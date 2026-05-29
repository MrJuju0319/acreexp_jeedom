# ACRE SPC MQTT

Ce plugin intègre une seule centrale ACRE/SPC dans Jeedom via MQTT. Les scripts nécessaires sont embarqués dans le plugin : l'installation ne clone pas GitHub.

Un watchdog Python publie les états sur MQTT, traite les commandes autorisées et notifie directement Jeedom sans second processus d'écoute MQTT. Les clics sur les commandes Jeedom publient seulement un ordre MQTT non retenu ; le watchdog l'exécute ensuite avec sa session SPC déjà ouverte. Au démarrage du démon, le plugin lance d'abord un scan de la centrale pour créer ou mettre à jour les équipements et commandes.


## Licence et propriété

Ce plugin est propriétaire. Copyright (c) 2026 MrJuju0319. Tous droits réservés.

La revente, la redistribution, la publication, le partage, la modification ou la création d'une version dérivée du plugin sont interdits sans accord écrit préalable du titulaire des droits. Le fichier `LICENSE` à la racine du plugin contient le texte complet.

## Configuration

Renseignez :

- l'adresse de la centrale ACRE/SPC ;
- l'utilisateur web ;
- le PIN ;
- la vérification du certificat HTTPS de la centrale si vous utilisez un certificat valide ;
- le broker MQTT ;
- l’option SSL/TLS MQTT si votre broker distant le supporte ;
- le `base_topic`, par défaut `acre_spc` ;
- les catégories d'information à publier ;
- le périmètre à récupérer : zones, groupes/secteurs, portes, sorties et infos centrale ;
- l'option de création automatique des commandes manquantes pendant **Synchroniser** ;
- les catégories de contrôle à autoriser si vous souhaitez piloter la centrale depuis Jeedom.

Les contrôles zones et groupes/secteurs sont prévus pour créer les actions demandées. Dans un contexte de sécurité des biens et des personnes, activez uniquement les actions nécessaires et vérifiez que votre broker MQTT n'est pas accessible à des clients non autorisés.

Le PIN SPC et le mot de passe MQTT local sont chiffrés en base de données par le core Jeedom. Une configuration runtime locale est générée pour permettre au watchdog d'interroger la centrale ; elle reste protégée par droits Unix restrictifs. Il est recommandé d'utiliser un compte SPC dédié avec les droits minimums nécessaires plutôt qu'un PIN maître lorsque la centrale le permet.

Le fichier runtime `config.yml` généré pour les scripts Python est limité en droits `0600`. Son champ `pin_b64` est seulement encodé en Base64 pour rester compatible YAML : il doit donc être traité comme un secret.

## Utilisateur SPC recommandé

Créez si possible un utilisateur web dédié dans l'interface Vanderbilt/ACRE SPC plutôt que d'utiliser un compte administrateur personnel. Ce compte doit disposer uniquement des droits nécessaires aux pages consultées par le plugin : états des zones, groupes/secteurs, portes, sorties et informations centrale. N'activez les droits de commande que si vous autorisez les contrôles correspondants dans Jeedom.

Les zones et groupes/secteurs sont rafraîchis sur l'intervalle rapide. Les autres informations (centrale, portes, sorties) utilisent l'intervalle lent, typiquement 60 ou 300 secondes.

Le plugin s'appuie actuellement sur l'interface web SPC. Si une API officielle REST/FlexC est disponible sur votre modèle et firmware, elle sera préférable à terme pour réduire la dépendance au HTML de l'interface centrale.

## Démarrage

1. Sauvegardez la configuration.
2. Installez les dépendances.
3. Démarrez le démon.
4. Démarrez le démon ou cliquez sur **Synchroniser** pour créer ou nettoyer les équipements et commandes selon le périmètre choisi.

Le log des dépendances est `acreexp_update`. Il indique la progression, l'environnement détecté, les paquets système de base vérifiés/installés, la préparation du venv local isolé, les commandes pip exécutées, les versions Python installées, le contrôle des modules et les permissions appliquées. Les bibliothèques Python applicatives sont installées depuis `resources/requirements.txt` dans ce venv, avec versions exactes et sans réutiliser les paquets Python système.

## Dépannage

```bash
tail -n 100 /var/www/html/log/acreexp_update
tail -n 100 /var/www/html/log/acreexp_spc_watchdog
mosquitto_sub -h 127.0.0.1 -t 'acre_spc/#' -v
```

## Commandes

Les commandes Jeedom publient en MQTT et le watchdog écoute `acre_spc/<categorie>/<id>/set`. Le démon doit donc être démarré pour piloter la centrale. Le payload contient l'action : `mes`, `mhs`, `partset_a`, `partset_b`, `normal`, `lock`, `unlock`, `pulse`, `on`, `off`, `inhibit`, `uninhibit`, `isolate`, `unisolate`, `testjdb` ou `restore` selon la catégorie. Les anciens payloads `nuit` et `partb` restent acceptés.

Les zones reçoivent les commandes `Nom de la Zone`, `Etat Ouvert/Fermé`, `Etat de la zone`, puis les actions `Inhiber`, `Dé-inhiber`, `Isoler`, `Dé-isoler`, `Test JDB` et `Restaurer`.

Les groupes/secteurs reçoivent `Etat du secteur`, `Etat du secteur texte`, puis `Action MES`, `Action MHS` et les deux actions partielles. Si la centrale affiche un nom personnalisé pour le partiel A ou B, ce libellé est repris dans Jeedom.
