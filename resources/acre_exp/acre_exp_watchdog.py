#!/usr/bin/env python3
# -*- coding: utf-8 -*-

import os, re, sys, time, argparse, signal, logging, warnings, threading
import queue
import yaml
import requests
from bs4 import BeautifulSoup
from http.cookiejar import MozillaCookieJar
from typing import Dict, Optional

from acre_exp_status import SPCClient as StatusSPCClient

# Watchdog lancé par Jeedom : il lit la centrale en boucle, publie les états MQTT et traite les commandes reçues.
PLUGIN_ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
DEFAULT_CONFIG_FILE = os.path.join(PLUGIN_ROOT, "data", "config.yml")

AREA_STATE_LABELS = {
    0: "MHS",
    1: "MES",
    2: "MES Partiel A",
    3: "MES Partiel B",
    4: "Alarme",
}

# paho-mqtt v2.x (API V5) recommandé — compatibilité assurée avec v1.x
try:
    from paho.mqtt import client as mqtt
except Exception:
    print("[ERREUR] paho-mqtt non disponible : relancez les dépendances du plugin acreexp")
    sys.exit(1)

try:
    from paho.mqtt.client import CallbackAPIVersion
except Exception:
    CallbackAPIVersion = None  # paho-mqtt < 1.6

# Charge la configuration runtime écrite par PHP juste avant le démarrage du démon.
def load_cfg(path: str):
    with open(path, "r", encoding="utf-8") as f:
        return yaml.safe_load(f) or {}

def _redact_session(value: str) -> str:
    if not value:
        return ""
    value = str(value)
    if len(value) <= 8:
        return "***"
    return value[:4] + "..." + value[-4:]

def ensure_dir(p):
    import pathlib
    pathlib.Path(p).mkdir(parents=True, exist_ok=True)


def _coerce_bool(value, default: bool) -> bool:
    if isinstance(value, bool):
        return value
    if value is None:
        return default
    if isinstance(value, (int, float)):
        return bool(value)
    if isinstance(value, str):
        normalized = value.strip().lower()
        if not normalized:
            return default
        true_tokens = {"1", "true", "yes", "y", "on", "oui"}
        false_tokens = {"0", "false", "no", "n", "off", "non"}
        if normalized in true_tokens:
            return True
        if normalized in false_tokens:
            return False
    return default


def _coerce_float(value, default: float, min_value: float) -> float:
    try:
        result = float(value)
    except Exception:
        result = default
    if result < min_value:
        return min_value
    return result


def _coerce_int(value, default: int, min_value: int, max_value: int) -> int:
    try:
        result = int(value)
    except Exception:
        result = default
    if result < min_value:
        return min_value
    if result > max_value:
        return max_value
    return result


