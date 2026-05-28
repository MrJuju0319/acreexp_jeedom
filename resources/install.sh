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
  echo "$LOG_PREFIX $*"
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

check_python_modules() {
  "$VENV_DIR/bin/python3" - <<'PY'
import requests
import bs4
import yaml
import paho.mqtt.client
PY
}

progress 0
log "Installation depuis les ressources locales du plugin: $BASE_DIR"
require_file "$SRC_DIR/acre_exp_watchdog.py"
require_file "$SRC_DIR/acre_exp_status.py"
require_file "$SRC_DIR/acre_exp_command.py"
require_file "$REQ_FILE"

progress 5

log "Vérification des paquets système"
if command -v apt-get >/dev/null 2>&1; then
  export DEBIAN_FRONTEND=noninteractive
  packages=(
    python3
    python3-venv
    python3-pip
    python3-requests
    python3-bs4
    python3-yaml
    python3-paho-mqtt
    ca-certificates
  )
  missing=()
  for package in "${packages[@]}"; do
    dpkg -s "$package" >/dev/null 2>&1 || missing+=("$package")
  done
  if (( ${#missing[@]} > 0 )); then
    log "Installation paquets manquants: ${missing[*]}"
    run_as_root apt-get update
    run_as_root apt-get install -y "${missing[@]}"
  else
    log "Paquets système déjà présents"
  fi
else
  log "apt-get indisponible, vérifiez python3, venv et pip"
fi

progress 30

log "Normalisation des scripts embarqués"
find "$BASE_DIR/resources" -type f \( -name "*.sh" -o -name "*.py" -o -name "*.service" \) -exec sed -i 's/\r$//' {} +
chmod +x "$SRC_DIR/acre_exp_watchdog.py" "$SRC_DIR/acre_exp_status.py" "$SRC_DIR/acre_exp_command.py"

progress 45

log "Préparation du venv Python local"
if [[ -f "$VENV_DIR/pyvenv.cfg" ]] && grep -q '^include-system-site-packages = false' "$VENV_DIR/pyvenv.cfg"; then
  log "Recréation du venv pour utiliser les paquets système Jeedom/Debian"
  rm -rf "$VENV_DIR"
fi
if [[ ! -x "$VENV_DIR/bin/python3" ]]; then
  python3 -m venv --system-site-packages "$VENV_DIR"
fi
"$VENV_DIR/bin/python3" -m ensurepip --upgrade >/dev/null 2>&1 || true

progress 60

log "Vérification des modules Python"
if check_python_modules; then
  log "Modules Python OK"
else
  log "Modules Python manquants, installation via requirements embarqué"
  export PIP_DISABLE_PIP_VERSION_CHECK=1
  export PIP_NO_CACHE_DIR=1
  "$VENV_DIR/bin/python3" -m pip install --upgrade --timeout 60 --retries 1 -r "$REQ_FILE"
  check_python_modules
fi

progress 80

log "Contrôle syntaxe Python"
"$VENV_DIR/bin/python3" -m py_compile "$SRC_DIR/acre_exp_status.py" "$SRC_DIR/acre_exp_watchdog.py" "$SRC_DIR/acre_exp_command.py"

progress 90

log "Sécurisation des répertoires runtime"
mkdir -p "$DATA_DIR" "$STATE_DIR"
chmod 750 "$DATA_DIR" || true
chmod 700 "$STATE_DIR" || true
if [[ -f "$DATA_DIR/config.yml" ]]; then
  chmod 640 "$DATA_DIR/config.yml" || true
fi

if id www-data >/dev/null 2>&1; then
  run_as_root chown -R www-data:www-data "$DATA_DIR" "$VENV_DIR" "$SRC_DIR"
fi

find "$VENV_DIR" -type d -exec chmod 750 {} + || true
find "$VENV_DIR" -type f -exec chmod 640 {} + || true
find "$VENV_DIR/bin" -type f -exec chmod 750 {} + || true
chmod 750 "$SRC_DIR" || true
chmod 750 "$SRC_DIR/acre_exp_watchdog.py" "$SRC_DIR/acre_exp_status.py" "$SRC_DIR/acre_exp_command.py" || true

progress 100
log "Terminé"
rm -f "$PROGRESS_FILE" 2>/dev/null || true
exit 0
