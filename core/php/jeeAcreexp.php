<?php

require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';

try {
    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Méthode HTTP non autorisée');
    }

    if (!jeedom::apiAccess(init('apikey'), 'acreexp')) {
        throw new Exception('Clef API invalide');
    }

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

    acreexp::handleMqttMessage($topic, $payload);

    echo json_encode(array(
        'state' => 'ok'
    ), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    log::add('acreexp', 'error', 'Erreur callback : ' . $e->getMessage());
    echo json_encode(array(
        'state' => 'error',
        'message' => $e->getMessage()
    ), JSON_UNESCAPED_UNICODE);
}