# Client SPC en mode supervision : il réutilise le parser du scan ponctuel et renforce la gestion de session.
class SPCClient(StatusSPCClient):
    def __init__(self, cfg: dict, debug: bool = False):
        super().__init__(cfg, debug)

    def _last_login_too_recent(self) -> bool:
        try:
            data = self._load_session_cache()
            last = float(data.get("time", 0) or 0)
        except Exception:
            last = 0.0
        delta = time.time() - last
        too_recent = delta < self.min_login_interval
        if too_recent and self.debug:
            logging.debug("Dernière tentative de login il y a %.1fs — attente min %ss", delta, self.min_login_interval)
        return too_recent

    # Vérifie qu'un SID SPC en cache existe sans requête de ping : le fetch suivant gérera une session expirée.
    def _session_valid(self, sid: str) -> bool:
        if not sid:
            return False
        # On évite de charger spc_home à chaque cycle rapide. Si la centrale a fermé la session,
        # fetch() recevra la page de login, purgera le cache et relancera une authentification.
        return True

    # Connexion à la centrale avec les identifiants fournis dans Jeedom, puis sauvegarde du SID et des cookies.
    def _do_login(self) -> str:
        if self.debug:
            logging.debug("Connexion SPC…")
        try:
            self._get(f"{self.host}/login.htm")
        except Exception:
            if self.debug:
                logging.debug("Pré-chargement login.htm échoué", exc_info=True)
        url = f"{self.host}/login.htm?action=login&language={self.lang}"
        try:
            r = self._post(
                url,
                {"userid": self.user, "password": self.pin},
                allow_redirects=True,
                referer=f"{self.host}/login.htm",
            )
        except Exception:
            if self.debug:
                logging.debug("POST login échoué", exc_info=True)
            return ""

        sid = self._extract_session(getattr(r, "url", "")) or self._extract_session(r.text)
        if self.debug:
            logging.debug("Login SID=%s", _redact_session(sid) or "(aucun)")
        if sid:
            self._save_session_cache(sid)
            self._save_cookies()
            return sid
        return ""

    # Fournit une session valide au watchdog en évitant les reconnexions trop rapprochées.
    def get_or_login(self) -> str:
        data = self._load_session_cache()
        sid = data.get("session", "")
        if sid:
            if self._session_valid(sid):
                return sid
            if self.debug:
                logging.debug("Session cache invalide — purge")
            self._reset_session_state()
            sid = ""

        if self._last_login_too_recent():
            time.sleep(2)
            cached_sid = data.get("session", "")
            if cached_sid and self._session_valid(cached_sid):
                return cached_sid

        sid = self._do_login()
        if sid:
            return sid

        logging.warning("SPC: login échoué, purge du cache et nouvel essai")
        self._reset_session_state()
        if self._last_login_too_recent():
            time.sleep(2)
        return self._do_login()

    @staticmethod
    def _extract_session(text_or_url):
        if not text_or_url:
            return ""
        m = re.search(r"[?&]session=([0-9A-Za-zx]+)", text_or_url)
        if m:
            return m.group(1)
        m = re.search(r"secure\.htm\?[^\"'>]*session=([0-9A-Za-zx]+)", text_or_url)
        return m.group(1) if m else ""

    @staticmethod
    def _is_login_response(resp_text: str, resp_url: str, expect_table: bool) -> bool:
        if resp_url and "login.htm" in resp_url.lower():
            return True
        if not expect_table:
            return False
        low = resp_text.lower()
        has_user = ('name="userid"' in low) or ('id="userid"' in low) or ("id='userid'" in low)
        has_pass = ('name="password"' in low) or ('id="password"' in low) or ("id='password'" in low)
        if has_user and has_pass:
            return True
        return "utilisateur déconnecté" in low

    @staticmethod
    def _normalize_state_text(txt: str) -> str:
        return (txt or "").strip().lower()

    @classmethod
    def zone_bin(cls, zone) -> int:
        # Convention: 1 = zone FERMÉE (normal/repos/isolée/inhibée), 0 = zone OUVERTE (alarme/active/trouble).
        if isinstance(zone, dict):
            etat = zone.get("etat")
            if isinstance(etat, int):
                if etat == 1:
                    return 0
                if etat in (0, 2, 3):
                    return 1
                if etat >= 4:
                    return 0
            etat_txt = zone.get("etat_txt")
        else:
            etat_txt = zone

        s = cls._normalize_state_text(etat_txt)
        if any(x in s for x in ("activ", "alarm", "alarme", "trouble", "défaut", "defaut")):
            return 0
        if any(x in s for x in ("normal", "repos", "isol", "inhib")):
            return 1
        return -1

    @classmethod
    def area_num(cls, area) -> int:
        if isinstance(area, dict):
            etat = area.get("etat")
            if isinstance(etat, int) and etat >= 0:
                return etat
            etat_txt = area.get("etat_txt")
        else:
            etat_txt = area

        s = cls._normalize_state_text(etat_txt)
        if not s:
            return -1
        if "nuit" in s or "night" in s:
            return 2
        if "partiel b" in s or "partielle b" in s or "partial b" in s or "part b" in s:
            return 3
        if "partiel a" in s or "partielle a" in s or "partial a" in s or "part a" in s:
            return 2
        if "mes partiel" in s or "mes partielle" in s or "partiel" in s or "partielle" in s or "partial" in s:
            return 2
        if "mes totale" in s or "total" in s or "totale" in s or "tot" in s:
            return 1
        if "alarme" in s:
            return 4
        if "mhs" in s or "désarm" in s or "desarm" in s or "desactiv" in s or "desactive" in s:
            return 0
        return -1

    @staticmethod
    def area_action_labels(area) -> Dict[str, str]:
        defaults = {
            "fullset": "MES",
            "unset": "MHS",
            "partset_a": "MES Partiel A",
            "partset_b": "MES Partiel B",
        }
        if not isinstance(area, dict):
            return defaults
        actions = area.get("actions")
        if not isinstance(actions, dict):
            return defaults
        labels = dict(defaults)
        for key, fallback in defaults.items():
            value = str(actions.get(key) or "").strip()
            if value and value not in ("0", "1"):
                labels[key] = value
        return labels

    @classmethod
    def area_state_label(cls, area) -> str:
        if isinstance(area, dict):
            label = str(area.get("etat_label") or "").strip()
            if label:
                return label
            raw = str(area.get("etat_txt") or "").strip()
            if raw and not raw.isdigit():
                labels = cls.area_action_labels(area)
                norm = StatusSPCClient._normalize_label(raw)
                if any(k in norm for k in ("partiel b", "partielle b", "partial b", "part b")):
                    return labels.get("partset_b") or AREA_STATE_LABELS[3]
                if any(k in norm for k in ("partiel a", "partielle a", "partial a", "part a")):
                    return labels.get("partset_a") or AREA_STATE_LABELS[2]
                if any(k in norm for k in ("mes totale", "total", "totale", "fullset")):
                    return labels.get("fullset") or AREA_STATE_LABELS[1]
                if any(k in norm for k in ("mhs", "desarm", "desactive", "unset")):
                    return labels.get("unset") or AREA_STATE_LABELS[0]
                return raw
            state = cls.area_num(area)
            labels = cls.area_action_labels(area)
        else:
            state = cls.area_num(area)
            labels = cls.area_action_labels({})
        if state == 0:
            return labels.get("unset") or AREA_STATE_LABELS[0]
        if state == 1:
            return labels.get("fullset") or AREA_STATE_LABELS[1]
        if state == 2:
            return labels.get("partset_a") or AREA_STATE_LABELS[2]
        if state == 3:
            return labels.get("partset_b") or AREA_STATE_LABELS[3]
        if state == 4:
            return AREA_STATE_LABELS[4]
        return ""

    @staticmethod
    def zone_id_from_name(zone) -> str:
        if isinstance(zone, dict):
            name = zone.get("zone") or zone.get("zname") or zone.get("name") or ""
        else:
            name = zone or ""
        m = re.match(r"^\s*(\d+)\b", name)
        if m:
            return m.group(1)
        slug = re.sub(r"[^a-zA-Z0-9]+", "_", name).strip("_").lower()
        return slug or "unknown"

    @staticmethod
    def zone_name(zone) -> str:
        if isinstance(zone, dict):
            return zone.get("zone") or zone.get("zname") or ""
        return str(zone or "")

    @staticmethod
    def zone_sector(zone) -> str:
        if isinstance(zone, dict):
            return zone.get("secteur") or zone.get("sect") or ""
        return ""

    @staticmethod
    def zone_input(zone) -> int:
        if isinstance(zone, dict):
            entree = zone.get("entree")
            if isinstance(entree, int) and entree in (0, 1, 2, 3, 4):
                return entree
            entree_txt = zone.get("entree_txt")
            etat_val = zone.get("etat") if isinstance(zone.get("etat"), int) else None
        else:
            entree_txt = zone
            etat_val = None

        s = SPCClient._normalize_state_text(entree_txt)
        if "isol" in s:
            return 2
        if "inhib" in s:
            return 3
        if "test" in s or "jdb" in s or "walk" in s:
            return 4
        if "ferm" in s:
            return 0
        if "ouvr" in s or "alarm" in s:
            return 1
        if etat_val is not None:
            if etat_val == 2:
                return 2
            if etat_val == 3:
                return 3
            if etat_val == 4:
                return 4
            if etat_val == 1:
                return 1
            if etat_val == 0:
                return 0
            if etat_val >= 4:
                return 1
        return -1

    @staticmethod
    def zone_input_label(value) -> str:
        labels = {
            0: "Fermée",
            1: "Ouverte",
            2: "Isolée",
            3: "Inhibée",
            4: "Test JDB",
        }
        try:
            code = int(value)
        except Exception:
            return str(value or "")
        return labels.get(code, str(value))

    @classmethod
    def door_id(cls, door) -> str:
        if isinstance(door, dict):
            did = door.get("id") or door.get("door")
            if did:
                return str(did).strip()
        return cls.door_id_from_name(door)

    @staticmethod
    def door_name(door) -> str:
        if isinstance(door, dict):
            return str(door.get("door") or door.get("name") or "").strip()
        return str(door or "")

    @staticmethod
    def door_zone(door) -> str:
        if isinstance(door, dict):
            return str(door.get("zone") or "").strip()
        return ""

    @staticmethod
    def door_sector(door) -> str:
        if isinstance(door, dict):
            return str(door.get("secteur") or door.get("sector") or "").strip()
        return ""

    @classmethod
    def door_drs(cls, door) -> int:
        if isinstance(door, dict):
            val = door.get("drs")
            if isinstance(val, int) and val >= 0:
                return val
            txt = door.get("drs_txt")
            color = door.get("drs_color")
        else:
            txt = None
            color = ""
        if not txt and not color:
            return -1
        return StatusSPCClient._map_door_release_state(txt, color)

    @classmethod
    def door_state(cls, door) -> int:
        if isinstance(door, dict):
            state = door.get("etat")
            if isinstance(state, int) and state >= 0:
                return state
            txt = door.get("etat_txt")
        else:
            txt = door
        if not txt:
            return -1
        return StatusSPCClient._map_door_state(txt)

    @staticmethod
    def output_id(output) -> str:
        if isinstance(output, dict):
            oid = output.get("id") or output.get("interaction")
            if oid is not None:
                return str(oid).strip()
        return str(output or "").strip()

    @staticmethod
    def output_name(output) -> str:
        if isinstance(output, dict):
            return str(output.get("name") or "").strip()
        return str(output or "").strip()

    @staticmethod
    def output_state(output) -> int:
        if isinstance(output, dict):
            state = output.get("state")
            if isinstance(state, int):
                return state
        return -1

    @staticmethod
    def output_state_txt(output) -> str:
        if isinstance(output, dict):
            return str(output.get("state_txt") or "").strip()
        return str(output or "").strip()

    @staticmethod
    def output_button(output, kind: str) -> Dict[str, str]:
        if not isinstance(output, dict):
            return {}
        key = "button_on" if kind == "on" else "button_off" if kind == "off" else kind
        button = output.get(key)
        if isinstance(button, dict):
            name = str(button.get("name") or "").strip()
            value = str(button.get("value") or "").strip()
            if name:
                return {"name": name, "value": value}
        return {}

    @staticmethod
    def area_id(area) -> str:
        if isinstance(area, dict):
            sid = area.get("sid")
            if sid:
                return str(sid).strip()
            label = area.get("secteur") or ""
            m = re.match(r"^\s*(\d+)\b", label)
            if m:
                return m.group(1)
            name = area.get("nom")
            if name:
                return SPCClient.zone_id_from_name(name)
        return ""

    # Récupère les informations actives selon la configuration : zones, secteurs, portes, sorties et centrale.
    def fetch(self, include=None):
        data = super().fetch_status(include=include)
        if isinstance(data, dict) and data.get("error") == "Impossible d’obtenir une session":
            logging.warning("SPC: session invalide — purge du cache et nouvel essai")
            self._reset_session_state()
            data = super().fetch_status(include=include)
        if not isinstance(data, dict):
            return {"zones": [], "areas": [], "doors": [], "outputs": [], "controller": []}
        if "error" in data:
            raise RuntimeError(data["error"])

        zones = data.get("zones", [])
        for z in zones:
            if isinstance(z, dict):
                if not z.get("id"):
                    z["id"] = self.zone_id_from_name(z)

        areas = data.get("areas", [])
        for a in areas:
            if isinstance(a, dict):
                sid = self.area_id(a)
                if sid:
                    a.setdefault("sid", sid)

        doors = data.get("doors", [])
        for d in doors:
            if isinstance(d, dict):
                if not d.get("id"):
                    d["id"] = self.door_id(d)

        outputs = data.get("outputs", [])
        for o in outputs:
            if isinstance(o, dict):
                if not o.get("id"):
                    o["id"] = self.output_id(o)

        controller = data.get("controller", [])

        return {"zones": zones, "areas": areas, "doors": doors, "outputs": outputs, "controller": controller}

    @staticmethod
    def _normalize_command(cmd: str) -> str:
        return StatusSPCClient._normalize_label(cmd)

    def _resolve_area_suffix(self, area_id: str):
        if area_id is None:
            raise ValueError("identifiant de secteur manquant")

        raw = str(area_id).strip()
        if not raw:
            raise ValueError("identifiant de secteur vide")

        norm = self._normalize_command(raw)
        if raw == "0" or norm in ("0", "all", "tous", "all_secteurs", "tous_secteurs", "toussecteurs", "allareas"):
            return "0", "all_areas", "Tous Secteurs"

        if norm.startswith("area") and norm[4:].isdigit():
            raw = norm[4:]

        if raw.isdigit():
            num = str(int(raw))
            return num, f"area{num}", ""

        # Essayer de retrouver par nom de secteur connu
        try:
            data = self.fetch()
        except Exception:
            data = {"areas": []}
        for area in data.get("areas", []):
            sid = str(area.get("sid") or "").strip()
            label = str(area.get("nom") or area.get("secteur") or "").strip()
            if sid:
                if sid == raw:
                    return sid, f"area{sid}", label
                if sid.isdigit() and self._normalize_command(sid) == norm:
                    num = str(int(sid))
                    return num, f"area{num}", label
            if label and self._normalize_command(label) == norm:
                sid = str(area.get("sid") or self.area_id(area) or "").strip()
                if sid:
                    num = sid if not sid.isdigit() else str(int(sid))
                    return num, ("all_areas" if num == "0" else f"area{num}"), label

        raise ValueError(f"secteur '{raw}' introuvable")

    def _command_to_button(self, area_suffix: str, command: str):
        norm = self._normalize_command(command)
        if not norm:
            raise ValueError("commande vide")

        mapping = {
            "fullset": {
                "mode": 1,
                "tokens": {"1", "mes", "fullset", "set"},
                "label": "MES totale",
            },
            "partset_a": {
                "mode": 2,
                "tokens": {"2", "part", "nuit", "nightset", "partseta", "partset_a", "mes_partiel_a", "mes_partielle_a"},
                "label": "MES Partiel A",
            },
            "partset_b": {
                "mode": 3,
                "tokens": {"3", "partb", "partsetb", "partset_b", "mes_partiel_b", "mes_partielle_b"},
                "label": "MES Partiel B",
            },
            "unset": {
                "mode": 0,
                "tokens": {"0", "mhs", "unset"},
                "label": "MHS",
            },
        }

        for action, info in mapping.items():
            if norm in info["tokens"]:
                mode = info["mode"]
                label = info.get("token_labels", {}).get(norm) or info.get("label") or action
                return action, mode, label, norm

        raise ValueError(f"commande '{command}' inconnue")

    def _area_button_candidates(self, action: str, area_num: str, area_suffix: str):
        if area_num == "0" or area_suffix == "all_areas":
            candidates = [
                f"{action}_all_areas",
                f"{action}_allareas",
                f"{action}_area0",
                f"{action}0",
            ]
            if action == "fullset":
                candidates.extend(["fullset_all", "set_all_areas"])
            if action == "unset":
                candidates.extend(["unset_all", "mhs_all_areas"])
            return candidates

        candidates = [
            f"{action}_area{area_num}",
            f"{action}_area_{area_num}",
            f"{action}{area_num}",
            f"{action}_{area_num}",
        ]
        if action == "fullset":
            candidates.extend([
                f"fullset_force{area_num}",
                f"fullset_force_area{area_num}",
                f"set_area{area_num}",
                f"set{area_num}",
            ])
        elif action == "unset":
            candidates.extend([
                f"mhs_area{area_num}",
                f"mhs{area_num}",
                f"unset_area{area_num}",
                f"unset{area_num}",
            ])
        return candidates

    def _resolve_area_button_from_html(self, html: str, action: str, area_num: str, area_suffix: str):
        candidates = self._area_button_candidates(action, area_num, area_suffix)
        candidate_set = set(candidates)
        soup = BeautifulSoup(html or "", "html.parser")
        disabled_matches = []

        for input_node in soup.find_all("input"):
            name = str(input_node.get("name") or "").strip()
            if not name or name not in candidate_set:
                continue
            disabled = input_node.has_attr("disabled") or input_node.has_attr("DISABLED")
            if disabled:
                disabled_matches.append(name)
                continue
            return name

        if disabled_matches:
            raise RuntimeError("commande secteur indisponible sur la centrale (bouton désactivé: " + ", ".join(disabled_matches) + ")")

        available = []
        for input_node in soup.find_all("input"):
            name = str(input_node.get("name") or "").strip()
            if not name:
                continue
            if "area" in name or re.search(r"(fullset|partset|unset|mhs|force)\d+$", name):
                available.append(name)
        suffix = ". Boutons vus: " + ", ".join(available[:12]) if available else ""
        raise RuntimeError("bouton de commande secteur introuvable pour " + action + "/" + area_suffix + suffix)

    def _area_current_mode(self, area_num: str):
        try:
            data = self.fetch(include={"zones": False, "areas": True, "doors": False, "outputs": False, "controller": False})
        except TypeError:
            data = self.fetch()
        except Exception:
            return None, ""
        for area in data.get("areas", []):
            sid = str(area.get("sid") or "").strip() if isinstance(area, dict) else ""
            if sid.isdigit():
                sid = str(int(sid))
            if sid != str(area_num):
                continue
            label = str(area.get("nom") or area.get("secteur") or sid).strip() if isinstance(area, dict) else sid
            return self.area_num(area), label
        return None, ""

    # Envoie une action secteur à la centrale en retrouvant le bouton HTML correspondant.
    def send_area_command(self, area_id: str, command: str):
        area_num, suffix, area_label = self._resolve_area_suffix(area_id)
        action, mode, mode_label, matched = self._command_to_button(suffix, command)
        current_mode, current_label = self._area_current_mode(area_num)
        if current_mode == mode:
            return {
                "ok": True,
                "area_id": area_num or "0",
                "mode": mode,
                "button": action,
                "label": current_label or area_label or area_num or suffix,
                "mode_label": mode_label,
                "token": matched,
                "noop": True,
            }


        sid = self.get_or_login()
        if not sid:
            raise RuntimeError("Impossible d’obtenir une session")

        def _post_action(current_sid):
            url = f"{self.host}/secure.htm?session={current_sid}&page=system_summary&action=update"
            referer = f"{self.host}/secure.htm?session={current_sid}&page=system_summary"
            summary = self._get(referer, referer=referer)
            button = self._resolve_area_button_from_html(summary.text, action, area_num, suffix)
            data = {button: "1"}
            if suffix.startswith("area"):
                num = suffix[4:]
                if num:
                    data[f"area_{num}_expanded"] = "1"
            return self._post(url, data=data, referer=referer)

        try:
            r = _post_action(sid)
        except Exception as exc:
            logging.debug("POST commande secteur échoué, tentative relogin", exc_info=True)
            sid = self._do_login()
            if not sid:
                raise RuntimeError(f"Impossible d’envoyer la commande ({exc})")
            r = _post_action(sid)

        if self._is_login_response(getattr(r, "text", ""), getattr(r, "url", ""), True):
            sid = self._do_login()
            if not sid:
                raise RuntimeError("Session expirée, relogin impossible")
            r = _post_action(sid)
            if self._is_login_response(getattr(r, "text", ""), getattr(r, "url", ""), True):
                raise RuntimeError("Commande refusée (retour page login)")

        label = area_label or area_num or suffix
        return {
            "ok": True,
            "area_id": area_num or "0",
            "mode": mode,
            "button": action,
            "label": label,
            "mode_label": mode_label,
            "token": matched,
        }

    def _resolve_zone_number(self, zone_id: str):
        if zone_id is None:
            raise ValueError("identifiant de zone manquant")

        raw = str(zone_id).strip()
        if not raw:
            raise ValueError("identifiant de zone vide")

        norm = self._normalize_command(raw)

        candidate_numbers = []
        if raw.isdigit():
            candidate_numbers.append(str(int(raw)))
        if norm.startswith("zone") and norm[4:].isdigit():
            candidate_numbers.append(str(int(norm[4:])))
        if norm.startswith("z") and norm[1:].isdigit():
            candidate_numbers.append(str(int(norm[1:])))

        fallback_label = ""
        if candidate_numbers:
            fallback_label = f"Zone {candidate_numbers[0]}"

        try:
            data = self.fetch()
        except Exception:
            data = {"zones": []}

        for zone in data.get("zones", []):
            zid = str(zone.get("id") or self.zone_id_from_name(zone) or "").strip()
            if not zid:
                continue
            zid_norm = zid if not zid.isdigit() else str(int(zid))
            zone_label = self.zone_name(zone) or zid_norm or fallback_label or f"Zone {zid_norm or zid}"
            zone_label_no_num = re.sub(r"^\s*\d+\s*", "", zone_label).strip()
            sector_label = self.zone_sector(zone)
            sector_label_no_num = re.sub(r"^\s*\d+\s*", "", sector_label or "").strip()

            candidates = [
                zid,
                zid_norm,
                self.zone_name(zone),
                zone_label_no_num,
                sector_label,
                sector_label_no_num,
                self.zone_id_from_name(zone),
            ]
            for candidate in candidates:
                if not candidate:
                    continue
                candidate = str(candidate).strip()
                cand_norm = self._normalize_command(candidate)
                if candidate == raw or (cand_norm and cand_norm == norm):
                    return zid_norm or zid, zone_label

            if zid_norm and zid_norm in candidate_numbers:
                return zid_norm, zone_label

        if candidate_numbers:
            return candidate_numbers[0], fallback_label or f"Zone {candidate_numbers[0]}"

        raise ValueError(f"zone '{raw}' introuvable")

    def _zone_command_to_button(self, zone_num: str, command: str):
        norm = self._normalize_command(command)
        if not norm:
            raise ValueError("commande vide")

        mapping = {
            "inhibit": {
                "tokens": {"inhibit"},
                "button": "inhibit",
                "value": "Inhiber",
                "label": "Inhiber",
            },
            "uninhibit": {
                "tokens": {"uninhibit"},
                "button": "uninhibit",
                "value": "Dé-Inhiber",
                "label": "Dé-Inhiber",
            },
            "isolate": {
                "tokens": {"isolate"},
                "button": "isolate",
                "value": "Isoler",
                "label": "Isoler",
            },
            "unisolate": {
                "tokens": {"unisolate"},
                "button": "unisolate",
                "value": "Dé-Isoler",
                "label": "Dé-Isoler",
            },
            "soak": {
                "tokens": {"testjdb"},
                "button": "soak",
                "value": "TestJDB",
                "label": "Test JDB",
            },
            "restore": {
                "tokens": {"restore"},
                "button": "restore",
                "value": "Restaurer",
                "label": "Restaurer",
            },
        }

        for action, info in mapping.items():
            if norm in info["tokens"]:
                button = f"{info['button']}{zone_num}"
                return button, info["value"], action, info["label"]

        raise ValueError(f"commande '{command}' inconnue")

    # Envoie une action zone, par exemple inhiber, isoler ou restaurer.
    def send_zone_command(self, zone_id: str, command: str):
        zone_num, zone_label = self._resolve_zone_number(zone_id)
        button, value, action, action_label = self._zone_command_to_button(zone_num, command)

        sid = self.get_or_login()
        if not sid:
            raise RuntimeError("Impossible d’obtenir une session")

        def _post_action(current_sid):
            url = (
                f"{self.host}/secure.htm?session={current_sid}&page=status_zones"
                f"&action=update&zone={zone_num}"
            )
            referer = f"{self.host}/secure.htm?session={current_sid}&page=status_zones"
            data = {button: value}
            return self._post(url, data=data, referer=referer)

        try:
            r = _post_action(sid)
        except Exception as exc:
            logging.debug("POST commande zone échoué, tentative relogin", exc_info=True)
            sid = self._do_login()
            if not sid:
                raise RuntimeError(f"Impossible d’envoyer la commande zone ({exc})")
            r = _post_action(sid)

        if self._is_login_response(getattr(r, "text", ""), getattr(r, "url", ""), True):
            sid = self._do_login()
            if not sid:
                raise RuntimeError("Session expirée, relogin impossible")
            r = _post_action(sid)
            if self._is_login_response(getattr(r, "text", ""), getattr(r, "url", ""), True):
                raise RuntimeError("Commande zone refusée (retour page login)")

        label = zone_label or f"Zone {zone_num}"
        return {
            "ok": True,
            "zone_id": zone_num,
            "button": button,
            "action": action,
            "action_label": action_label,
            "label": label,
        }

    def _resolve_door_number(self, door_id: str):
        if door_id is None:
            raise ValueError("identifiant de porte manquant")

        raw = str(door_id).strip()
        if not raw:
            raise ValueError("identifiant de porte vide")

        norm = self._normalize_command(raw)
        if raw.isdigit():
            num = str(int(raw))
            return num, f"Porte {num}"

        try:
            data = self.fetch()
        except Exception:
            data = {"doors": []}

        for door in data.get("doors", []):
            did = str(door.get("id") or door.get("door") or "").strip()
            name = str(door.get("door") or door.get("name") or "").strip()
            zone_lbl = str(door.get("zone") or "").strip()
            secteur_lbl = str(door.get("secteur") or door.get("sector") or "").strip()
            label = zone_lbl or secteur_lbl or name or did

            candidates = [did, name, zone_lbl, secteur_lbl]
            for candidate in candidates:
                if not candidate:
                    continue
                cand_norm = self._normalize_command(candidate)
                if cand_norm == norm or candidate == raw:
                    if did:
                        num = did if not did.isdigit() else str(int(did))
                        return num, label or f"Porte {num}"
            if did and self._normalize_command(did) == norm:
                num = did if not did.isdigit() else str(int(did))
                return num, label or f"Porte {num}"

        raise ValueError(f"porte '{raw}' introuvable")

    def _door_command_to_button(self, door_num: str, command: str):
        norm = self._normalize_command(command)
        if not norm:
            raise ValueError("commande vide")

        mapping = {
            "normal": {
                "tokens": {"normal"},
                "value": "Normal",
                "label": "Normal",
                "button_prefix": "normal",
            },
            "lock": {
                "tokens": {"lock"},
                "value": "Verrouiller",
                "label": "Verrouiller",
                "button_prefix": "lock",
            },
            "unlock": {
                "tokens": {"unlock"},
                "value": "Déverrouiller",
                "label": "Déverrouiller",
                "button_prefix": "unlock",
            },
            "pulse": {
                "tokens": {"pulse"},
                "value": "Impulsion",
                "label": "Impulsion",
                "button_prefix": "momentary",
            },
        }

        for action, info in mapping.items():
            if norm in info["tokens"]:
                prefix = info.get("button_prefix") or action
                button = f"{prefix}{door_num}"
                return button, info["value"], action, info["label"]

        raise ValueError(f"commande '{command}' inconnue")

    # Envoie une action porte, par exemple verrouiller, déverrouiller ou impulsion.
    def send_door_command(self, door_id: str, command: str):
        door_num, door_label = self._resolve_door_number(door_id)
        button, value, action, action_label = self._door_command_to_button(door_num, command)

        sid = self.get_or_login()
        if not sid:
            raise RuntimeError("Impossible d’obtenir une session")

        def _post_action(current_sid):
            url = (
                f"{self.host}/secure.htm?session={current_sid}&page=door_status"
                f"&action=update&door={door_num}"
            )
            referer = f"{self.host}/secure.htm?session={current_sid}&page=door_status"
            data = {button: value}
            return self._post(url, data=data, referer=referer)

        try:
            r = _post_action(sid)
        except Exception as exc:
            logging.debug("POST commande porte échoué, tentative relogin", exc_info=True)
            sid = self._do_login()
            if not sid:
                raise RuntimeError(f"Impossible d’envoyer la commande porte ({exc})")
            r = _post_action(sid)

        if self._is_login_response(getattr(r, "text", ""), getattr(r, "url", ""), True):
            sid = self._do_login()
            if not sid:
                raise RuntimeError("Session expirée, relogin impossible")
            r = _post_action(sid)
            if self._is_login_response(getattr(r, "text", ""), getattr(r, "url", ""), True):
                raise RuntimeError("Commande porte refusée (retour page login)")

        label = door_label or door_num
        return {
            "ok": True,
            "door_id": door_num,
            "button": button,
            "action": action,
            "action_label": action_label,
            "label": label,
        }

