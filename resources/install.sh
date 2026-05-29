#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

LOG_PREFIX="[acreexp][dependencies]"
BASE_DIR="$(cd "$(dirname "$0")/.." && pwd)"
SRC_DIR="$BASE_DIR/resources/acre_exp"
VENV_DIR="$BASE_DIR/resources/venv"
REQ_FILE="$BASE_DIR/resources/requirements.txt"
DATA_DIR="$BASE_DIR/data"
STATE_DIR="$DATA_DIR/state"
PROGRESS_FILE="${1:-${PROGRESS_FILE:-/tmp/jeedom/acreexp/dependance}}"

log() {
  local now
  now="$(date '+%Y-%m-%d %H:%M:%S' 2>/dev/null || true)"
  if [[ -n "$now" ]]; then
    echo "$LOG_PREFIX [$now] $*"
  else
    echo "$LOG_PREFIX $*"
  fi
}

log_cmd() {
  log "+ $*"
  "$@"
}

log_kv() {
  log "$1=$2"
}

progress() {
  local value="$1"
  mkdir -p "$(dirname "$PROGRESS_FILE")" 2>/dev/null || true
  printf '%s' "$value" > "$PROGRESS_FILE" 2>/dev/null || true
  log "progress=${value}%"
}

on_error() {
  local code=$?
  log "ERREUR: installation interrompue ligne ${BASH_LINENO[0]} (code ${code})"
  progress 0 || true
  rm -f "$PROGRESS_FILE" 2>/dev/null || true
  exit "$code"
}
trap on_error ERR

run_as_root() {
  if [[ "${EUID:-$(id -u)}" -eq 0 ]]; then
    "$@"
  elif command -v sudo >/dev/null 2>&1; then
    sudo "$@"
  else
    echo "$LOG_PREFIX sudo introuvable pour: $*" >&2
    return 1
  fi
}

require_file() {
  local file="$1"
  if [[ ! -f "$file" ]]; then
    log "ERREUR: fichier requis absent: $file"
    exit 1
  fi
}

show_environment() {
  log_kv "Utilisateur courant" "$(id -un 2>/dev/null || echo unknown) (uid=$(id -u 2>/dev/null || echo unknown))"
  log_kv "Dossier plugin" "$BASE_DIR"
  log_kv "Dossier scripts Python" "$SRC_DIR"
  log_kv "Venv Python" "$VENV_DIR"
  log_kv "Requirements" "$REQ_FILE"
  log_kv "Dossier runtime data" "$DATA_DIR"
  log_kv "Dossier runtime state" "$STATE_DIR"
  log_kv "Fichier progression" "$PROGRESS_FILE"
  if command -v python3 >/dev/null 2>&1; then
    log_kv "Python système" "$(command -v python3) ($(python3 --version 2>&1))"
  else
    log "Python système introuvable dans PATH"
  fi
  if command -v pip3 >/dev/null 2>&1; then
    log_kv "pip système" "$(command -v pip3) ($(pip3 --version 2>&1))"
  else
    log "pip3 système introuvable dans PATH"
  fi
}

show_venv_versions() {
  "$VENV_DIR/bin/python3" - <<'PY'
from importlib import metadata
import sys
print(f"Python venv: {sys.executable} ({sys.version.split()[0]})")
for package in ("pip", "setuptools", "requests", "beautifulsoup4", "PyYAML", "paho-mqtt"):
    try:
        print(f"{package}: {metadata.version(package)}")
    except Exception as exc:
        print(f"{package}: absent ({exc})")
PY
}

check_python_modules() {
  "$VENV_DIR/bin/python3" - <<'PY'
from importlib import metadata


def version_tuple(name):
    raw = metadata.version(name).split("+", 1)[0]
    parts = []
    for part in raw.split("."):
        digits = ""
        for char in part:
            if not char.isdigit():
                break
            digits += char
        parts.append(int(digits or 0))
    while len(parts) < 3:
        parts.append(0)
    return tuple(parts[:3])

checks = {
    "requests": (2, 32, 4),
    "beautifulsoup4": (4, 12, 3),
    "PyYAML": (6, 0, 1),
    "paho-mqtt": (2, 1, 0),
}
for package, expected in checks.items():
    installed = version_tuple(package)
    if installed != expected:
        raise SystemExit(f"{package} {metadata.version(package)} différent de la version attendue {expected}")

import requests
import bs4
import yaml
import paho.mqtt.client
PY
}

progress 0
log "Début installation dépendances acreexp"
show_environment
log "Vérification des fichiers embarqués obligatoires"
require_file "$SRC_DIR/acre_exp_watchdog.py"; log "OK fichier: $SRC_DIR/acre_exp_watchdog.py"
require_file "$SRC_DIR/acre_exp_status.py"; log "OK fichier: $SRC_DIR/acre_exp_status.py"
require_file "$SRC_DIR/acre_exp_command.py"; log "OK fichier: $SRC_DIR/acre_exp_command.py"
require_file "$REQ_FILE"; log "OK fichier: $REQ_FILE"
log "Contenu requirements.txt:"; sed 's/^/[requirements] /' "$REQ_FILE"

progress 5

