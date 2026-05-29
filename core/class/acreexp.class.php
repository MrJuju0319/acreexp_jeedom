<?php

// Classe principale du plugin : elle fait le lien entre Jeedom, la centrale SPC, MQTT et les scripts Python.
class acreexp extends eqLogic {
    const PLUGIN_ID = 'acreexp';
    const SINGLE_CONTROLLER_KEY = 'spc';
    const SINGLE_CONTROLLER_NAME = 'Centrale SPC';

    // Jeedom chiffre ces champs en base : ils contiennent les secrets saisis dans la configuration du plugin.
    public static $_encryptConfigKey = array('spc_pin', 'mqtt_pass');

    // Chemins locaux du plugin et fichiers PID utilisés pour suivre les processus Python lancés en arrière-plan.
    private static function pluginDir() {
        return realpath(dirname(__FILE__) . '/../../');
    }

    private static function runtimeDir() {
        $dir = jeedom::getTmpFolder(self::PLUGIN_ID);
        if (!file_exists($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir;
    }

    private static function pidFile($_name) {
        return self::runtimeDir() . '/' . $_name . '.pid';
    }

    // Normalise les noms de catégories venant de la centrale ou de MQTT pour toujours manipuler les mêmes clés internes.
    public static function normalizeType($_type) {
        $type = strtolower(trim((string) $_type));
        $map = array(
            'zones' => 'zones',
            'zone' => 'zones',
            'secteurs' => 'secteurs',
            'areas' => 'secteurs',
            'area' => 'secteurs',
            'doors' => 'doors',
            'portes' => 'doors',
            'door' => 'doors',
            'outputs' => 'outputs',
            'sorties' => 'outputs',
            'output' => 'outputs',
            'centrale' => 'centrale',
            'central' => 'centrale',
            'controller' => 'centrale',
            'etat' => 'centrale',
            'state' => 'centrale',
        );
        return isset($map[$type]) ? $map[$type] : '';
    }

    // Transforme un nom libre en identifiant stable utilisable dans les logicalId Jeedom, chemins et topics MQTT.
    public static function cleanKey($_value, $_fallback = 'value') {
        $value = trim((string) $_value);
        if ($value === '') {
            return $_fallback;
        }
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($converted !== false) {
                $value = $converted;
            }
        }
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9_-]+/', '_', $value);
        $value = preg_replace('/_+/', '_', $value);
        $value = trim($value, '_-');
        if ($value === '') {
            return $_fallback;
        }
        return substr($value, 0, 80);
    }

    // Nettoie un morceau de topic MQTT pour éviter les caractères interdits comme /, + ou #.
    private static function safeMqttTopicLevel($_value, $_fallback = 'value') {
        $value = trim((string) $_value);
        $value = preg_replace('/\s*[:：]\s*$/u', '', $value);
        if ($value === '') {
            $value = trim((string) $_fallback);
        }
        $value = str_replace('/', '_', $value);
        $value = str_replace('+', ' plus ', $value);
        $value = str_replace('#', ' hash ', $value);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
        $value = trim(preg_replace('/\s+/', ' ', $value));
        if ($value === '') {
            return 'value';
        }
        return substr($value, 0, 160);
    }

    private static function controllerTopicSegment($_slug) {
        $slug = trim((string) $_slug);
        if ($slug === '') {
            return '';
        }
        $map = array(
            'systeme' => 'système',
            'alimentation' => 'alimentation',
            'ethernet' => 'ethernet',
            'modem_1' => 'modem1',
            'modem_2' => 'modem2',
            'x_bus' => 'X-BUS',
        );
        if (isset($map[$slug])) {
            return self::safeMqttTopicLevel($map[$slug], $slug);
        }
        return self::safeMqttTopicLevel(str_replace('_', '', $slug), $slug);
    }

    private static function normalizeTopic($_topic, $_fallback = 'acre_spc') {
        $topic = trim((string) $_topic);
        $topic = preg_replace('#/+#', '/', $topic);
        $topic = trim($topic, " \t\n\r\0\x0B/");
        $topic = preg_replace('/[^A-Za-z0-9_\/-]+/', '_', $topic);
        return ($topic === '') ? $_fallback : substr($topic, 0, 120);
    }

