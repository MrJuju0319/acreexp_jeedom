#!/usr/bin/env python3
# -*- coding: utf-8 -*-

import argparse
import json
import logging
import sys

from acre_exp_watchdog import SPCClient, load_cfg

# Script de secours/diagnostic : le chemin normal des commandes Jeedom passe désormais par MQTT et le watchdog.
def main():
    parser = argparse.ArgumentParser(description="Commande directe ACRE/SPC")
    parser.add_argument("-c", "--config", required=True)
    parser.add_argument("--type", required=True, choices=["secteurs", "zones", "doors", "outputs"])
    parser.add_argument("--id", required=True)
    parser.add_argument("--payload", required=True)
    parser.add_argument("--debug", action="store_true")
    args = parser.parse_args()

    logging.basicConfig(
        stream=sys.stderr,
        level=(logging.DEBUG if args.debug else logging.WARNING),
        format="%(levelname)s:%(message)s",
    )

    # Le fichier config contient l'adresse de la centrale et les identifiants générés par PHP au démarrage du démon.
    cfg = load_cfg(args.config)
    spc = SPCClient(cfg, debug=args.debug)

    # Oriente la commande vers la bonne méthode SPC selon la catégorie de l'équipement Jeedom.
    if args.type == "secteurs":
        result = spc.send_area_command(args.id, args.payload)
    elif args.type == "zones":
        result = spc.send_zone_command(args.id, args.payload)
    elif args.type == "doors":
        result = spc.send_door_command(args.id, args.payload)
    elif args.type == "outputs":
        result = spc.send_output_command(args.id, args.payload)
    else:
        raise ValueError("type de commande inconnu")

    # PHP lit cette réponse JSON pour savoir si l'action a réussi ou quelle erreur afficher.
    sys.stdout.write(json.dumps(result, ensure_ascii=False) + "\n")


# Garde l'encodage UTF-8 et transforme toute exception en JSON exploitable par Jeedom.
if __name__ == "__main__":
    try:
        sys.stdout.reconfigure(encoding="utf-8")
    except Exception:
        pass
    try:
        main()
    except Exception as exc:
        sys.stdout.write(json.dumps({"ok": False, "error": str(exc)}, ensure_ascii=False) + "\n")
        sys.exit(1)
