# Changelog

## 0.3.1

- **Zones** : inversion de la convention de l'état binaire — `1` = zone **fermée** (normal/repos/isolée/inhibée), `0` = zone **ouverte** (alarme/active/trouble). Modifié dans `zone_bin()` de `resources/acre_exp/acre_exp_watchdog.py`.

## 0.3.0

- Licence clarifiée en propriétaire / tous droits réservés : revente, redistribution et modification interdites sans accord écrit.
- Passage à une seule centrale SPC configurée depuis l'onglet Configuration.
- Scan initial automatique au démarrage du démon.
- Commandes zones et groupes/secteurs réordonnées et renommées selon le modèle attendu.
- Bascule des actions Jeedom vers une publication MQTT directe : plus de lancement Python ni réécriture de config à chaque clic.
- Optimisations réseau du watchdog : suppression du ping `spc_home`, keep-alive HTTP vers Jeedom et fermeture explicite des sockets SPC.
- Ajout du nom de zone et de l'état texte des groupes/secteurs.
- Prise en compte des libellés personnalisés des modes partiels SPC.
- Regroupement des informations hardware/statuts centrale sur l'équipement centrale SPC.
- Chiffrement en base de données des configurations sensibles `spc_pin` et `mqtt_pass` via le core Jeedom.
- Durcissement des dépendances Python : venv isolé sans `--system-site-packages`, installation forcée depuis `requirements.txt` et contrôle des versions exactes.
- Log d'installation enrichi : environnement, paquets système, venv, versions pip/Python, contrôles et permissions appliquées.
- Sécurité runtime renforcée : `config.yml` en `0600`, code/venv non modifiables par `www-data`, option HTTPS centrale, option MQTT TLS et limite de tentatives MQTT.
- Dépendances Python figées à des versions exactes dans `resources/requirements.txt`, avec `requests` remonté en `2.32.4` pour conserver Python 3.8+ tout en corrigeant la fuite `.netrc`.

## 0.1.0

Première version de base.

## 0.2.0

- Ciblage Jeedom Core 4.5.
- Suppression des secrets runtime du dépôt.
- Contrôles MQTT désactivés par défaut et configurables par catégorie.
- Correction du format des commandes `.../<id>/set`.
- Démons suivis par PID files au lieu d'un `pkill` global.
- Création/suppression des équipements et commandes limitée au bouton **Synchroniser**.
- Ajout des filtres de récupération par zones, secteurs, portes, sorties et infos centrale.
- Séparation du polling rapide zones/secteurs et du polling lent centrale/portes/sorties.
- Installation des dépendances alignée sur Jeedom : log `acreexp_update`, progression dédiée, venv local au plugin, aucun clone GitHub.
- Compatibilité Paho-MQTT v2 renforcée et callback Jeedom découplé du thread MQTT.
- Suppression de l'ancien listener MQTT `acred.py` au profit d'un watchdog unique par centrale.
- PIN SPC encodé en Base64 dans la configuration runtime générée.
- Interface équipements adaptée aux thèmes clair/sombre Jeedom.
- Dépendances Python déclarées dans `resources/requirements.txt`.
