<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
?>
<form class="form-horizontal" id="jeeremi_config_form">
    <fieldset>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{Identifiant UrbanHello (Email)}}</label>
            <div class="col-sm-4">
                <input class="configKey form-control" data-l1key="username" id="jeeremi_cfg_username" type="text" autocomplete="username" placeholder="email@exemple.fr"/>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{Mot de passe UrbanHello}}</label>
            <div class="col-sm-4">
                <input class="configKey form-control" data-l1key="password" id="jeeremi_cfg_password" type="password" autocomplete="current-password"/>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{Actions}}</label>
            <div class="col-sm-8">
                <a class="btn btn-info" id="bt_testConnection"><i class="fas fa-plug"></i> {{Tester la connexion}}</a>
                <a class="btn btn-success" id="bt_saveAndSyncRemi"><i class="fas fa-check-circle"></i> {{Sauvegarder, synchroniser et lancer}}</a>
                <a class="btn btn-default" id="bt_dumpApiRemi" title="{{Diagnostic API dans le log JeeRemi}}"><i class="fas fa-bug"></i> {{Dump API}}</a>
            </div>
        </div>
    </fieldset>
</form>

<script>
(function() {
    var isBusy = false;

    function getCredentials() {
        return {
            username: ($('#jeeremi_cfg_username').val() || '').trim(),
            password: ($('#jeeremi_cfg_password').val() || '')
        };
    }

    function setBusy(state) {
        isBusy = state;
        $('#bt_testConnection, #bt_saveAndSyncRemi').toggleClass('disabled', state);
    }

    function refreshDaemonPanel() {
        if (typeof jeeP !== 'undefined' && typeof jeeP.printPluginDeamon === 'function') {
            jeeP.printPluginDeamon();
        } else if (typeof printPluginDeamon === 'function') {
            printPluginDeamon();
        }
    }

    $('#bt_testConnection').off('click.jeeremi').on('click.jeeremi', function() {
        if (isBusy) return;
        var creds = getCredentials();
        if (creds.username === '' || creds.password === '') {
            $('#div_alert').showAlert({message: '{{Veuillez renseigner l\'identifiant et le mot de passe UrbanHello.}}', level: 'warning'});
            return;
        }
        setBusy(true);
        $.ajax({
            type: 'POST',
            url: 'plugins/JeeRemi/core/ajax/JeeRemi.ajax.php',
            data: {
                action: 'testConnection',
                username: creds.username,
                password: creds.password
            },
            dataType: 'json',
            complete: function() {
                setBusy(false);
            },
            error: function(request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function(data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#div_alert').showAlert({message: data.result.message, level: 'success'});
            }
        });
    });

    $('#bt_saveAndSyncRemi').off('click.jeeremi').on('click.jeeremi', function() {
        if (isBusy) return;
        var creds = getCredentials();
        if (creds.username === '' || creds.password === '') {
            $('#div_alert').showAlert({message: '{{Veuillez renseigner l\'identifiant et le mot de passe UrbanHello.}}', level: 'warning'});
            return;
        }
        setBusy(true);
        $.ajax({
            type: 'POST',
            url: 'plugins/JeeRemi/core/ajax/JeeRemi.ajax.php',
            data: {
                action: 'saveAndSync',
                username: creds.username,
                password: creds.password
            },
            dataType: 'json',
            complete: function() {
                setBusy(false);
            },
            error: function(request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function(data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                window.modifyWithoutSave = false;
                $('#div_alert').showAlert({message: data.result.message, level: 'success'});
                refreshDaemonPanel();
            }
        });
    });

    $('#bt_dumpApiRemi').off('click.jeeremi').on('click.jeeremi', function() {
        $.ajax({
            type: 'POST',
            url: 'plugins/JeeRemi/core/ajax/JeeRemi.ajax.php',
            data: { action: 'dumpApi' },
            dataType: 'json',
            error: function(request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function(data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#div_alert').showAlert({message: data.result.message, level: 'info'});
            }
        });
    });
})();
</script>