# Couche MQTT : publication des états vers le broker, réception des commandes et rappel HTTP vers Jeedom.
class MQ:
    # Initialise le client MQTT avec le broker et les droits de contrôle définis dans la configuration Jeedom.
    def __init__(self, cfg: dict, control_flags: Optional[Dict[str, bool]] = None):
        m = cfg.get("mqtt", {})
        j = cfg.get("jeedom", {})
        self.host = m.get("host", "127.0.0.1")
        self.port = int(m.get("port", 1883))
        self.user = m.get("user", "")
        self.pwd  = m.get("pass", "")
        self.base = m.get("base_topic", "spc").strip("/")
        self.qos  = int(m.get("qos", 0))
        self.retain = bool(m.get("retain", True))
        self.tls = _coerce_bool(m.get("tls"), False)
        self.connect_retries = _coerce_int(m.get("connect_retries", 15), 15, 1, 120)
        self.client_id = m.get("client_id", "spc42-watchdog")
        proto = str(m.get("protocol", "v311")).lower()
        self.protocol = mqtt.MQTTv5 if proto in ("v5", "mqttv5", "5") else mqtt.MQTTv311
        self.base_parts = [p for p in self.base.split("/") if p]
        defaults = {"secteurs": False, "zones": False, "doors": False, "outputs": False}
        control_flags = control_flags or {}
        self.control_enabled = {}
        for key, default in defaults.items():
            self.control_enabled[key] = _coerce_bool(control_flags.get(key), default)

        # Les commandes MQTT reçues sont mises en file pour être exécutées dans la boucle principale, hors callback MQTT.
        self.command_queue: "queue.Queue" = queue.Queue(maxsize=200)
        self.jeedom_callback = str(j.get("callback") or "").strip()
        self.jeedom_apikey = str(j.get("apikey") or "").strip()
        self.jeedom_queue: "queue.Queue" = queue.Queue(maxsize=1000)
        self.jeedom_stop = object()
        self.jeedom_thread = None
        if self.jeedom_callback and self.jeedom_apikey:
            self.jeedom_thread = threading.Thread(
                target=self._jeedom_worker,
                name="jeedom-callback-worker",
                daemon=True,
            )
            self.jeedom_thread.start()
        self.command_topics = []
        for key in ("secteurs", "zones", "doors", "outputs"):
            if self.control_enabled.get(key, True):
                topic = self._topic(f"{key}/+/set") or f"{key}/+/set"
                self.command_topics.append(topic)

        client_kwargs = {
            "client_id": self.client_id,
            "protocol": self.protocol,
        }

        callback_version = None
        if CallbackAPIVersion is not None:
            for attr in ("VERSION2", "V5", "V311", "V3"):
                ver = getattr(CallbackAPIVersion, attr, None)
                if ver is not None:
                    callback_version = ver
                    client_kwargs["callback_api_version"] = ver
                    break
        if callback_version is None:
            print("[MQTT] Attention : API callbacks V3 utilisée (paho-mqtt ancien)")

        with warnings.catch_warnings():
            if callback_version is None:
                warnings.filterwarnings(
                    "ignore",
                    message="Callback API version 1 is deprecated, update to latest version",
                    category=DeprecationWarning,
                    module="paho.mqtt.client",
                )
            try:
                self.client = mqtt.Client(**client_kwargs)
            except TypeError:
                client_kwargs.pop("callback_api_version", None)
                print("[MQTT] callback_api_version non supporté par cette version de Paho")
                self.client = mqtt.Client(**client_kwargs)

        def _normalize_reason_code(code):
            if code is None:
                return 0
            value = getattr(code, "value", code)
            try:
                return int(value)
            except Exception:
                return 0

        def _on_connect(client, userdata, flags, reason_code=0, *rest):
            rc = _normalize_reason_code(reason_code)
            self._set_conn(rc == 0, rc)
            if rc == 0:
                for topic_name in self.command_topics:
                    try:
                        client.subscribe(topic_name, qos=self.qos)
                        print(f"[MQTT] Souscription commandes: {topic_name}")
                    except Exception as exc:
                        print(f"[MQTT] Souscription impossible ({topic_name}): {exc}")

        def _on_disconnect(client, userdata, *args):
            # paho v1: (rc), paho v2: (disconnect_flags, reason_code, properties)
            reason_code = args[-2] if len(args) >= 2 else (args[0] if args else 0)
            rc = _normalize_reason_code(reason_code)
            self._unset_conn(rc)

        if self.user:
            self.client.username_pw_set(self.user, self.pwd)
        if self.tls:
            self.client.tls_set()
            print("[MQTT] TLS activé")

        self.connected = False
        self.client.on_connect = _on_connect
        self.client.on_disconnect = _on_disconnect
        self.client.on_message = self._on_message

    def _topic(self, suffix: str) -> str:
        suffix = (suffix or "").strip("/")
        if not self.base:
            return suffix
        if not suffix:
            return self.base
        return f"{self.base}/{suffix}"

    # Worker séparé : notifie Jeedom sans bloquer la boucle MQTT si l'HTTP est lent.
    def _jeedom_worker(self):
        # Une Session conserve le socket TCP vers Jeedom quand Apache/Nginx autorise le keep-alive.
        session = requests.Session()
        try:
            while True:
                item = self.jeedom_queue.get()
                try:
                    if item is self.jeedom_stop:
                        return
                    topic, payload = item
                    response = session.post(
                        self.jeedom_callback,
                        data={
                            "apikey": self.jeedom_apikey,
                            "topic": topic,
                            "payload": str(payload),
                        },
                        timeout=10,
                    )
                    response.raise_for_status()
                except Exception as exc:
                    print(f"[Jeedom] Callback impossible: {exc}")
                finally:
                    self.jeedom_queue.task_done()
        finally:
            session.close()

    def _notify_jeedom(self, topic, payload):
        if not self.jeedom_thread:
            return
        try:
            self.jeedom_queue.put_nowait((topic, payload))
        except queue.Full:
            print(f"[Jeedom] File callback pleine, message ignoré: {topic}")

    # Callback MQTT appelé à chaque topic .../set : valide la catégorie puis place la commande en file.
    def _on_message(self, client, userdata, msg):
        topic = msg.topic if isinstance(msg.topic, str) else msg.topic.decode("utf-8", "ignore")
        if not topic:
            return
        parts = topic.split("/")
        if len(parts) < len(self.base_parts) + 3:
            return
        if parts[: len(self.base_parts)] != self.base_parts:
            return
        sub = parts[len(self.base_parts):]
        if len(sub) != 3 or sub[2] != "set":
            return
        category = sub[0]
        if category == "secteurs":
            cmd_type = "area"
        elif category == "zones":
            cmd_type = "zone"
        elif category == "doors":
            cmd_type = "door"
        elif category == "outputs":
            cmd_type = "output"
        else:
            return
        if not self.control_enabled.get(category, True):
            target = sub[1]
            print(f"[MQTT] Commande ignorée ({category} désactivé) pour {target}")
            self.pub(f"{category}/{target}/command_result", "error:control-disabled")
            return
        try:
            payload = msg.payload.decode("utf-8", errors="ignore").strip()
        except Exception:
            payload = ""
        target = sub[1]
        if not payload:
            print(f"[MQTT] Commande ignorée (payload vide) pour {category[:-1]} {target}")
            self.pub(f"{category}/{target}/command_result", "error:payload-empty")
            return
        try:
            self.command_queue.put_nowait((cmd_type, target, payload, topic))
        except queue.Full:
            print(f"[MQTT] File commandes pleine, commande ignorée: {topic}")
            self.pub(f"{category}/{target}/command_result", "error:command-queue-full")
            return
        print(f"[MQTT] Commande reçue: {topic} → '{payload}'")

    def _set_conn(self, ok: bool, rc: int):
        self.connected = ok
        print("[MQTT] Connecté" if ok else f"[MQTT] Connexion échouée rc={rc}")

    def _unset_conn(self, rc: int):
        self.connected = False
        print("[MQTT] Déconnecté")

    # Connexion au broker avec nombre d'essais limité pour laisser Jeedom marquer le démon en NOK si la config est mauvaise.
    def connect(self):
        for attempt in range(1, self.connect_retries + 1):
            try:
                print(f"[MQTT] Connexion tentative {attempt}/{self.connect_retries} vers {self.host}:{self.port}")
                self.client.connect(self.host, self.port, keepalive=30)
                self.client.loop_start()
                for _ in range(30):
                    if self.connected:
                        return
                    time.sleep(0.2)
                self.client.loop_stop()
                try:
                    self.client.disconnect()
                except Exception:
                    pass
                print("[MQTT] Connexion non établie pendant la fenêtre d'attente")
            except Exception as e:
                try:
                    self.client.loop_stop()
                except Exception:
                    pass
                print(f"[MQTT] Erreur tentative {attempt}/{self.connect_retries}: {e}")
            if attempt < self.connect_retries:
                time.sleep(2)
        raise RuntimeError(f"Connexion MQTT impossible après {self.connect_retries} tentative(s)")

    # Publie un état sur MQTT et pousse la même valeur vers Jeedom via le callback HTTP.
    def pub(self, topic, payload):
        full = self._topic(topic)
        try:
            self.client.publish(full, payload=str(payload), qos=self.qos, retain=self.retain)
        except Exception as e:
            print(f"[MQTT] publish ERR {full}: {e}")
        self._notify_jeedom(full, payload)

    def next_command(self):
        try:
            return self.command_queue.get_nowait()
        except queue.Empty:
            return None

    def close(self):
        if not self.jeedom_thread:
            return
        try:
            self.jeedom_queue.put_nowait(self.jeedom_stop)
        except queue.Full:
            pass
        self.jeedom_thread.join(timeout=3)

