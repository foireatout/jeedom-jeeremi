<?php
require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
require_once dirname(__FILE__) . '/../class/JeeRemi.class.php';

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    if (!jeedom::apiAccess(init('apikey'), 'JeeRemi')) {
        http_response_code(401);
        echo json_encode(['state' => 'error', 'message' => 'Clé API invalide']);
        exit(1);
    }
}

$raw = file_get_contents($isCli ? 'php://stdin' : 'php://input');
$data = json_decode((string) $raw, true);
if (!is_array($data)) {
    if (!$isCli) {
        http_response_code(400);
    }
    echo json_encode(['state' => 'error', 'message' => 'JSON invalide']) . "\n";
    exit(1);
}

$action = (string) ($data['action'] ?? '');

try {
    switch ($action) {
        case 'remi_update':
            $obj = $data['object'] ?? null;
            if (!is_array($obj) or empty($obj['objectId'])) {
                echo json_encode(['state' => 'error', 'message' => 'Objet REMI manquant']) . "\n";
                exit(1);
            }
            $eq = JeeRemi::byLogicalId((string) $obj['objectId'], 'JeeRemi');
            if (is_object($eq) && $eq->getIsEnable()) {
                $eq->applyRemiInfo($obj, true);
            }
            echo json_encode(['state' => 'ok']) . "\n";
            break;

        case 'refresh_config':
            $force = !empty($data['forceRefresh']);
            $token = JeeRemi::getValidSessionToken($force);
            $remis = [];
            foreach (JeeRemi::byType('JeeRemi', true) as $eq) {
                $lid = trim((string) $eq->getLogicalId());
                if ($lid !== '') {
                    $remis[] = $lid;
                }
            }
            echo json_encode([
                'state' => 'ok',
                'token' => (string) $token,
                'remis' => $remis,
            ]) . "\n";
            break;

        default:
            if (!$isCli) {
                http_response_code(400);
            }
            echo json_encode(['state' => 'error', 'message' => 'Action inconnue']) . "\n";
            exit(1);
    }
} catch (Exception $e) {
    log::add('JeeRemi', 'error', 'Erreur handler jeeJeeRemi.php : ' . $e->getMessage());
    if (!$isCli) {
        http_response_code(500);
    }
    echo json_encode(['state' => 'error', 'message' => $e->getMessage()]) . "\n";
    exit(1);
}