log "Vérification des paquets système de base"
if command -v apt-get >/dev/null 2>&1; then
  log_kv "apt-get" "$(command -v apt-get)"
  export DEBIAN_FRONTEND=noninteractive
  packages=(
    python3
    python3-venv
    python3-pip
    ca-certificates
  )
  missing=()
  log "Paquets requis: ${packages[*]}"
  for package in "${packages[@]}"; do
    if dpkg -s "$package" >/dev/null 2>&1; then
      version="$(dpkg-query -W -f='${Version}' "$package" 2>/dev/null || echo unknown)"
      log "OK paquet système: $package ($version)"
    else
      log "Paquet système manquant: $package"
      missing+=("$package")
    fi
  done
  if (( ${#missing[@]} > 0 )); then
    log "Installation paquets manquants: ${missing[*]}"
    log_cmd run_as_root apt-get update
    log_cmd run_as_root apt-get install -y "${missing[@]}"
  else
    log "Paquets système déjà présents"
  fi
else
  log "apt-get indisponible, vérifiez python3, venv et pip"
fi

progress 30

log "Normalisation des scripts embarqués"
script_count="$(find "$BASE_DIR/resources" -type f \( -name "*.sh" -o -name "*.py" -o -name "*.service" \) | wc -l)"
log "Suppression CRLF sur $script_count fichier(s) script/service"
find "$BASE_DIR/resources" -type f \( -name "*.sh" -o -name "*.py" -o -name "*.service" \) -exec sed -i 's/\r$//' {} +
log "Application des droits exécutables sur les scripts Python"
chmod +x "$SRC_DIR/acre_exp_watchdog.py" "$SRC_DIR/acre_exp_status.py" "$SRC_DIR/acre_exp_command.py"

progress 45

log "Préparation du venv Python local isolé"
if [[ -d "$VENV_DIR" ]]; then
  log "Nettoyage de l'ancien environnement virtuel pour une mise à jour propre..."
  rm -rf "$VENV_DIR"
fi

log "Création du venv isolé: python3 -m venv $VENV_DIR"
python3 -m venv "$VENV_DIR"

log "Activation ensurepip dans le venv"
"$VENV_DIR/bin/python3" -m ensurepip --upgrade >/dev/null 2>&1 || log "ensurepip indisponible ou déjà initialisé"
log "Etat du venv avant installation des modules:"
show_venv_versions | sed 's/^/[venv] /'

progress 60

log "Installation et vérification des modules Python isolés"
export PIP_DISABLE_PIP_VERSION_CHECK=1
export PIP_NO_CACHE_DIR=1
log "Mise à jour pip/setuptools/wheel dans le venv"
"$VENV_DIR/bin/python3" -m pip install --upgrade --timeout 60 --retries 1 pip setuptools wheel
log "Installation requirements: $REQ_FILE"
"$VENV_DIR/bin/python3" -m pip install --upgrade --timeout 60 --retries 1 -r "$REQ_FILE"
log "Versions installées après pip install:"
show_venv_versions | sed 's/^/[venv] /'
log "Contrôle imports et versions Python exactes"
check_python_modules
log "Contrôle cohérence pip check"
"$VENV_DIR/bin/python3" -m pip check

progress 80

log "Nettoyage du cache Python..."
rm -rf "$SRC_DIR/__pycache__" 2>/dev/null || true
find "$SRC_DIR" -name "*.pyc" -delete 2>/dev/null || true

log "Contrôle syntaxe Python"
for script in "$SRC_DIR/acre_exp_status.py" "$SRC_DIR/acre_exp_watchdog.py" "$SRC_DIR/acre_exp_command.py"; do
  log "Compilation Python: $script"
  "$VENV_DIR/bin/python3" -m py_compile "$script"
done

progress 90

log "Sécurisation des répertoires runtime"
log "Création dossiers runtime: $DATA_DIR et $STATE_DIR"
mkdir -p "$DATA_DIR" "$STATE_DIR"
log "chmod 750 $DATA_DIR"
chmod 750 "$DATA_DIR" || true
log "chmod 700 $STATE_DIR"
chmod 700 "$STATE_DIR" || true
if [[ -f "$DATA_DIR/config.yml" ]]; then
  log "chmod 600 $DATA_DIR/config.yml"
  chmod 600 "$DATA_DIR/config.yml" || true
else
  log "Aucun config.yml runtime à sécuriser pour le moment"
fi

if id www-data >/dev/null 2>&1; then
  log "Protection code/venv: propriétaire root, groupe www-data, écriture interdite à www-data"
  run_as_root chown -R root:www-data "$VENV_DIR" "$SRC_DIR"
  log "Dossier data writable par Jeedom: propriétaire www-data"
  run_as_root chown -R www-data:www-data "$DATA_DIR"
else
  log "Utilisateur www-data absent: chown ignoré"
fi

venv_dir_count="$(find "$VENV_DIR" -type d | wc -l)"
venv_file_count="$(find "$VENV_DIR" -type f | wc -l)"
log "Application permissions venv: $venv_dir_count dossier(s), $venv_file_count fichier(s)"
find "$VENV_DIR" -type d -exec chmod 750 {} + || true
find "$VENV_DIR" -type f -exec chmod 640 {} + || true
find "$VENV_DIR/bin" -type f -exec chmod 750 {} + || true
log "Application permissions scripts embarqués"
chmod 750 "$SRC_DIR" || true
chmod 750 "$SRC_DIR"/*.py || true
log "Résumé final des versions Python isolées:"
show_venv_versions | sed 's/^/[venv] /'

progress 100
log "Installation dépendances acreexp terminée avec succès"
log "Suppression du fichier progression: $PROGRESS_FILE"
rm -f "$PROGRESS_FILE" 2>/dev/null || true
exit 0