    // Prépare l'adresse web de la centrale : ajoute http:// si besoin et refuse les URL non HTTP/HTTPS.
    private static function normalizeUrl($_url) {
        $url = trim((string) $_url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        if (!in_array(strtolower($parts['scheme']), array('http', 'https'))) {
            return '';
        }
        return rtrim($url, '/');
    }

    private static function yamlScalar($_value) {
        $value = (string) $_value;
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private static function yamlBool($_value, $_default = false) {
        if ($_value === null || $_value === '') {
            return $_default ? 'true' : 'false';
        }
        return ($_value == 1 || $_value === true || strtolower((string) $_value) === 'true') ? 'true' : 'false';
    }

    private static function singleControllerLogicalId() {
        return self::controllerLogicalId(self::SINGLE_CONTROLLER_KEY);
    }

    // Liste les options stockées globalement dans la configuration du plugin plutôt que sur un équipement.
    private static function globalConfigKeys() {
        $keys = array(
            'spc_host' => true,
            'spc_user' => true,
            'spc_pin' => true,
            'spc_language' => true,
            'spc_verify_ssl' => true,
            'mqtt_base_topic' => true,
            'mqtt_tls' => true,
            'watchdog_refresh_interval' => true,
            'watchdog_controller_refresh_interval' => true,
            'watchdog_slow_refresh_interval' => true,
            'auto_add_commands' => true,
            'mqtt_connect_retries' => true,
        );
        foreach (array('zones', 'secteurs', 'doors', 'outputs', 'controller') as $type) {
            $keys['info_' . $type] = true;
            $keys['filter_' . $type] = true;
            if ($type !== 'controller') {
                $keys['control_' . $type] = true;
            }
        }
        return $keys;
    }

    private static function isGlobalConfigKey($_key) {
        $keys = self::globalConfigKeys();
        return isset($keys[$_key]);
    }

    // Lit une configuration en respectant la transition ancien format équipement -> configuration globale.
    private static function configValue($_key, $_default = '', $_controller = null) {
        if (self::isGlobalConfigKey($_key)) {
            return config::byKey($_key, self::PLUGIN_ID, $_default);
        }
        if (is_object($_controller)) {
            $value = $_controller->getConfiguration($_key, null);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }
        return config::byKey($_key, self::PLUGIN_ID, $_default);
    }

    // Convertit les champs de filtres saisis par l'utilisateur en liste de clés comparables.
    private static function configList($_key, $_controller = null) {
        $raw = (string) self::configValue($_key, '', $_controller);
        if (trim($raw) === '') {
            return array();
        }

        $values = array();
        foreach (preg_split('/[,\n;\r]+/', $raw) as $part) {
            $key = self::cleanKey($part, '');
            if ($key === '' || $key === 'all' || $key === 'tous' || $key === '*') {
                continue;
            }
            $values[$key] = true;
        }
        return array_keys($values);
    }

    private static function yamlList($_values) {
        if (!is_array($_values) || count($_values) === 0) {
            return '[]';
        }
        $items = array();
        foreach ($_values as $value) {
            $items[] = self::yamlScalar($value);
        }
        return '[' . implode(', ', $items) . ']';
    }

    private static function filterAllowsAny($_key, $_values, $_controller = null) {
        $allowed = array_flip(self::configList($_key, $_controller));
        if (count($allowed) === 0) {
            return true;
        }
        foreach ((array) $_values as $value) {
            $key = self::cleanKey($value, '');
            if ($key !== '' && isset($allowed[$key])) {
                return true;
            }
        }
        return false;
    }

    public static function autoAddCommands($_controller = null) {
        return self::configValue('auto_add_commands', 1, $_controller) == 1;
    }

    private static function clampInt($_value, $_default, $_min, $_max) {
        $value = is_numeric($_value) ? (int) $_value : (int) $_default;
        return max($_min, min($_max, $value));
    }

    private static function clampFloat($_value, $_default, $_min, $_max) {
        $value = is_numeric($_value) ? (float) $_value : (float) $_default;
        return max($_min, min($_max, $value));
    }

    // Récupère la configuration MQTT : soit celle du plugin, soit celle du plugin MQTT Manager si l'option est cochée.
    public static function getMqttConfig($_controller = null) {
        $config = array(
            'host' => trim((string) config::byKey('mqtt_host', self::PLUGIN_ID, '127.0.0.1')),
            'port' => self::clampInt(config::byKey('mqtt_port', self::PLUGIN_ID, '1883'), 1883, 1, 65535),
            'user' => (string) config::byKey('mqtt_user', self::PLUGIN_ID, ''),
            'pass' => (string) config::byKey('mqtt_pass', self::PLUGIN_ID, ''),
            'tls' => config::byKey('mqtt_tls', self::PLUGIN_ID, 0) == 1,
            'connect_retries' => self::clampInt(config::byKey('mqtt_connect_retries', self::PLUGIN_ID, 15), 15, 1, 120),
        );

        if (config::byKey('use_mqtt_manager', self::PLUGIN_ID, 0) != 1) {
            return $config;
        }

        $managerHost = trim((string) config::byKey('mqtt::address', 'mqtt2', ''));
        $managerPort = trim((string) config::byKey('mqtt::port', 'mqtt2', ''));
        $managerUser = (string) config::byKey('mqtt::username', 'mqtt2', '');
        $managerPass = (string) config::byKey('mqtt::password', 'mqtt2', '');

        if (strpos($managerPass, ':') !== false && $managerUser == '') {
            $parts = explode(':', $managerPass, 2);
            $managerUser = $parts[0];
            $managerPass = $parts[1];
        } elseif (strpos($managerUser, ':') !== false) {
            $parts = explode(':', $managerUser, 2);
            $managerUser = $parts[0];
            $managerPass = $parts[1];
        }

        if ($managerHost != '') {
            $config['host'] = $managerHost;
        }
        if ($managerPort != '') {
            $config['port'] = self::clampInt($managerPort, 1883, 1, 65535);
        }
        $config['user'] = $managerUser;
        $config['pass'] = $managerPass;

        return $config;
    }

    // Indique si Jeedom a le droit d'envoyer des commandes vers cette catégorie de la centrale.
    public static function isControlEnabled($_type, $_controller = null) {
        $type = self::normalizeType($_type);
        if (!in_array($type, array('zones', 'secteurs', 'doors', 'outputs'))) {
            return false;
        }
        return self::configValue('control_' . $type, 0, $_controller) == 1;
    }

    private static function isInfoEnabled($_type, $_controller = null) {
        $type = self::normalizeType($_type);
        if ($type === 'centrale') {
            return self::configValue('info_controller', 1, $_controller) == 1;
        }
        if (!in_array($type, array('zones', 'secteurs', 'doors', 'outputs'))) {
            return true;
        }
        return self::configValue('info_' . $type, 1, $_controller) == 1;
    }

    public static function getBaseTopic($_controller = null) {
        return self::normalizeTopic(config::byKey('mqtt_base_topic', self::PLUGIN_ID, 'acre_spc'), 'acre_spc');
    }

    // Produit la clé technique de la centrale, utilisée pour les dossiers runtime et les logicalId enfants.
    public static function controllerKey($_controller) {
        if (is_object($_controller) && self::isController($_controller)) {
            return self::SINGLE_CONTROLLER_KEY;
        }
        if (!is_object($_controller)) {
            return self::SINGLE_CONTROLLER_KEY;
        }
        $key = self::cleanKey($_controller->getConfiguration('acre_id', ''), '');
        if ($key === '') {
            $key = self::cleanKey($_controller->getLogicalId(), '');
        }
        if ($key === '' || strpos($key, 'acreexp_centrale_') === 0) {
            $key = self::cleanKey($_controller->getName(), '');
        }
        if ($key === '') {
            $key = 'centrale_' . (int) $_controller->getId();
        }
        return $key;
    }

    private static function controllerLogicalId($_key) {
        return 'acreexp_centrale_' . self::cleanKey($_key, self::SINGLE_CONTROLLER_KEY);
    }

    public static function isController($_eqLogic) {
        if (!is_object($_eqLogic)) {
            return false;
        }
        $rawType = strtolower(trim((string) $_eqLogic->getConfiguration('acre_type', '')));
        return $rawType === 'centrale' || strpos((string) $_eqLogic->getLogicalId(), 'acreexp_centrale_') === 0;
    }

    // Crée ou récupère l'équipement Jeedom représentant la centrale unique configurée dans le plugin.
    public static function ensureDefaultController() {
        $controller = null;
        $fallbackController = null;
        foreach (eqLogic::byType(self::PLUGIN_ID) as $eqLogic) {
            if (self::isController($eqLogic)) {
                if ((string) $eqLogic->getLogicalId() === self::singleControllerLogicalId()) {
                    $controller = $eqLogic;
                    break;
                }
                if (!is_object($fallbackController)) {
                    $fallbackController = $eqLogic;
                }
            }
        }
        if (!is_object($controller)) {
            $controller = $fallbackController;
        }

        $host = self::normalizeUrl(config::byKey('spc_host', self::PLUGIN_ID, ''));
        $user = trim((string) config::byKey('spc_user', self::PLUGIN_ID, ''));
        $pin = trim((string) config::byKey('spc_pin', self::PLUGIN_ID, ''));
        if (!is_object($controller) && $host === '' && $user === '' && $pin === '') {
            return null;
        }

        if (is_object($controller)) {
            self::migrateControllerConfigToGlobal($controller);
        } else {
            $controller = new self();
            $controller->setEqType_name(self::PLUGIN_ID);
            $controller->setName(__(self::SINGLE_CONTROLLER_NAME, __FILE__));
        }

        $controller->setLogicalId(self::singleControllerLogicalId());
        if (trim((string) $controller->getName()) === '' || strtolower(trim((string) $controller->getName())) === 'centrale acre') {
            $controller->setName(__(self::SINGLE_CONTROLLER_NAME, __FILE__));
        }
        $controller->setIsEnable(1);
        $controller->setIsVisible(1);
        $controller->setConfiguration('acre_type', 'centrale');
        $controller->setConfiguration('acre_id', self::SINGLE_CONTROLLER_KEY);
        $controller->save();
        return $controller;
    }

    // Récupère les anciennes valeurs stockées sur l'équipement centrale et les migre vers la configuration globale.
    private static function migrateControllerConfigToGlobal($_controller) {
        if (!is_object($_controller)) {
            return;
        }
        foreach (self::globalConfigKeys() as $key => $_enabled) {
            $current = config::byKey($key, self::PLUGIN_ID, null);
            $legacy = $_controller->getConfiguration($key, null);
            $isDefaultTopic = ($key === 'mqtt_base_topic' && in_array((string) $current, array('acre_XXX', 'acre_spc'), true)
                && !in_array((string) $legacy, array('', 'acre_XXX', 'acre_spc'), true));
            if (($current === null || $current === '' || $isDefaultTopic) && $legacy !== null && $legacy !== '') {
                config::save($key, $legacy, self::PLUGIN_ID);
            }
        }
    }

    // Retourne la centrale gérée par le plugin ; la structure garde une liste pour rester extensible.
    public static function getControllers($_onlyEnabled = false) {
        $controller = self::ensureDefaultController();
        $controllers = array();
        if (is_object($controller) && (!$_onlyEnabled || $controller->getIsEnable())) {
            $controllers[] = $controller;
        }
        return $controllers;
    }

    public static function getControllerById($_id) {
        $id = trim((string) $_id);
        if ($id === '') {
            return self::ensureDefaultController();
        }
        if (ctype_digit($id)) {
            $eqLogic = eqLogic::byId((int) $id);
            if (self::isController($eqLogic)) {
                return self::ensureDefaultController();
            }
        }
        $eqLogic = self::byLogicalId($id, self::PLUGIN_ID);
        if (self::isController($eqLogic)) {
            return self::ensureDefaultController();
        }
        return null;
    }

    public static function getControllerForEqLogic($_eqLogic) {
        if (!is_object($_eqLogic)) {
            return null;
        }
        if (self::isController($_eqLogic)) {
            return self::ensureDefaultController();
        }
        return self::ensureDefaultController();
    }

    // Prépare le dossier runtime de la centrale : config générée, cache session et cookies SPC.
    private static function controllerDataDir($_controller) {
        $dir = self::pluginDir() . '/data/controllers/' . self::controllerKey($_controller);
        if (!file_exists($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir;
    }

    private static function controllerStateDir($_controller) {
        $dir = self::controllerDataDir($_controller) . '/state';
        if (!file_exists($dir)) {
            mkdir($dir, 0700, true);
        }
        return $dir;
    }

    private static function controllerConfigFile($_controller) {
        return self::controllerDataDir($_controller) . '/config.yml';
    }

    public static function getControllerConfigFile($_controller) {
        return self::controllerConfigFile($_controller);
    }

    private static function processName($_controller, $_name) {
        return self::controllerKey($_controller) . '_' . $_name;
    }

    public static function controllerLogName($_controller, $_suffix = 'watchdog') {
        $key = is_object($_controller) ? self::controllerKey($_controller) : 'global';
        return self::PLUGIN_ID . '_' . $key . '_' . self::cleanKey($_suffix, 'watchdog');
    }

    // Génère le fichier config.yml lu par les scripts Python. Il contient l'adresse SPC, l'utilisateur, le PIN encodé, MQTT et l'URL callback Jeedom.
    public static function generateConfig($_controller = null) {
        if (!is_object($_controller)) {
            foreach (self::getControllers(true) as $controller) {
                self::generateConfig($controller);
            }
            return;
        }

        $dataDir = self::controllerDataDir($_controller);
        $stateDir = self::controllerStateDir($_controller);
        $configFile = self::controllerConfigFile($_controller);

        @chmod($dataDir, 0750);
        @chmod($stateDir, 0700);

        $spcHost = self::normalizeUrl(self::configValue('spc_host', '', $_controller));
        if ($spcHost === '') {
            throw new Exception(__('Adresse de centrale ACRE/SPC non configurée ou invalide pour ', __FILE__) . $_controller->getName());
        }

        $mqttConfig = self::getMqttConfig($_controller);
        $baseTopic = self::getBaseTopic($_controller);
        $refresh = self::clampFloat(self::configValue('watchdog_refresh_interval', 2, $_controller), 2, 0.5, 3600);
        $slowDefault = self::configValue('watchdog_controller_refresh_interval', 300, $_controller);
        $slowRefresh = self::clampInt(self::configValue('watchdog_slow_refresh_interval', $slowDefault, $_controller), 300, 30, 86400);
        $callback = network::getNetworkAccess('internal') . '/plugins/acreexp/core/php/jeeAcreexp.php';
        $controllerKey = self::controllerKey($_controller);

        // Bloc spc : informations de connexion à la centrale, issues de l'onglet Configuration du plugin.
        $yaml = "spc:\n";
        $yaml .= "  host: " . self::yamlScalar($spcHost) . "\n";
        $yaml .= "  user: " . self::yamlScalar(self::configValue('spc_user', '', $_controller)) . "\n";
        $yaml .= "  pin_b64: " . self::yamlScalar(base64_encode((string) self::configValue('spc_pin', '', $_controller))) . "\n";
        $yaml .= "  language: " . self::clampInt(self::configValue('spc_language', 253, $_controller), 253, 0, 999) . "\n";
        $yaml .= "  verify_ssl: " . self::yamlBool(self::configValue('spc_verify_ssl', 0, $_controller), false) . "\n";
        $yaml .= "  session_cache_dir: " . self::yamlScalar($stateDir) . "\n";
        $yaml .= "  min_login_interval_sec: 60\n\n";

        // Bloc mqtt : broker utilisé par le watchdog pour publier les états et écouter les commandes.
        $yaml .= "mqtt:\n";
        $yaml .= "  host: " . self::yamlScalar($mqttConfig['host']) . "\n";
        $yaml .= "  port: " . (int) $mqttConfig['port'] . "\n";
        $yaml .= "  user: " . self::yamlScalar($mqttConfig['user']) . "\n";
        $yaml .= "  pass: " . self::yamlScalar($mqttConfig['pass']) . "\n";
        $yaml .= "  base_topic: " . self::yamlScalar($baseTopic) . "\n";
        $yaml .= "  client_id: " . self::yamlScalar('acre-exp-jeedom-' . $controllerKey) . "\n";
        $yaml .= "  qos: 0\n";
        $yaml .= "  retain: true\n";
        $yaml .= "  tls: " . ($mqttConfig['tls'] ? 'true' : 'false') . "\n";
        $yaml .= "  connect_retries: " . (int) $mqttConfig['connect_retries'] . "\n\n";

        // Bloc jeedom : URL de rappel appelée par le watchdog lorsqu'un message MQTT doit mettre à jour Jeedom.
        $yaml .= "jeedom:\n";
        $yaml .= "  callback: " . self::yamlScalar($callback) . "\n";
        $yaml .= "  apikey: " . self::yamlScalar(jeedom::getApiKey(self::PLUGIN_ID)) . "\n\n";

        // Bloc watchdog : fréquence de scan, création automatique des commandes, filtres et contrôles autorisés.
        $yaml .= "watchdog:\n";
        $yaml .= "  refresh_interval: " . str_replace(',', '.', (string) $refresh) . "\n";
        $yaml .= "  slow_refresh_interval: " . (int) $slowRefresh . "\n";
        $yaml .= "  controller_refresh_interval: " . (int) $slowRefresh . "\n";
        $yaml .= "  auto_add_commands: " . (self::autoAddCommands($_controller) ? 'true' : 'false') . "\n";
        $yaml .= "  log_changes: true\n";
        $yaml .= "  information:\n";
        foreach (array('zones', 'secteurs', 'doors', 'outputs', 'controller') as $type) {
            $yaml .= "    " . $type . ": " . (self::isInfoEnabled($type, $_controller) ? 'true' : 'false') . "\n";
        }
        $yaml .= "  filters:\n";
        foreach (array('zones', 'secteurs', 'doors', 'outputs', 'controller') as $type) {
            $yaml .= "    " . $type . ": " . self::yamlList(self::configList('filter_' . $type, $_controller)) . "\n";
        }
        $yaml .= "  controle:\n";
        foreach (array('zones', 'secteurs', 'doors', 'outputs') as $type) {
            $yaml .= "    " . $type . ": " . (self::isControlEnabled($type, $_controller) ? 'true' : 'false') . "\n";
        }

        if (file_put_contents($configFile, $yaml, LOCK_EX) === false) {
            throw new Exception(__('Impossible d’écrire la configuration runtime acreexp', __FILE__));
        }
        @chmod($configFile, 0600);

        log::add(self::PLUGIN_ID, 'debug', 'Configuration runtime générée pour ' . $_controller->getName());
    }

    private static function readPid($_name) {
        $file = self::pidFile($_name);
        if (!file_exists($file)) {
            return 0;
        }
        return (int) trim(file_get_contents($file));
    }

    private static function pidIsRunning($_pid, $_needle = '') {
        $pid = (int) $_pid;
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_kill') && !@posix_kill($pid, 0)) {
            return false;
        }
        if ($_needle === '') {
            return true;
        }
        $output = array();
        exec('/bin/ps -p ' . (int) $pid . ' -o args=', $output);
        $cmdline = implode(' ', $output);
        return strpos($cmdline, $_needle) !== false;
    }

    private static function findPidsByNeedle($_needle) {
        $pids = array();
        $lines = array();
        exec('/bin/ps -eo pid=,args=', $lines);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, $_needle) === false) {
                continue;
            }
            $parts = preg_split('/\s+/', $line, 2);
            $pid = isset($parts[0]) ? (int) $parts[0] : 0;
            if ($pid > 0 && $pid !== getmypid()) {
                $pids[] = $pid;
            }
        }
        return array_unique($pids);
    }

