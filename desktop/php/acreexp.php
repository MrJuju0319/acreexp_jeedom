<?php
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('acreexp');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());
$controllers = acreexp::getControllers(false);

if (!function_exists('acreexp_html')) {
    function acreexp_html($_value) {
        return htmlspecialchars((string) $_value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('acreexp_sort_eq')) {
    function acreexp_sort_eq($a, $b) {
        $order = array('outputs' => 20, 'secteurs' => 30, 'zones' => 40, 'doors' => 50);
        $typeA = acreexp::normalizeType($a->getConfiguration('acre_type', ''));
        $typeB = acreexp::normalizeType($b->getConfiguration('acre_type', ''));
        $rankA = isset($order[$typeA]) ? $order[$typeA] : 99;
        $rankB = isset($order[$typeB]) ? $order[$typeB] : 99;
        if ($rankA !== $rankB) {
            return $rankA - $rankB;
        }
        return strnatcasecmp($a->getName(), $b->getName());
    }
}

if (!function_exists('acreexp_card_meta')) {
    function acreexp_card_meta($eqLogic) {
        $rawType = strtolower(trim((string) $eqLogic->getConfiguration('acre_type', '')));
        $type = acreexp::normalizeType($rawType);
        $id = $eqLogic->getConfiguration('acre_id', '');
        $idKey = acreexp::cleanKey($id, '');
        $meta = array('icon' => 'fas fa-shield-alt', 'color' => '#94ca02');
        if ($type == 'zones') {
            $meta = array('icon' => 'fas fa-walking', 'color' => '#00a3cc');
        } elseif ($type == 'secteurs') {
            $meta = array('icon' => 'fas fa-lock', 'color' => '#ff3333');
        } elseif ($type == 'doors') {
            $meta = array('icon' => 'fas fa-door-closed', 'color' => '#e68a00');
        } elseif ($type == 'outputs') {
            $meta = array('icon' => 'fas fa-toggle-on', 'color' => '#cccc00');
        } elseif ($type == 'centrale' && $rawType == 'centrale') {
            $meta = array('icon' => 'fas fa-broadcast-tower', 'color' => '#94ca02');
            if ($idKey == 'alimentation') {
                $meta['icon'] = 'fas fa-plug';
            } elseif ($idKey == 'ethernet') {
                $meta['icon'] = 'fas fa-network-wired';
            } elseif (strpos($idKey, 'modem') !== false) {
                $meta['icon'] = 'fas fa-sim-card';
            }
        } elseif ($type == 'centrale') {
            $meta = array('icon' => 'fas fa-info-circle', 'color' => '#8c8c8c');
        }
        return $meta;
    }
}

if (!function_exists('acreexp_render_card')) {
    function acreexp_render_card($eqLogic, $extraClass = '') {
        $opacity = ($eqLogic->getIsEnable()) ? '' : 'disableCard';
        $meta = acreexp_card_meta($eqLogic);
        echo '<div class="eqLogicDisplayCard acreexp-card cursor ' . acreexp_html(trim($opacity . ' ' . $extraClass)) . '" data-eqLogic_id="' . (int) $eqLogic->getId() . '" title="' . acreexp_html($eqLogic->getName()) . '">';
        echo '<i class="' . acreexp_html($meta['icon']) . '" style="color: ' . acreexp_html($meta['color']) . ';"></i>';
        echo '<span class="name">' . acreexp_html($eqLogic->getName()) . '</span>';
        echo '</div>';
    }
}

if (!function_exists('acreexp_log_name')) {
    function acreexp_log_name($controller) {
        return acreexp_html(acreexp::controllerLogName($controller, 'watchdog'));
    }
}

usort($controllers, function ($a, $b) {
    return strnatcasecmp($a->getName(), $b->getName());
});
usort($eqLogics, 'acreexp_sort_eq');

$controllerByLogicalId = array();
$childrenByController = array();
foreach ($controllers as $controller) {
    $controllerByLogicalId[$controller->getLogicalId()] = $controller;
    $childrenByController[$controller->getLogicalId()] = array();
}
$orphanChildren = array();

$acreexpCounts = array('centrale' => count($controllers), 'outputs' => 0, 'secteurs' => 0, 'zones' => 0, 'doors' => 0, 'other' => 0);
foreach ($eqLogics as $eqLogic) {
    $countType = acreexp::normalizeType($eqLogic->getConfiguration('acre_type', ''));
    if (acreexp::isController($eqLogic)) {
        continue;
    }
    if ($countType === 'centrale') {
        $countType = 'other';
    }
    if ($countType === '' || !isset($acreexpCounts[$countType])) {
        $countType = 'other';
    }
    $acreexpCounts[$countType]++;

    $controllerLogicalId = (string) $eqLogic->getConfiguration('acre_controller', '');
    if ($controllerLogicalId !== '' && isset($childrenByController[$controllerLogicalId])) {
        $childrenByController[$controllerLogicalId][] = $eqLogic;
    } else {
        $orphanChildren[] = $eqLogic;
    }
}
?>

<style>
    .acreexp-page .acreexp-toolbar {
        align-items: center;
        background: var(--el-bg-color, #202424);
        border-bottom: 1px solid var(--border-color, rgba(255,255,255,.10));
        color: var(--txt-color, #d5d5d5);
        display: flex;
        gap: 14px;
        justify-content: space-between;
        margin: -5px -10px 18px -10px;
        padding: 14px 18px;
    }
    .acreexp-page .acreexp-title {
        color: var(--txt-color, #d5d5d5);
        font-size: 18px;
        font-weight: 600;
    }
    .acreexp-page .acreexp-title small {
        color: var(--link-color, #777);
        display: block;
        font-size: 12px;
        font-weight: 400;
        margin-top: 4px;
    }
    .acreexp-page .acreexp-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        justify-content: flex-end;
    }
    .acreexp-page .acreexp-summary {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin: 0 10px 12px 10px;
    }
    .acreexp-page .acreexp-chip {
        background: var(--el-bg-color, #242929);
        border: 1px solid var(--border-color, rgba(255,255,255,.12));
        border-radius: 4px;
        color: var(--txt-color, #cfcfcf);
        display: inline-flex;
        gap: 7px;
        line-height: 20px;
        min-width: 98px;
        padding: 7px 10px;
    }
    .acreexp-page .acreexp-chip strong {
        color: #94ca02;
    }
    .acreexp-page .acreexp-equipment-panel {
        background: var(--bg-color, #202424);
        border-top: 1px solid var(--border-color, rgba(255,255,255,.10));
        padding: 10px 10px 12px 10px;
    }
    .acreexp-page .acreexp-controller-block {
        background: var(--el-bg-color, #232828);
        border: 1px solid var(--border-color, rgba(255,255,255,.12));
        border-radius: 4px;
        margin-bottom: 10px;
        overflow: hidden;
    }
    .acreexp-page .acreexp-controller-header {
        align-items: center;
        background: var(--form-bg-color, rgba(0,0,0,.06));
        border-bottom: 1px solid var(--border-color, rgba(255,255,255,.10));
        display: flex;
        gap: 12px;
        justify-content: space-between;
        min-height: 42px;
        padding: 8px 12px;
    }
    .acreexp-page .acreexp-controller-title {
        align-items: center;
        color: var(--txt-color, #bfc6c6);
        display: flex;
        font-size: 13px;
        font-weight: 600;
        gap: 8px;
        min-width: 0;
    }
    .acreexp-page .acreexp-controller-title small {
        color: var(--link-color, #777);
        font-weight: 400;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .acreexp-page .acreexp-controller-stats {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        justify-content: flex-end;
    }
    .acreexp-page .acreexp-mini-stat {
        background: var(--form-bg-color, rgba(255,255,255,.05));
        border: 1px solid var(--border-color, rgba(255,255,255,.10));
        border-radius: 4px;
        color: var(--txt-color, #bcc4c4);
        display: inline-flex;
        gap: 5px;
        line-height: 18px;
        padding: 2px 7px;
    }
    .acreexp-page .acreexp-mini-stat strong {
        color: #94ca02;
    }
    .acreexp-page .acreexp-controller-body {
        display: grid;
        gap: 12px;
        grid-template-columns: 150px minmax(0, 1fr);
        padding: 12px;
    }
    .acreexp-page .acreexp-equipment-area {
        min-width: 0;
    }
    .acreexp-page .acreexp-area-title {
        align-items: center;
        color: var(--txt-color, #bfc6c6);
        display: flex;
        font-size: 12px;
        font-weight: 600;
        gap: 6px;
        margin-bottom: 8px;
    }
    .acreexp-page .acreexp-area-title small {
        color: var(--link-color, #777);
        font-weight: 400;
    }
    .acreexp-page .acreexp-equipment-grid {
        display: grid;
        gap: 8px;
        grid-template-columns: repeat(auto-fill, 112px);
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card {
        align-items: center;
        background: var(--form-bg-color, rgba(255,255,255,.03));
        border: 1px solid var(--border-color, rgba(255,255,255,.10));
        border-radius: 4px;
        color: var(--txt-color, inherit);
        display: flex;
        flex-direction: column;
        height: 92px;
        justify-content: center;
        margin: 0;
        min-width: 0;
        padding: 9px 8px;
        text-align: center;
        transition: background .15s ease, border-color .15s ease;
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card:hover {
        background: var(--el-bg-color, rgba(255,255,255,.06));
        border-color: rgba(148,202,2,.32);
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card i {
        font-size: 30px;
        line-height: 34px;
        margin-bottom: 8px;
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card .name {
        display: block;
        font-weight: 600;
        line-height: 16px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        width: 100%;
    }
    .acreexp-page .acreexp-controller-slot .eqLogicDisplayCard.acreexp-card {
        height: 100%;
        min-height: 118px;
    }
    .acreexp-page .acreexp-controller-slot .eqLogicDisplayCard.acreexp-card i {
        font-size: 42px;
        line-height: 46px;
    }
    .acreexp-page .acreexp-empty-state {
        align-items: center;
        background: var(--form-bg-color, rgba(255,255,255,.03));
        border: 1px dashed var(--border-color, rgba(255,255,255,.16));
        border-radius: 4px;
        color: var(--txt-color, #bfc6c6);
        display: flex;
        min-height: 92px;
        padding: 12px;
    }
    @media (max-width: 767px) {
        .acreexp-page .acreexp-controller-header {
            align-items: flex-start;
            flex-direction: column;
        }
        .acreexp-page .acreexp-controller-body {
            grid-template-columns: 1fr;
        }
    }
    .acreexp-page #in_searchEqlogic {
        margin: 0 10px 10px 10px;
        width: calc(100% - 20px);
    }
    .acreexp-page .acreexp-controller-form {
        border-top: 1px solid var(--border-color, #e6e6e6);
        margin-top: 10px;
        padding-top: 12px;
    }
</style>

<div class="row row-overflow acreexp-page">
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <div class="acreexp-toolbar">
            <div class="acreexp-title">
                <i class="fas fa-shield-alt"></i> {{ACRE SPC MQTT}}
                <small>{{Inventaire, synchronisation et supervision de la centrale SPC}}</small>
            </div>
            <div class="acreexp-actions">
                <a class="btn btn-default eqLogicAction" data-action="gotoPluginConf"><i class="fas fa-wrench"></i> {{Configuration}}</a>
                <a class="btn btn-success bt_syncAcreExp" id="bt_syncAcreExp"><i class="fas fa-sync"></i> {{Synchroniser}}</a>
                <a class="btn btn-danger" id="bt_resetAcreExp"><i class="fas fa-eraser"></i> {{Reset}}</a>
            </div>
        </div>

        <legend><i class="fas fa-table"></i> {{Mes équipements ACRE}}</legend>
        <div class="acreexp-summary">
            <span class="acreexp-chip"><i class="fas fa-broadcast-tower"></i> {{Centrale}} <strong><?php echo (int) $acreexpCounts['centrale']; ?></strong></span>
            <span class="acreexp-chip"><i class="fas fa-toggle-on"></i> {{Sorties}} <strong><?php echo (int) $acreexpCounts['outputs']; ?></strong></span>
            <span class="acreexp-chip"><i class="fas fa-lock"></i> {{Secteurs}} <strong><?php echo (int) $acreexpCounts['secteurs']; ?></strong></span>
            <span class="acreexp-chip"><i class="fas fa-walking"></i> {{Zones}} <strong><?php echo (int) $acreexpCounts['zones']; ?></strong></span>
            <span class="acreexp-chip"><i class="fas fa-door-closed"></i> {{Portes}} <strong><?php echo (int) $acreexpCounts['doors']; ?></strong></span>
        </div>
        <?php if (count($controllers) == 0) { ?>
            <div class="alert alert-info">{{Aucune centrale configurée. Ouvrez Configuration, renseignez la connexion SPC puis lancez une synchronisation ou démarrez le démon.}}</div>
        <?php } else { ?>
            <input class="form-control" placeholder="{{Rechercher}}" id="in_searchEqlogic" />
            <div class="eqLogicThumbnailContainer acreexp-equipment-panel">
                <?php foreach ($controllers as $controller) {
                    $controllerLogicalId = $controller->getLogicalId();
                    $children = isset($childrenByController[$controllerLogicalId]) ? $childrenByController[$controllerLogicalId] : array();
                    usort($children, 'acreexp_sort_eq');
                    $localCounts = array('outputs' => 0, 'secteurs' => 0, 'zones' => 0, 'doors' => 0);
                    foreach ($children as $child) {
                        $childType = acreexp::normalizeType($child->getConfiguration('acre_type', ''));
                        if (isset($localCounts[$childType])) {
                            $localCounts[$childType]++;
                        }
                    }
                    ?>
                    <div class="acreexp-controller-block">
                        <div class="acreexp-controller-header">
                            <div class="acreexp-controller-title">
                                <i class="fas fa-broadcast-tower"></i>
                                <span><?php echo acreexp_html($controller->getName()); ?></span>
                                <small><?php echo acreexp_html(acreexp::getBaseTopic($controller)); ?></small>
                            </div>
                            <div class="acreexp-controller-stats">
                                <a class="btn btn-default btn-xs acreexp-open-log" data-log="<?php echo acreexp_log_name($controller); ?>" title="{{Log de cette centrale}}"><i class="fas fa-file-alt"></i></a>
                                <span class="acreexp-mini-stat"><i class="fas fa-toggle-on"></i> {{Sorties}} <strong><?php echo (int) $localCounts['outputs']; ?></strong></span>
                                <span class="acreexp-mini-stat"><i class="fas fa-lock"></i> {{Secteurs}} <strong><?php echo (int) $localCounts['secteurs']; ?></strong></span>
                                <span class="acreexp-mini-stat"><i class="fas fa-walking"></i> {{Zones}} <strong><?php echo (int) $localCounts['zones']; ?></strong></span>
                                <span class="acreexp-mini-stat"><i class="fas fa-door-closed"></i> {{Portes}} <strong><?php echo (int) $localCounts['doors']; ?></strong></span>
                            </div>
                        </div>
                        <div class="acreexp-controller-body">
                            <div class="acreexp-controller-slot">
                                <?php acreexp_render_card($controller, 'acreexp-controller-card'); ?>
                            </div>
                            <div class="acreexp-equipment-area">
                                <div class="acreexp-area-title"><i class="fas fa-layer-group"></i> {{Équipements}} <small><?php echo count($children); ?> {{élément(s)}}</small></div>
                                <?php if (count($children) == 0) { ?>
                                    <div class="acreexp-empty-state">{{Aucun équipement découvert. Synchronisez cette centrale après sauvegarde.}}</div>
                                <?php } else { ?>
                                    <div class="acreexp-equipment-grid">
                                        <?php foreach ($children as $child) {
                                            acreexp_render_card($child);
                                        } ?>
                                    </div>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                <?php } ?>
                <?php if (count($orphanChildren) > 0) { ?>
                    <div class="acreexp-controller-block">
                        <div class="acreexp-controller-header">
                            <div class="acreexp-controller-title"><i class="fas fa-unlink"></i> <span>{{Équipements sans centrale associée}}</span></div>
                        </div>
                        <div class="acreexp-controller-body" style="grid-template-columns:1fr;">
                            <div class="acreexp-equipment-grid">
                                <?php foreach ($orphanChildren as $child) { acreexp_render_card($child); } ?>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>
    </div>

    <div class="col-xs-12 eqLogic" style="display: none;">
        <div class="input-group pull-right" style="display:inline-flex;">
            <span class="input-group-btn">
                <a class="btn btn-sm btn-default bt_syncAcreExp roundedLeft"><i class="fas fa-sync"></i> {{Synchroniser}}</a>
                <a class="btn btn-sm btn-default eqLogicAction" data-action="configure"><i class="fas fa-cogs"></i> {{Configuration avancée}}</a>
                <a class="btn btn-sm btn-success eqLogicAction" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}</a>
                <a class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}</a>
            </span>
        </div>

        <div class="btn-group pull-left" style="margin-right:8px;">
            <a class="btn btn-sm btn-default" id="bt_backToAcreExpList" title="{{Retour aux équipements}}"><i class="fas fa-arrow-circle-left"></i></a>
        </div>
        <ul class="nav nav-tabs" role="tablist" style="margin-left:40px;">
            <li role="presentation" class="active"><a href="#eqlogictab" aria-controls="home" role="tab" data-toggle="tab"><i class="fas fa-tachometer-alt"></i> {{Equipement}}</a></li>
            <li role="presentation"><a href="#commandtab" aria-controls="profile" role="tab" data-toggle="tab"><i class="fas fa-list-alt"></i> {{Commandes}}</a></li>
        </ul>

        <div class="tab-content">
            <div role="tabpanel" class="tab-pane active" id="eqlogictab">
                <br />
                <form class="form-horizontal">
                    <fieldset>
                        <div class="form-group">
                            <label class="col-sm-3 control-label">{{Nom de l'équipement}}</label>
                            <div class="col-sm-3">
                                <input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display:none;" />
                                <input type="text" class="eqLogicAttr form-control" data-l1key="name" placeholder="{{Nom}}" />
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-3 control-label">{{Objet parent}}</label>
                            <div class="col-sm-3">
                                <select class="eqLogicAttr form-control" data-l1key="object_id">
                                    <option value="">{{Aucun}}</option>
                                    <?php
                                    foreach (jeeObject::all() as $object) {
                                        echo '<option value="' . (int) $object->getId() . '">' . str_repeat('&nbsp;&nbsp;', (int) $object->getConfiguration('parentNumber')) . acreexp_html($object->getName()) . '</option>';
                                    }
                                    ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-3 control-label">{{Catégorie}}</label>
                            <div class="col-sm-9">
                                <?php
                                foreach (jeedom::getConfiguration('eqLogic:category') as $key => $value) {
                                    echo '<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="' . acreexp_html($key) . '" />' . acreexp_html($value['name']) . '</label>';
                                }
                                ?>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-3 control-label">{{Options}}</label>
                            <div class="col-sm-9">
                                <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" checked />{{Activer}}</label>
                                <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" checked />{{Visible}}</label>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-sm-3 control-label">{{Identifiant logique}}</label>
                            <div class="col-sm-5">
                                <input type="text" class="eqLogicAttr form-control" data-l1key="logicalId" readonly />
                                <input type="hidden" class="eqLogicAttr" data-l1key="configuration" data-l2key="acre_type" value="centrale" />
                            </div>
                        </div>

                        <div class="acreexp-child-form">
                            <div class="form-group">
                                <label class="col-sm-3 control-label">{{Centrale associée}}</label>
                                <div class="col-sm-5">
                                    <input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="acre_controller" readonly />
                                </div>
                            </div>
                        </div>

                        <div class="acreexp-controller-form">
                            <legend><i class="fas fa-broadcast-tower"></i> {{Centrale SPC}}</legend>
                            <div class="alert alert-info">{{La connexion, MQTT, les filtres et les actions autorisées se règlent dans l’onglet Configuration du plugin. Cet équipement regroupe les statuts et informations hardware de la centrale.}}</div>
                            <div class="form-group">
                                <label class="col-sm-3 control-label">{{Actions}}</label>
                                <div class="col-sm-7">
                                    <a class="btn btn-default btn-sm" id="bt_startAcreExpController"><i class="fas fa-play"></i> {{Démarrer}}</a>
                                    <a class="btn btn-default btn-sm" id="bt_stopAcreExpController"><i class="fas fa-stop"></i> {{Arrêter}}</a>
                                    <a class="btn btn-success btn-sm" id="bt_syncAcreExpController"><i class="fas fa-sync"></i> {{Synchroniser}}</a>
                                    <a class="btn btn-default btn-sm eqLogicAction" data-action="gotoPluginConf"><i class="fas fa-wrench"></i> {{Configuration}}</a>
                                    <a class="btn btn-info btn-sm acreexp-open-current-log"><i class="fas fa-file-alt"></i> {{Log centrale}}</a>
                                </div>
                            </div>
                        </div>
                    </fieldset>
                </form>
            </div>

            <div role="tabpanel" class="tab-pane" id="commandtab">
                <br />
                <table id="table_cmd" class="table table-bordered table-condensed">
                    <thead>
                        <tr>
                            <th>{{ID}}</th>
                            <th>{{Nom}}</th>
                            <th>{{Type}}</th>
                            <th>{{Options}}</th>
                            <th>{{Paramètres}}</th>
                            <th>{{Etat}}</th>
                            <th>{{Actions}}</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include_file('desktop', 'acreexp', 'js', 'acreexp'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
