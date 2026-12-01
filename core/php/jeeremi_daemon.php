<?php
if (php_sapi_name() !== 'cli') {
    exit(1);
}

$options = getopt('', ['config:', 'pid:']);
$configFile = $options['config'] ?? '';
$pidFile    = $options['pid'] ?? '';

if ($configFile === '' || !file_exists($configFile)) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "][ERROR] Fichier de configuration démon introuvable.\n");
    exit(1);
}

$config = json_decode((string) file_get_contents($configFile), true);
if (!is_array($config)) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "][ERROR] Configuration démon invalide.\n");
    exit(1);
}

$logLevel = strtolower((string) ($config['logLevel'] ?? 'info'));

function dlog($level, $msg) {
    global $logLevel;
    if ($logLevel === 'none') {
        return;
    }
    $ranks = ['debug' => 1, 'info' => 2, 'warning' => 3, 'error' => 4];
    $curRank = $ranks[$logLevel] ?? 2;
    $msgRank = $ranks[strtolower($level)] ?? 2;
    if ($msgRank < $curRank) {
        return;
    }
    echo '[' . date('Y-m-d H:i:s') . '][' . strtoupper($level) . '] ' . $msg . "\n";
    fflush(STDOUT);
}

if ($pidFile !== '') {
    @mkdir(dirname($pidFile), 0775, true);
    file_put_contents($pidFile, (string) getmypid());
}

$running = true;
$currentSocket = null;

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
}
if (function_exists('pcntl_signal')) {
    $stopHandler = function () use (&$running, &$currentSocket) {
        dlog('info', 'Signal d\'arrêt reçu, fermeture du démon JeeRemi...');
        $running = false;
        if (is_resource($currentSocket)) {
            @fclose($currentSocket);
        }
    };
    pcntl_signal(SIGTERM, $stopHandler);
    pcntl_signal(SIGINT, $stopHandler);
}

register_shutdown_function(function () use ($pidFile) {
    if ($pidFile !== '' && file_exists($pidFile)) {
        $stored = trim((string) @file_get_contents($pidFile));
        if ($stored === (string) getmypid()) {
            @unlink($pidFile);
        }
    }
});

function postCallback(array $payload) {
    $handler = dirname(__FILE__) . '/jeeJeeRemi.php';
    if (!file_exists($handler)) {
        dlog('error', 'Script handler interne introuvable : ' . $handler);
        return false;
    }

    $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : '/usr/bin/php';
    $cmd = escapeshellcmd($phpBin) . ' ' . escapeshellarg($handler);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        dlog('error', 'Impossible de lancer le sous-processus PHP : ' . $cmd);
        return false;
    }

    fwrite($pipes[0], json_encode($payload, JSON_UNESCAPED_UNICODE));
    fclose($pipes[0]);

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($proc);
    $trimmedOut = trim($stdout);

    if ($exitCode !== 0) {
        dlog('error', 'Erreur handler Jeedom (exit ' . $exitCode . ') : ' . trim($stderr . ' ' . $trimmedOut));
        return false;
    }

    $decoded = json_decode($trimmedOut, true);
    if (!is_array($decoded)) {
        dlog('error', 'Réponse invalide handler Jeedom : ' . substr($trimmedOut, 0, 250));
        return false;
    }

    return $decoded;
}

function wsBuildFrame($payload, $opcode = 0x1) {
    $len = strlen($payload);
    $mask = random_bytes(4);
    $hdr = chr(0x80 | ($opcode & 0x0F));
    if ($len <= 125) {
        $hdr .= chr(0x80 | $len);
    } elseif ($len <= 65535) {
        $hdr .= chr(0x80 | 126) . pack('n', $len);
    } else {
        $hdr .= chr(0x80 | 127) . pack('J', $len);
    }
    $masked = '';
    for ($i = 0; $i < $len; $i++) {
        $masked .= $payload[$i] ^ $mask[$i % 4];
    }
    return $hdr . $mask . $masked;
}

function wsSend($fp, $payload, $opcode = 0x1) {
    if (!is_resource($fp)) {
        return false;
    }
    $frame = wsBuildFrame($payload, $opcode);
    $written = @fwrite($fp, $frame);
    return ($written !== false && $written === strlen($frame));
}