    // Lance un script Python en arrière-plan et enregistre son PID pour pouvoir l'arrêter proprement ensuite.
    private static function startProcess($_name, $_cmd, $_logPath) {
        $launcher = file_exists('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
        $shellCmd = 'nohup ' . $launcher . $_cmd . ' </dev/null >> ' . escapeshellarg($_logPath) . ' 2>&1 & echo $!';
        $output = array();
        $returnCode = 0;
        exec('/bin/sh -c ' . escapeshellarg($shellCmd), $output, $returnCode);

        $pid = isset($output[0]) ? (int) trim($output[0]) : 0;
        if ($returnCode !== 0 || $pid <= 0) {
            throw new Exception(__('Impossible de démarrer le processus ', __FILE__) . $_name);
        }

        file_put_contents(self::pidFile($_name), (string) $pid, LOCK_EX);
        @chmod(self::pidFile($_name), 0640);
        @chown(self::pidFile($_name), 'www-data');
        @chgrp(self::pidFile($_name), 'www-data');
        log::add(self::PLUGIN_ID, 'debug', 'Processus ' . $_name . ' démarré pid=' . $pid);
    }

    // Vérifie que les champs obligatoires sont présents avant de lancer un scan ou le démon.
    private static function controllerLaunchable($_controller) {
        if (!is_object($_controller)) {
            return false;
        }
        return self::normalizeUrl(self::configValue('spc_host', '', $_controller)) !== ''
            && trim((string) self::configValue('spc_user', '', $_controller)) !== ''
            && trim((string) self::configValue('spc_pin', '', $_controller)) !== '';
    }

    private static function controllerProcessState($_controller) {
        $pids = array();
        $pid = self::readPid(self::processName($_controller, 'watchdog'));
        if ($pid > 0) {
            $pids[] = $pid;
        }
        $configFile = self::controllerConfigFile($_controller);
        if (file_exists($configFile)) {
            $pids = array_merge($pids, self::findPidsByNeedle($configFile));
        }
        $watchdogOk = false;
        foreach (array_unique($pids) as $candidatePid) {
            if (self::pidIsRunning($candidatePid, 'acre_exp_watchdog.py')) {
                $watchdogOk = true;
                if ($pid !== (int) $candidatePid) {
                    $pidFile = self::pidFile(self::processName($_controller, 'watchdog'));
                    file_put_contents($pidFile, (string) (int) $candidatePid, LOCK_EX);
                    @chmod($pidFile, 0640);
                    @chown($pidFile, 'www-data');
                    @chgrp($pidFile, 'www-data');
                }
                break;
            }
        }
        return array(
            'watchdog' => $watchdogOk,
            'ok' => $watchdogOk,
        );
    }

    // Méthode attendue par Jeedom pour afficher l'état du démon dans la page de santé du plugin.
    public static function deamon_info() {
        $return = array();
        $return['log'] = self::PLUGIN_ID;
        $return['state'] = 'nok';
        $return['launchable'] = 'ok';

        $controllers = self::getControllers(true);
        if (count($controllers) === 0) {
            $return['launchable'] = 'nok';
            $return['launchable_message'] = __('Ajoutez au moins une centrale ACRE/SPC active', __FILE__);
            return $return;
        }

        $launchable = 0;
        $running = 0;
        $missing = array();
        foreach ($controllers as $controller) {
            if (!self::controllerLaunchable($controller)) {
                $missing[] = $controller->getName();
                continue;
            }
            $launchable++;
            $state = self::controllerProcessState($controller);
            if (!empty($state['ok'])) {
                $running++;
            }
        }

        if ($launchable === 0) {
            $return['launchable'] = 'nok';
            $return['launchable_message'] = __('Adresse, utilisateur et PIN SPC sont obligatoires sur chaque centrale', __FILE__);
            return $return;
        }
        if ($running === $launchable) {
            $return['state'] = 'ok';
        }
        if (count($missing) > 0) {
            $return['launchable_message'] = __('Configuration incomplète : ', __FILE__) . implode(', ', $missing);
        }

        return $return;
    }

    // Démarre la supervision : génère la config, fait un scan initial puis lance le watchdog Python.
    public static function startController($_controller, $_debug = false) {
        if (!is_object($_controller)) {
            throw new Exception(__('Centrale introuvable', __FILE__));
        }
        if (!self::controllerLaunchable($_controller)) {
            throw new Exception(__('Adresse, utilisateur et PIN SPC sont obligatoires pour ', __FILE__) . $_controller->getName());
        }
        self::stopController($_controller);
        // Avant le scan, on régénère la config runtime pour utiliser les derniers identifiants et filtres saisis dans Jeedom.
        self::generateConfig($_controller);

        $pluginDir = self::pluginDir();
        $configFile = self::controllerConfigFile($_controller);
        $python = $pluginDir . '/resources/venv/bin/python3';
        $watchdogScript = $pluginDir . '/resources/acre_exp/acre_exp_watchdog.py';

        if (!file_exists($python)) {
            throw new Exception(__('Dépendances Python non installées', __FILE__));
        }
        if (!file_exists($watchdogScript)) {
            throw new Exception(__('Scripts acreexp introuvables', __FILE__));
        }

        try {
            log::add(self::PLUGIN_ID, 'info', 'Scan initial SPC avant démarrage du watchdog pour ' . $_controller->getName());
            self::syncFromStatus($_controller);
        } catch (Exception $e) {
            log::add(self::PLUGIN_ID, 'warning', 'Scan initial impossible avant démarrage : ' . $e->getMessage());
        }

        $logLevel = ($_debug || log::convertLogLevel(log::getLogLevel(self::PLUGIN_ID)) == 'debug') ? 'debug' : 'info';
        log::add(self::PLUGIN_ID, 'info', 'Lancement du watchdog acreexp pour ' . $_controller->getName());

        $cmdWatchdog = escapeshellarg($python) . ' ' . escapeshellarg($watchdogScript) . ' -c ' . escapeshellarg($configFile);
        if ($logLevel === 'debug') {
            $cmdWatchdog .= ' --debug';
        }
        $logName = self::controllerLogName($_controller, 'watchdog');
        self::startProcess(self::processName($_controller, 'watchdog'), $cmdWatchdog, log::getPathToLog($logName));

        sleep(2);
        $state = self::controllerProcessState($_controller);
        if (empty($state['ok'])) {
            log::add(self::PLUGIN_ID, 'error', 'Le watchdog de ' . $_controller->getName() . ' n’a pas pu démarrer. Consultez le log ' . $logName . '.');
        } else {
            log::add(self::PLUGIN_ID, 'info', 'Watchdog acreexp démarré avec succès pour ' . $_controller->getName());
        }
    }

    public static function deamon_start($_debug = false) {
        self::deamon_stop();
        foreach (self::getControllers(true) as $controller) {
            if (!self::controllerLaunchable($controller)) {
                log::add(self::PLUGIN_ID, 'warning', 'Centrale ignorée au démarrage, configuration incomplète : ' . $controller->getName());
                continue;
            }
            self::startController($controller, $_debug);
        }
    }

    private static function stopPidList($_pids, $_needle) {
        foreach (array_unique($_pids) as $pid) {
            if ($pid <= 0 || !self::pidIsRunning($pid, $_needle)) {
                continue;
            }
            if (function_exists('posix_kill')) {
                @posix_kill($pid, 15);
                for ($i = 0; $i < 20; $i++) {
                    if (!self::pidIsRunning($pid, $_needle)) {
                        break;
                    }
                    usleep(100000);
                }
                if (self::pidIsRunning($pid, $_needle)) {
                    @posix_kill($pid, 9);
                }
            } else {
                exec('/bin/kill ' . (int) $pid . ' 2>/dev/null');
            }
        }
    }

    // Arrête les processus liés à une centrale, y compris les anciens listeners hérités si présents.
    public static function stopController($_controller) {
        if (!is_object($_controller)) {
            return;
        }
        log::add(self::PLUGIN_ID, 'info', 'Arrêt des démons acreexp pour ' . $_controller->getName());
        $configFile = self::controllerConfigFile($_controller);

        $legacyListenerPidName = self::processName($_controller, 'listener');
        $legacyListenerPids = array();
        $legacyListenerPid = self::readPid($legacyListenerPidName);
        if ($legacyListenerPid > 0) {
            $legacyListenerPids[] = $legacyListenerPid;
        }
        if (file_exists($configFile)) {
            $legacyListenerPids = array_merge($legacyListenerPids, self::findPidsByNeedle($configFile));
        }
        self::stopPidList($legacyListenerPids, 'acred.py');
        if (file_exists(self::pidFile($legacyListenerPidName))) {
            @unlink(self::pidFile($legacyListenerPidName));
        }

        foreach (array('watchdog' => 'acre_exp_watchdog.py') as $name => $needle) {
            $pids = array();
            $pidName = self::processName($_controller, $name);
            $pid = self::readPid($pidName);
            if ($pid > 0) {
                $pids[] = $pid;
            }
            if (file_exists($configFile)) {
                $pids = array_merge($pids, self::findPidsByNeedle($configFile));
            }
            self::stopPidList($pids, $needle);
            if (file_exists(self::pidFile($pidName))) {
                @unlink(self::pidFile($pidName));
            }
        }
    }

    public static function deamon_stop() {
        log::add(self::PLUGIN_ID, 'info', 'Arrêt des démons locaux acreexp');
        foreach (self::getControllers(false) as $controller) {
            self::stopController($controller);
        }

        $legacyListenerPid = self::readPid('listener');
        $legacyListenerScriptNeedle = self::pluginDir() . '/resources/acred/acred.py';
        $legacyListenerPids = array_merge($legacyListenerPid > 0 ? array($legacyListenerPid) : array(), self::findPidsByNeedle($legacyListenerScriptNeedle));
        self::stopPidList($legacyListenerPids, 'acred.py');
        if (file_exists(self::pidFile('listener'))) {
            @unlink(self::pidFile('listener'));
        }

        foreach (array('watchdog' => 'acre_exp_watchdog.py') as $name => $needle) {
            $legacyPid = self::readPid($name);
            $scriptNeedle = self::pluginDir() . '/resources/acre_exp/acre_exp_watchdog.py';
            $pids = array_merge($legacyPid > 0 ? array($legacyPid) : array(), self::findPidsByNeedle($scriptNeedle));
            self::stopPidList($pids, $needle);
            if (file_exists(self::pidFile($name))) {
                @unlink(self::pidFile($name));
            }
        }
    }

    private static function removeDir($_dir) {
        if (!is_dir($_dir)) {
            return;
        }
        $items = scandir($_dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = rtrim($_dir, '/') . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($_dir);
    }

    // Reset complet demandé par l'interface : arrêt démon, suppression équipements Jeedom et fichiers runtime.
    public static function resetPluginData() {
        log::add(self::PLUGIN_ID, 'warning', 'Reset complet acreexp demandé : arrêt démons, suppression équipements et runtime');
        self::deamon_stop();

        $removed = 0;
        foreach (eqLogic::byType(self::PLUGIN_ID) as $eqLogic) {
            if (!is_object($eqLogic)) {
                continue;
            }
            try {
                $eqLogic->remove();
                $removed++;
            } catch (Exception $e) {
                log::add(self::PLUGIN_ID, 'warning', 'Impossible de supprimer équipement #' . $eqLogic->getId() . ' : ' . $e->getMessage());
            }
        }

        $pluginDir = self::pluginDir();
        self::removeDir($pluginDir . '/data/controllers');
        self::removeDir($pluginDir . '/data/state');
        foreach (glob(self::runtimeDir() . '/*.pid') as $pidFile) {
            @unlink($pidFile);
        }

        log::add(self::PLUGIN_ID, 'warning', 'Reset complet acreexp terminé : ' . $removed . ' équipement(s) supprimé(s)');
        return array('removed_equipments' => $removed);
    }

    // Contrôle que l'environnement Python et les modules nécessaires sont installés.
    public static function dependancy_info() {
        $return = array();
        $return['log'] = self::PLUGIN_ID . '_update';
        $return['progress_file'] = jeedom::getTmpFolder(self::PLUGIN_ID) . '/dependance';
        $return['state'] = 'ok';

        $pluginDir = self::pluginDir();
        $python = $pluginDir . '/resources/venv/bin/python3';
        $watchdog = $pluginDir . '/resources/acre_exp/acre_exp_watchdog.py';
        $command = $pluginDir . '/resources/acre_exp/acre_exp_command.py';
        $requirements = $pluginDir . '/resources/requirements.txt';
        $missing = array();
        $pythonOk = false;
        if (!file_exists($python)) {
            $missing[] = 'venv python absent';
        } elseif (!is_executable($python)) {
            $missing[] = 'venv python non exécutable';
        } else {
            $check = 'import requests, bs4, yaml; import paho.mqtt.client';
            $output = array();
            $returnCode = 1;
            exec(escapeshellarg($python) . ' -c ' . escapeshellarg($check) . ' 2>&1', $output, $returnCode);
            $pythonOk = ($returnCode === 0);
            if (!$pythonOk) {
                $missing[] = 'modules python indisponibles: ' . implode(' ', $output);
            }
        }
        if (!file_exists($watchdog)) {
            $missing[] = 'watchdog absent';
        }
        if (!file_exists($command)) {
            $missing[] = 'script commande de secours absent';
        }
        if (!file_exists($requirements)) {
            $missing[] = 'requirements absent';
        }

        if (count($missing) > 0 || !$pythonOk) {
            $return['state'] = 'nok';
            log::add(self::PLUGIN_ID, 'warning', 'Dépendances NOK : ' . implode(', ', $missing));
        }
        return $return;
    }

    // Lance le script d'installation des dépendances fourni avec le plugin.
    public static function dependancy_install() {
        log::remove(self::PLUGIN_ID . '_update');
        $script = realpath(dirname(__FILE__) . '/../../resources/install.sh');
        if ($script === false || !file_exists($script)) {
            log::add(self::PLUGIN_ID, 'error', 'Installateur de dépendances introuvable');
            return array();
        }
        $progressFile = jeedom::getTmpFolder(self::PLUGIN_ID) . '/dependance';
        @file_put_contents($progressFile, '0');
        return array(
            'script' => $script . ' ' . $progressFile,
            'log' => log::getPathToLog(self::PLUGIN_ID . '_update')
        );
    }

    private static function payloadNumericUnit($_payload) {
        $payload = trim((string) $_payload);
        if ($payload === '') {
            return null;
        }
        $matches = array();
        if (!preg_match('/^([+-]?\d+(?:[,.]\d+)?)\s*([%a-zA-Zµμ°][%a-zA-Z0-9µμ°\/\.\-]*)$/u', $payload, $matches)) {
            return null;
        }

        $rawUnit = trim($matches[2]);
        $unit = str_replace('μ', 'µ', $rawUnit);
        $unitKey = strtolower(str_replace('µ', 'u', $unit));
        $allowed = array(
            '%' => '%',
            'v' => 'V',
            'mv' => 'mV',
            'kv' => 'kV',
            'a' => 'A',
            'ma' => 'mA',
            'ua' => 'µA',
            'w' => 'W',
            'kw' => 'kW',
            'wh' => 'Wh',
            'kwh' => 'kWh',
            'hz' => 'Hz',
            'khz' => 'kHz',
            'mhz' => 'MHz',
            'db' => 'dB',
            'dbm' => 'dBm',
            'c' => '°C',
            '°c' => '°C',
            's' => 's',
            'ms' => 'ms',
            'min' => 'min',
            'h' => 'h',
        );
        if (!isset($allowed[$unitKey])) {
            return null;
        }

        return array(
            'value' => str_replace(',', '.', $matches[1]),
            'unit' => $allowed[$unitKey],
        );
    }

    // Choisit le type Jeedom d'une commande info selon la donnée reçue : binaire, numérique ou texte.
    private static function configureInfoCommand($_cmd, $_type, $_field, $_payload = null, $_isNew = false) {
        $_cmd->setType('info');
        if ($_isNew) {
            $_cmd->setIsVisible(1);
            $_cmd->setIsHistorized(0);
        }

        $field = strtolower((string) $_field);
        $type = self::normalizeType($_type);
        $numericUnit = self::payloadNumericUnit($_payload);

        if (($type === 'zones' && in_array($field, array('name', 'entree')))
            || ($type === 'secteurs' && $field === 'state_label')) {
            $_cmd->setSubType('string');
            $_cmd->setUnite('');
            return 'string';
        }

        if (is_array($numericUnit)) {
            $_cmd->setSubType('numeric');
            $_cmd->setUnite($numericUnit['unit']);
            return 'numeric';
        }

        if (($type === 'zones' && $field === 'state') || ($type === 'outputs' && $field === 'state') || ($type === 'doors' && $field === 'drs')) {
            $_cmd->setSubType('binary');
            if ($_isNew && $type === 'zones') {
                $_cmd->setTemplate('dashboard', 'window');
                $_cmd->setTemplate('mobile', 'window');
            }
            return 'binary';
        }

        if (($type === 'secteurs' && $field === 'state')
            || ($type === 'doors' && $field === 'state')
            || $field === 'etat') {
            $_cmd->setSubType('numeric');
            return 'numeric';
        }

        if ($type === 'centrale' && (strpos($field, 'tension') !== false || strpos($field, 'courant') !== false)) {
            $_cmd->setSubType('numeric');
            if (strpos($field, 'tension') !== false) {
                $_cmd->setUnite('V');
            } elseif (strpos($field, 'courant') !== false) {
                $_cmd->setUnite('mA');
            }
            return 'numeric';
        }

        $_cmd->setSubType('string');
        $_cmd->setUnite('');
        return 'string';
    }

    private static function infoCommandDisplayName($_type, $_field, $_fallback) {
        $type = self::normalizeType($_type);
        $field = self::normalizeInfoLogical($_field);
        $names = array(
            'zones' => array(
                'name' => __('Nom de la Zone', __FILE__),
                'state' => __('Etat Ouvert/Fermé', __FILE__),
                'entree' => __('Etat de la zone', __FILE__),
            ),
            'secteurs' => array(
                'state' => __('Etat du secteur', __FILE__),
                'state_label' => __('Etat du secteur texte', __FILE__),
            ),
        );
        if (isset($names[$type]) && isset($names[$type][$field])) {
            return $names[$type][$field];
        }
        return $_fallback;
    }

    private static function infoCommandOrder($_type, $_field) {
        $type = self::normalizeType($_type);
        $field = self::normalizeInfoLogical($_field);
        $orders = array(
            'zones' => array(
                'name' => 1,
                'state' => 2,
                'entree' => 3,
            ),
            'secteurs' => array(
                'state' => 1,
                'state_label' => 2,
            ),
        );
        if (isset($orders[$type]) && isset($orders[$type][$field])) {
            return (int) $orders[$type][$field];
        }
        return 1;
    }

    private static function normalizeInfoLogical($_value) {
        $value = html_entity_decode(strip_tags((string) $_value), ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/\s*[:：]\s*$/u', '', $value);
        return self::cleanKey($value, 'value');
    }

    private static function cleanDisplayName($_value, $_fallback = 'Info') {
        $value = html_entity_decode(strip_tags((string) $_value), ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/\s*[:：]\s*$/u', '', $value);
        $value = trim(preg_replace('/\s+/', ' ', $value));
        return ($value === '') ? $_fallback : $value;
    }

    // Retrouve une commande info existante, même si une ancienne version utilisait le nom au lieu du logicalId.
    private static function findInfoCommand($_eqLogic, $_logicalId, $_name) {
        if (!is_object($_eqLogic)) {
            return null;
        }

        $logicalId = self::normalizeInfoLogical($_logicalId);
        $nameKey = self::normalizeInfoLogical($_name);

        $cmds = $_eqLogic->getCmd();
        if (is_array($cmds)) {
            foreach ($cmds as $candidate) {
                if (!is_object($candidate) || $candidate->getType() !== 'info') {
                    continue;
                }
                $candidateName = self::normalizeInfoLogical($candidate->getName());
                if ($candidateName === $logicalId || $candidateName === $nameKey) {
                    return $candidate;
                }
            }

            foreach ($cmds as $candidate) {
                if (!is_object($candidate) || $candidate->getType() !== 'info') {
                    continue;
                }
                $candidateLogical = self::normalizeInfoLogical($candidate->getLogicalId());
                if ($candidateLogical === $logicalId || $candidateLogical === $nameKey) {
                    return $candidate;
                }
            }
        }

        $cmd = $_eqLogic->getCmd(null, $logicalId);
        if (is_object($cmd)) {
            return $cmd;
        }

        return null;
    }

    private static function commandFieldUsed($_eqLogic, $_field, $_value, $_exceptId = null) {
        if (!is_object($_eqLogic)) {
            return false;
        }
        $needle = self::normalizeInfoLogical($_value);
        $cmds = $_eqLogic->getCmd();
        if (!is_array($cmds)) {
            return false;
        }
        foreach ($cmds as $cmd) {
            if (!is_object($cmd) || $cmd->getType() !== 'info') {
                continue;
            }
            if ($_exceptId !== null && (int) $cmd->getId() === (int) $_exceptId) {
                continue;
            }
            $value = ($_field === 'name') ? $cmd->getName() : $cmd->getLogicalId();
            if (self::normalizeInfoLogical($value) === $needle) {
                return true;
            }
        }
        return false;
    }

    // Nettoie les commandes info doublonnées après synchronisation pour garder un équipement lisible.
    public static function cleanupDuplicates() {
        $removed = 0;
        foreach (eqLogic::byType(self::PLUGIN_ID) as $eqLogic) {
            if (!is_object($eqLogic)) {
                continue;
            }
            $cmds = $eqLogic->getCmd();
            if (!is_array($cmds)) {
                continue;
            }

            $groups = array();
            foreach ($cmds as $cmd) {
                if (!is_object($cmd) || $cmd->getType() !== 'info') {
                    continue;
                }
                $key = self::normalizeInfoLogical($cmd->getLogicalId());
                if ($key === 'value') {
                    $key = self::normalizeInfoLogical($cmd->getName());
                }
                if (!isset($groups[$key])) {
                    $groups[$key] = array();
                }
                $groups[$key][] = $cmd;
            }

            foreach ($groups as $key => $list) {
                usort($list, function ($a, $b) {
                    return ((int) $a->getId()) - ((int) $b->getId());
                });
                $keep = array_shift($list);
                foreach ($list as $duplicate) {
                    try {
                        $duplicate->remove();
                        $removed++;
                    } catch (Exception $e) {
                        log::add(self::PLUGIN_ID, 'warning', 'Impossible de supprimer la commande doublon #' . $duplicate->getId() . ' : ' . $e->getMessage());
                    }
                }

                if (is_object($keep)) {
                    $name = self::cleanDisplayName($keep->getName(), str_replace('_', ' ', $key));
                    $changed = false;
                    if ($keep->getName() !== $name) {
                        $keep->setName($name);
                        $changed = true;
                    }
                    if ($keep->getLogicalId() !== $key) {
                        $keep->setLogicalId($key);
                        $changed = true;
                    }
                    if ($changed) {
                        $keep->save();
                    }
                }
            }
        }
        if ($removed > 0) {
            log::add(self::PLUGIN_ID, 'info', 'Nettoyage doublons commandes : ' . $removed . ' supprimée(s)');
        }
        return $removed;
    }

    // Supprime les équipements en double en conservant celui qui correspond le mieux à l'inventaire attendu.
    private static function cleanupDuplicateEquipments($_expected = array()) {
        $groups = array();
        try {
            $rows = DB::Prepare(
                "SELECT e.id, e.logicalId, COUNT(c.id) AS cmd_count
                FROM eqLogic e
                LEFT JOIN cmd c ON c.eqLogic_id = e.id
                WHERE e.eqType_name = :plugin
                AND e.logicalId IN (
                    SELECT logicalId
                    FROM eqLogic
                    WHERE eqType_name = :plugin2
                    AND logicalId IS NOT NULL
                    AND logicalId != ''
                    GROUP BY logicalId
                    HAVING COUNT(*) > 1
                )
                GROUP BY e.id, e.logicalId
                ORDER BY e.logicalId ASC, e.id ASC",
                array('plugin' => self::PLUGIN_ID, 'plugin2' => self::PLUGIN_ID),
                DB::FETCH_TYPE_ALL
            );
        } catch (Exception $e) {
            log::add(self::PLUGIN_ID, 'warning', 'Recherche SQL des doublons équipements impossible : ' . $e->getMessage());
            $rows = array();
        }

        if (!is_array($rows) || count($rows) === 0) {
            return 0;
        }

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['logicalId'])) {
                continue;
            }
            $logicalId = (string) $row['logicalId'];
            if ($logicalId === '') {
                continue;
            }
            if (!isset($groups[$logicalId])) {
                $groups[$logicalId] = array();
            }
            $groups[$logicalId][] = array(
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'logicalId' => $logicalId,
                'cmd_count' => isset($row['cmd_count']) ? (int) $row['cmd_count'] : 0,
            );
        }

        $removed = 0;
        foreach ($groups as $list) {
            if (count($list) < 2) {
                continue;
            }
            usort($list, function ($a, $b) use ($_expected) {
                $aExpected = isset($_expected[$a['logicalId']]) ? 1 : 0;
                $bExpected = isset($_expected[$b['logicalId']]) ? 1 : 0;
                if ($aExpected !== $bExpected) {
                    return $bExpected - $aExpected;
                }
                if ($a['cmd_count'] !== $b['cmd_count']) {
                    return $b['cmd_count'] - $a['cmd_count'];
                }
                return ((int) $a['id']) - ((int) $b['id']);
            });

            array_shift($list);
            foreach ($list as $duplicateRow) {
                try {
                    $duplicate = eqLogic::byId($duplicateRow['id']);
                    if (!is_object($duplicate)) {
                        continue;
                    }
                    $name = $duplicate->getName();
                    $duplicate->remove();
                    $removed++;
                    log::add(self::PLUGIN_ID, 'info', 'Suppression équipement doublon acreexp : ' . $name);
                } catch (Exception $e) {
                    log::add(self::PLUGIN_ID, 'warning', 'Impossible de supprimer équipement doublon #' . (int) $duplicateRow['id'] . ' : ' . $e->getMessage());
                }
            }
        }
        if ($removed > 0) {
            log::add(self::PLUGIN_ID, 'info', 'Nettoyage doublons équipements : ' . $removed . ' supprimé(s)');
        }
        return $removed;
    }

    private static function normalizePayloadForCommand($_payload, $_subType) {
        $payload = trim((string) $_payload);
        $numericUnit = self::payloadNumericUnit($payload);
        if ($_subType === 'numeric' && is_array($numericUnit)) {
            return (float) $numericUnit['value'];
        }
        if ($_subType === 'binary') {
            return in_array(strtolower($payload), array('1', 'on', 'true', 'yes', 'oui'), true) ? 1 : 0;
        }
        if ($_subType === 'numeric' && is_numeric(str_replace(',', '.', $payload))) {
            return (float) str_replace(',', '.', $payload);
        }
        return substr($payload, 0, 2048);
    }

    private static function zoneStateLabel($_value) {
        $value = strtolower(trim((string) $_value));
        $labels = array(
            '0' => 'Fermée',
            '1' => 'Ouverte',
            '2' => 'Isolée',
            '3' => 'Inhibée',
            '4' => 'Test JDB',
        );
        if (isset($labels[$value])) {
            return $labels[$value];
        }
        if (strpos($value, 'ferm') !== false || strpos($value, 'close') !== false) {
            return 'Fermée';
        }
        if (strpos($value, 'ouvr') !== false || strpos($value, 'open') !== false) {
            return 'Ouverte';
        }
        if (strpos($value, 'isol') !== false) {
            return 'Isolée';
        }
        if (strpos($value, 'inhib') !== false) {
            return 'Inhibée';
        }
        if (strpos($value, 'test') !== false || strpos($value, 'jdb') !== false || strpos($value, 'walk') !== false) {
            return 'Test JDB';
        }
        return substr((string) $_value, 0, 2048);
    }

    private static function controllerMatchFromTopic($_topic) {
        $topic = trim((string) $_topic);
        $matches = array();
        foreach (self::getControllers(false) as $controller) {
            $base = self::getBaseTopic($controller);
            if ($base !== '' && strpos($topic, $base . '/') === 0) {
                $matches[] = array('controller' => $controller, 'base' => $base, 'length' => strlen($base));
            }
        }
        if (count($matches) > 0) {
            usort($matches, function ($a, $b) {
                return $b['length'] - $a['length'];
            });
            return $matches[0];
        }

        $legacyBase = self::getBaseTopic();
        if ($legacyBase !== '' && strpos($topic, $legacyBase . '/') === 0) {
            return array('controller' => null, 'base' => $legacyBase, 'length' => strlen($legacyBase));
        }
        return null;
    }

    // Analyse un topic MQTT pour savoir quel équipement Jeedom et quelle commande info il doit mettre à jour.
    private static function parseMqttTopic($_topic, $_ignoreInfoDisabled = false) {
        $topic = trim((string) $_topic);
        if ($topic === '' || strlen($topic) > 512) {
            return null;
        }

        $match = self::controllerMatchFromTopic($topic);
        if (!is_array($match)) {
            return null;
        }

        $baseTopic = $match['base'];
        $controller = $match['controller'];
        $controllerKey = is_object($controller) ? self::controllerKey($controller) : 'default';
        $controllerLogicalId = is_object($controller) ? $controller->getLogicalId() : self::controllerLogicalId($controllerKey);

        $relative = substr($topic, strlen($baseTopic) + 1);
        $parts = explode('/', $relative);
        if (count($parts) < 3) {
            return null;
        }

        $type = self::normalizeType(array_shift($parts));
        if ($type === '') {
            return null;
        }
        if (!$_ignoreInfoDisabled && !self::isInfoEnabled($type, $controller)) {
            return null;
        }

        $rawId = array_shift($parts);
        if (isset($parts[0]) && self::cleanKey($parts[0], '') === 'set') {
            return null;
        }
        $rawField = ($type === 'centrale') ? $rawId . '_' . implode('_', $parts) : implode('_', $parts);
        $fieldKey = self::normalizeInfoLogical($rawField);

        $idKey = self::cleanKey($rawId, 'unknown');
        $eqLogicalId = 'acreexp_' . $controllerKey . '_' . $type . '_' . $idKey;
        $eqName = ucfirst($type) . ' ' . str_replace('_', ' ', $rawId);
        $cmdName = self::cleanDisplayName(str_replace('_', ' ', $rawField));

        if ($type === 'centrale') {
            $eqLogicalId = $controllerLogicalId;
            $idKey = $controllerKey;
            $eqName = is_object($controller) ? $controller->getName() : __('Centrale ACRE', __FILE__);
            $cmdName = self::cleanDisplayName(str_replace('_', ' ', $rawField), __('Info centrale', __FILE__));
        }

        return array(
            'type' => $type,
            'raw_id' => $rawId,
            'id' => $idKey,
            'raw_field' => $rawField,
            'field' => $fieldKey,
            'eq_logical_id' => $eqLogicalId,
            'eq_name' => $eqName,
            'cmd_name' => $cmdName,
            'controller' => $controller,
            'controller_key' => $controllerKey,
            'controller_logical_id' => $controllerLogicalId,
        );
    }

    private static function registerExpectedTopic($_topic, &$_expected, $_ignoreInfoDisabled = false) {
        $parsed = self::parseMqttTopic($_topic, $_ignoreInfoDisabled);
        if (!is_array($parsed)) {
            return null;
        }
        if (!isset($_expected[$parsed['eq_logical_id']])) {
            $_expected[$parsed['eq_logical_id']] = array(
                'type' => $parsed['type'],
                'id' => $parsed['id'],
                'controller' => $parsed['controller_logical_id'],
                'commands' => array(),
            );
        }
        $_expected[$parsed['eq_logical_id']]['commands'][$parsed['field']] = true;
        return $parsed;
    }

    private static function addSyncResult(&$_stats, $_result) {
        if (!is_array($_stats) || !is_array($_result)) {
            return;
        }
        $_stats['events']++;
        if (!empty($_result['equipmentCreated'])) {
            $_stats['equipments_created']++;
        }
        if (!empty($_result['infoCommandCreated'])) {
            $_stats['info_commands_created']++;
        }
        if (!empty($_result['commandUpdated'])) {
            $_stats['commands_updated']++;
        }
        if (isset($_result['actionCommandsCreated'])) {
            $_stats['action_commands_created'] += (int) $_result['actionCommandsCreated'];
        }
    }

    private static function syncMqttMessage($_topic, $_payload, &$_expected, $_allowCommandCreate = true, &$_stats = null) {
        $parsed = self::registerExpectedTopic($_topic, $_expected, true);
        if (!is_array($parsed)) {
            return;
        }
        $result = self::handleMqttMessage($_topic, $_payload, true, $_allowCommandCreate, true);
        self::addSyncResult($_stats, $result);
    }

    private static function syncEquipmentName($_topic, $_name) {
        $parsed = self::parseMqttTopic($_topic, true);
        if (!is_array($parsed) || $parsed['type'] === 'centrale') {
            return;
        }
        $eqLogic = self::byLogicalId($parsed['eq_logical_id'], self::PLUGIN_ID);
        if (!is_object($eqLogic)) {
            return;
        }
        $name = self::cleanDisplayName($_name, '');
        if ($name !== '' && $eqLogic->getName() !== $name) {
            $eqLogic->setName($name);
            $eqLogic->save();
        }
    }

    // Point central de réception MQTT : crée l'équipement/commande si autorisé puis pousse la valeur dans Jeedom.
    public static function handleMqttMessage($_topic, $_payload, $_allowCreate = false, $_allowCommandCreate = null, $_ignoreInfoDisabled = false) {
        $result = array(
            'equipmentCreated' => false,
            'infoCommandCreated' => false,
            'actionCommandsCreated' => 0,
            'commandUpdated' => false,
            'eventUpdated' => false,
        );

        if ($_allowCommandCreate === null) {
            $_allowCommandCreate = $_allowCreate;
        }

        $parsed = self::parseMqttTopic($_topic, $_ignoreInfoDisabled);
        if (!is_array($parsed)) {
            return $result;
        }

        $eqLogic = self::byLogicalId($parsed['eq_logical_id'], self::PLUGIN_ID);
        if (!is_object($eqLogic)) {
            if (!$_allowCreate) {
                return $result;
            }
            $eqLogic = new self();
            $eqLogic->setEqType_name(self::PLUGIN_ID);
            $eqLogic->setLogicalId($parsed['eq_logical_id']);
            $eqLogic->setName($parsed['eq_name']);
            $eqLogic->setIsEnable(1);
            $eqLogic->setIsVisible(0);
            $eqLogic->setConfiguration('acre_type', $parsed['type']);
            $eqLogic->setConfiguration('acre_id', $parsed['id']);
            if ($parsed['type'] !== 'centrale') {
                $eqLogic->setConfiguration('acre_controller', $parsed['controller_logical_id']);
            }
            $eqLogic->save();
            $result['equipmentCreated'] = true;

            log::add(self::PLUGIN_ID, 'info', 'Création équipement acreexp masqué : ' . $eqLogic->getName());
        } elseif ($parsed['type'] !== 'centrale' && $eqLogic->getConfiguration('acre_controller', '') !== $parsed['controller_logical_id']) {
            $eqLogic->setConfiguration('acre_controller', $parsed['controller_logical_id']);
            $eqLogic->save();
        }
        if ($_allowCreate && $_allowCommandCreate) {
            $result['actionCommandsCreated'] = self::createDefaultCommands($eqLogic, $parsed['type'], $parsed['id']);
        }

        $fieldKey = $parsed['field'];
        $displayName = self::infoCommandDisplayName($parsed['type'], $fieldKey, $parsed['cmd_name']);
        $cmd = self::findInfoCommand($eqLogic, $fieldKey, $displayName);
        $saveCmd = false;
        $previousType = '';
        $previousSubType = '';
        $previousUnite = '';
        if (!is_object($cmd)) {
            if (!$_allowCommandCreate) {
                return $result;
            }
            $cmd = new acreexpCmd();
            $cmd->setEqLogic_id($eqLogic->getId());
            $cmd->setLogicalId($fieldKey);
            $cmd->setName($displayName);
            $saveCmd = true;
            $result['infoCommandCreated'] = true;
        } else {
            $previousType = $cmd->getType();
            $previousSubType = $cmd->getSubType();
            $previousUnite = $cmd->getUnite();
            if ($cmd->getLogicalId() !== $fieldKey && !self::commandFieldUsed($eqLogic, 'logicalId', $fieldKey, $cmd->getId())) {
                $cmd->setLogicalId($fieldKey);
                $saveCmd = true;
            }
            if (trim((string) $cmd->getName()) === '') {
                $cmd->setName($displayName);
                $saveCmd = true;
            }
        }

        $subType = self::configureInfoCommand($cmd, $parsed['type'], $fieldKey, $_payload, !empty($result['infoCommandCreated']));
        if (!empty($result['infoCommandCreated'])) {
            $order = self::infoCommandOrder($parsed['type'], $fieldKey);
            if (method_exists($cmd, 'setOrder') && method_exists($cmd, 'getOrder') && (int) $cmd->getOrder() !== $order) {
                $cmd->setOrder($order);
                $saveCmd = true;
            }
        }
        if ($saveCmd || $previousType !== 'info' || $previousSubType !== $subType || $previousUnite !== $cmd->getUnite()) {
            $cmd->save();
            if (!$result['infoCommandCreated']) {
                $result['commandUpdated'] = true;
            }
        }
        $eventValue = ($parsed['type'] === 'zones' && $fieldKey === 'entree')
            ? self::zoneStateLabel($_payload)
            : self::normalizePayloadForCommand($_payload, $subType);
        $cmd->event($eventValue);
        $result['eventUpdated'] = true;
        return $result;
    }

    // Après un scan complet, supprime les équipements ou commandes qui ne sont plus présents côté centrale.
    private static function pruneMissingFromSync($_expected, $_controller = null) {
        if (!is_array($_expected) || count($_expected) === 0) {
            log::add(self::PLUGIN_ID, 'warning', 'Synchronisation acreexp sans inventaire exploitable : aucune suppression effectuée');
            return array('equipments' => 0, 'commands' => 0);
        }

        $removedEquipments = 0;
        $removedCommands = 0;
        $controllerLogicalId = is_object($_controller) ? $_controller->getLogicalId() : '';
        foreach (eqLogic::byType(self::PLUGIN_ID) as $eqLogic) {
            if (!is_object($eqLogic)) {
                continue;
            }

            $type = self::normalizeType($eqLogic->getConfiguration('acre_type', ''));
            if ($type === '') {
                continue;
            }
            if ($controllerLogicalId !== '') {
                if (self::isController($eqLogic) && (string) $eqLogic->getLogicalId() !== $controllerLogicalId) {
                    continue;
                }
            }

            $logicalId = $eqLogic->getLogicalId();
            if (!isset($_expected[$logicalId])) {
                if ($type !== 'centrale' || !self::isController($eqLogic)) {
                    try {
                        $eqLogic->remove();
                        $removedEquipments++;
                    } catch (Exception $e) {
                        log::add(self::PLUGIN_ID, 'warning', 'Impossible de supprimer équipement absent #' . $eqLogic->getId() . ' : ' . $e->getMessage());
                    }
                }
                continue;
            }

            $expectedCommands = isset($_expected[$logicalId]['commands']) ? $_expected[$logicalId]['commands'] : array();
            $cmds = $eqLogic->getCmd();
            if (!is_array($cmds)) {
                continue;
            }
            foreach ($cmds as $cmd) {
                if (!is_object($cmd) || $cmd->getType() !== 'info') {
                    continue;
                }
                $logicalKey = self::normalizeInfoLogical($cmd->getLogicalId());
                $nameKey = self::normalizeInfoLogical($cmd->getName());
                if (!isset($expectedCommands[$logicalKey]) && !isset($expectedCommands[$nameKey])) {
                    try {
                        $cmd->remove();
                        $removedCommands++;
                    } catch (Exception $e) {
                        log::add(self::PLUGIN_ID, 'warning', 'Impossible de supprimer commande absente #' . $cmd->getId() . ' : ' . $e->getMessage());
                    }
                }
            }
        }

        log::add(self::PLUGIN_ID, 'info', 'Synchronisation acreexp : ' . $removedEquipments . ' équipement(s) et ' . $removedCommands . ' commande(s) absent(e)s supprimé(e)s');
        return array('equipments' => $removedEquipments, 'commands' => $removedCommands);
    }

    private static function emptySyncStats($_allowCommandCreate = true) {
        return array(
            'controllers_synced' => 0,
            'equipments_expected' => 0,
            'commands_expected' => 0,
            'equipments_created' => 0,
            'info_commands_created' => 0,
            'action_commands_created' => 0,
            'commands_updated' => 0,
            'events' => 0,
            'controller_sections_found' => 0,
            'controller_values_found' => 0,
            'controller_values_synced' => 0,
            'duplicate_equipments_removed' => 0,
            'duplicate_commands_removed' => 0,
            'removed_equipments' => 0,
            'removed_commands' => 0,
            'auto_add_commands' => $_allowCommandCreate ? 1 : 0,
        );
    }

    private static function mergeSyncStats(&$_target, $_source) {
        foreach ($_source as $key => $value) {
            if (is_numeric($value)) {
                if (!isset($_target[$key])) {
                    $_target[$key] = 0;
                }
                $_target[$key] += $value;
            }
        }
    }

    private static function actionDisplayLabel($_value, $_fallback) {
        $label = self::cleanDisplayName($_value, '');
        if ($label === '' || $label === '1' || $label === '0') {
            return $_fallback;
        }
        return $label;
    }

    private static function areaActionLabelsFromData($_area) {
        $labels = array(
            'mes' => __('MES', __FILE__),
            'mhs' => __('MHS', __FILE__),
            'partset_a' => __('MES Partiel A', __FILE__),
            'partset_b' => __('MES Partiel B', __FILE__),
        );
        if (!is_array($_area) || !isset($_area['actions']) || !is_array($_area['actions'])) {
            return $labels;
        }
        $actions = $_area['actions'];
        $map = array(
            'mes' => array('fullset', 'mes'),
            'mhs' => array('unset', 'mhs'),
            'partset_a' => array('partset_a', 'partseta', 'nuit'),
            'partset_b' => array('partset_b', 'partsetb', 'partb'),
        );
        foreach ($map as $target => $keys) {
            foreach ($keys as $key) {
                if (isset($actions[$key]) && $actions[$key] !== '') {
                    $labels[$target] = self::actionDisplayLabel($actions[$key], $labels[$target]);
                    break;
                }
            }
        }
        return $labels;
    }

    private static function areaStateLabelFromData($_area) {
        if (!is_array($_area)) {
            return '';
        }
        if (isset($_area['etat_label']) && trim((string) $_area['etat_label']) !== '') {
            return self::cleanDisplayName($_area['etat_label'], '');
        }
        $labels = self::areaActionLabelsFromData($_area);
        $state = isset($_area['etat']) && is_numeric($_area['etat']) ? (int) $_area['etat'] : -1;
        if ($state === 0) {
            return $labels['mhs'];
        }
        if ($state === 1) {
            return $labels['mes'];
        }
        if ($state === 2) {
            return $labels['partset_a'];
        }
        if ($state === 3) {
            return $labels['partset_b'];
        }
        if ($state === 4) {
            return __('Alarme', __FILE__);
        }
        return isset($_area['etat_txt']) ? self::cleanDisplayName($_area['etat_txt'], '') : '';
    }

    private static function updateAreaActionLabels($_controller, $_area) {
        if (!is_object($_controller) || !is_array($_area)) {
            return 0;
        }
        $id = isset($_area['sid']) ? $_area['sid'] : '';
        if ($id === '') {
            return 0;
        }
        $eqLogicalId = 'acreexp_' . self::controllerKey($_controller) . '_secteurs_' . self::cleanKey($id, 'unknown');
        $eqLogic = self::byLogicalId($eqLogicalId, self::PLUGIN_ID);
        if (!is_object($eqLogic)) {
            return 0;
        }
        $changed = false;
        $actions = (isset($_area['actions']) && is_array($_area['actions'])) ? $_area['actions'] : array();
        $available = array('mes', 'mhs');
        if (isset($actions['partset_a']) || isset($actions['partseta']) || isset($actions['nuit'])) {
            $available[] = 'partset_a';
        }
        if (isset($actions['partset_b']) || isset($actions['partsetb']) || isset($actions['partb'])) {
            $available[] = 'partset_b';
        }
        $availableText = implode(',', array_unique($available));
        if ($eqLogic->getConfiguration('acre_available_actions', '') !== $availableText) {
            $eqLogic->setConfiguration('acre_available_actions', $availableText);
            $changed = true;
        }
        $labels = self::areaActionLabelsFromData($_area);
        foreach ($labels as $key => $label) {
            $configKey = 'acre_label_' . $key;
            if ($eqLogic->getConfiguration($configKey, '') !== $label) {
                $eqLogic->setConfiguration($configKey, $label);
                $changed = true;
            }
        }
        if ($changed) {
            $eqLogic->save();
        }
        return self::createDefaultCommands($eqLogic, 'secteurs', $id);
    }

    // Synchronise Jeedom depuis un scan direct de la centrale via acre_exp_status.py, puis crée/nettoie équipements et commandes.
    public static function syncFromStatus($_controller = null) {
        if (!is_object($_controller)) {
            $summary = self::emptySyncStats(false);
            foreach (self::getControllers(true) as $controller) {
                if (!self::controllerLaunchable($controller)) {
                    log::add(self::PLUGIN_ID, 'warning', 'Synchronisation ignorée, centrale incomplète : ' . $controller->getName());
                    continue;
                }
                $result = self::syncFromStatus($controller);
                self::mergeSyncStats($summary, $result);
            }
            $summary['auto_add_commands'] = self::autoAddCommands() ? 1 : 0;
            return $summary;
        }

        self::generateConfig($_controller);

        $pluginDir = self::pluginDir();
        $python = $pluginDir . '/resources/venv/bin/python3';
        $statusScript = $pluginDir . '/resources/acre_exp/acre_exp_status.py';
        $configFile = self::controllerConfigFile($_controller);
        if (!file_exists($python) || !file_exists($statusScript)) {
            throw new Exception(__('Dépendances Python non installées', __FILE__));
        }

        // Exécute le script Python qui se connecte à la centrale et renvoie l'inventaire complet en JSON.
        $cmd = escapeshellarg($python) . ' ' . escapeshellarg($statusScript) . ' -c ' . escapeshellarg($configFile);
        $output = array();
        $returnCode = 0;
        exec($cmd . ' 2>&1', $output, $returnCode);
        $raw = implode("\n", $output);
        $data = json_decode($raw, true);
        if ($returnCode !== 0 || !is_array($data)) {
            throw new Exception(__('Synchronisation impossible : réponse status invalide', __FILE__));
        }
        if (isset($data['error'])) {
            throw new Exception(__('Synchronisation impossible : ', __FILE__) . $data['error']);
        }

        $base = self::getBaseTopic($_controller);
        $expected = array(
            $_controller->getLogicalId() => array(
                'type' => 'centrale',
                'id' => self::controllerKey($_controller),
                'controller' => $_controller->getLogicalId(),
                'commands' => array(),
            ),
        );
        $allowCommandCreate = self::autoAddCommands($_controller);
        $stats = self::emptySyncStats($allowCommandCreate);
        $stats['controllers_synced'] = 1;

        foreach ((isset($data['zones']) && is_array($data['zones'])) ? $data['zones'] : array() as $zone) {
            if (!is_array($zone)) { continue; }
            $id = isset($zone['id']) ? $zone['id'] : '';
            if ($id === '') { continue; }
            if (!self::filterAllowsAny('filter_zones', array($id, isset($zone['zone']) ? $zone['zone'] : ''), $_controller)) { continue; }
            if (isset($zone['zone']) && trim((string) $zone['zone']) !== '') {
                self::syncMqttMessage($base . '/zones/' . $id . '/name', $zone['zone'], $expected, $allowCommandCreate, $stats);
            }
            if (isset($zone['etat'])) { self::syncMqttMessage($base . '/zones/' . $id . '/state', $zone['etat'], $expected, $allowCommandCreate, $stats); }
            if (isset($zone['entree_txt']) && $zone['entree_txt'] !== '') {
                self::syncMqttMessage($base . '/zones/' . $id . '/entree', $zone['entree_txt'], $expected, $allowCommandCreate, $stats);
            } elseif (isset($zone['entree'])) {
                self::syncMqttMessage($base . '/zones/' . $id . '/entree', $zone['entree'], $expected, $allowCommandCreate, $stats);
            }
            if (isset($zone['zone'])) { self::syncEquipmentName($base . '/zones/' . $id . '/state', $zone['zone']); }
        }

        foreach ((isset($data['areas']) && is_array($data['areas'])) ? $data['areas'] : array() as $area) {
            if (!is_array($area)) { continue; }
            $id = isset($area['sid']) ? $area['sid'] : '';
            if ($id === '') { continue; }
            if (!self::filterAllowsAny('filter_secteurs', array($id, isset($area['nom']) ? $area['nom'] : '', isset($area['secteur']) ? $area['secteur'] : ''), $_controller)) { continue; }
            if (isset($area['etat'])) { self::syncMqttMessage($base . '/secteurs/' . $id . '/state', $area['etat'], $expected, $allowCommandCreate, $stats); }
            $areaStateLabel = self::areaStateLabelFromData($area);
            if ($areaStateLabel !== '') {
                self::syncMqttMessage($base . '/secteurs/' . $id . '/state_label', $areaStateLabel, $expected, $allowCommandCreate, $stats);
            }
            if (isset($area['nom'])) { self::syncEquipmentName($base . '/secteurs/' . $id . '/state', $area['nom']); }
            if ($allowCommandCreate) {
                $stats['action_commands_created'] += self::updateAreaActionLabels($_controller, $area);
            }
        }

        foreach ((isset($data['doors']) && is_array($data['doors'])) ? $data['doors'] : array() as $door) {
            if (!is_array($door)) { continue; }
            $id = isset($door['id']) ? $door['id'] : (isset($door['door']) ? $door['door'] : '');
            if ($id === '') { continue; }
            if (!self::filterAllowsAny('filter_doors', array($id, isset($door['door']) ? $door['door'] : '', isset($door['zone']) ? $door['zone'] : '', isset($door['secteur']) ? $door['secteur'] : ''), $_controller)) { continue; }
            if (isset($door['etat'])) { self::syncMqttMessage($base . '/doors/' . $id . '/state', $door['etat'], $expected, $allowCommandCreate, $stats); }
            if (isset($door['drs'])) { self::syncMqttMessage($base . '/doors/' . $id . '/drs', $door['drs'], $expected, $allowCommandCreate, $stats); }
            if (isset($door['door'])) { self::syncEquipmentName($base . '/doors/' . $id . '/state', $door['door']); }
        }

        foreach ((isset($data['outputs']) && is_array($data['outputs'])) ? $data['outputs'] : array() as $output) {
            if (!is_array($output)) { continue; }
            $id = isset($output['id']) ? $output['id'] : '';
            if ($id === '') { continue; }
            if (!self::filterAllowsAny('filter_outputs', array($id, isset($output['name']) ? $output['name'] : '', isset($output['interaction']) ? $output['interaction'] : ''), $_controller)) { continue; }
            if (isset($output['state'])) { self::syncMqttMessage($base . '/outputs/' . $id . '/state', $output['state'], $expected, $allowCommandCreate, $stats); }
            if (isset($output['name'])) { self::syncEquipmentName($base . '/outputs/' . $id . '/state', $output['name']); }
        }

        foreach ((isset($data['controller']) && is_array($data['controller'])) ? $data['controller'] : array() as $section) {
            if (!is_array($section) || !isset($section['values']) || !is_array($section['values'])) { continue; }
            $slug = isset($section['slug']) ? $section['slug'] : 'etat';
            $topicSegment = self::controllerTopicSegment($slug);
            if ($topicSegment === '') { continue; }
            $title = isset($section['title']) ? $section['title'] : '';
            $stats['controller_sections_found']++;
            $stats['controller_values_found'] += count($section['values']);
            foreach ($section['values'] as $key => $value) {
                $label = $key;
                if (isset($section['labels']) && is_array($section['labels']) && isset($section['labels'][$key])) {
                    $label = $section['labels'][$key];
                }
                if (!self::filterAllowsAny('filter_controller', array($slug, $title, $key, $label), $_controller)) { continue; }
                self::syncMqttMessage($base . '/etat/' . $topicSegment . '/' . self::safeMqttTopicLevel($label, $key), $value, $expected, $allowCommandCreate, $stats);
                $stats['controller_values_synced']++;
            }
        }

        $commandsExpected = 0;
        foreach ($expected as $item) {
            if (isset($item['commands']) && is_array($item['commands'])) {
                $commandsExpected += count($item['commands']);
            }
        }
        $stats['equipments_expected'] = count($expected);
        $stats['commands_expected'] = $commandsExpected;

        $stats['duplicate_equipments_removed'] = self::cleanupDuplicateEquipments($expected);
        $stats['duplicate_commands_removed'] = self::cleanupDuplicates();
        $removed = self::pruneMissingFromSync($expected, $_controller);
        $stats['removed_equipments'] = isset($removed['equipments']) ? (int) $removed['equipments'] : 0;
        $stats['removed_commands'] = isset($removed['commands']) ? (int) $removed['commands'] : 0;
        return $stats;
    }

    // Décrit les commandes action que Jeedom peut créer selon le type d'équipement et les droits configurés.
    private static function actionDefinitions($_type, $_eqLogic = null) {
        $type = self::normalizeType($_type);
        $partA = __('MES Partiel A', __FILE__);
        $partB = __('MES Partiel B', __FILE__);
        if (is_object($_eqLogic)) {
            $partA = self::actionDisplayLabel($_eqLogic->getConfiguration('acre_custom_label_partset_a', $_eqLogic->getConfiguration('acre_label_partset_a', $partA)), $partA);
            $partB = self::actionDisplayLabel($_eqLogic->getConfiguration('acre_custom_label_partset_b', $_eqLogic->getConfiguration('acre_label_partset_b', $partB)), $partB);
        }
        $definitions = array(
            'secteurs' => array(
                array('name' => __('Action MES', __FILE__), 'payload' => 'mes', 'order' => 10),
                array('name' => __('Action MHS', __FILE__), 'payload' => 'mhs', 'order' => 11),
                array('name' => __('Action', __FILE__) . ' ' . $partA, 'payload' => 'partset_a', 'order' => 12),
                array('name' => __('Action', __FILE__) . ' ' . $partB, 'payload' => 'partset_b', 'order' => 13),
            ),
            'doors' => array(
                array('name' => __('Normal', __FILE__), 'payload' => 'normal', 'order' => 10),
                array('name' => __('Verrouiller', __FILE__), 'payload' => 'lock', 'order' => 11),
                array('name' => __('Déverrouiller', __FILE__), 'payload' => 'unlock', 'order' => 12),
                array('name' => __('Impulsion', __FILE__), 'payload' => 'pulse', 'order' => 13),
            ),
            'outputs' => array(
                array('name' => __('ON', __FILE__), 'payload' => 'on', 'order' => 10),
                array('name' => __('OFF', __FILE__), 'payload' => 'off', 'order' => 11),
            ),
            'zones' => array(
                array('name' => __('Inhiber', __FILE__), 'payload' => 'inhibit', 'order' => 10),
                array('name' => __('Dé-inhiber', __FILE__), 'payload' => 'uninhibit', 'order' => 11),
                array('name' => __('Isoler', __FILE__), 'payload' => 'isolate', 'order' => 12),
                array('name' => __('Dé-isoler', __FILE__), 'payload' => 'unisolate', 'order' => 13),
                array('name' => __('Test JDB', __FILE__), 'payload' => 'testjdb', 'order' => 14),
                array('name' => __('Restaurer', __FILE__), 'payload' => 'restore', 'order' => 15),
            ),
        );
        if ($type === 'secteurs' && is_object($_eqLogic)) {
            $availableRaw = trim((string) $_eqLogic->getConfiguration('acre_available_actions', ''));
            if ($availableRaw !== '') {
                $available = array_flip(array_filter(array_map('trim', explode(',', $availableRaw))));
                $filtered = array();
                foreach ($definitions['secteurs'] as $definition) {
                    if (isset($available[$definition['payload']])) {
                        $filtered[] = $definition;
                    }
                }
                $definitions['secteurs'] = $filtered;
            }
        }
        return isset($definitions[$type]) ? $definitions[$type] : array();
    }

    private static function actionPayloads($_type) {
        $actions = array();
        foreach (self::actionDefinitions($_type) as $definition) {
            $actions[$definition['name']] = $definition['payload'];
        }
        return $actions;
    }

    // Crée les commandes action autorisées sur un équipement, par exemple MES/MHS pour un secteur.
    private static function createDefaultCommands($_eqLogic, $_type, $_id) {
        $controller = self::getControllerForEqLogic($_eqLogic);
        if (!self::isControlEnabled($_type, $controller)) {
            return 0;
        }
        $created = 0;
        $allowedPayloads = array();
        foreach (self::actionDefinitions($_type, $_eqLogic) as $definition) {
            $allowedPayloads[self::normalizeActionPayload($definition['payload'])] = true;
        }
        $knownPayloads = array();
        foreach (self::actionDefinitions($_type) as $definition) {
            $knownPayloads[self::normalizeActionPayload($definition['payload'])] = true;
        }
        foreach ($_eqLogic->getCmd() as $cmd) {
            if (!is_object($cmd) || $cmd->getType() !== 'action') {
                continue;
            }
            $payload = self::normalizeActionPayload($cmd->getConfiguration('payload', substr((string) $cmd->getLogicalId(), 0, 4) === 'set_' ? substr((string) $cmd->getLogicalId(), 4) : ''));
            if (isset($knownPayloads[$payload]) && !isset($allowedPayloads[$payload])) {
                try { $cmd->remove(); } catch (Exception $e) { log::add(self::PLUGIN_ID, 'warning', 'Impossible de supprimer commande indisponible #' . $cmd->getId() . ' : ' . $e->getMessage()); }
            }
        }
        foreach (self::actionDefinitions($_type, $_eqLogic) as $definition) {
            $created += self::addAction($_eqLogic, $definition);
        }
        return $created;
    }

    private static function findActionCommand($_eqLogic, $_definition) {
        if (!is_object($_eqLogic) || !is_array($_definition) || !isset($_definition['payload'])) {
            return null;
        }
        $logicalId = 'set_' . self::cleanKey(self::normalizeActionPayload($_definition['payload']));
        $cmd = $_eqLogic->getCmd(null, $logicalId);
        if (is_object($cmd)) {
            return $cmd;
        }
        $wantedPayload = self::normalizeActionPayload($_definition['payload']);
        $cmds = $_eqLogic->getCmd();
        if (!is_array($cmds)) {
            return null;
        }
        foreach ($cmds as $candidate) {
            if (!is_object($candidate) || $candidate->getType() !== 'action') {
                continue;
            }
            $payload = $candidate->getConfiguration('payload', '');
            $logical = $candidate->getLogicalId();
            if (strpos($logical, 'set_') === 0 && $payload === '') {
                $payload = substr($logical, 4);
            }
            if (self::normalizeActionPayload($payload) === $wantedPayload) {
                return $candidate;
            }
        }
        return null;
    }

    private static function addAction($_eqLogic, $_definition) {
        $cmd = self::findActionCommand($_eqLogic, $_definition);
        $created = 0;
        if (!is_object($cmd)) {
            $cmd = new acreexpCmd();
            $cmd->setEqLogic_id($_eqLogic->getId());
            $created = 1;
        }

        $payload = self::normalizeActionPayload($_definition['payload']);
        $logicalId = 'set_' . self::cleanKey($payload);
        $name = isset($_definition['name']) ? $_definition['name'] : $payload;
        $order = isset($_definition['order']) ? (int) $_definition['order'] : 10;

        $changed = false;
        if ($cmd->getName() !== $name) {
            $cmd->setName($name);
            $changed = true;
        }
        if ($cmd->getLogicalId() !== $logicalId) {
            $cmd->setLogicalId($logicalId);
            $changed = true;
        }
        $cmd->setType('action');
        $cmd->setSubType('other');
        if ($cmd->getConfiguration('topic', '') !== '') {
            $cmd->setConfiguration('topic', '');
            $changed = true;
        }
        if ($cmd->getConfiguration('payload', '') !== $payload) {
            $cmd->setConfiguration('payload', $payload);
            $changed = true;
        }
        if (!$cmd->getIsVisible()) {
            $cmd->setIsVisible(1);
            $changed = true;
        }
        if (method_exists($cmd, 'setOrder') && method_exists($cmd, 'getOrder') && (int) $cmd->getOrder() !== $order) {
            $cmd->setOrder($order);
            $changed = true;
        }
        if ($created || $changed) {
            $cmd->save();
        }
        return $created;
    }

    // Accepte plusieurs libellés humains ou anciens payloads et les ramène vers le nom d'action attendu par le script Python.
    public static function normalizeActionPayload($_payload) {
        $payload = self::cleanKey($_payload);
        $aliases = array(
            'mes_totale' => 'mes',
            'mes_total' => 'mes',
            'fullset' => 'mes',
            'set' => 'mes',
            'unset' => 'mhs',
            'nightset' => 'partset_a',
            'nuit' => 'partset_a',
            'mes_partiel_a' => 'partset_a',
            'mes_partielle_a' => 'partset_a',
            'partiel_a' => 'partset_a',
            'partielle_a' => 'partset_a',
            'partseta' => 'partset_a',
            'mes_partiel_b' => 'partset_b',
            'mes_partielle_b' => 'partset_b',
            'partiel_b' => 'partset_b',
            'partielle_b' => 'partset_b',
            'partb' => 'partset_b',
            'partsetb' => 'partset_b',
            'walktest' => 'testjdb',
            'test_jdb' => 'testjdb',
            'soak' => 'testjdb',
        );
        return isset($aliases[$payload]) ? $aliases[$payload] : $payload;
    }

    public static function normalizeActionTopicPayload($_topic, $_payload, $_type, $_id, $_logicalId, $_baseTopic = null) {
        $base = ($_baseTopic === null) ? self::getBaseTopic() : self::normalizeTopic($_baseTopic);
        $type = self::normalizeType($_type);
        $id = self::cleanKey($_id);
        $topic = trim((string) $_topic);
        $payload = trim((string) $_payload);

        $legacyPrefix = $base . '/' . $type . '/' . $id . '/set/';
        if (strpos($topic, $legacyPrefix) === 0) {
            $payload = substr($topic, strlen($legacyPrefix));
            $topic = $base . '/' . $type . '/' . $id . '/set';
        }
        if ($payload === '' || $payload === '1') {
            $logical = (string) $_logicalId;
            if (strpos($logical, 'set_') === 0) {
                $payload = substr($logical, 4);
            }
        }

        $payload = self::normalizeActionPayload($payload);
        return array($topic, $payload);
    }

    public static function actionIsAllowed($_type, $_payload) {
        $payload = self::normalizeActionPayload($_payload);
        foreach (self::actionPayloads($_type) as $allowed) {
            if ($payload === self::normalizeActionPayload($allowed)) {
                return true;
            }
        }
        return false;
    }

    // Hook Jeedom avant sauvegarde : impose les valeurs techniques indispensables selon le type d'équipement.
    public function preSave() {
        $rawType = strtolower(trim((string) $this->getConfiguration('acre_type', '')));
        $type = self::normalizeType($rawType);
        if ($rawType === '') {
            $rawType = 'centrale';
            $type = 'centrale';
            $this->setConfiguration('acre_type', 'centrale');
        }

        if ($rawType === 'centrale' || strpos((string) $this->getLogicalId(), 'acreexp_centrale_') === 0) {
            $this->setLogicalId(self::singleControllerLogicalId());
            $this->setConfiguration('acre_id', self::SINGLE_CONTROLLER_KEY);
            $this->setIsVisible(1);
            if (trim((string) $this->getName()) === '') {
                $this->setName(__(self::SINGLE_CONTROLLER_NAME, __FILE__));
            }
            return;
        }

        if ($this->getConfiguration('acre_controller', '') === '') {
            $this->setConfiguration('acre_controller', self::singleControllerLogicalId());
        }
    }

    // Hook Jeedom après sauvegarde : recrée les actions de secteur si leurs libellés ont changé.
    public function postSave() {
        $type = self::normalizeType($this->getConfiguration('acre_type', ''));
        if ($type === 'secteurs') {
            self::createDefaultCommands($this, 'secteurs', $this->getConfiguration('acre_id', ''));
        }
    }

    public function preRemove() {
        if (self::isController($this)) {
            self::stopController($this);
        }
    }

    public static function controllerInventoryCounts($_controller) {
        $counts = array('zones' => 0, 'secteurs' => 0, 'doors' => 0, 'outputs' => 0);
        if (!is_object($_controller)) {
            return $counts;
        }
        foreach (eqLogic::byType(self::PLUGIN_ID) as $eqLogic) {
            if (!is_object($eqLogic) || self::isController($eqLogic)) {
                continue;
            }
            if ((string) $eqLogic->getConfiguration('acre_controller', '') !== $_controller->getLogicalId()) {
                continue;
            }
            $type = self::normalizeType($eqLogic->getConfiguration('acre_type', ''));
            if (isset($counts[$type])) {
                $counts[$type]++;
            }
        }
        return $counts;
    }

    // Alimente la page Santé de Jeedom avec l'état de connexion et le nombre d'équipements découverts.
    public static function health() {
        $rows = array();
        $controllers = self::getControllers(false);
        if (count($controllers) === 0) {
            return array(array(
                'test' => __('Centrale SPC', __FILE__),
                'result' => __('Aucune centrale SPC configurée', __FILE__),
                'advice' => __('Renseignez la centrale dans la configuration du plugin', __FILE__),
                'state' => false,
            ));
        }

        foreach ($controllers as $controller) {
            $launchable = self::controllerLaunchable($controller);
            $state = self::controllerProcessState($controller);
            $counts = self::controllerInventoryCounts($controller);
            $connected = $launchable && !empty($state['ok']);
            $rows[] = array(
                'test' => __('Centrale', __FILE__) . ' ' . $controller->getName(),
                'result' => ($connected ? __('Connectée', __FILE__) : __('Déconnectée', __FILE__))
                    . ' - ' . __('Zones', __FILE__) . ': ' . (int) $counts['zones']
                    . ', ' . __('Groupes', __FILE__) . ': ' . (int) $counts['secteurs']
                    . ', ' . __('Portes', __FILE__) . ': ' . (int) $counts['doors']
                    . ', ' . __('Sorties', __FILE__) . ': ' . (int) $counts['outputs'],
                'advice' => $launchable ? '' : __('Adresse, utilisateur ou PIN manquant', __FILE__),
                'state' => $connected,
            );
        }
        return $rows;
    }

    public static function controllerDaemonRunning($_controller) {
        if (!is_object($_controller)) {
            return false;
        }
        $state = self::controllerProcessState($_controller);
        return !empty($state['ok']);
    }

    private static function mqttEncodeRemainingLength($_length) {
        $length = (int) $_length;
        if ($length < 0) {
            throw new Exception(__('Longueur MQTT invalide', __FILE__));
        }
        $encoded = '';
        do {
            $digit = $length % 128;
            $length = intdiv($length, 128);
            if ($length > 0) {
                $digit = $digit | 128;
            }
            $encoded .= chr($digit);
        } while ($length > 0);
        return $encoded;
    }

    private static function mqttString($_value) {
        $value = (string) $_value;
        return pack('n', strlen($value)) . $value;
    }

    private static function mqttWrite($_socket, $_data) {
        $offset = 0;
        $length = strlen($_data);
        while ($offset < $length) {
            $written = @fwrite($_socket, substr($_data, $offset));
            if ($written === false || $written === 0) {
                throw new Exception(__('Écriture MQTT impossible', __FILE__));
            }
            $offset += $written;
        }
    }

    private static function mqttRead($_socket, $_length) {
        $data = '';
        while (strlen($data) < $_length) {
            $chunk = @fread($_socket, $_length - strlen($data));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($_socket);
                if (is_array($meta) && !empty($meta['timed_out'])) {
                    throw new Exception(__('Timeout lecture MQTT', __FILE__));
                }
                throw new Exception(__('Lecture MQTT impossible', __FILE__));
            }
            $data .= $chunk;
        }
        return $data;
    }

