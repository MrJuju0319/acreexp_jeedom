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
        // Chaque carte récupère ici son icône, sa couleur et son libellé court pour rester lisible dans la grille.
        $meta = array('icon' => 'fas fa-shield-alt', 'color' => '#94ca02', 'label' => '{{Equipement}}');
        if ($type == 'zones') {
            $meta = array('icon' => 'fas fa-walking', 'color' => '#00a3cc', 'label' => '{{Zone}}');
        } elseif ($type == 'secteurs') {
            $meta = array('icon' => 'fas fa-lock', 'color' => '#ff3333', 'label' => '{{Secteur}}');
        } elseif ($type == 'doors') {
            $meta = array('icon' => 'fas fa-door-closed', 'color' => '#e68a00', 'label' => '{{Porte}}');
        } elseif ($type == 'outputs') {
            $meta = array('icon' => 'fas fa-toggle-on', 'color' => '#cccc00', 'label' => '{{Sortie}}');
        } elseif ($type == 'centrale' && $rawType == 'centrale') {
            $meta = array('icon' => 'fas fa-broadcast-tower', 'color' => '#94ca02', 'label' => '{{Centrale}}');
            if ($idKey == 'alimentation') {
                $meta['icon'] = 'fas fa-plug';
            } elseif ($idKey == 'ethernet') {
                $meta['icon'] = 'fas fa-network-wired';
            } elseif (strpos($idKey, 'modem') !== false) {
                $meta['icon'] = 'fas fa-sim-card';
            }
        } elseif ($type == 'centrale') {
            $meta = array('icon' => 'fas fa-info-circle', 'color' => '#8c8c8c', 'label' => '{{Info centrale}}');
        }
        return $meta;
    }
}

if (!function_exists('acreexp_render_card')) {
    function acreexp_render_card($eqLogic, $extraClass = '') {
        $opacity = ($eqLogic->getIsEnable()) ? '' : 'disableCard';
        $meta = acreexp_card_meta($eqLogic);
        echo '<div class="eqLogicDisplayCard acreexp-card cursor ' . acreexp_html(trim($opacity . ' ' . $extraClass)) . '" data-eqLogic_id="' . (int) $eqLogic->getId() . '" title="' . acreexp_html($eqLogic->getName()) . '">';
        echo '<span class="acreexp-card-icon" style="border-color: ' . acreexp_html($meta['color']) . ';"><i class="' . acreexp_html($meta['icon']) . '" style="color: ' . acreexp_html($meta['color']) . ';"></i></span>';
        echo '<span class="name">' . acreexp_html($eqLogic->getName()) . '</span>';
        echo '<span class="acreexp-card-type" style="color: ' . acreexp_html($meta['color']) . ';">' . $meta['label'] . '</span>';
        echo '</div>';
    }
}

