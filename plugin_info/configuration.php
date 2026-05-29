<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect('admin')) {
    include_file('desktop', '404', 'php');
    die();
}
?>
<form class="form-horizontal">
    <fieldset>
        <legend><i class="fas fa-broadcast-tower"></i> {{Centrale SPC}}</legend>

        <div class="alert alert-info">
            {{Le plugin gère une seule centrale SPC. Après sauvegarde, démarrez le démon ou lancez une synchronisation : la centrale est scannée et les équipements/commandes sont créés automatiquement.}}
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Adresse centrale}}</label>
            <div class="col-lg-4">
                <input class="configKey form-control" data-l1key="spc_host" placeholder="http://192.168.1.100" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Utilisateur web SPC}}</label>
            <div class="col-lg-4">
                <input class="configKey form-control" data-l1key="spc_user" autocomplete="off" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{PIN / Mot de passe}}</label>
            <div class="col-lg-4">
                <input type="password" class="configKey form-control" data-l1key="spc_pin" autocomplete="new-password" />
            </div>
            <div class="col-lg-4 help-block">{{Utilisez de préférence un compte SPC dédié avec les droits strictement nécessaires.}}</div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Langue SPC}}</label>
            <div class="col-lg-2">
                <input class="configKey form-control" data-l1key="spc_language" placeholder="253" />
            </div>
            <div class="col-lg-4 help-block">253 = Français, 0 = Anglais</div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Vérifier certificat HTTPS}}</label>
            <div class="col-lg-2">
                <input type="checkbox" class="configKey" data-l1key="spc_verify_ssl" />
            </div>
            <div class="col-lg-4 help-block">{{Décochez pour les centrales avec certificat auto-signé.}}</div>
        </div>

        <legend><i class="fas fa-network-wired"></i> {{MQTT}}</legend>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Base topic}}</label>
            <div class="col-lg-4">
                <input class="configKey form-control" data-l1key="mqtt_base_topic" placeholder="acre_spc" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Utiliser MQTT Manager}}</label>
            <div class="col-lg-2">
                <input type="checkbox" class="configKey" data-l1key="use_mqtt_manager" />
            </div>
            <div class="col-lg-4 help-block">{{Si coché, hôte/port/login MQTT sont récupérés depuis le plugin mqtt2.}}</div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Broker MQTT}}</label>
            <div class="col-lg-4">
                <input class="configKey form-control" data-l1key="mqtt_host" placeholder="127.0.0.1" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Port MQTT}}</label>
            <div class="col-lg-2">
                <input class="configKey form-control" data-l1key="mqtt_port" placeholder="1883" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Utilisateur MQTT}}</label>
            <div class="col-lg-4">
                <input class="configKey form-control" data-l1key="mqtt_user" autocomplete="off" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Mot de passe MQTT}}</label>
            <div class="col-lg-4">
                <input type="password" class="configKey form-control" data-l1key="mqtt_pass" autocomplete="new-password" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{MQTT SSL/TLS}}</label>
            <div class="col-lg-2">
                <input type="checkbox" class="configKey" data-l1key="mqtt_tls" />
            </div>
            <div class="col-lg-4 help-block">{{À activer uniquement si le broker MQTT distant accepte TLS.}}</div>
        </div>

        <legend><i class="fas fa-cogs"></i> {{Scan et rafraîchissement}}</legend>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Intervalle zones/groupes}}</label>
            <div class="col-lg-2">
                <input class="configKey form-control" data-l1key="watchdog_refresh_interval" placeholder="2" />
            </div>
            <div class="col-lg-4 help-block">{{En secondes. Minimum appliqué : 0.5.}}</div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Intervalle infos centrale}}</label>
            <div class="col-lg-2">
                <input class="configKey form-control" data-l1key="watchdog_slow_refresh_interval" placeholder="300" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">{{Créer les commandes manquantes}}</label>
            <div class="col-lg-2">
                <input type="checkbox" class="configKey" data-l1key="auto_add_commands" />
            </div>
        </div>

        <legend><i class="fas fa-eye"></i> {{Informations à créer}}</legend>
        <?php foreach (array('zones' => 'Zones', 'secteurs' => 'Groupes / secteurs', 'controller' => 'Etat et hardware centrale', 'doors' => 'Portes', 'outputs' => 'Sorties') as $key => $label) { ?>
            <div class="form-group">
                <label class="col-lg-4 control-label"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></label>
                <div class="col-lg-2">
                    <input type="checkbox" class="configKey" data-l1key="info_<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>" />
                </div>
            </div>
        <?php } ?>

        <legend><i class="fas fa-filter"></i> {{Filtres optionnels}}</legend>
        <?php foreach (array('zones' => 'Zones à récupérer', 'secteurs' => 'Groupes / secteurs à récupérer', 'controller' => 'Infos centrale à récupérer', 'doors' => 'Portes à récupérer', 'outputs' => 'Sorties à récupérer') as $key => $label) { ?>
            <div class="form-group">
                <label class="col-lg-4 control-label"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></label>
                <div class="col-lg-5">
                    <input class="configKey form-control" data-l1key="filter_<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>" placeholder="{{vide = tous}}" />
                </div>
            </div>
        <?php } ?>

        <legend><i class="fas fa-lock"></i> {{Actions autorisées}}</legend>
        <?php foreach (array('zones' => 'Zones', 'secteurs' => 'Groupes / secteurs', 'doors' => 'Portes', 'outputs' => 'Sorties') as $key => $label) { ?>
            <div class="form-group">
                <label class="col-lg-4 control-label"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></label>
                <div class="col-lg-2">
                    <input type="checkbox" class="configKey" data-l1key="control_<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>" />
                </div>
            </div>
        <?php } ?>
    </fieldset>
</form>
