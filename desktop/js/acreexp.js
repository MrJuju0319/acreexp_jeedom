(function () {
    'use strict';

    function acreexpIsset(_value) {
        return typeof _value !== 'undefined' && _value !== null;
    }

    function acreexpInit(_value, _default) {
        if (!acreexpIsset(_value) || _value === '') {
            return acreexpIsset(_default) ? _default : '';
        }
        return _value;
    }

    function acreexpEscape(_value) {
        return String(acreexpInit(_value)).replace(/[&<>"']/g, function (_char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[_char];
        });
    }

    function acreexpCommandKey(_cmd) {
        if (acreexpIsset(_cmd.id) && _cmd.id !== '') {
            return 'id_' + _cmd.id;
        }
        if (acreexpIsset(_cmd.logicalId) && _cmd.logicalId !== '') {
            return 'logical_' + _cmd.logicalId;
        }
        var topic = acreexpInit(_cmd.configuration && _cmd.configuration.topic);
        return 'tmp_' + acreexpInit(_cmd.type) + '_' + acreexpInit(_cmd.name) + '_' + topic;
    }

    function acreexpNestedValue(_object, _key, _subKey) {
        if (!acreexpIsset(_object) || !acreexpIsset(_key)) {
            return '';
        }
        if (acreexpIsset(_subKey) && _subKey !== '') {
            if (!acreexpIsset(_object[_key])) {
                return '';
            }
            return acreexpInit(_object[_key][_subKey]);
        }
        return acreexpInit(_object[_key]);
    }

    function acreexpSetField(_field, _value) {
        if (_field.is(':checkbox')) {
            _field.prop('checked', _value === true || _value === 1 || _value === '1');
            return;
        }
        if (_field.is('input') || _field.is('select') || _field.is('textarea')) {
            _field.val(acreexpInit(_value));
            return;
        }
        _field.html(acreexpInit(_value));
    }

    function acreexpApplyCommandValues(_row, _cmd) {
        _row.find('.cmdAttr').each(function () {
            var field = $(this);
            var key = field.attr('data-l1key');
            var subKey = field.attr('data-l2key');
            if (!key) {
                return;
            }
            acreexpSetField(field, acreexpNestedValue(_cmd, key, subKey));
        });
    }

    window.addCmdToTable = function (_cmd) {
        _cmd = _cmd || {};
        _cmd.configuration = _cmd.configuration || {};

        var commandKey = acreexpCommandKey(_cmd);
        var alreadyExists = false;
        $('#table_cmd tbody tr.cmd').each(function () {
            if ($(this).attr('data-cmd_key') === commandKey) {
                alreadyExists = true;
                return false;
            }
        });
        if (alreadyExists) {
            return;
        }

        var row = '';
        row += '<tr class="cmd" data-cmd_id="' + acreexpEscape(acreexpInit(_cmd.id)) + '" data-cmd_key="' + acreexpEscape(commandKey) + '">';
        row += '<td><span class="cmdAttr" data-l1key="id"></span></td>';
        row += '<td><input class="cmdAttr form-control input-sm" data-l1key="name" placeholder="{{Nom}}" /></td>';
        row += '<td>';
        row += '<select class="cmdAttr form-control input-sm cmdType" data-l1key="type">';
        row += '<option value="info">{{Info}}</option>';
        row += '<option value="action">{{Action}}</option>';
        row += '</select>';
        row += '<select class="cmdAttr form-control input-sm cmdSubType" data-l1key="subType" style="margin-top:5px;"></select>';
        row += '</td>';
        row += '<td><input class="cmdAttr form-control input-sm" data-l1key="configuration" data-l2key="topic" placeholder="{{Topic}}" /></td>';
        row += '<td>';
        row += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked /> {{Afficher}}</label>';
        row += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized" /> {{Historiser}}</label>';
        row += '</td>';
        row += '<td><span class="cmdAttr" data-l1key="htmlstate"></span></td>';
        row += '<td>';
        row += '<a class="btn btn-default btn-xs cmdAction cmdTester" data-action="test" title="{{Tester}}"><i class="fas fa-rss"></i> {{Tester}}</a> ';
        row += '<a class="btn btn-default btn-xs cmdAction" data-action="configure" title="{{Configurer}}"><i class="fas fa-cogs"></i></a> ';
        row += '<a class="btn btn-danger btn-xs cmdAction" data-action="remove" title="{{Supprimer}}"><i class="fas fa-minus-circle"></i></a>';
        row += '</td>';
        row += '</tr>';

        $('#table_cmd tbody').append(row);
        var rowElement = $('#table_cmd tbody tr.cmd:last');

        rowElement.find('.cmdType').off('change.acreexp').on('change.acreexp', function () {
            var subType = rowElement.find('.cmdSubType');
            subType.empty();
            if ($(this).val() === 'info') {
                subType.append('<option value="binary">{{Binaire}}</option>');
                subType.append('<option value="numeric">{{Numérique}}</option>');
                subType.append('<option value="string">{{Autre}}</option>');
                rowElement.find('.cmdTester').hide();
            } else {
                subType.append('<option value="other">{{Défaut}}</option>');
                subType.append('<option value="slider">{{Curseur}}</option>');
                rowElement.find('.cmdTester').show();
            }
        });

        acreexpApplyCommandValues(rowElement, _cmd);
        rowElement.find('.cmdType').trigger('change.acreexp');
        rowElement.find('.cmdSubType').val(acreexpInit(_cmd.subType, 'string'));
    };

    function acreexpBackToList() {
        $('.eqLogic').hide();
        $('.eqLogicThumbnailDisplay').show();
        $('#table_cmd tbody').empty();
        var equipementTab = $('.eqLogic .nav-tabs a[href="#eqlogictab"]');
        if (typeof equipementTab.tab === 'function') {
            equipementTab.tab('show');
        }
        if (window.history && window.history.pushState) {
            window.history.pushState('', document.title, window.location.pathname + window.location.search);
        }
    }

    function acreexpAlert(_level, _message) {
        if (typeof jeedomUtils !== 'undefined' && typeof jeedomUtils.showAlert === 'function') {
            jeedomUtils.showAlert({ level: _level, message: _message });
            return;
        }
        if (typeof $.fn.showAlert === 'function') {
            $.fn.showAlert({ level: _level, message: _message });
            return;
        }
        if (_level === 'danger') {
            alert(_message);
        }
    }

    function acreexpCurrentEqId() {
        return acreexpInit($('.eqLogicAttr[data-l1key="id"]').val());
    }

    function acreexpCurrentType() {
        return acreexpInit($('.eqLogicAttr[data-l1key="configuration"][data-l2key="acre_type"]').val(), 'centrale');
    }

    function acreexpCleanKey(_value, _fallback) {
        var value = String(acreexpInit(_value, '')).toLowerCase();
        try {
            value = value.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        } catch (_ignore) {}
        value = value.replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
        return value || acreexpInit(_fallback, 'centrale');
    }

    function acreexpCurrentControllerLogName() {
        var acreId = $('.eqLogicAttr[data-l1key="configuration"][data-l2key="acre_id"]').val();
        if (!acreId) {
            acreId = $('.eqLogicAttr[data-l1key="name"]').val();
        }
        return 'acreexp_' + acreexpCleanKey(acreId, 'centrale') + '_watchdog';
    }

    function acreexpOpenLog(_logName) {
        var logName = acreexpInit(_logName, '');
        if (logName === '') {
            return;
        }
        window.open('index.php?v=d&p=log&logfile=' + encodeURIComponent(logName), '_blank');
    }

    function acreexpRefreshEqForm() {
        var type = acreexpCurrentType();
        var isController = type === 'centrale';
        var isSector = type === 'secteurs';
        $('.acreexp-controller-form').toggle(isController);
        $('.acreexp-child-form').toggle(!isController);
        $('.acreexp-controller-form .eqLogicAttr').prop('disabled', !isController);
        $(".acreexp-sector-form").toggle(isSector);
        $(".acreexp-sector-form .eqLogicAttr").prop("disabled", !isSector);
        $('.acreexp-child-form .eqLogicAttr').prop('disabled', isController);
        if (isController) {
            var typeField = $('.eqLogicAttr[data-l1key="configuration"][data-l2key="acre_type"]');
            if (typeField.val() === '') {
                typeField.val('centrale');
            }
        }
    }

    function acreexpControllerAjax(_action, _button, _successMessage) {
        var eqId = acreexpCurrentEqId();
        if (eqId === '') {
            acreexpAlert('warning', '{{Sauvegardez la centrale avant cette action}}');
            return;
        }
        var icon = _button.find('i');
        _button.addClass('disabled');
        icon.addClass('fa-spin');
        $.ajax({
            type: 'POST',
            url: 'plugins/acreexp/core/ajax/acreexp.ajax.php',
            data: { action: _action, eqLogic_id: eqId },
            dataType: 'json',
            success: function (_response) {
                if (_action === 'sync') {
                    acreexpAlert('success', acreexpSyncMessage(_response));
                    setTimeout(function () {
                        window.location.reload();
                    }, 900);
                    return;
                }
                acreexpAlert('success', _successMessage);
            },
            error: function (_request) {
                var message = '{{Action impossible}}';
                if (_request && _request.responseJSON && _request.responseJSON.message) {
                    message = _request.responseJSON.message;
                }
                acreexpAlert('danger', message);
            },
            complete: function () {
                _button.removeClass('disabled');
                icon.removeClass('fa-spin');
            }
        });
    }

    function acreexpSyncMessage(_response) {
        var payload = (_response && _response.result) ? _response.result : _response;
        var summary = payload && payload.summary ? payload.summary : {};
        if (!summary || typeof summary !== 'object') {
            return '{{Synchronisation terminée}}';
        }
        var parts = [];
        parts.push(acreexpInit(summary.equipments_expected, 0) + ' {{équipement(s)}}');
        parts.push(acreexpInit(summary.commands_expected, 0) + ' {{commande(s) vérifiée(s)}}');
        if (parseInt(acreexpInit(summary.controller_values_found, 0), 10) > 0) {
            parts.push(acreexpInit(summary.controller_values_synced, 0) + '/' + acreexpInit(summary.controller_values_found, 0) + ' {{info(s) centrale}}');
        }
        if (parseInt(acreexpInit(summary.equipments_created, 0), 10) > 0) {
            parts.push(acreexpInit(summary.equipments_created, 0) + ' {{équipement(s) ajouté(s)}}');
        }
        var createdCommands = parseInt(acreexpInit(summary.info_commands_created, 0), 10) + parseInt(acreexpInit(summary.action_commands_created, 0), 10);
        if (createdCommands > 0) {
            parts.push(createdCommands + ' {{commande(s) ajoutée(s)}}');
        }
        var removed = parseInt(acreexpInit(summary.removed_equipments, 0), 10)
            + parseInt(acreexpInit(summary.removed_commands, 0), 10)
            + parseInt(acreexpInit(summary.duplicate_equipments_removed, 0), 10)
            + parseInt(acreexpInit(summary.duplicate_commands_removed, 0), 10);
        if (removed > 0) {
            parts.push(removed + ' {{doublon(s)/absent(s) retiré(s)}}');
        }
        return '{{Synchronisation terminée}} : ' + parts.join(', ');
    }

    $('#table_cmd').off('addCmdToTable.acreexp').on('addCmdToTable.acreexp', function (_event, _cmd) {
        window.addCmdToTable(_cmd);
    });

    $(function () {
        if (typeof eqLogic_commands !== 'undefined') {
            var nativeArray = typeof Array.isArray === 'function' && Array.isArray(eqLogic_commands);
            var jqueryArray = typeof $.isArray === 'function' && $.isArray(eqLogic_commands);
            var commandListIsArray = nativeArray || jqueryArray;
            if (!commandListIsArray) {
                return;
            }
            for (var i = 0; i < eqLogic_commands.length; i++) {
                window.addCmdToTable(eqLogic_commands[i]);
            }
        }
    });

    $(document).off('click.acreexpSync', '.bt_syncAcreExp').on('click.acreexpSync', '.bt_syncAcreExp', function () {
        var syncButtons = $('.bt_syncAcreExp');
        if (syncButtons.hasClass('disabled')) {
            return;
        }
        syncButtons.addClass('disabled');
        syncButtons.find('i').addClass('fa-spin');
        $.ajax({
            type: 'POST',
            url: 'plugins/acreexp/core/ajax/acreexp.ajax.php',
            data: { action: 'sync' },
            dataType: 'json',
            success: function (_response) {
                acreexpAlert('success', acreexpSyncMessage(_response));
                setTimeout(function () {
                    window.location.reload();
                }, 900);
            },
            error: function (_request) {
                var message = '{{Synchronisation impossible}}';
                if (_request && _request.responseJSON && _request.responseJSON.message) {
                    message = _request.responseJSON.message;
                }
                acreexpAlert('danger', message);
            },
            complete: function () {
                syncButtons.removeClass('disabled');
                syncButtons.find('i').removeClass('fa-spin');
            }
        });
    });

    $(document).off('click.acreexpBack', '#bt_backToAcreExpList').on('click.acreexpBack', '#bt_backToAcreExpList', function (_event) {
        _event.preventDefault();
        acreexpBackToList();
    });

    $(document).off('click.acreexpReset', '#bt_resetAcreExp').on('click.acreexpReset', '#bt_resetAcreExp', function (_event) {
        _event.preventDefault();
        if (!confirm('{{Supprimer la centrale, les équipements et commandes ACRE SPC MQTT ?}}')) {
            return;
        }
        var button = $(this);
        var icon = button.find('i');
        button.addClass('disabled');
        icon.addClass('fa-spin');
        $.ajax({
            type: 'POST',
            url: 'plugins/acreexp/core/ajax/acreexp.ajax.php',
            data: { action: 'resetPluginData' },
            dataType: 'json',
            success: function (_response) {
                var summary = _response && _response.result && _response.result.summary ? _response.result.summary : {};
                acreexpAlert('success', '{{Reset terminé}} : ' + acreexpInit(summary.removed_equipments, 0) + ' {{équipement(s) supprimé(s)}}');
                setTimeout(function () {
                    window.location.reload();
                }, 900);
            },
            error: function (_request) {
                var message = '{{Reset impossible}}';
                if (_request && _request.responseJSON && _request.responseJSON.message) {
                    message = _request.responseJSON.message;
                }
                acreexpAlert('danger', message);
            },
            complete: function () {
                button.removeClass('disabled');
                icon.removeClass('fa-spin');
            }
        });
    });

    $(document).off('click.acreexpControllerSync', '#bt_syncAcreExpController').on('click.acreexpControllerSync', '#bt_syncAcreExpController', function (_event) {
        _event.preventDefault();
        acreexpControllerAjax('sync', $(this), '{{Synchronisation terminée}}');
    });

    $(document).off('click.acreexpControllerStart', '#bt_startAcreExpController').on('click.acreexpControllerStart', '#bt_startAcreExpController', function (_event) {
        _event.preventDefault();
        acreexpControllerAjax('startController', $(this), '{{Démon centrale démarré}}');
    });

    $(document).off('click.acreexpControllerStop', '#bt_stopAcreExpController').on('click.acreexpControllerStop', '#bt_stopAcreExpController', function (_event) {
        _event.preventDefault();
        acreexpControllerAjax('stopController', $(this), '{{Démon centrale arrêté}}');
    });

    $(document).off('click.acreexpOpenLog', '.acreexp-open-log').on('click.acreexpOpenLog', '.acreexp-open-log', function (_event) {
        _event.preventDefault();
        _event.stopPropagation();
        acreexpOpenLog($(this).attr('data-log'));
    });

    $(document).off('click.acreexpOpenCurrentLog', '.acreexp-open-current-log').on('click.acreexpOpenCurrentLog', '.acreexp-open-current-log', function (_event) {
        _event.preventDefault();
        acreexpOpenLog(acreexpCurrentControllerLogName());
    });

    $(document).off('click.acreexpRefreshForm', '.eqLogicDisplayCard,.eqLogicAction[data-action="add"]').on('click.acreexpRefreshForm', '.eqLogicDisplayCard,.eqLogicAction[data-action="add"]', function () {
        setTimeout(acreexpRefreshEqForm, 250);
        setTimeout(acreexpRefreshEqForm, 800);
    });

    $(document).off('change.acreexpType', '.eqLogicAttr[data-l1key="configuration"][data-l2key="acre_type"]').on('change.acreexpType', '.eqLogicAttr[data-l1key="configuration"][data-l2key="acre_type"]', acreexpRefreshEqForm);

    $(function () {
        acreexpRefreshEqForm();
    });
}());
