# Jeedom plugin `acreexp` - ACRE SPC MQTT

Plugin Jeedom autonome pour intégrer une seule centrale ACRE/SPC via MQTT.

## Principe

- Le watchdog embarqué dans `resources/acre_exp` interroge la centrale ACRE/SPC, publie les états sur MQTT, traite les commandes autorisées et notifie Jeedom directement.
- L'installation des dépendances utilise uniquement les ressources du plugin, sans cloner de dépôt GitHub.
- Le démon du plugin écoute les topics MQTT `base_topic/#`.
- La réception MQTT met uniquement à jour les commandes existantes. Le démarrage du démon lance aussi un scan initial, équivalent à **Synchroniser**, pour créer ou nettoyer les équipements et commandes.
- La synchronisation peut être limitée à certaines zones, secteurs, portes, sorties et informations centrale.
- Le watchdog interroge rapidement zones/secteurs, puis interroge les autres informations sur un intervalle lent configurable (par défaut 5 minutes).
- Les commandes Jeedom envoient l'action directement à l'interface web SPC.
- Les actions zones et secteurs sont activées par défaut pour créer les commandes demandées. Les autres contrôles restent désactivés tant qu'ils ne sont pas cochés.

## Installation depuis Jeedom

1. Zipper le dossier `acreexp` en `acreexp.zip`.
2. Installer le plugin depuis le fichier zip/local dans Jeedom.
4. Activer le plugin.
5. Renseigner l'onglet Configuration du plugin : centrale SPC, MQTT, base topic.
6. Lancer les dépendances.
7. Démarrer le démon.

## Points de sécurité

- Ne pas versionner `data/config.yml` ni `data/state/` : ces fichiers contiennent des secrets runtime et sont régénérés par Jeedom.
- Le PIN SPC est nécessaire au watchdog et reste stocké en Base64 dans la configuration runtime locale du plugin ; utiliser si possible un compte/PIN dédié avec droits limités.
- Protéger le broker MQTT : toute catégorie de contrôle activée accepte des commandes publiées sur les topics `.../set`.
- Garder les contrôles inutiles désactivés si l'usage attendu est uniquement la remontée d'état.
- Tester chaque commande sur une centrale de test avant usage réel.

## Topics gérés

Le plugin s'appuie sur les topics ACRE/SPC MQTT suivants, par exemple :

- `acre_spc/zones/<id>/name`
- `acre_spc/zones/<id>/state`
- `acre_spc/zones/<id>/entree`
- `acre_spc/secteurs/<id>/state`
- `acre_spc/secteurs/<id>/state_label`
- `acre_spc/doors/<id>/state`
- `acre_spc/outputs/<id>/state`
- `acre_spc/etat/<section>/<libellé>`

Les commandes publient sur les topics suivants, avec un payload d'action :

- `acre_spc/secteurs/<id>/set`
- `acre_spc/doors/<id>/set`
- `acre_spc/outputs/<id>/set`
- `acre_spc/zones/<id>/set`

Payloads principaux :

- secteurs : `mes`, `mhs`, `partset_a`, `partset_b` (`nuit` et `partb` restent acceptés)
- portes : `normal`, `lock`, `unlock`, `pulse`
- sorties : `on`, `off`
- zones : `inhibit`, `uninhibit`, `isolate`, `unisolate`, `testjdb`, `restore`
