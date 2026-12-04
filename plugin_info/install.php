<?php
require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function JeeRemi_cleanup_legacy_python() {
    $venvDir = dirname(__FILE__) . '/../resources/python_venv';
    if (is_dir($venvDir)) {
        log::add('JeeRemi', 'info', 'Migration v1.3.0 : suppression de l\'ancien environnement Python (' . $venvDir . ')');
        @exec('rm -rf ' . escapeshellarg($venvDir) . ' >/dev/null 2>&1');
        if (is_dir($venvDir)) {
            @exec('sudo rm -rf ' . escapeshellarg($venvDir) . ' >/dev/null 2>&1');
        }
    }
}

function JeeRemi_install() {
    $u = trim((string) config::byKey('username', 'JeeRemi', ''));
    $p = (string) config::byKey('password', 'JeeRemi', '');
    if ($u === '' || $p === '') {
        config::save('deamonAutoMode', 0, 'JeeRemi');
    }

    message::add(
        'JeeRemi',
        __('JeeRemi v1.3.0 installé : renseignez vos identifiants UrbanHello puis cliquez sur "Sauvegarder, synchroniser et lancer", et vérifiez que le démon est bien démarré.', __FILE__),
        __('Configuration du plugin JeeRemi', __FILE__),
        'jeeremi_daemon_check'
    );
}

function JeeRemi_update() {
    JeeRemi_cleanup_legacy_python();

    $u = trim((string) config::byKey('username', 'JeeRemi', ''));
    $p = (string) config::byKey('password', 'JeeRemi', '');
    if ($u === '' || $p === '') {
        config::save('deamonAutoMode', 0, 'JeeRemi');
        $msg = __('JeeRemi v1.3.0 : renseignez vos identifiants UrbanHello dans la configuration du plugin puis cliquez sur "Sauvegarder, synchroniser et lancer" afin de démarrer le démon.', __FILE__);
    } else {
        // Migration transparente depuis la v1.2.4 : initialise lastAuthHash pour conserver le sessionToken existant
        if (config::byKey('lastAuthHash', 'JeeRemi', '') === '' && config::byKey('sessionToken', 'JeeRemi', '') !== '') {
            config::save('lastAuthHash', hash('sha256', $u . ':' . $p), 'JeeRemi');
        }
        $msg = __('Mise à jour JeeRemi v1.3.0 : pensez à ouvrir la configuration du plugin pour vérifier que le démon est bien démarré.', __FILE__);
    }

    require_once dirname(__FILE__) . '/../core/class/JeeRemi.class.php';
    foreach (eqLogic::byType('JeeRemi') as $eq) {
        if (method_exists($eq, 'createCommands')) {
            $eq->createCommands();
        }
        $eq->emptyCacheWidget();
    }

    message::add(
        'JeeRemi',
        $msg,
        __('Vérifier le démon dans la configuration du plugin', __FILE__),
        'jeeremi_daemon_check'
    );
}

function JeeRemi_remove() {
    if (class_exists('JeeRemi')) {
        JeeRemi::deamon_stop();
    }
    JeeRemi_cleanup_legacy_python();
    message::removeAll('JeeRemi');
}
