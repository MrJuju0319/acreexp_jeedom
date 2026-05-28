# ACRE SPC MQTT

Ce plugin intègre une seule centrale ACRE/SPC dans Jeedom via MQTT. Les scripts nécessaires sont embarqués dans le plugin : l'installation ne clone pas GitHub.

Un watchdog Python publie les états sur MQTT, traite les commandes autorisées et notifie directement Jeedom sans second processus d'écoute MQTT. Au démarrage du démon, le plugin lance d'abord un scan de la centrale pour créer ou mettre à jour les équipements et commandes.

## Configuration

Renseignez :

- l'adresse de la centrale ACRE/SPC ;
- l'utilisateur web ;
- le PIN ;
- le broker MQTT ;
- le `base_topic`, par défaut `acre_spc` ;
- les catégories d'information à publier ;
- le périmètre à récupérer : zones, groupes/secteurs, portes, sorties et infos centrale ;
- l'option de création automatique des commandes manquantes pendant **Synchroniser** ;
- les catégories de contrôle à autoriser si vous souhaitez piloter la centrale depuis Jeedom.

Les contrôles zones et groupes/secteurs sont prévus pour créer les actions demandées. Dans un contexte de sécurité des biens et des personnes, activez uniquement les actions nécessaires et vérifiez que votre broker MQTT n'est pas accessible à des clients non autorisés.

Le PIN et les identifiants de connexion sont écrits dans la configuration runtime locale du plugin afin de permettre au watchdog d'interroger la centrale. Le PIN est encodé en Base64 dans ce fichier et le plugin protège ces fichiers par droits Unix restrictifs, mais il est recommandé d'utiliser un compte SPC dédié avec les droits minimums nécessaires plutôt qu'un PIN maître lorsque la centrale le permet.

## Utilisateur SPC recommandé

Créez si possible un utilisateur web dédié dans l'interface Vanderbilt/ACRE SPC plutôt que d'utiliser un compte administrateur personnel. Ce compte doit disposer uniquement des droits nécessaires aux pages consultées par le plugin : états des zones, groupes/secteurs, portes, sorties et informations centrale. N'activez les droits de commande que si vous autorisez les contrôles correspondants dans Jeedom.

Les zones et groupes/secteurs sont rafraîchis sur l'intervalle rapide. Les autres informations (centrale, portes, sorties) utilisent l'intervalle lent, typiquement 60 ou 300 secondes.

Le plugin s'appuie actuellement sur l'interface web SPC. Si une API officielle REST/FlexC est disponible sur votre modèle et firmware, elle sera préférable à terme pour réduire la dépendance au HTML de l'interface centrale.

## Démarrage

1. Sauvegardez la configuration.
2. Installez les dépendances.
3. Démarrez le démon.
4. Démarrez le démon ou cliquez sur **Synchroniser** pour créer ou nettoyer les équipements et commandes selon le périmètre choisi.

Le log des dépendances est `acreexp_update`. Il indique la progression, les paquets système vérifiés/installés, la préparation du venv local au plugin et le contrôle des modules Python.

## Dépannage

```bash
tail -n 100 /var/www/html/log/acreexp_update
tail -n 100 /var/www/html/log/acreexp_spc_watchdog
mosquitto_sub -h 127.0.0.1 -t 'acre_spc/#' -v
```

## Commandes

Le watchdog écoute `acre_spc/<categorie>/<id>/set`. Le payload contient l'action : `mes`, `mhs`, `partset_a`, `partset_b`, `normal`, `lock`, `unlock`, `pulse`, `on`, `off`, `inhibit`, `uninhibit`, `isolate`, `unisolate`, `testjdb` ou `restore` selon la catégorie. Les anciens payloads `nuit` et `partb` restent acceptés.

Les zones reçoivent les commandes `Nom de la Zone`, `Etat Ouvert/Fermé`, `Etat de la zone`, puis les actions `Inhiber`, `Dé-inhiber`, `Isoler`, `Dé-isoler`, `Test JDB` et `Restaurer`.

Les groupes/secteurs reçoivent `Etat du secteur`, `Etat du secteur texte`, puis `Action MES`, `Action MHS` et les deux actions partielles. Si la centrale affiche un nom personnalisé pour le partiel A ou B, ce libellé est repris dans Jeedom.