if (!function_exists('acreexp_web_url')) {
    function acreexp_web_url($_value) {
        // Normalise l'adresse saisie en configuration pour générer un lien web sûr vers la centrale.
        $url = trim((string) $_value);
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
}

if (!function_exists('acreexp_render_web_button')) {
    function acreexp_render_web_button($_url, $_extraClass = '') {
        // Centralise le bouton d'accès à la centrale pour garder le même comportement dans la liste et la fiche.
        $classes = trim('btn btn-info acreexp-web-link ' . $_extraClass);
        if ($_url === '') {
            echo '<a class="' . acreexp_html($classes . ' disabled') . '" title="{{Renseignez l&#039;adresse centrale dans Configuration}}"><i class="fas fa-external-link-alt"></i> {{Web centrale}}</a>';
            return;
        }
        echo '<a class="' . acreexp_html($classes) . '" href="' . acreexp_html($_url) . '" target="_blank" rel="noopener noreferrer" title="{{Ouvrir l&#039;interface web de la centrale}}"><i class="fas fa-external-link-alt"></i> {{Web centrale}}</a>';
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

// URL utilisée par le bouton "Web centrale" ; vide si l'adresse configurée n'est pas exploitable.
$acreexpSpcUrl = acreexp_web_url(config::byKey('spc_host', $plugin->getId(), ''));
?>

<style>
    /* Habillage general de la page : couleurs sobres avec un accent vert ACRE et un accent bleu pour les liens web. */
    .acreexp-page {
        --acreexp-accent: #94ca02;
        --acreexp-info: #00a3cc;
        --acreexp-danger: #ff4d4d;
        --acreexp-panel: rgba(255,255,255,.045);
        --acreexp-panel-strong: rgba(255,255,255,.075);
    }
    .acreexp-page .acreexp-toolbar {
        align-items: center;
        background: linear-gradient(135deg, rgba(28,36,36,.96), rgba(20,29,31,.96) 58%, rgba(23,39,43,.96));
        border: 1px solid var(--border-color, rgba(255,255,255,.12));
        border-left: 4px solid var(--acreexp-accent);
        border-radius: 6px;
        box-shadow: 0 10px 22px rgba(0,0,0,.18);
        color: var(--txt-color, #d5d5d5);
        display: flex;
        gap: 14px;
        justify-content: space-between;
        margin: 0 10px 16px 10px;
        padding: 16px 18px;
    }
    .acreexp-page .acreexp-title {
        color: var(--txt-color, #f2f4f4);
        font-size: 19px;
        font-weight: 700;
        min-width: 220px;
    }
    .acreexp-page .acreexp-title i {
        color: var(--acreexp-accent);
        margin-right: 7px;
    }
    .acreexp-page .acreexp-title small {
        color: var(--link-color, #a9b0b0);
        display: block;
        font-size: 12px;
        font-weight: 400;
        margin-top: 5px;
    }
    .acreexp-page .acreexp-actions,
    .acreexp-page .acreexp-controller-actions {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        justify-content: flex-end;
    }
    .acreexp-page .acreexp-actions .btn,
    .acreexp-page .acreexp-controller-actions .btn {
        border-radius: 4px !important;
        font-weight: 600;
        min-height: 32px;
    }
    .acreexp-page .acreexp-web-link.disabled {
        cursor: not-allowed;
        opacity: .55;
        pointer-events: none;
    }
    .acreexp-page > .eqLogicThumbnailDisplay > legend {
        border: 0;
        color: var(--txt-color, #dcdede);
        font-size: 18px;
        font-weight: 700;
        margin: 0 10px 12px 10px;
    }

    /* Resume rapide : les compteurs restent visibles, scannables et compatibles avec les themes Jeedom. */
    .acreexp-page .acreexp-summary {
        display: grid;
        gap: 8px;
        grid-template-columns: repeat(auto-fit, minmax(132px, 1fr));
        margin: 0 10px 12px 10px;
    }
    .acreexp-page .acreexp-chip {
        align-items: center;
        background: var(--acreexp-panel);
        border: 1px solid var(--border-color, rgba(255,255,255,.12));
        border-radius: 6px;
        color: var(--txt-color, #cfcfcf);
        display: inline-flex;
        gap: 8px;
        min-height: 38px;
        min-width: 0;
        padding: 8px 10px;
    }
    .acreexp-page .acreexp-chip i {
        align-items: center;
        background: rgba(148,202,2,.12);
        border-radius: 4px;
        color: var(--acreexp-accent);
        display: inline-flex;
        height: 24px;
        justify-content: center;
        width: 24px;
    }
    .acreexp-page .acreexp-chip strong {
        color: var(--acreexp-accent);
        font-size: 15px;
        margin-left: auto;
    }
    .acreexp-page #in_searchEqlogic {
        background: var(--form-bg-color, rgba(255,255,255,.06));
        border: 1px solid var(--border-color, rgba(255,255,255,.12));
        border-radius: 6px;
        margin: 0 10px 10px 10px;
        min-height: 34px;
        width: calc(100% - 20px);
    }

    /* Bloc centrale : la carte centrale est separee de la grille pour mieux guider la lecture. */
    .acreexp-page .acreexp-equipment-panel {
        background: transparent;
        border: 0;
        padding: 0 10px 12px 10px;
    }
    .acreexp-page .acreexp-controller-block {
        background: var(--el-bg-color, #232828);
        border: 1px solid var(--border-color, rgba(255,255,255,.12));
        border-left: 4px solid var(--acreexp-accent);
        border-radius: 6px;
        box-shadow: 0 8px 20px rgba(0,0,0,.14);
        margin-bottom: 12px;
        overflow: hidden;
    }
    .acreexp-page .acreexp-controller-header {
        align-items: center;
        background: var(--acreexp-panel);
        border-bottom: 1px solid var(--border-color, rgba(255,255,255,.10));
        display: flex;
        gap: 12px;
        justify-content: space-between;
        min-height: 48px;
        padding: 10px 12px;
    }
    .acreexp-page .acreexp-controller-title {
        align-items: center;
        color: var(--txt-color, #e4e7e7);
        display: flex;
        flex-wrap: wrap;
        font-size: 14px;
        font-weight: 700;
        gap: 8px;
        min-width: 0;
    }
    .acreexp-page .acreexp-controller-title i {
        color: var(--acreexp-accent);
    }
    .acreexp-page .acreexp-controller-title small {
        color: var(--link-color, #9da5a5);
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
        align-items: center;
        background: var(--form-bg-color, rgba(255,255,255,.05));
        border: 1px solid var(--border-color, rgba(255,255,255,.10));
        border-radius: 4px;
        color: var(--txt-color, #c9d0d0);
        display: inline-flex;
        gap: 5px;
        line-height: 18px;
        padding: 3px 8px;
    }
    .acreexp-page .acreexp-mini-stat strong {
        color: var(--acreexp-accent);
    }
    .acreexp-page .acreexp-controller-body {
        display: grid;
        gap: 14px;
        grid-template-columns: 174px minmax(0, 1fr);
        padding: 14px;
    }
    .acreexp-page .acreexp-equipment-area {
        min-width: 0;
    }
    .acreexp-page .acreexp-area-title {
        align-items: center;
        color: var(--txt-color, #d7dbdb);
        display: flex;
        flex-wrap: wrap;
        font-size: 13px;
        font-weight: 700;
        gap: 7px;
        margin-bottom: 10px;
    }
    .acreexp-page .acreexp-area-title i {
        color: var(--acreexp-info);
    }
    .acreexp-page .acreexp-area-title small {
        color: var(--link-color, #9da5a5);
        font-weight: 400;
    }
    .acreexp-page .acreexp-equipment-grid {
        display: grid;
        gap: 10px;
        grid-template-columns: repeat(auto-fill, minmax(118px, 132px));
    }

    /* Cartes equipements : dimensions stables, icone encadree et libelle de type ajoute sous le nom. */
    .acreexp-page .eqLogicDisplayCard.acreexp-card {
        align-items: center;
        background: var(--acreexp-panel);
        border: 1px solid var(--border-color, rgba(255,255,255,.10));
        border-radius: 6px;
        color: var(--txt-color, inherit);
        display: flex;
        flex-direction: column;
        height: 118px;
        justify-content: center;
        margin: 0;
        min-width: 0;
        padding: 10px 8px;
        text-align: center;
        transition: background .15s ease, border-color .15s ease, box-shadow .15s ease, transform .15s ease;
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card:hover {
        background: var(--acreexp-panel-strong);
        border-color: rgba(148,202,2,.42);
        box-shadow: 0 8px 18px rgba(0,0,0,.16);
        transform: translateY(-1px);
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card .acreexp-card-icon {
        align-items: center;
        background: rgba(0,0,0,.12);
        border: 1px solid;
        border-radius: 50%;
        display: inline-flex;
        height: 48px;
        justify-content: center;
        margin-bottom: 8px;
        width: 48px;
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card .acreexp-card-icon i {
        font-size: 25px;
        line-height: 1;
        margin: 0;
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card .name {
        display: -webkit-box;
        font-weight: 700;
        line-height: 16px;
        max-height: 32px;
        overflow: hidden;
        text-overflow: ellipsis;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        width: 100%;
        word-break: break-word;
    }
    .acreexp-page .eqLogicDisplayCard.acreexp-card .acreexp-card-type {
        display: block;
        font-size: 11px;
        font-weight: 700;
        line-height: 14px;
        margin-top: 4px;
        text-transform: uppercase;
    }
    .acreexp-page .acreexp-controller-slot .eqLogicDisplayCard.acreexp-card {
        height: 100%;
        min-height: 142px;
    }
    .acreexp-page .acreexp-controller-slot .eqLogicDisplayCard.acreexp-card .acreexp-card-icon {
        height: 58px;
        width: 58px;
    }
    .acreexp-page .acreexp-controller-slot .eqLogicDisplayCard.acreexp-card .acreexp-card-icon i {
        font-size: 31px;
    }
    .acreexp-page .acreexp-empty-state {
        align-items: center;
        background: var(--acreexp-panel);
        border: 1px dashed var(--border-color, rgba(255,255,255,.18));
        border-radius: 6px;
        color: var(--txt-color, #c9d0d0);
        display: flex;
        min-height: 94px;
        padding: 14px;
    }

    /* Formulaire de fiche : les options propres aux centrales et aux secteurs sont separees visuellement. */
    .acreexp-page .acreexp-controller-form,
    .acreexp-page .acreexp-sector-form {
        border-top: 1px solid var(--border-color, #e6e6e6);
        margin-top: 10px;
        padding-top: 12px;
    }
    @media (max-width: 767px) {
        .acreexp-page .acreexp-toolbar,
        .acreexp-page .acreexp-controller-header {
            align-items: flex-start;
            flex-direction: column;
        }
        .acreexp-page .acreexp-actions,
        .acreexp-page .acreexp-controller-actions {
            justify-content: flex-start;
            width: 100%;
        }
        .acreexp-page .acreexp-controller-body {
            grid-template-columns: 1fr;
        }
        .acreexp-page .acreexp-equipment-grid {
            grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
        }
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
                <?php acreexp_render_web_button($acreexpSpcUrl); ?>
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

                        <!-- Le bloc secteur est hors du bloc centrale pour afficher les bons champs selon le type d'equipement selectionne. -->
                        <div class="acreexp-sector-form">
                            <legend><i class="fas fa-lock"></i> {{Libellés des partiels}}</legend>
                            <div class="form-group">
                                <label class="col-sm-3 control-label">{{Nom Partiel A}}</label>
                                <div class="col-sm-4">
                                    <input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="acre_custom_label_partset_a" placeholder="{{Auto / Nuit / Coffre}}" />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-3 control-label">{{Nom Partiel B}}</label>
                                <div class="col-sm-4">
                                    <input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="acre_custom_label_partset_b" placeholder="{{Auto / Nuit / Coffre}}" />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-3 control-label">{{Actions disponibles}}</label>
                                <div class="col-sm-5">
                                    <input type="text" class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="acre_available_actions" readonly />
                                </div>
                            </div>
                        </div>

                        <div class="acreexp-controller-form">
                            <legend><i class="fas fa-broadcast-tower"></i> {{Centrale SPC}}</legend>
                            <div class="alert alert-info">{{La connexion, MQTT, les filtres et les actions autorisées se règlent dans l’onglet Configuration du plugin. Cet équipement regroupe les statuts et informations hardware de la centrale.}}</div>
                            <div class="form-group">
                                <label class="col-sm-3 control-label">{{Actions}}</label>
                                <div class="col-sm-7 acreexp-controller-actions">
                                    <a class="btn btn-default btn-sm" id="bt_startAcreExpController"><i class="fas fa-play"></i> {{Démarrer}}</a>
                                    <a class="btn btn-default btn-sm" id="bt_stopAcreExpController"><i class="fas fa-stop"></i> {{Arrêter}}</a>
                                    <a class="btn btn-success btn-sm" id="bt_syncAcreExpController"><i class="fas fa-sync"></i> {{Synchroniser}}</a>
                                    <a class="btn btn-default btn-sm eqLogicAction" data-action="gotoPluginConf"><i class="fas fa-wrench"></i> {{Configuration}}</a>
                                    <?php acreexp_render_web_button($acreexpSpcUrl, 'btn-sm'); ?>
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
