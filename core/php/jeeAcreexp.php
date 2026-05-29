<?php

require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';

try {
    // Callback HTTP appelé par le watchdog lorsqu'un message MQTT doit être répercuté dans Jeedom.
    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Méthode HTTP non autorisée');
    }

    // Vérifie la clé API Jeedom transmise dans la config runtime avant d'accepter une mise à jour.
    if (!jeedom::apiAccess(init('apikey'), 'acreexp')) {
        throw new Exception('Clef API invalide');
    }

    // Le watchdog envoie le topic MQTT et son payload ; le PHP valide les tailles avant traitement.
    $topic = trim((string) init('topic'));
    if ($topic === '') {
        throw new Exception('Topic manquant');
    }
    if (strlen($topic) > 512 || preg_match('/[\x00-\x1F\x7F]/', $topic)) {
        throw new Exception('Topic invalide');
    }

    $payload = trim((string) init('payload'));
    if (strlen($payload) > 2048) {
        throw new Exception('Payload trop long');
    }

    log::add('acreexp', 'debug', 'Callback MQTT topic=' . $topic . ' payload_len=' . strlen($payload));

    // Délègue à la classe principale : elle retrouve l'équipement/commande Jeedom et publie l'événement.
    acreexp::handleMqttMessage($topic, $payload);

    echo json_encode(array(
        'state' => 'ok'
    ), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    // Les erreurs sont journalisées et renvoyées au watchdog en JSON.
    log::add('acreexp', 'error', 'Erreur callback : ' . $e->getMessage());
    echo json_encode(array(
        'state' => 'error',
        'message' => $e->getMessage()
    ), JSON_UNESCAPED_UNICODE);
}
