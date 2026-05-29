<?php
try {
    // Point d'entrée AJAX appelé par les boutons de l'interface Jeedom : sync, démarrage, arrêt et reset.
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');
    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }
    ajax::init();

    // Les actions modifient l'état du plugin, donc seules les requêtes POST authentifiées sont acceptées.

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception(__('Méthode HTTP non autorisée', __FILE__));
    }

    // Lance une synchronisation complète : le plugin scanne la centrale puis crée/met à jour les équipements Jeedom.
    if (init('action') == 'sync') {
        $controller = acreexp::getControllerById(init('eqLogic_id', ''));
        $result = is_object($controller) ? acreexp::syncFromStatus($controller) : acreexp::syncFromStatus();
        ajax::success(array(
            'message' => __('Synchronisation acreexp terminée', __FILE__),
            'summary' => $result
        ));
    }

    // Démarre le watchdog Python chargé de surveiller la centrale en continu.
    if (init('action') == 'startController') {
        $controller = acreexp::getControllerById(init('eqLogic_id', ''));
        if (!is_object($controller)) {
            throw new Exception(__('Centrale introuvable', __FILE__));
        }
        acreexp::startController($controller);
        ajax::success(array(
            'message' => __('Démon centrale démarré', __FILE__)
        ));
    }

    // Arrête le watchdog Python associé à la centrale sélectionnée.
    if (init('action') == 'stopController') {
        $controller = acreexp::getControllerById(init('eqLogic_id', ''));
        if (!is_object($controller)) {
            throw new Exception(__('Centrale introuvable', __FILE__));
        }
        acreexp::stopController($controller);
        ajax::success(array(
            'message' => __('Démon centrale arrêté', __FILE__)
        ));
    }

    // Supprime les équipements et fichiers runtime du plugin après confirmation côté interface.
    if (init('action') == 'resetPluginData') {
        $result = acreexp::resetPluginData();
        ajax::success(array(
            'message' => __('Reset acreexp terminé', __FILE__),
            'summary' => $result
        ));
    }

    throw new Exception(__('Aucune méthode correspondante à : ', __FILE__) . init('action'));
} catch (Exception $e) {
    // Retourne les erreurs au JavaScript Jeedom pour affichage dans une alerte.
    ajax::error(displayException($e), $e->getCode());
}