function readExact($fp, $length, &$running) {
    $buf = '';
    $deadline = microtime(true) + 10.0;
    while (strlen($buf) < $length && $running) {
        if (!is_resource($fp) || feof($fp)) {
            return false;
        }
        $chunk = @fread($fp, $length - strlen($buf));
        if ($chunk === false) {
            return false;
        }
        if ($chunk === '') {
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(20000);
            continue;
        }
        $buf .= $chunk;
    }
    return (strlen($buf) === $length) ? $buf : false;
}

function wsReadMessage($fp, &$running, $waitSeconds = 2) {
    $meta = stream_get_meta_data($fp);
    if (($meta['unread_bytes'] ?? 0) === 0) {
        $read = [$fp];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, $waitSeconds, 0);
        if ($ready === false) {
            return ['type' => 'eof'];
        }
        if ($ready === 0) {
            return ['type' => 'timeout'];
        }
    }

    $fullPayload = '';

    while ($running) {
        $hdr = readExact($fp, 2, $running);
        if ($hdr === false) {
            return ['type' => 'eof'];
        }

        $b1 = ord($hdr[0]);
        $b2 = ord($hdr[1]);
        $fin = (($b1 & 0x80) !== 0);
        $opcode = ($b1 & 0x0F);
        $masked = (($b2 & 0x80) !== 0);
        $len = ($b2 & 0x7F);

        if ($len === 126) {
            $ext = readExact($fp, 2, $running);
            if ($ext === false) {
                return ['type' => 'eof'];
            }
            $len = unpack('n', $ext)[1];
        } elseif ($len === 127) {
            $ext = readExact($fp, 8, $running);
            if ($ext === false) {
                return ['type' => 'eof'];
            }
            $len = unpack('J', $ext)[1];
        }

        $maskKey = '';
        if ($masked) {
            $maskKey = readExact($fp, 4, $running);
            if ($maskKey === false) {
                return ['type' => 'eof'];
            }
        }

        $payload = '';
        if ($len > 0) {
            $payload = readExact($fp, $len, $running);
            if ($payload === false) {
                return ['type' => 'eof'];
            }
            if ($masked) {
                for ($i = 0; $i < $len; $i++) {
                    $payload[$i] = $payload[$i] ^ $maskKey[$i % 4];
                }
            }
        }

        if ($opcode === 0x9) {
            wsSend($fp, $payload, 0xA);
            return ['type' => 'ping'];
        }
        if ($opcode === 0xA) {
            return ['type' => 'pong'];
        }
        if ($opcode === 0x8) {
            return ['type' => 'close'];
        }

        $fullPayload .= $payload;

        if ($fin) {
            return ['type' => 'text', 'payload' => $fullPayload];
        }
    }

    return ['type' => 'eof'];
}

function wsConnect($host, $path) {
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'SNI_enabled'      => true,
            'peer_name'        => $host,
        ],
    ]);

    $fp = @stream_socket_client("tls://{$host}:443", $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        dlog('warning', "Endpoint UrbanHello ({$host}:443) injoignable ({$errno}: {$errstr}) — serveur distant indisponible.");
        return false;
    }

    stream_set_timeout($fp, 12);
    $key = base64_encode(random_bytes(16));
    $req = "GET {$path} HTTP/1.1\r\n"
         . "Host: {$host}\r\n"
         . "Upgrade: websocket\r\n"
         . "Connection: Upgrade\r\n"
         . "Sec-WebSocket-Key: {$key}\r\n"
         . "Sec-WebSocket-Version: 13\r\n"
         . "User-Agent: JeeRemi-Daemon/1.6\r\n\r\n";

    if (@fwrite($fp, $req) === false) {
        dlog('warning', "Endpoint UrbanHello ({$host}) : échec d'envoi de la requête d'ouverture WebSocket.");
        @fclose($fp);
        return false;
    }

    $statusLine = @fgets($fp);
    if ($statusLine === false) {
        dlog('warning', "Endpoint UrbanHello (wss://{$host}{$path}) en timeout (> 12s) — surcharge côté serveur UrbanHello.");
        @fclose($fp);
        return false;
    }
    if (strpos($statusLine, '101') === false) {
        dlog('warning', "Endpoint UrbanHello (wss://{$host}{$path}) a refusé le handshake : " . trim((string) $statusLine));
        @fclose($fp);
        return false;
    }

    while (($line = @fgets($fp)) !== false) {
        if ($line === "\r\n" || $line === "\n") {
            break;
        }
    }

    stream_set_timeout($fp, 5);
    return $fp;
}

