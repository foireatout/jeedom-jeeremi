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
}

function JeeRemi_update() {
    JeeRemi_cleanup_legacy_python();

    $u = trim((string) config::byKey('username', 'JeeRemi', ''));
    $p = (string) config::byKey('password', 'JeeRemi', '');
    if ($u === '' || $p === '') {
        config::save('deamonAutoMode', 0, 'JeeRemi');
    } else {
        // Migration transparente depuis la v1.2.4 : initialise lastAuthHash pour conserver le sessionToken existant
        if (config::byKey('lastAuthHash', 'JeeRemi', '') === '' && config::byKey('sessionToken', 'JeeRemi', '') !== '') {
            config::save('lastAuthHash', hash('sha256', $u . ':' . $p), 'JeeRemi');
        }
    }

    require_once dirname(__FILE__) . '/../core/class/JeeRemi.class.php';
    foreach (eqLogic::byType('JeeRemi') as $eq) {
        if (method_exists($eq, 'createCommands')) {
            $eq->createCommands();
        }
        $eq->emptyCacheWidget();
    }
}

function JeeRemi_remove() {
    if (class_exists('JeeRemi')) {
        JeeRemi::deamon_stop();
    }
    JeeRemi_cleanup_legacy_python();
}