    private static function mqttConnackError($_code) {
        $messages = array(
            1 => __('protocole MQTT refusé', __FILE__),
            2 => __('identifiant client MQTT refusé', __FILE__),
            3 => __('broker MQTT indisponible', __FILE__),
            4 => __('identifiants MQTT invalides', __FILE__),
            5 => __('connexion MQTT non autorisée', __FILE__),
        );
        return isset($messages[$_code]) ? $messages[$_code] : __('erreur MQTT inconnue', __FILE__) . ' ' . (int) $_code;
    }

    private static function mqttConnectionConfig($_controller) {
        $config = self::getMqttConfig($_controller);
        $host = trim((string) $config['host']);
        $port = isset($config['port']) ? (int) $config['port'] : 1883;
        $tls = !empty($config['tls']);

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $host)) {
            $parts = parse_url($host);
            if (is_array($parts) && !empty($parts['host'])) {
                $scheme = strtolower((string) $parts['scheme']);
                $host = $parts['host'];
                if (isset($parts['port'])) {
                    $port = (int) $parts['port'];
                }
                if (in_array($scheme, array('mqtts', 'ssl', 'tls', 'mqtt+ssl', 'mqtt+tls'))) {
                    $tls = true;
                }
            }
        } elseif (preg_match('/^([^:\[\]]+):(\d+)$/', $host, $matches)) {
            $host = $matches[1];
            $port = (int) $matches[2];
        }

        if ($host === '') {
            throw new Exception(__('Broker MQTT non configuré', __FILE__));
        }
        return array(
            'host' => $host,
            'port' => self::clampInt($port, 1883, 1, 65535),
            'user' => (string) $config['user'],
            'pass' => (string) $config['pass'],
            'tls' => $tls,
        );
    }

    // Publie directement en MQTT 3.1.1/QoS0 sans lancer de processus externe ni écrire de fichier runtime.
    private static function publishMqttDirect($_topic, $_payload, $_controller = null) {
        $config = self::mqttConnectionConfig($_controller);
        $socketHost = $config['host'];
        if (strpos($socketHost, ':') !== false && substr($socketHost, 0, 1) !== '[') {
            $socketHost = '[' . $socketHost . ']';
        }
        $transport = $config['tls'] ? 'tls' : 'tcp';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($transport . '://' . $socketHost . ':' . $config['port'], $errno, $errstr, 4, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new Exception(__('Connexion au broker MQTT impossible : ', __FILE__) . trim($errstr . ' ' . $errno));
        }

        try {
            stream_set_timeout($socket, 4);
            $clientId = 'acreexp_php_' . substr(md5(self::PLUGIN_ID . microtime(true) . mt_rand()), 0, 18);
            $flags = 0x02; // clean session : la commande ne doit jamais être rejouée après reconnexion.
            $payload = self::mqttString($clientId);
            if ($config['user'] !== '' || $config['pass'] !== '') {
                $flags |= 0x80;
                $payload .= self::mqttString($config['user']);
            }
            if ($config['pass'] !== '') {
                $flags |= 0x40;
                $payload .= self::mqttString($config['pass']);
            }

            $variableHeader = "\x00\x04MQTT" . chr(4) . chr($flags) . pack('n', 10);
            $connectBody = $variableHeader . $payload;
            self::mqttWrite($socket, chr(0x10) . self::mqttEncodeRemainingLength(strlen($connectBody)) . $connectBody);

            $connack = self::mqttRead($socket, 4);
            if (ord($connack[0]) !== 0x20 || ord($connack[1]) !== 0x02) {
                throw new Exception(__('Réponse MQTT CONNACK invalide', __FILE__));
            }
            $returnCode = ord($connack[3]);
            if ($returnCode !== 0) {
                throw new Exception(self::mqttConnackError($returnCode));
            }

            $publishBody = self::mqttString($_topic) . (string) $_payload;
            self::mqttWrite($socket, chr(0x30) . self::mqttEncodeRemainingLength(strlen($publishBody)) . $publishBody);
            self::mqttWrite($socket, "\xE0\x00");
        } finally {
            @fclose($socket);
        }
    }

    private static function loadMqttManagerClass() {
        if (class_exists('mqtt2')) {
            return true;
        }
        $mqtt2Class = dirname(__FILE__) . '/../../../mqtt2/core/class/mqtt2.class.php';
        if (file_exists($mqtt2Class)) {
            require_once $mqtt2Class;
        }
        return class_exists('mqtt2');
    }

    // Secours si le broker n'est joignable que par le démon MQTT Manager de Jeedom.
    private static function publishViaMqttManager($_topic, $_payload) {
        try {
            $plugin = plugin::byId('mqtt2');
            if (!is_object($plugin) || !$plugin->isActive() || !self::loadMqttManagerClass() || !method_exists('mqtt2', 'publish')) {
                return false;
            }
            $method = new ReflectionMethod('mqtt2', 'publish');
            $options = array('qos' => 0, 'retain' => false);
            if ($method->getNumberOfParameters() >= 3) {
                $result = $method->invoke(null, $_topic, $_payload, $options);
            } else {
                $result = $method->invoke(null, $_topic, $_payload);
            }
            return $result !== false;
        } catch (Exception $e) {
            log::add(self::PLUGIN_ID, 'warning', 'Publication via MQTT Manager impossible : ' . $e->getMessage());
        } catch (Throwable $e) {
            log::add(self::PLUGIN_ID, 'warning', 'Publication via MQTT Manager impossible : ' . $e->getMessage());
        }
        return false;
    }

    private static function publishMqttMessage($_topic, $_payload, $_controller = null) {
        try {
            self::publishMqttDirect($_topic, $_payload, $_controller);
            return 'direct';
        } catch (Exception $e) {
            log::add(self::PLUGIN_ID, 'warning', 'Publication MQTT directe impossible, tentative via MQTT Manager : ' . $e->getMessage());
            if (self::publishViaMqttManager($_topic, $_payload)) {
                return 'mqtt2';
            }
            throw $e;
        }
    }

    // Chemin normal des commandes Jeedom : un message MQTT non retained est consommé par le watchdog puis exécuté en file.
    public static function publishActionCommand($_controller, $_type, $_id, $_payload) {
        if (!is_object($_controller)) {
            throw new Exception(__('Centrale acreexp introuvable pour la commande', __FILE__));
        }
        if (!self::controllerDaemonRunning($_controller)) {
            throw new Exception(__('Démon acreexp arrêté : démarrez le démon avant d’envoyer des commandes', __FILE__));
        }
        $type = self::normalizeType($_type);
        if (!in_array($type, array('secteurs', 'zones', 'doors', 'outputs'))) {
            throw new Exception(__('Type de commande acreexp invalide : ', __FILE__) . $_type);
        }
        $id = self::cleanKey($_id, '');
        if ($id === '') {
            throw new Exception(__('Identifiant de commande acreexp vide', __FILE__));
        }
        $payload = self::normalizeActionPayload($_payload);
        if (!self::actionIsAllowed($type, $payload)) {
            throw new Exception(__('Commande acreexp non autorisée : ', __FILE__) . $payload);
        }

        $topic = self::getBaseTopic($_controller) . '/' . $type . '/' . $id . '/set';
        $transport = self::publishMqttMessage($topic, $payload, $_controller);
        log::add(self::PLUGIN_ID, 'debug', 'Commande MQTT SPC publiée : topic=' . $topic . ' payload=' . $payload . ' transport=' . $transport);
        return array('topic' => $topic, 'payload' => $payload, 'transport' => $transport);
    }
}

// Classe des commandes Jeedom : elle transforme un clic utilisateur en ordre MQTT pour le watchdog.
class acreexpCmd extends cmd {
    // Exécution d'une commande action : vérifie les droits puis publie un message MQTT non retained.
    public function execute($_options = array()) {
        $eqLogic = $this->getEqLogic();
        $type = acreexp::normalizeType($eqLogic->getConfiguration('acre_type'));
        $id = $eqLogic->getConfiguration('acre_id');
        $controller = acreexp::getControllerForEqLogic($eqLogic);

        if (!acreexp::isControlEnabled($type, $controller)) {
            throw new Exception(__('Contrôle désactivé pour cette catégorie acreexp', __FILE__));
        }

        $payload = $this->getConfiguration('payload', '1');
        $normalizedAction = acreexp::normalizeActionTopicPayload('', $payload, $type, $id, $this->getLogicalId(), acreexp::getBaseTopic($controller));
        $payload = isset($normalizedAction[1]) ? $normalizedAction[1] : $payload;

        // Le watchdog déjà connecté à la centrale consomme ce topic et sérialise les actions dans sa file interne.
        acreexp::publishActionCommand($controller, $type, $id, $payload);
    }
}
