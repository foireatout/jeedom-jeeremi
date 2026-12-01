<?php
try {
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }

    require_once dirname(__FILE__) . '/../class/JeeRemi.class.php';
    ajax::init();

    $action = init('action');

    if ($action === 'testConnection') {
        $res = JeeRemi::testConnection(init('username', null), init('password', null));
        ajax::success([
            'message'   => sprintf(__('Connexion UrbanHello réussie (%d REMI associé(s)).', __FILE__), $res['remiCount']),
            'remiCount' => $res['remiCount'],
        ]);
    }

    if ($action === 'saveAndSync') {
        $u = trim((string) init('username', config::byKey('username', 'JeeRemi', '')));
        $p = (string) init('password', config::byKey('password', 'JeeRemi', ''));

        $testRes = JeeRemi::testConnection($u, $p);

        config::save('username', $u, 'JeeRemi');
        config::save('password', $p, 'JeeRemi');
        config::save('sessionToken', $testRes['sessionToken'], 'JeeRemi');
        config::save('userId', $testRes['userId'], 'JeeRemi');
        config::save('lastAuthHash', hash('sha256', $u . ':' . $p), 'JeeRemi');

        $count = JeeRemi::syncRemi(false);

        config::save('deamonAutoMode', 1, 'JeeRemi');
        $daemonStarted = JeeRemi::deamon_start();

        ajax::success([
            'message'       => sprintf(
                __('Configuration sauvegardée, %d REMI synchronisé(s) et démon %s.', __FILE__),
                $count,
                $daemonStarted ? __('démarré', __FILE__) : __('en attente de reconnexion', __FILE__)
            ),
            'remiCount'     => $count,
            'daemonStarted' => $daemonStarted,
        ]);
    }

    if ($action === 'syncRemi') {
        $count = JeeRemi::syncRemi(true);
        ajax::success([
            'message'   => sprintf(__('Synchronisation réussie (%d REMI).', __FILE__), $count),
            'remiCount' => $count,
        ]);
    }

    if ($action === 'refreshRemi') {
        $eqId = init('id', init('eqLogic_id', ''));
        $eq = JeeRemi::byId($eqId);
        if (!is_object($eq)) {
            throw new Exception(__('Équipement REMI introuvable : ', __FILE__) . $eqId);
        }
        $ok = $eq->updateInfos(true);
        if (!$ok) {
            throw new Exception(__('Échec du rafraîchissement du REMI : ', __FILE__) . JeeRemiApi::getLastError());
        }
        ajax::success([
            'message' => __('REMI rafraîchi avec succès.', __FILE__),
            'visual'  => $eq->getVisualState(),
        ]);
    }

    if ($action === 'dumpApi' || $action === 'dumpRemi') {
        $eqId = init('id', init('eqLogic_id', ''));
        $eq = ($eqId !== '') ? JeeRemi::byId($eqId) : (JeeRemi::byType('JeeRemi')[0] ?? null);
        if (!is_object($eq)) {
            throw new Exception(__('Aucun équipement REMI trouvé.', __FILE__));
        }
        $eq->dumpApiToLog();
        ajax::success(['message' => __('Dump API écrit dans le log JeeRemi.', __FILE__)]);
    }

    throw new Exception(__('Aucune méthode correspondante à : ', __FILE__) . $action);
} catch (Exception $e) {
    ajax::error(displayException($e), $e->getCode());
}
