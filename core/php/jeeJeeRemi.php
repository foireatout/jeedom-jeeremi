<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit(1);
}

ob_start();

try {
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    require_once dirname(__FILE__) . '/../class/JeeRemi.class.php';

    $raw = (string) stream_get_contents(STDIN);
    $payload = json_decode($raw, true);
    if (!is_array($payload) || empty($payload['action'])) {
        ob_end_clean();
        echo json_encode(['state' => 'error', 'message' => 'Payload JSON invalide']);
        exit(0);
    }

    $action = (string) $payload['action'];

    if ($action === 'refresh_config') {
        if (!JeeRemi::hasCredentials()) {
            config::save('deamonAutoMode', 0, 'JeeRemi');
            message::add(
                'JeeRemi',
                __('Identifiants UrbanHello manquants : le démon temps réel a été arrêté. Renseignez vos identifiants dans la configuration du plugin.', __FILE__),
                __('Configuration du plugin JeeRemi', __FILE__),
                'jeeremi_auth_error'
            );
            ob_end_clean();
            echo json_encode(['state' => 'auth_error', 'message' => 'Identifiants non renseignés']);
            exit(0);
        }

        $force = !empty($payload['forceRefresh']);
        $token = JeeRemi::getValidSessionToken($force);

        if (!$token) {
            $lastErr = (string) JeeRemiApi::getLastError();
            if (preg_match('/(101|invalid username|invalid password|unauthorized|401)/i', $lastErr)) {
                config::save('deamonAutoMode', 0, 'JeeRemi');
                message::add(
                    'JeeRemi',
                    __('Identifiants UrbanHello invalides : le démon temps réel a été arrêté. Vérifiez votre mot de passe dans la configuration du plugin.', __FILE__),
                    __('Configuration du plugin JeeRemi', __FILE__),
                    'jeeremi_auth_error'
                );
                ob_end_clean();
                echo json_encode(['state' => 'auth_error', 'message' => $lastErr]);
                exit(0);
            }
            ob_end_clean();
            echo json_encode(['state' => 'error', 'message' => $lastErr]);
            exit(0);
        }

        message::removeAll('JeeRemi', 'jeeremi_auth_error');

        $remis = [];
        foreach (JeeRemi::byType('JeeRemi', true) as $eq) {
            $lid = trim((string) $eq->getLogicalId());
            if ($lid !== '') {
                $remis[] = $lid;
            }
        }

        ob_end_clean();
        echo json_encode([
            'state' => 'ok',
            'token' => $token,
            'remis' => $remis,
        ], JSON_UNESCAPED_UNICODE);
        exit(0);
    }

    if ($action === 'remi_update') {
        $obj = $payload['object'] ?? null;
        if (!is_array($obj) || empty($obj['objectId'])) {
            ob_end_clean();
            echo json_encode(['state' => 'error', 'message' => 'Objet REMI manquant']);
            exit(0);
        }

        $eq = eqLogic::byLogicalId((string) $obj['objectId'], 'JeeRemi');
        if (!is_object($eq) || !$eq->getIsEnable()) {
            ob_end_clean();
            echo json_encode(['state' => 'ignored']);
            exit(0);
        }

        $eq->applyRemiInfo($obj, true);
        ob_end_clean();
        echo json_encode(['state' => 'ok']);
        exit(0);
    }

    ob_end_clean();
    echo json_encode(['state' => 'error', 'message' => 'Action inconnue : ' . $action]);
    exit(0);
} catch (Throwable $e) {
    if (class_exists('log')) {
        log::add('JeeRemi', 'error', 'Erreur jeeJeeRemi.php : ' . $e->getMessage());
    }
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    echo json_encode(['state' => 'error', 'message' => $e->getMessage()]);
    exit(0);
}