# Boucle principale : charge la config, publie un snapshot initial, puis alterne refresh rapide, refresh lent et commandes.
def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("-c", "--config", default=DEFAULT_CONFIG_FILE,
                    help="chemin vers le fichier de configuration YAML")
    ap.add_argument("--debug", action="store_true",
                    help="activer les logs détaillés (HTTP, parse, relogin)")
    args = ap.parse_args()

    logging.basicConfig(stream=sys.stderr, level=(logging.DEBUG if args.debug else logging.INFO),
                        format="%(levelname)s:%(message)s")

    cfg = load_cfg(args.config)
    wd  = cfg.get("watchdog", {})
    interval = _coerce_float(wd.get("refresh_interval", 2), 2.0, 0.2)

    slow_interval = _coerce_float(
        wd.get("slow_refresh_interval", wd.get("controller_refresh_interval", 300)),
        300.0,
        30.0,
    )

    log_changes = bool(wd.get("log_changes", True))

    spc = SPCClient(cfg, debug=args.debug)
    def _build_feature_flags(section, default=True):
        if not isinstance(section, dict):
            section = {}
        flags = {}
        for key in ("zones", "secteurs", "doors", "outputs", "controller"):
            flags[key] = _coerce_bool(section.get(key), default)
        return flags

    # Ces flags viennent de l'onglet Configuration et indiquent quelles familles d'informations publier.
    info_flags = _build_feature_flags(wd.get("information"), True)
    control_flags = _build_feature_flags(wd.get("controle"), False)

    info_zones = info_flags.get("zones", True)
    info_secteurs = info_flags.get("secteurs", True)
    info_doors = info_flags.get("doors", True)
    info_outputs = info_flags.get("outputs", True)
    info_controller = info_flags.get("controller", True)

    def _filter_token(value) -> str:
        token = SPCClient._normalize_command(str(value or ""))
        token = re.sub(r"[^a-z0-9]+", "_", token).strip("_")
        return token

    def _strip_number_prefix(value: str) -> str:
        return re.sub(r"^\s*\d+\s*", "", str(value or "")).strip()

    def _build_filters(section):
        if not isinstance(section, dict):
            section = {}
        filters = {}
        for key in ("zones", "secteurs", "doors", "outputs", "controller"):
            raw = section.get(key, [])
            if isinstance(raw, str):
                values = re.split(r"[,;\n\r]+", raw)
            elif isinstance(raw, (list, tuple, set)):
                values = raw
            else:
                values = []
            filters[key] = {
                token for token in (_filter_token(v) for v in values)
                if token and token not in {"all", "tous", "*"}
            }
        return filters

    # Filtres optionnels : limitent les zones/secteurs/portes/sorties réellement suivis par le watchdog.
    filters = _build_filters(wd.get("filters"))

    def _allowed(kind: str, *values) -> bool:
        allowed = filters.get(kind) or set()
        if not allowed:
            return True
        for value in values:
            token = _filter_token(value)
            if token and token in allowed:
                return True
        return False

    def apply_filters(data):
        if not isinstance(data, dict):
            data = {}
        result = dict(data)

        result["zones"] = [
            z for z in data.get("zones", [])
            if _allowed("zones", SPCClient.zone_id_from_name(z), SPCClient.zone_name(z), _strip_number_prefix(SPCClient.zone_name(z)))
        ]
        result["areas"] = [
            a for a in data.get("areas", [])
            if _allowed("secteurs", SPCClient.area_id(a), a.get("nom", "") if isinstance(a, dict) else "", a.get("secteur", "") if isinstance(a, dict) else "")
        ]
        result["doors"] = [
            d for d in data.get("doors", [])
            if _allowed("doors", SPCClient.door_id(d), SPCClient.door_name(d), SPCClient.door_zone(d), SPCClient.door_sector(d))
        ]
        result["outputs"] = [
            o for o in data.get("outputs", [])
            if _allowed("outputs", SPCClient.output_id(o), SPCClient.output_name(o), o.get("interaction", "") if isinstance(o, dict) else "")
        ]

        controller_sections = []
        for section in data.get("controller", []):
            if not isinstance(section, dict):
                continue
            values = section.get("values")
            if not isinstance(values, dict):
                continue
            labels = section.get("labels") if isinstance(section.get("labels"), dict) else {}
            slug = section.get("slug", "")
            title = section.get("title", "")
            section_allowed = _allowed("controller", slug, title)
            kept_values = {}
            kept_labels = {}
            for key, value in values.items():
                label = labels.get(key, key)
                if section_allowed or _allowed("controller", key, label):
                    kept_values[key] = value
                    if key in labels:
                        kept_labels[key] = labels[key]
            if kept_values:
                kept = dict(section)
                kept["values"] = kept_values
                kept["labels"] = kept_labels
                controller_sections.append(kept)
        result["controller"] = controller_sections
        return result

    full_include = {
        "zones": info_zones,
        "areas": info_secteurs,
        "doors": info_doors,
        "outputs": info_outputs,
        "controller": info_controller,
    }
    fast_include = {
        "zones": info_zones,
        "areas": info_secteurs,
        "doors": False,
        "outputs": False,
        # Les informations centrale changent lentement : elles restent sur slow_include pour soulager l'interface SPC.
        "controller": False,
    }
    slow_include = {
        "zones": False,
        "areas": False,
        "doors": info_doors,
        "outputs": info_outputs,
        "controller": info_controller,
    }

    # MQTT est démarré après lecture des droits de contrôle pour ne souscrire qu'aux commandes autorisées.
    mq  = MQ(cfg, control_flags=control_flags)

    print(
        "[SPC→MQTT] Démarrage (refresh={zones}s, slow_refresh={slow}s) — Broker {host}:{port}".format(
            zones=interval,
            slow=slow_interval,
            host=mq.host,
            port=mq.port,
        )
    )
    info_summary = ", ".join(
        f"{k}={'ON' if info_flags.get(k) else 'OFF'}" for k in ("zones", "secteurs", "doors", "outputs", "controller")
    )
    control_summary = ", ".join(
        f"{k}={'ON' if control_flags.get(k) else 'OFF'}" for k in ("zones", "secteurs", "doors", "outputs")
    )
    print(f"[Config] Information → {info_summary}")
    print(f"[Config] Contrôle → {control_summary}")
    mq.connect()

    last_z: Dict[str, int] = {}
    last_z_in: Dict[str, int] = {}
    last_zone_name: Dict[str, str] = {}
    last_a: Dict[str, int] = {}
    last_a_label: Dict[str, str] = {}
    last_door_state: Dict[str, int] = {}
    last_door_drs: Dict[str, int] = {}
    last_output_state: Dict[str, int] = {}
    last_output_text: Dict[str, str] = {}
    zone_names: Dict[str, str] = {}
    door_names: Dict[str, str] = {}
    output_names: Dict[str, str] = {}
    last_controller: Dict[str, str] = {}
    area_names: Dict[str, str] = {"0": "Tous Secteurs"}

    controller_topic_map = {
        "systeme": "système",
        "alimentation": "alimentation",
        "ethernet": "ethernet",
        "modem_1": "modem1",
        "modem_2": "modem2",
        "x_bus": "X-BUS",
    }

    def _controller_topic(slug: str) -> str:
        slug = (slug or "").strip()
        if not slug:
            return ""
        mapped = controller_topic_map.get(slug)
        if mapped:
            return _safe_topic_level(mapped, slug)
        compact = slug.replace("_", "")
        return _safe_topic_level(compact, slug)

    def _safe_topic_level(value: str, fallback: str = "value") -> str:
        text = str(value or "").strip()
        if text:
            text = text.rstrip(":：").rstrip()
        if not text:
            text = str(fallback or "value").strip()
        text = text.replace("/", "_")
        text = text.replace("+", " plus ")
        text = text.replace("#", " hash ")
        text = re.sub(r"[\x00-\x1F\x7F]", "", text)
        text = re.sub(r"\s+", " ", text).strip()
        return text or "value"

    def _controller_label_topic(label: str, fallback: str) -> str:
        return _safe_topic_level(label, fallback)

    def realtime_controller_sections(sections):
        kept = []
        for section in sections or []:
            if not isinstance(section, dict):
                continue
            if section.get("slug") in {"alimentation"}:
                kept.append(section)
        return kept

    # Publie les informations hardware/système de la centrale uniquement quand une valeur change.
    def publish_controller_sections(sections, tick_label=None, log_section=False):
        changed = False
        for section in sections or []:
            if not isinstance(section, dict):
                continue
            slug = section.get("slug", "")
            topic_suffix = _controller_topic(slug)
            if not topic_suffix:
                continue
            values = section.get("values")
            if not isinstance(values, dict) or not values:
                continue
            labels = section.get("labels")
            ordered_keys = sorted(values)
            title = section.get("title") or topic_suffix
            for key in ordered_keys:
                value = values.get(key)
                if value is None:
                    continue
                label = ""
                if isinstance(labels, dict):
                    label = labels.get(key, "")
                label = label or key
                topic_label = _controller_label_topic(label, key)
                topic = f"etat/{topic_suffix}/{topic_label}"
                payload = str(value)
                old_payload = last_controller.get(topic)
                if old_payload == payload:
                    continue
                last_controller[topic] = payload
                mq.pub(topic, payload)
                changed = True
                if log_section and tick_label:
                    print(f"[{tick_label}] 🧩 {title} · {label} = {payload}")
        return changed

    def record_area_names(areas):
        for area in areas:
            sid = SPCClient.area_id(area)
            if not sid:
                continue
            label = area.get("nom") or area.get("secteur") or sid
            area_names[str(sid)] = label

    running = True
    def stop(*_):
        nonlocal running
        running = False
    signal.signal(signal.SIGINT, stop)
    signal.signal(signal.SIGTERM, stop)

    # Snapshot initial : publie l'état complet au démarrage pour que Jeedom ait tout de suite des valeurs cohérentes.
    snap = apply_filters(spc.fetch(include=full_include))
    for z in snap["zones"]:
        zid = SPCClient.zone_id_from_name(z)
        zname = SPCClient.zone_name(z)
        if not zid or not zname:
            continue
        zone_names[zid] = zname
        if not info_zones:
            continue
        last_zone_name[zid] = zname
        mq.pub(f"zones/{zid}/name", zname)
        b = SPCClient.zone_bin(z)
        if b in (0, 1):
            last_z[zid] = b
            mq.pub(f"zones/{zid}/state", b)
        entree = SPCClient.zone_input(z)
        if entree in (0, 1, 2, 3, 4):
            last_z_in[zid] = entree
            mq.pub(f"zones/{zid}/entree", SPCClient.zone_input_label(entree))

    record_area_names(snap.get("areas", []))
    for a in snap["areas"]:
        sid = SPCClient.area_id(a)
        if not sid:
            continue
        s = SPCClient.area_num(a)
        if s >= 0 and info_secteurs:
            last_a[sid] = s
            mq.pub(f"secteurs/{sid}/state", s)
            label = SPCClient.area_state_label(a)
            if label:
                last_a_label[sid] = label
                mq.pub(f"secteurs/{sid}/state_label", label)

    for d in snap.get("doors", []):
        did = SPCClient.door_id(d)
        dname = SPCClient.door_name(d)
        if not did or not dname:
            continue
        zone_lbl = SPCClient.door_zone(d)
        secteur_lbl = SPCClient.door_sector(d)
        door_names[did] = zone_lbl or secteur_lbl or dname
        state = SPCClient.door_state(d)
        if state >= 0 and info_doors:
            last_door_state[did] = state
            mq.pub(f"doors/{did}/state", state)
        drs = SPCClient.door_drs(d)
        if drs >= 0 and info_doors:
            last_door_drs[did] = drs
            mq.pub(f"doors/{did}/drs", drs)

    for output in snap.get("outputs", []):
        oid = SPCClient.output_id(output)
        oname = SPCClient.output_name(output)
        if not oid:
            continue
        output_names[oid] = oname or output_names.get(oid) or f"Sortie {oid}"
        if not info_outputs:
            continue
        state = SPCClient.output_state(output)
        if isinstance(state, int) and state >= 0:
            last_output_state[oid] = state
            mq.pub(f"outputs/{oid}/state", state)

    publish_controller_sections(snap.get("controller", []))
    next_slow_publish = time.monotonic() + slow_interval

    print("[SPC→MQTT] État initial publié.")

    command_state_labels = dict(AREA_STATE_LABELS)
    command_state_labels[1] = "MES"

    def _normalize_area_token(token: str) -> str:
        tok = (token or "").strip()
        if not tok:
            return ""
        low = tok.lower()
        if low in ("all", "tous", "all_areas", "toussecteurs", "tous_secteurs", "*"):
            return "0"
        if low.startswith("area") and low[4:].isdigit():
            return str(int(low[4:]))
        if tok.isdigit():
            return str(int(tok))
        return tok

    def _normalize_zone_token(token: str) -> str:
        tok = (token or "").strip()
        if not tok:
            return ""
        low = tok.lower()
        if low.startswith("zone") and low[4:].isdigit():
            return str(int(low[4:]))
        if low.startswith("z") and low[1:].isdigit():
            return str(int(low[1:]))
        if tok.isdigit():
            return str(int(tok))
        return tok

    def _normalize_output_token(token: str) -> str:
        tok = (token or "").strip()
        if not tok:
            return ""
        low = tok.lower()
        if low.startswith("output") and low[6:].isdigit():
            return str(int(low[6:]))
        if low.startswith("out") and low[3:].isdigit():
            return str(int(low[3:]))
        if tok.isdigit():
            return str(int(tok))
        return tok

    # Traite toutes les commandes MQTT en attente et publie un command_result pour Jeedom.
    def process_commands() -> bool:
        handled = False
        while True:
            item = mq.next_command()
            if item is None:
                break
            handled = True
            cmd_type, target, payload, _topic = item
            tick_cmd = time.strftime("%H:%M:%S")

            if cmd_type == "zone":
                zone_token = target
                ack_id = _normalize_zone_token(zone_token) or "unknown"
                label = zone_names.get(ack_id, ack_id)
                try:
                    result = spc.send_zone_command(zone_token, payload)
                    ack_id = str(result.get("zone_id") or ack_id or "unknown").strip()
                    label = result.get("label") or zone_names.get(ack_id, ack_id)
                    if ack_id:
                        zone_names[ack_id] = label
                    action_code = str(result.get("action") or "").strip()
                    action_label = result.get("action_label") or action_code or payload
                    status_payload = f"ok:{action_code}" if action_code else "ok"
                    ack_topic_id = ack_id or "unknown"
                    mq.pub(f"zones/{ack_topic_id}/command_result", status_payload)
                    if log_changes:
                        print(f"[{tick_cmd}] ✅ Commande zone '{label}' → {action_label}")
                except Exception as err:
                    ack_topic_id = ack_id or "unknown"
                    mq.pub(f"zones/{ack_topic_id}/command_result", f"error:{err}")
                    if log_changes:
                        print(f"[{tick_cmd}] ❌ Commande zone '{label}' échouée: {err}")
                continue

            if cmd_type == "area":
                area_token = target
                ack_id = _normalize_area_token(area_token)
                ack_id = ack_id or "unknown"
                label = area_names.get(ack_id, ack_id)
                try:
                    result = spc.send_area_command(area_token, payload)
                    ack_id = str(result.get("area_id") or ack_id or "0")
                    label = result.get("label") or area_names.get(ack_id, ack_id)
                    area_names[ack_id] = label
                    mode = int(result.get("mode", -1))
                    status_payload = f"ok:{mode}" if mode >= 0 else "ok"
                    mq.pub(f"secteurs/{ack_id}/command_result", status_payload)
                    if log_changes:
                        mode_label = result.get("mode_label") or command_state_labels.get(mode, str(mode))
                        print(f"[{tick_cmd}] ✅ Commande secteur '{label}' → {mode_label}")
                except Exception as err:
                    mq.pub(f"secteurs/{ack_id}/command_result", f"error:{err}")
                    if log_changes:
                        print(f"[{tick_cmd}] ❌ Commande secteur '{label}' échouée: {err}")
                continue

            if cmd_type == "door":
                door_token = target
                ack_id = str(door_token).strip()
                if not ack_id:
                    ack_id = "unknown"
                label = door_names.get(ack_id, ack_id)
                try:
                    result = spc.send_door_command(door_token, payload)
                    ack_id = str(result.get("door_id") or ack_id or "unknown")
                    label = result.get("label") or door_names.get(ack_id, ack_id)
                    if ack_id:
                        door_names[ack_id] = label
                    action_code = str(result.get("action") or "").strip()
                    action_label = result.get("action_label") or action_code or payload
                    status_payload = f"ok:{action_code}" if action_code else "ok"
                    ack_topic_id = ack_id or "unknown"
                    mq.pub(f"doors/{ack_topic_id}/command_result", status_payload)
                    if log_changes:
                        print(f"[{tick_cmd}] ✅ Commande porte '{label}' → {action_label}")
                except Exception as err:
                    ack_topic_id = ack_id or "unknown"
                    mq.pub(f"doors/{ack_topic_id}/command_result", f"error:{err}")
                    if log_changes:
                        print(f"[{tick_cmd}] ❌ Commande porte '{label}' échouée: {err}")
                continue

            if cmd_type == "output":
                output_token = target
                ack_id = _normalize_output_token(output_token) or "unknown"
                label = output_names.get(ack_id, ack_id)
                try:
                    result = spc.send_output_command(output_token, payload)
                    ack_id = str(result.get("output_id") or ack_id or "unknown")
                    label = result.get("label") or output_names.get(ack_id, ack_id)
                    if ack_id:
                        output_names[ack_id] = label
                    action_code = str(result.get("action") or "").strip()
                    action_label = result.get("action_label") or action_code or payload
                    status_payload = f"ok:{action_code}" if action_code else "ok"
                    ack_topic_id = ack_id or "unknown"
                    mq.pub(f"outputs/{ack_topic_id}/command_result", status_payload)
                    if log_changes:
                        print(f"[{tick_cmd}] ✅ Commande sortie '{label}' → {action_label}")
                except Exception as err:
                    ack_topic_id = ack_id or "unknown"
                    mq.pub(f"outputs/{ack_topic_id}/command_result", f"error:{err}")
                    if log_changes:
                        print(f"[{tick_cmd}] ❌ Commande sortie '{label}' échouée: {err}")
                continue

            if log_changes:
                print(f"[{tick_cmd}] ⚠️ Commande inconnue ignorée: {item}")
        return handled


    while running:
        iteration_start = time.monotonic()
        commands_processed = bool(process_commands())
        tick = time.strftime("%H:%M:%S")
        try:
            data = apply_filters(spc.fetch(include=fast_include))
        except Exception as e:
            print(f"[SPC] fetch ERR: {e}")
            if not commands_processed:
                elapsed = time.monotonic() - iteration_start
                sleep_time = interval - elapsed
                if sleep_time > 0:
                    time.sleep(sleep_time)
            continue

        record_area_names(data.get("areas", []))

        for z in data["zones"]:
            zid = SPCClient.zone_id_from_name(z)
            zname = SPCClient.zone_name(z)
            if not zid or not zname:
                continue
            zone_names[zid] = zname
            if not info_zones:
                continue
            old_name = last_zone_name.get(zid)
            if old_name is None or zname != old_name:
                mq.pub(f"zones/{zid}/name", zname)
                last_zone_name[zid] = zname
            b = SPCClient.zone_bin(z)
            if b in (0, 1):
                old = last_z.get(zid)
                if old is None or b != old:
                    mq.pub(f"zones/{zid}/state", b)
                    last_z[zid] = b
                    if log_changes:
                        print(f"[{tick}] 🟡 Zone '{zname}' → {b}")

            entree = SPCClient.zone_input(z)
            if entree in (0, 1, 2, 3, 4):
                old_in = last_z_in.get(zid)
                if old_in is None or entree != old_in:
                    mq.pub(f"zones/{zid}/entree", SPCClient.zone_input_label(entree))
                    last_z_in[zid] = entree
                    if log_changes:
                        state_txt = SPCClient.zone_input_label(entree).lower()
                        print(f"[{tick}] 🟢 Entrée zone '{zname}' → {state_txt}")

        for a in data["areas"]:
            sid = SPCClient.area_id(a)
            if not sid:
                continue
            if not info_secteurs:
                continue
            s = SPCClient.area_num(a)
            if s < 0:
                continue
            old = last_a.get(sid)
            if old is None or s != old:
                mq.pub(f"secteurs/{sid}/state", s)
                last_a[sid] = s
                if log_changes:
                    state_txt = AREA_STATE_LABELS.get(s, str(s))
                    print(f"[{tick}] 🔵 Secteur '{a.get('nom', sid)}' → {state_txt}")
            label = SPCClient.area_state_label(a)
            if label:
                old_label = last_a_label.get(sid)
                if old_label is None or label != old_label:
                    mq.pub(f"secteurs/{sid}/state_label", label)
                    last_a_label[sid] = label

        if info_controller:
            publish_controller_sections(realtime_controller_sections(data.get("controller", [])), tick, log_changes)

        slow_data = {"doors": [], "outputs": [], "controller": []}
        now_monotonic = time.monotonic()
        if now_monotonic >= next_slow_publish:
            try:
                slow_data = apply_filters(spc.fetch(include=slow_include))
            except Exception as e:
                print(f"[SPC] slow fetch ERR: {e}")
            else:
                publish_controller_sections(slow_data.get("controller", []), tick, log_changes)
            next_slow_publish = now_monotonic + slow_interval

        processed_after = bool(process_commands())
        commands_processed = commands_processed or processed_after

        for d in slow_data.get("doors", []):
            did = SPCClient.door_id(d)
            dname = SPCClient.door_name(d)
            if not did or not dname:
                continue
            zone_lbl = SPCClient.door_zone(d)
            secteur_lbl = SPCClient.door_sector(d)
            door_names[did] = zone_lbl or secteur_lbl or dname

            if not info_doors:
                continue

            state = SPCClient.door_state(d)
            if state >= 0:
                old_state = last_door_state.get(did)
                if old_state is None or state != old_state:
                    mq.pub(f"doors/{did}/state", state)
                    last_door_state[did] = state
                    if log_changes:
                        state_txt = {
                            0: "normale",
                            1: "déverrouillée",
                            4: "alarme",
                        }.get(state, str(state))
                        print(f"[{tick}] 🟠 Porte '{dname}' → {state_txt}")

            drs = SPCClient.door_drs(d)
            if drs >= 0:
                old_drs = last_door_drs.get(did)
                if old_drs is None or drs != old_drs:
                    mq.pub(f"doors/{did}/drs", drs)
                    last_door_drs[did] = drs
                    if log_changes:
                        drs_txt = {
                            0: "fermée",
                            1: "ouverte",
                        }.get(drs, str(drs))
                        print(f"[{tick}] 🟤 Libération porte '{dname}' → {drs_txt}")

        for output in slow_data.get("outputs", []):
            oid = SPCClient.output_id(output)
            if not oid:
                continue
            oname = SPCClient.output_name(output)
            current_label = output_names.get(oid, "")
            if oname:
                output_names[oid] = oname
            elif not current_label:
                output_names[oid] = f"Sortie {oid}"
            label = output_names.get(oid) or oname or oid

            if not info_outputs:
                continue

            state = SPCClient.output_state(output)
            if isinstance(state, int) and state >= 0:
                old_state = last_output_state.get(oid)
                if old_state is None or state != old_state:
                    mq.pub(f"outputs/{oid}/state", state)
                    last_output_state[oid] = state
                    if log_changes:
                        state_txt = {0: "off", 1: "on"}.get(state, str(state))
                        print(f"[{tick}] 🟥 Sortie '{label}' → {state_txt}")

        if not commands_processed:
            elapsed = time.monotonic() - iteration_start
            sleep_time = interval - elapsed
            if sleep_time > 0:
                time.sleep(sleep_time)

    mq.client.loop_stop()
    try:
        mq.client.disconnect()
    except Exception:
        pass
    mq.close()
    print("[SPC→MQTT] Arrêt propre.")

if __name__ == "__main__":
    main()
