# Changelog

## 0.3.0

- Passage à une seule centrale SPC configurée depuis l'onglet Configuration.
- Scan initial automatique au démarrage du démon.
- Commandes zones et groupes/secteurs réordonnées et renommées selon le modèle attendu.
- Ajout du nom de zone et de l'état texte des groupes/secteurs.
- Prise en compte des libellés personnalisés des modes partiels SPC.
- Regroupement des informations hardware/statuts centrale sur l'équipement centrale SPC.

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
- Versions Python minimales verrouillées dans `resources/requirements.txt`.