function checkMaxDowntime(&$disconnectedSince, $maxDowntimeSeconds) {
    if ($disconnectedSince === null) {
        $disconnectedSince = time();
    }
    $downtime = time() - $disconnectedSince;
    if ($downtime >= $maxDowntimeSeconds) {
        dlog('error', "Connexion WebSocket UrbanHello perdue depuis plus d'une heure ({$downtime}s) sans reconnexion possible. Arrêt du démon (Jeedom tentera de le relancer).");
        exit(1);
    }
}

function sleepWithDowntimeCap($seconds, &$running, &$disconnectedSince, $maxDowntimeSeconds) {
    checkMaxDowntime($disconnectedSince, $maxDowntimeSeconds);
    $remaining = $maxDowntimeSeconds - (time() - $disconnectedSince);
    $actualWait = max(1, min((int) $seconds, $remaining));
    for ($s = 0; $s < $actualWait && $running; $s++) {
        sleep(1);
    }
    if ($running) {
        checkMaxDowntime($disconnectedSince, $maxDowntimeSeconds);
    }
}

dlog('info', 'Démarrage du démon LiveQuery JeeRemi (PID ' . getmypid() . ')');

$host  = $config['wsHost'] ?? 'remi2.urbanhello.com';
$path  = $config['wsPath'] ?? '/parse';
$appId = $config['appId'] ?? 'jf1a0bADt5fq';
$token = (string) ($config['token'] ?? '');
$remis = is_array($config['remis'] ?? null) ? $config['remis'] : [];

$backoff = 30;
$forceTokenRefresh = false;
$maxDowntimeSeconds = 3600; // 1 heure max sans connexion WSS active avant arrêt du démon
$disconnectedSince = time();

