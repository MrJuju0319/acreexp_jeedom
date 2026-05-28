<?php
try {
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');
    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }
    ajax::init();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception(__('Méthode HTTP non autorisée', __FILE__));
    }

    if (init('action') == 'sync') {
        $controller = acreexp::getControllerById(init('eqLogic_id', ''));
        $result = is_object($controller) ? acreexp::syncFromStatus($controller) : acreexp::syncFromStatus();
        ajax::success(array(
            'message' => __('Synchronisation acreexp terminée', __FILE__),
            'summary' => $result
        ));
    }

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

    if (init('action') == 'resetPluginData') {
        $result = acreexp::resetPluginData();
        ajax::success(array(
            'message' => __('Reset acreexp terminé', __FILE__),
            'summary' => $result
        ));
    }

    throw new Exception(__('Aucune méthode correspondante à : ', __FILE__) . init('action'));
} catch (Exception $e) {
    ajax::error(displayException($e), $e->getCode());
}
