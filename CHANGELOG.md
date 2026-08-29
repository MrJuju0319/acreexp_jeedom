# Changelog

## 0.3.1

- **Zones** : inversion de la convention de l'état binaire — `1` = zone **fermée** (normal/repos/isolée/inhibée), `0` = zone **ouverte** (alarme/active/trouble). Modifié dans `zone_bin()` de `resources/acre_exp/acre_exp_watchdog.py`.

## 0.3.0

- Licence clarifiée en propriétaire / tous droits réservés : revente, redistribution et modification interdites sans accord écrit.
- Passage à une seule centrale SPC configurée depuis l'onglet Configuration du plugin.
- Scan initial automatique au démarrage du démon pour créer/mettre à jour les équipements et commandes.
- Commandes zones normalisées : nom, état binaire, état texte, puis actions inhiber/isoler/test/restaurer.
- Commandes groupes/secteurs normalisées : état numérique, état texte et actions MES/MHS/partiels.
- Reprise des libellés personnalisés des modes partiels depuis l'interface web SPC quand ils sont disponibles.
- Regroupement des statuts et informations hardware de la centrale sur l'équipement centrale SPC.
- Chiffrement en base de données des configurations sensibles `spc_pin` et `mqtt_pass` via le core Jeedom.

## 0.1.0

- Première base de plugin Jeedom pour acre_exp.
- Installation des dépendances et des démons locaux acreexp.
- Démon MQTT -> Jeedom.
- Création automatique des équipements et commandes.

## 0.2.0

- Patch sécurité et compatibilité Jeedom 4.5.
- Secrets runtime ignorés et générés localement.
- Contrôles désactivés par défaut, commandes MQTT corrigées.
- Supervision des démons par PID files.
- Installation des dépendances revue pour utiliser uniquement les ressources locales du plugin, sans GitHub.
- Compatibilité Paho-MQTT v2 renforcée et callback Jeedom découplé du thread MQTT.
- Suppression de l'ancien listener MQTT `acred.py` au profit d'un watchdog unique par centrale.
- PIN SPC encodé en Base64 dans la configuration runtime générée.
- Interface équipements adaptée aux thèmes clair/sombre Jeedom.
- Versions Python minimales verrouillées dans `resources/requirements.txt`.
