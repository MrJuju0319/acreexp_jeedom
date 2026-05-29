<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function acreexp_encrypt_sensitive_config() {
    foreach (array('spc_pin', 'mqtt_pass') as $key) {
        $value = config::byKey($key, 'acreexp', '');
        if ($value !== null && $value !== '') {
            config::save($key, $value, 'acreexp');
        }
    }
}

function acreexp_install() {
    config::save('spc_host', '', 'acreexp');
    config::save('spc_user', '', 'acreexp');
    config::save('spc_pin', '', 'acreexp');
    config::save('spc_language', '253', 'acreexp');
    config::save('spc_verify_ssl', 0, 'acreexp');
    config::save('mqtt_host', '127.0.0.1', 'acreexp');
    config::save('mqtt_port', '1883', 'acreexp');
    config::save('mqtt_user', '', 'acreexp');
    config::save('mqtt_pass', '', 'acreexp');
    config::save('mqtt_tls', 0, 'acreexp');
    config::save('mqtt_connect_retries', 15, 'acreexp');
    config::save('use_mqtt_manager', 1, 'acreexp');
    config::save('mqtt_base_topic', 'acre_spc', 'acreexp');
    config::save('watchdog_refresh_interval', '2', 'acreexp');
    config::save('watchdog_controller_refresh_interval', '300', 'acreexp');
    config::save('watchdog_slow_refresh_interval', '300', 'acreexp');
    config::save('auto_add_commands', 1, 'acreexp');
    foreach (array('zones', 'secteurs', 'doors', 'outputs', 'controller') as $type) {
        config::save('info_' . $type, 1, 'acreexp');
        if ($type !== 'controller') {
            config::save('control_' . $type, in_array($type, array('zones', 'secteurs')) ? 1 : 0, 'acreexp');
        }
        config::save('filter_' . $type, '', 'acreexp');
    }
}

function acreexp_update() {
    foreach (array(
        'spc_host' => '',
        'spc_user' => '',
        'spc_pin' => '',
        'spc_language' => '253',
        'spc_verify_ssl' => 0,
        'mqtt_host' => '127.0.0.1',
        'mqtt_port' => '1883',
        'mqtt_user' => '',
        'mqtt_pass' => '',
        'mqtt_tls' => 0,
        'mqtt_connect_retries' => 15,
        'use_mqtt_manager' => 1,
        'mqtt_base_topic' => 'acre_spc',
        'watchdog_refresh_interval' => '2',
        'watchdog_controller_refresh_interval' => '300',
        'watchdog_slow_refresh_interval' => '300',
        'auto_add_commands' => 1,
        'info_zones' => 1,
        'info_secteurs' => 1,
        'info_doors' => 1,
        'info_outputs' => 1,
        'info_controller' => 1,
        'filter_zones' => '',
        'filter_secteurs' => '',
        'filter_doors' => '',
        'filter_outputs' => '',
        'filter_controller' => '',
        'control_zones' => 1,
        'control_secteurs' => 1,
        'control_doors' => 0,
        'control_outputs' => 0
    ) as $key => $default) {
        if (config::byKey($key, 'acreexp', null) === null) {
            config::save($key, $default, 'acreexp');
        }
    }
    if (config::byKey('mqtt_base_topic', 'acreexp', '') === 'acre_XXX') {
        config::save('mqtt_base_topic', 'acre_spc', 'acreexp');
    }
    acreexp_encrypt_sensitive_config();
    config::save('control_zones', 1, 'acreexp');
    config::save('control_secteurs', 1, 'acreexp');
    try {
        acreexp::ensureDefaultController();
    } catch (Exception $e) {
        log::add('acreexp', 'warning', 'Migration centrale par défaut impossible : ' . $e->getMessage());
    }
}

function acreexp_remove() {
    try {
        acreexp::deamon_stop();
    } catch (Exception $e) {
        log::add('acreexp', 'warning', 'Erreur arrêt démon pendant suppression : ' . $e->getMessage());
    }
}