while ($running) {
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }

    if ($token === '' || empty($remis) || $forceTokenRefresh) {
        $ref = postCallback([
            'action'       => 'refresh_config',
            'forceRefresh' => $forceTokenRefresh,
        ]);
        if (is_array($ref)) {
            if (($ref['state'] ?? '') === 'auth_error') {
                dlog('error', 'Identifiants UrbanHello invalides ou manquants : arrêt définitif du démon.');
                exit(2);
            }
            if (($ref['state'] ?? '') === 'ok') {
                $token = (string) ($ref['token'] ?? '');
                $remis = is_array($ref['remis'] ?? null) ? $ref['remis'] : [];
                $forceTokenRefresh = false;
                if (empty($remis)) {
                    dlog('warning', 'Aucun équipement REMI actif à surveiller : arrêt du démon.');
                    exit(0);
                }
            }
        }
    }

    if ($token === '' || empty($remis)) {
        dlog('warning', "Session ou équipements REMI absents, nouvelle tentative dans {$backoff}s...");
        sleepWithDowntimeCap($backoff, $running, $disconnectedSince, $maxDowntimeSeconds);
        $backoff = min(300, $backoff * 2);
        continue;
    }

    dlog('info', "Connexion à l'endpoint LiveQuery UrbanHello (wss://{$host}{$path}) pour " . count($remis) . ' REMI...');
    $fp = wsConnect($host, $path);
    if ($fp === false) {
        $wait = $backoff + random_int(0, 5);
        dlog('info', "Endpoint UrbanHello indisponible, nouvelle tentative dans {$wait}s (le cron15 assure le repli)...");
        sleepWithDowntimeCap($wait, $running, $disconnectedSince, $maxDowntimeSeconds);
        $backoff = min(300, $backoff * 2);
        continue;
    }
    $currentSocket = $fp;

    $connectOk = wsSend($fp, json_encode([
        'op'            => 'connect',
        'applicationId' => $appId,
        'sessionToken'  => $token,
    ]));

    if (!$connectOk) {
        @fclose($fp);
        $currentSocket = null;
        sleepWithDowntimeCap($backoff, $running, $disconnectedSince, $maxDowntimeSeconds);
        $backoff = min(300, $backoff * 2);
        continue;
    }

    $connectedAt = time();
    $lastActivity = time();
    $clientPingSent = false;
    $subscribed = false;

    while ($running) {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }

        $frame = wsReadMessage($fp, $running, 2);

        if ($frame['type'] === 'eof' || $frame['type'] === 'close') {
            dlog('warning', "Connexion fermée par l'endpoint UrbanHello ({$frame['type']}), reconnexion prévue...");
            break;
        }

        if ($frame['type'] === 'ping' || $frame['type'] === 'pong') {
            $lastActivity = time();
            $clientPingSent = false;
            dlog('debug', 'Heartbeat WebSocket (' . $frame['type'] . ')');
            continue;
        }

        if ($frame['type'] === 'timeout') {
            $idle = time() - $lastActivity;
            if ($idle >= 50 && !$clientPingSent) {
                dlog('debug', "Silence de l'endpoint UrbanHello depuis 50s, envoi PING de contrôle...");
                if (!wsSend($fp, 'jeeremi', 0x9)) {
                    break;
                }
                $clientPingSent = true;
            } elseif ($idle >= 75) {
                dlog('warning', "Endpoint UrbanHello (wss://{$host}{$path}) ne répond plus depuis 75s — coupure et reconnexion...");
                break;
            }
            continue;
        }

        $lastActivity = time();
        $clientPingSent = false;
        $msg = json_decode((string) ($frame['payload'] ?? ''), true);
        if (!is_array($msg)) {
            continue;
        }

        $op = (string) ($msg['op'] ?? '');

        if ($op === 'connected') {
            dlog('info', 'Connecté à Parse LiveQuery (clientId=' . ($msg['clientId'] ?? '?') . '). Abonnement aux REMI...');
            $reqId = 1;
            foreach ($remis as $remiId) {
                wsSend($fp, json_encode([
                    'op'           => 'subscribe',
                    'requestId'    => $reqId,
                    'query'        => [
                        'className' => 'Remi',
                        'where'     => ['objectId' => $remiId],
                    ],
                    'sessionToken' => $token,
                ]));
                $reqId++;
            }
            continue;
        }

        if ($op === 'subscribed') {
            $subscribed = true;
            $disconnectedSince = null;
            dlog('info', 'Abonnement LiveQuery actif (requestId=' . ($msg['requestId'] ?? '?') . ').');
            continue;
        }

        if ($op === 'update' || $op === 'enter') {
            $obj = $msg['object'] ?? null;
            if (is_array($obj) && !empty($obj['objectId'])) {
                dlog('debug', 'Événement LiveQuery ' . $op . ' reçu pour REMI ' . $obj['objectId']);
                postCallback([
                    'action' => 'remi_update',
                    'object' => $obj,
                ]);
            }
            continue;
        }

        if ($op === 'error') {
            $errCode = (int) ($msg['code'] ?? 0);
            $errMsg  = (string) ($msg['error'] ?? json_encode($msg));
            dlog('error', 'Erreur Parse LiveQuery (code ' . $errCode . ') : ' . $errMsg);
            if ($errCode === 209 || $errCode === 101 || stripos($errMsg, 'session') !== false) {
                $forceTokenRefresh = true;
                break;
            }
        }
    }

    if (is_resource($fp)) {
        @fclose($fp);
    }
    $currentSocket = null;

    if (!$running) {
        break;
    }

    if ($disconnectedSince === null) {
        $disconnectedSince = time();
    }

    if ($subscribed && (time() - $connectedAt) >= 60) {
        $backoff = 30;
    } else {
        $backoff = min(300, $backoff * 2);
    }

    checkMaxDowntime($disconnectedSince, $maxDowntimeSeconds);

    $ref = postCallback([
        'action'       => 'refresh_config',
        'forceRefresh' => $forceTokenRefresh,
    ]);
    if (is_array($ref)) {
        if (($ref['state'] ?? '') === 'auth_error') {
            dlog('error', 'Identifiants UrbanHello invalides ou manquants : arrêt définitif du démon.');
            exit(2);
        }
        if (($ref['state'] ?? '') === 'ok') {
            $token = (string) ($ref['token'] ?? $token);
            if (is_array($ref['remis'] ?? null)) {
                $remis = $ref['remis'];
            }
            $forceTokenRefresh = false;
            if (empty($remis)) {
                dlog('warning', 'Aucun équipement REMI actif à surveiller : arrêt du démon.');
                exit(0);
            }
        }
    }

    $wait = $backoff + random_int(0, 5);
    dlog('info', "Reconnexion LiveQuery dans {$wait}s...");
    sleepWithDowntimeCap($wait, $running, $disconnectedSince, $maxDowntimeSeconds);
}

dlog('info', 'Arrêt propre du démon JeeRemi.');
exit(0);
