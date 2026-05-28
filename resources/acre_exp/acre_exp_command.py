#!/usr/bin/env python3
# -*- coding: utf-8 -*-

import argparse
import json
import logging
import sys

from acre_exp_watchdog import SPCClient, load_cfg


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

    cfg = load_cfg(args.config)
    spc = SPCClient(cfg, debug=args.debug)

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

    sys.stdout.write(json.dumps(result, ensure_ascii=False) + "\n")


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
