<?php
require_once dirname(__FILE__) . '/JeeRemiCmd.class.php';
require_once dirname(__FILE__) . '/../api/urbanhello_api_wrapper.php';

class JeeRemi extends eqLogic {

    const MUSIC_MODES = [
        0 => 'Normal',
        1 => 'Piste unique',
        2 => 'Répéter la piste',
        3 => 'Répéter la playlist',
    ];

    const COLOR_MAP = [
        'blue'   => [62, 177, 200],
        'pink'   => [255, 115, 120],
        'yellow' => [254, 219, 0],
        'grey'   => [205, 205, 205],
    ];

    const DEFAULT_FACE_LABELS = [
        'awakeFace'     => 'Visage éveillé',
        'sleepyFace'    => 'Visage endormi',
        'semiAwakeFace' => 'Visage semi-ouvert',
        'blankFace'     => 'Visage blanc',
        'smilyFace'     => 'Visage Smiley',
    ];

    const FACE_NUM_MAP = [
        'awakeFace'     => 1,
        'sleepyFace'    => 2,
        'semiAwakeFace' => 3,
        'blankFace'     => 4,
        'smilyFace'     => 5,
    ];

    public function postSave() {
        $this->emptyCacheWidget();
    }

    public function postRemove() {
        $info = self::deamon_info();
        if (($info['state'] ?? '') === 'ok') {
            if (($info['launchable'] ?? '') === 'ok') {
                self::deamon_start();
            } else {
                self::deamon_stop();
            }
        }
    }

    public static function postConfig_username($value) {
        if (trim((string) $value) === '') {
            config::save('deamonAutoMode', 0, 'JeeRemi');
            self::deamon_stop();
        }
    }

    public static function postConfig_password($value) {
        if ((string) $value === '') {
            config::save('deamonAutoMode', 0, 'JeeRemi');
            self::deamon_stop();
        }
    }

    /* =========================================================================
       GESTION DU DÉMON TEMPS RÉEL (Parse LiveQuery 100% PHP)
       ========================================================================= */

    private static function getDaemonPidFile() {
        return jeedom::getTmpFolder('JeeRemi') . '/deamon.pid';
    }

    private static function getDaemonConfigFile() {
        return jeedom::getTmpFolder('JeeRemi') . '/daemon_config.json';
    }

    private static function isPidAlive($pid) {
        $pid = (int) $pid;
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_getsid')) {
            return (@posix_getsid($pid) !== false);
        }
        return file_exists('/proc/' . $pid);
    }

    public static function hasCredentials() {
        $username = trim((string) config::byKey('username', 'JeeRemi', ''));
        $password = (string) config::byKey('password', 'JeeRemi', '');
        return ($username !== '' && $password !== '');
    }

    public static function deamon_info() {
        $return = [
            'log'                => 'JeeRemi_daemon',
            'state'              => 'nok',
            'launchable'         => 'ok',
            'launchable_message' => '',
        ];

        $pidFile = self::getDaemonPidFile();
        if (file_exists($pidFile)) {
            $pid = (int) trim((string) @file_get_contents($pidFile));
            if (self::isPidAlive($pid)) {
                $return['state'] = 'ok';
            } else {
                @unlink($pidFile);
            }
        }

        if (!self::hasCredentials()) {
            $return['launchable'] = 'nok';
            $return['launchable_message'] = __('Veuillez renseigner l\'identifiant et le mot de passe UrbanHello.', __FILE__);
            return $return;
        }

        $activeRemis = self::byType('JeeRemi', true);
        if (count($activeRemis) === 0) {
            $return['launchable'] = 'nok';
            $return['launchable_message'] = __('Aucun équipement REMI actif. Cliquez sur "Sauvegarder, synchroniser et lancer".', __FILE__);
            return $return;
        }

        return $return;
    }

    public static function deamon_start() {
        if (!self::hasCredentials()) {
            throw new Exception(__('Impossible de démarrer le démon : identifiant et mot de passe UrbanHello requis.', __FILE__));
        }

        self::deamon_stop();

        $deamonInfo = self::deamon_info();
        if (($deamonInfo['launchable'] ?? 'nok') !== 'ok') {
            throw new Exception('Démon JeeRemi non lançable : ' . ($deamonInfo['launchable_message'] ?? ''));
        }

        $token = self::getValidSessionToken(false);
        if (!$token) {
            throw new Exception('Impossible d\'obtenir un sessionToken UrbanHello pour démarrer le démon.');
        }

        $remis = [];
        foreach (self::byType('JeeRemi', true) as $eq) {
            $lid = trim((string) $eq->getLogicalId());
            if ($lid !== '') {
                $remis[] = $lid;
            }
        }
        if (empty($remis)) {
            throw new Exception('Aucun REMI actif à surveiller.');
        }

        $tmpDir = jeedom::getTmpFolder('JeeRemi');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }

        $pidFile = self::getDaemonPidFile();
        $cfgFile = self::getDaemonConfigFile();

        $logLevel = log::convertLogLevel(log::getLogLevel('JeeRemi'));
        $daemonConfig = [
            'wsHost'   => 'remi2.urbanhello.com',
            'wsPath'   => '/parse',
            'appId'    => JeeRemiApi::PARSE_APP_ID,
            'token'    => $token,
            'remis'    => $remis,
            'logLevel' => $logLevel,
        ];

        file_put_contents($cfgFile, json_encode($daemonConfig, JSON_UNESCAPED_UNICODE));
        @chmod($cfgFile, 0600);

        $script = realpath(dirname(__FILE__) . '/../php/jeeremi_daemon.php');
        if (!$script || !file_exists($script)) {
            throw new Exception('Script démon core/php/jeeremi_daemon.php introuvable.');
        }

        $phpBin = '/usr/bin/php';
        if (!is_executable($phpBin)) {
            $phpBin = 'php';
        }

        $cmd = escapeshellcmd($phpBin)
             . ' ' . escapeshellarg($script)
             . ' --config=' . escapeshellarg($cfgFile)
             . ' --pid=' . escapeshellarg($pidFile);

        log::add('JeeRemi', 'info', 'Lancement du démon LiveQuery JeeRemi...');
        exec($cmd . ' >> ' . log::getPathToLog('JeeRemi_daemon') . ' 2>&1 &');

        for ($i = 0; $i < 20; $i++) {
            $info = self::deamon_info();
            if ($info['state'] === 'ok') {
                message::removeAll('JeeRemi', 'jeeremi_daemon_check');
                return true;
            }
            usleep(500000);
        }

        log::add('JeeRemi', 'error', 'Impossible de démarrer le démon JeeRemi (voir log JeeRemi_daemon).');
        return false;
    }

    public static function deamon_stop() {
        $pidFile = self::getDaemonPidFile();
        $cfgFile = self::getDaemonConfigFile();
        $sigTerm = defined('SIGTERM') ? SIGTERM : 15;
        $sigKill = defined('SIGKILL') ? SIGKILL : 9;

        if (file_exists($pidFile)) {
            $pid = (int) trim((string) @file_get_contents($pidFile));
            if (self::isPidAlive($pid)) {
                log::add('JeeRemi', 'info', 'Arrêt du démon JeeRemi (PID ' . $pid . ')...');
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, $sigTerm);
                } else {
                    @exec('kill -15 ' . $pid . ' >/dev/null 2>&1');
                }
                for ($i = 0; $i < 15; $i++) {
                    if (!self::isPidAlive($pid)) {
                        break;
                    }
                    usleep(200000);
                }
                if (self::isPidAlive($pid)) {
                    if (function_exists('posix_kill')) {
                        @posix_kill($pid, $sigKill);
                    } else {
                        @exec('kill -9 ' . $pid . ' >/dev/null 2>&1');
                    }
                }
            }
            @unlink($pidFile);
        }

        @exec("pkill -f 'jeeremi_daemon.php' >/dev/null 2>&1");

        if (file_exists($cfgFile)) {
            @unlink($cfgFile);
        }
    }

    /* =========================================================================
       SESSION, TEST DE CONNEXION & APPELS API
       ========================================================================= */

    public static function getValidSessionToken($forceRefresh = false) {
        $username = trim((string) config::byKey('username', 'JeeRemi', ''));
        $password = (string) config::byKey('password', 'JeeRemi', '');
        if ($username === '' || $password === '') {
            log::add('JeeRemi', 'warning', 'Identifiants UrbanHello non configurés.');
            return null;
        }

        $credHash     = hash('sha256', $username . ':' . $password);
        $savedHash    = (string) config::byKey('lastAuthHash', 'JeeRemi', '');
        $sessionToken = (string) config::byKey('sessionToken', 'JeeRemi', '');
        $userId       = (string) config::byKey('userId', 'JeeRemi', '');

        $credentialsChanged = ($savedHash !== '' && !hash_equals($savedHash, $credHash));

        if ($sessionToken !== '' && $userId !== '' && !$forceRefresh && !$credentialsChanged) {
            if ($savedHash === '') {
                config::save('lastAuthHash', $credHash, 'JeeRemi');
            }
            return $sessionToken;
        }

        log::add('JeeRemi', 'info', 'Authentification Parse UrbanHello...');
        $login = JeeRemiApi::login($username, $password);
        if (is_array($login) && !empty($login['sessionToken'])) {
            config::save('sessionToken', $login['sessionToken'], 'JeeRemi');
            config::save('lastAuthHash', $credHash, 'JeeRemi');
            if (!empty($login['objectId'])) {
                config::save('userId', $login['objectId'], 'JeeRemi');
            }
            return $login['sessionToken'];
        }

        log::add('JeeRemi', 'warning', 'Échec d\'authentification UrbanHello : ' . JeeRemiApi::getLastError());
        return null;
    }

    public static function testConnection($username = null, $password = null) {
        $savedUser = trim((string) config::byKey('username', 'JeeRemi', ''));
        $savedPass = (string) config::byKey('password', 'JeeRemi', '');
        $u = ($username !== null) ? trim((string) $username) : $savedUser;
        $p = ($password !== null) ? (string) $password : $savedPass;

        if ($u === '' || $p === '') {
            throw new Exception(__('Veuillez renseigner l\'identifiant et le mot de passe UrbanHello.', __FILE__));
        }

        if ($u === $savedUser && $p === $savedPass) {
            $token = self::getValidSessionToken(false);
            if (!$token) {
                throw new Exception(__('Échec de connexion à UrbanHello : ', __FILE__) . JeeRemiApi::getLastError());
            }
            $userId = (string) config::byKey('userId', 'JeeRemi', '');
            $userInfo = JeeRemiApi::userInfo($token, $userId);
            if ($userInfo === false && JeeRemiApi::isSessionInvalid()) {
                $token = self::getValidSessionToken(true);
                if (!$token) {
                    throw new Exception(__('Échec de reconnexion à UrbanHello : ', __FILE__) . JeeRemiApi::getLastError());
                }
                $userId = (string) config::byKey('userId', 'JeeRemi', '');
                $userInfo = JeeRemiApi::userInfo($token, $userId);
            }
        } else {
            $login = JeeRemiApi::login($u, $p);
            if (!is_array($login) || empty($login['sessionToken']) || empty($login['objectId'])) {
                throw new Exception(__('Échec d\'authentification UrbanHello : ', __FILE__) . JeeRemiApi::getLastError());
            }
            $token = (string) $login['sessionToken'];
            $userId = (string) $login['objectId'];
            $userInfo = JeeRemiApi::userInfo($token, $userId);
        }

        if (!is_array($userInfo)) {
            throw new Exception(__('Serveur UrbanHello indisponible ou erreur API : ', __FILE__) . JeeRemiApi::getLastError());
        }

        $remiCount = (isset($userInfo['remis']) && is_array($userInfo['remis'])) ? count($userInfo['remis']) : 0;
        return [
            'userId'       => $userId,
            'sessionToken' => $token,
            'remiCount'    => $remiCount,
        ];
    }

    public static function callApi(callable $callback) {
        $token = self::getValidSessionToken(false);
        if (!$token) {
            return false;
        }

        $result = $callback($token);
        if ($result === false && JeeRemiApi::isSessionInvalid()) {
            log::add('JeeRemi', 'info', 'Session Parse expirée, reconnexion automatique...');
            $token = self::getValidSessionToken(true);
            if (!$token) {
                return false;
            }
            $result = $callback($token);
        }

        return $result;
    }

    private static function getStoredDynamicFaces() {
        $stored = config::byKey('dynamicFaces', 'JeeRemi', []);
        if (is_string($stored) && $stored !== '') {
            $decoded = json_decode($stored, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($stored) ? $stored : [];
    }

    public static function getFaceMap() {
        $map = JeeRemiApi::$DEFAULT_FACE_MAP;
        foreach (self::getStoredDynamicFaces() as $key => $info) {
            if (!empty($info['id'])) {
                $map[$key] = $info['id'];
            }
        }
        return $map;
    }

    public static function getFaceListValue() {
        $faceMap = self::getFaceMap();
        $items = [];

        foreach (self::DEFAULT_FACE_LABELS as $key => $label) {
            if (isset($faceMap[$key])) {
                $items[$key] = $key . '|' . $label;
            }
        }

        foreach (self::getStoredDynamicFaces() as $key => $info) {
            if (!isset($items[$key]) && !empty($info['id']) && !empty($info['label'])) {
                $items[$key] = $key . '|' . $info['label'];
            }
        }
        return implode(';', array_values($items));
    }

    public static function syncFaces() {
        $faces = self::callApi(function ($token) {
            return JeeRemiApi::listFaces($token);
        });
        if (!is_array($faces)) {
            return;
        }

        $defaultInv = array_flip(JeeRemiApi::$DEFAULT_FACE_MAP);
        $dynamic = [];
        foreach ($faces as $face) {
            $oid = $face['objectId'] ?? '';
            if ($oid === '') {
                continue;
            }
            if (isset($defaultInv[$oid])) {
                continue;
            }
            $rawName = trim((string) ($face['name'] ?? $face['label'] ?? $face['face_name'] ?? ''));

            if (stripos($rawName, 'smil') !== false) {
                $key = 'smilyFace';
                $label = 'Visage Smiley';
            } else {
                $key = ($rawName !== '') ? preg_replace('/[^A-Za-z0-9_]/', '', $rawName) : ('face_' . $oid);
                if ($key === '') {
                    $key = 'face_' . $oid;
                }
                $label = ($rawName !== '') ? $rawName : ('Visage ' . $oid);
            }

            $dynamic[$key] = ['id' => $oid, 'label' => $label];
        }

        config::save('dynamicFaces', $dynamic, 'JeeRemi');
    }

    public function syncFaceFromApi() {
        $id = $this->getLogicalId();
        if ($id === '') {
            return false;
        }

        $info = self::callApi(function ($token) use ($id) {
            return JeeRemiApi::remiInfo($token, $id);
        });
        if (!is_array($info)) {
            return false;
        }

        $faceMapInv = array_flip(self::getFaceMap());
        $faceId = $info['face']['objectId'] ?? null;
        if (empty($faceId)) {
            return false;
        }

        $actualFace = $faceMapInv[$faceId] ?? $faceId;
        $this->checkAndUpdateCmd('face', $actualFace);
        $this->checkAndUpdateCmd('Visage_num', self::FACE_NUM_MAP[$actualFace] ?? 0);
        $this->checkAndUpdateCmd('last_update', date('d-m-Y H:i:s'));
        $this->setCache('last_sync_ts', time());

        return $actualFace;
    }

    private static function parseDataBundle($raw) {
        $metrics = [];
        if (!is_string($raw) || trim($raw) === '') {
            return $metrics;
        }
        foreach (preg_split('/\s+/', trim($raw)) as $token) {
            if (strpos($token, ':') === false) {
                continue;
            }
            list($k, $v) = explode(':', $token, 2);
            $k = trim($k);
            $v = trim($v);
            if ($k !== '' && is_numeric($v)) {
                $metrics[$k] = (int) $v;
            }
        }
        return $metrics;
    }

    public static function syncRemi($restartDaemon = true) {
        log::add('JeeRemi', 'info', 'Synchronisation des réveils REMI...');

        $userInfo = self::callApi(function ($token) {
            $userId = config::byKey('userId', 'JeeRemi', '');
            if ($userId === '') {
                return false;
            }
            return JeeRemiApi::userInfo($token, $userId);
        });

        if (!is_array($userInfo) || empty($userInfo['remis']) || !is_array($userInfo['remis'])) {
            throw new Exception('Impossible de récupérer la liste des REMI : ' . JeeRemiApi::getLastError());
        }

        self::syncFaces();

        $count = 0;
        foreach ($userInfo['remis'] as $remi) {
            $remiId = (is_array($remi) && isset($remi['objectId'])) ? $remi['objectId'] : (string) $remi;
            if ($remiId === '') {
                continue;
            }

            $eq = eqLogic::byLogicalId($remiId, 'JeeRemi');
            $isNew = false;
            if (!is_object($eq)) {
                $isNew = true;
                $eq = new JeeRemi();
                $eq->setEqType_name('JeeRemi');
                $eq->setLogicalId($remiId);
                $eq->setName('REMI ' . $remiId);
                $eq->setIsEnable(1);
                $eq->setIsVisible(1);
                $eq->setConfiguration('usePluginWidget', 1);
                $eq->save();
            }

            $eq->cleanupObsoleteCommands();
            $eq->createCommands();
            $eq->updateInfos(true);
            $eq->emptyCacheWidget();

            if ($isNew) {
                $nomCmd = $eq->getCmd('info', 'nom');
                $realName = is_object($nomCmd) ? trim((string) $nomCmd->execCmd()) : '';
                if ($realName !== '') {
                    $eq->setName('REMI ' . $realName);
                    $eq->save();
                }
            }
            $count++;
        }

        log::add('JeeRemi', 'info', sprintf('Synchronisation terminée (%d REMI trouvé(s)).', $count));

        if ($restartDaemon) {
            $dInfo = self::deamon_info();
            if (($dInfo['state'] ?? '') === 'ok' && ($dInfo['launchable'] ?? '') === 'ok') {
                self::deamon_start();
            }
        }

        return $count;
    }

    /**
     * Mode classique de repli toutes les 15 minutes :
     * - Si le démon est arrêté : polling REST complet toutes les 15 min.
     * - Si le démon tourne : rattrapage automatique si aucune trame reçue depuis > 20 min.
     */
    public static function cron15() {
        if (!self::hasCredentials()) {
            return;
        }
        $daemonRunning = ((self::deamon_info()['state'] ?? 'nok') === 'ok');
        $now = time();

        foreach (self::byType('JeeRemi', true) as $eq) {
            if ($daemonRunning) {
                $lastTs = (int) $eq->getCache('last_sync_ts', 0);
                if (($now - $lastTs) < 1200) {
                    continue;
                }
            }
            $eq->updateInfos(false);
        }
    }

    public static function cronDaily() {
        if (!self::hasCredentials()) {
            return;
        }
        self::syncFaces();
        foreach (self::byType('JeeRemi', true) as $eq) {
            $eq->syncMusics();
            $eq->refreshFaceListOption();
        }
    }

    public function cleanupObsoleteCommands() {
        $removed = false;
        // Ne supprime jamais aucune commande existante de la v1.2.x (uniquement d'anciens essais bêta)
        $obsoleteExact = ['hour_format', 'set_hour_format', 'last_babyphone', 'wifi_reconnections', 'wifi_disconnection_time'];
        foreach ($this->getCmd() as $cmd) {
            $lid = (string) $cmd->getLogicalId();
            if (in_array($lid, $obsoleteExact, true)) {
                $cmd->remove();
                $removed = true;
                continue;
            }
            if (preg_match('/^alarm_.+_(on|off|time)$/', $lid)) {
                $cmd->remove();
                $removed = true;
            }
        }
        return $removed;
    }

    public function getVisualState() {
        $rgb = '';
        $rgbCmd = $this->getCmd('info', 'background_color_rgb');
        if (is_object($rgbCmd)) {
            $raw = preg_replace('/[^0-9,]/', '', (string) $rgbCmd->execCmd());
            if (count(explode(',', $raw)) === 3) {
                $rgb = $raw;
            }
        }

        if ($rgb === '') {
            $colorCmd = $this->getCmd('info', 'background_color');
            $colorName = is_object($colorCmd) ? trim((string) $colorCmd->execCmd()) : 'blue';
            $arr = self::COLOR_MAP[$colorName] ?? self::COLOR_MAP['blue'];
            $rgb = implode(',', $arr);
        }

        $faceCmd = $this->getCmd('info', 'face');
        $face = is_object($faceCmd) ? trim((string) $faceCmd->execCmd()) : 'awakeFace';
        if ($face === '') {
            $face = 'awakeFace';
        }

        return ['rgb' => $rgb, 'face' => $face];
    }

    private static function getFaceSvgElements($face, $mini = false) {
        $r = $mini ? '7' : '5.5';
        $sw = $mini ? '7.5' : '6';
        switch ($face) {
            case 'awakeFace':
                return '<circle cx="64" cy="82" r="' . $r . '" fill="#ffffff"/>'
                     . '<circle cx="116" cy="82" r="' . $r . '" fill="#ffffff"/>'
                     . '<path d="M 68,118 Q 90,140 112,118" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>';
            case 'sleepyFace':
                return '<path d="M 52,84 Q 64,95 76,84" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>'
                     . '<path d="M 104,84 Q 116,95 128,84" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>'
                     . '<path d="M 76,120 Q 90,130 104,120" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>';
            case 'semiAwakeFace':
                return '<circle cx="64" cy="82" r="' . $r . '" fill="#ffffff"/>'
                     . '<path d="M 104,84 Q 116,95 128,84" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>'
                     . '<path d="M 72,119 Q 90,134 108,119" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>';
            case 'blankFace':
                return '';
            case 'smilyFace':
            default:
                return '<path d="M 54,86 Q 64,74 74,86" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>'
                     . '<path d="M 106,86 Q 116,74 126,86" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>'
                     . '<path d="M 65,116 Q 90,144 115,116" fill="none" stroke="#ffffff" stroke-width="' . $sw . '" stroke-linecap="round"/>';
        }
    }


    private static function renderRemiClockSvg($hour = null, $min = null) {
        $hNum = ($hour !== null) ? (int) $hour : (int) date('G');
        $mNum = ($min !== null) ? (int) $min : (int) date('i');

        $digits = [
            'h1' => ($hNum >= 10) ? (string) ((int) floor($hNum / 10)) : '',
            'h2' => (string) ($hNum % 10),
            'm1' => (string) ((int) floor($mNum / 10)),
            'm2' => (string) ($mNum % 10),
        ];

        $segMap = [
            '0' => 'abcdef',
            '1' => 'bc',
            '2' => 'abdeg',
            '3' => 'abcdg',
            '4' => 'bcfg',
            '5' => 'acdfg',
            '6' => 'acdefg',
            '7' => 'abc',
            '8' => 'abcdefg',
            '9' => 'abcdfg',
            ''  => '',
        ];

        $polys = [
            'a' => '1.0,0 15.0,0 11.4,3.6 4.6,3.6',
            'b' => '16.0,1.0 16.0,12.4 14.9,12.7 12.4,10.2 12.4,4.6',
            'c' => '16.0,14.6 16.0,26.0 12.4,22.4 12.4,16.8 14.9,14.3',
            'd' => '4.6,23.4 11.4,23.4 15.0,27.0 1.0,27.0',
            'e' => '0,14.6 1.1,14.3 3.6,16.8 3.6,22.4 0,26.0',
            'f' => '0,1.0 3.6,4.6 3.6,10.2 1.1,12.7 0,12.4',
            'g' => '2.3,13.5 4.1,11.7 11.9,11.7 13.7,13.5 11.9,15.3 4.1,15.3',
        ];

        $xPos = [
            'h1' => 44,
            'h2' => 65,
            'm1' => 99,
            'm2' => 120,
        ];

        $out = '<g class="jeeremi-clock-7seg" shape-rendering="geometricPrecision">';
        foreach ($xPos as $pos => $x) {
            $active = $segMap[$digits[$pos]] ?? '';
            $out .= '<g class="jeeremi-seg-digit" data-pos="' . $pos . '" transform="translate(' . $x . ',158)" fill="#ffffff" stroke="#ffffff" stroke-width="0.35" stroke-linejoin="round">';
            foreach ($polys as $seg => $pts) {
                $style = (strpos($active, $seg) !== false) ? '' : ' style="display:none;"';
                $out .= '<polygon data-seg="' . $seg . '" points="' . $pts . '"' . $style . '/>';
            }
            $out .= '</g>';
        }
        $out .= '<circle cx="90" cy="166.5" r="2.0" fill="#ffffff"/>'
              . '<circle cx="90" cy="176.5" r="2.0" fill="#ffffff"/>'
              . '</g>';

        return $out;
    }

    public static function renderRemiDataUri($rgb = '62,177,200', $face = 'awakeFace') {
        $cleanRgb = preg_replace('/[^0-9,]/', '', (string) $rgb);
        if (count(explode(',', $cleanRgb)) !== 3) {
            $cleanRgb = '62,177,200';
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="180" height="220" viewBox="0 0 180 220">'
             . '<path d="M 22,92 A 68,68 0 0,1 158,92 L 168,194 Q 169,212 151,212 L 29,212 Q 11,212 12,194 Z" fill="rgb(' . $cleanRgb . ')"/>'
             . self::getFaceSvgElements($face, false)
             . self::renderRemiClockSvg()
             . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public static function renderRemiSvg($rgb = '62,177,200', $face = 'awakeFace', $width = '140px', $svgId = '') {
        $cleanRgb = preg_replace('/[^0-9,]/', '', (string) $rgb);
        if (count(explode(',', $cleanRgb)) !== 3) {
            $cleanRgb = '62,177,200';
        }
        $known = ['awakeFace', 'sleepyFace', 'semiAwakeFace', 'blankFace', 'smilyFace'];
        $activeFace = in_array($face, $known, true) ? $face : 'smilyFace';
        $idAttr = ($svgId !== '') ? ' id="' . htmlspecialchars($svgId, ENT_QUOTES, 'UTF-8') . '"' : '';

        $out = '<svg' . $idAttr . ' viewBox="0 0 180 220" xmlns="http://www.w3.org/2000/svg" style="width:' . htmlspecialchars($width, ENT_QUOTES, 'UTF-8') . ';height:auto;display:inline-block;">'
             . '<path class="jeeremi-preview-dome" d="M 22,92 A 68,68 0 0,1 158,92 L 168,194 Q 169,212 151,212 L 29,212 Q 11,212 12,194 Z" fill="rgb(' . $cleanRgb . ')"/>';
        foreach ($known as $k) {
            $disp = ($k === $activeFace) ? '' : ' style="display:none;"';
            $out .= '<g class="jeeremi-preview-face" data-face="' . $k . '"' . $disp . '>' . self::getFaceSvgElements($k, false) . '</g>';
        }
        $out .= self::renderRemiClockSvg() . '</svg>';
        return $out;
    }

    private function getUniqueCmdName($desiredName, $currentCmd = null) {
        $currentId = is_object($currentCmd) ? (string) $currentCmd->getId() : '';
        $existingNames = [];
        foreach ($this->getCmd() as $existing) {
            if ($currentId !== '' && (string) $existing->getId() === $currentId) {
                continue;
            }
            $existingNames[] = mb_strtolower(trim((string) $existing->getName()), 'UTF-8');
        }

        $candidate = trim((string) $desiredName);
        if (!in_array(mb_strtolower($candidate, 'UTF-8'), $existingNames, true)) {
            return $candidate;
        }

        $suffix = 2;
        while (in_array(mb_strtolower($candidate . ' (' . $suffix . ')', 'UTF-8'), $existingNames, true)) {
            $suffix++;
        }
        return $candidate . ' (' . $suffix . ')';
    }

    private function saveCmdSafely(cmd $cmd, $fallbackSuffix = '') {
        try {
            $cmd->save();
        } catch (Exception $e) {
            if (preg_match('/1062|Duplicate entry/', $e->getMessage())) {
                $suffix = ($fallbackSuffix !== '') ? (' [' . $fallbackSuffix . ']') : (' [' . substr(uniqid(), -4) . ']');
                $cmd->setName(trim((string) $cmd->getName()) . $suffix);
                $cmd->save();
            } else {
                throw $e;
            }
        }
    }

    private function ensureDynamicMetricCmd($logical, $name, $unit = '') {
        $cmd = $this->getCmd('info', $logical);
        if (!is_object($cmd)) {
            $cmd = new JeeRemiCmd();
            $cmd->setName($this->getUniqueCmdName($name));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId($logical);
            $cmd->setType('info');
            $cmd->setSubType('numeric');
            $cmd->setIsVisible(0);
            $cmd->setIsHistorized(0);
            if ($unit !== '') {
                $cmd->setUnite($unit);
            }
            $this->saveCmdSafely($cmd, $logical);
        }
        return $cmd;
    }

    public function createCommands() {
        $this->cleanupObsoleteCommands();

        if ($this->getConfiguration('usePluginWidget', '') === '') {
            $this->setConfiguration('usePluginWidget', 1);
            $this->save(true);
        }

        $musicModeList = '0|Normal;1|Piste unique;2|Répéter la piste;3|Répéter la playlist';
        $colorList     = 'blue|Bleu;pink|Rose;yellow|Jaune;grey|Gris';
        $faceList      = self::getFaceListValue();

        // Tous les logicalId de la v1.2.4 (et v1.2.0) sont strictement conservés pour préserver les IDs Jeedom
        $cmds = [
            // État & capteurs
            ['online', 'info', 'binary', 'En ligne', ['order' => 1, 'visible' => 1, 'generic' => 'ONLINE']],
            ['alive', 'info', 'binary', 'Actif (Alive)', ['order' => 2, 'visible' => 0]],
            ['temperature', 'info', 'numeric', 'Température', ['order' => 3, 'visible' => 1, 'unit' => '°C', 'historized' => 1, 'generic' => 'TEMPERATURE']],
            ['refresh', 'action', 'other', 'Rafraîchir', ['order' => 4, 'visible' => 1]],

            // Luminosité
            ['veilleuse', 'info', 'numeric', 'Luminosité', ['order' => 10, 'visible' => 0, 'min' => 0, 'max' => 100, 'unit' => '%', 'generic' => 'LIGHT_BRIGHTNESS']],
            ['set_veilleuse', 'action', 'slider', 'Régler luminosité', ['order' => 11, 'visible' => 1, 'min' => 0, 'max' => 100, 'unit' => '%', 'link' => 'veilleuse', 'generic' => 'LIGHT_SLIDER']],
            ['light_min', 'info', 'numeric', 'Lum. écran nuit', ['order' => 12, 'visible' => 0, 'min' => 0, 'max' => 100, 'unit' => '%']],
            ['set_light_min', 'action', 'slider', 'Régler lum. écran nuit', ['order' => 13, 'visible' => 1, 'min' => 0, 'max' => 100, 'unit' => '%', 'link' => 'light_min']],

            // Volume & Musique
            ['volume', 'info', 'numeric', 'Volume', ['order' => 20, 'visible' => 0, 'min' => 0, 'max' => 100, 'unit' => '%', 'generic' => 'VOLUME']],
            ['set_volume', 'action', 'slider', 'Régler volume', ['order' => 21, 'visible' => 1, 'min' => 0, 'max' => 100, 'unit' => '%', 'link' => 'volume', 'generic' => 'SET_VOLUME']],
            ['play_selectmusic', 'action', 'select', 'Jouer une musique', ['order' => 22, 'visible' => 1]],
            ['stop_music', 'action', 'other', 'Arrêter musique', ['order' => 23, 'visible' => 1]],
            ['play_music', 'action', 'message', 'Démarrer musique (fichier)', ['order' => 24, 'visible' => 0, 'template' => '{{message}}']],
            ['MusicMode', 'info', 'string', 'MusicMode', ['order' => 25, 'visible' => 0]],
            ['music_mode_label', 'info', 'string', 'Mode musique (libellé)', ['order' => 26, 'visible' => 0]],
            ['set_music_mode', 'action', 'select', 'Mode de lecture', ['order' => 27, 'visible' => 1, 'listValue' => $musicModeList, 'link' => 'MusicMode']],
            ['MusicPath', 'info', 'string', 'MusicPath', ['order' => 28, 'visible' => 0]],
            ['music_list', 'info', 'string', 'Liste musiques (JSON)', ['order' => 29, 'visible' => 0]],
            ['refresh_musics', 'action', 'other', 'Rafraîchir musiques', ['order' => 30, 'visible' => 0]],

            // Visages
            ['face', 'info', 'string', 'Visage', ['order' => 40, 'visible' => 0]],
            ['Visage_num', 'info', 'numeric', 'Visage (num)', ['order' => 41, 'visible' => 0]],
            ['set_face', 'action', 'select', 'Changer de visage', ['order' => 42, 'visible' => 1, 'listValue' => $faceList, 'link' => 'face']],
            ['awakeFace', 'action', 'other', 'Visage éveillé', ['order' => 43, 'visible' => 0]],
            ['sleepyFace', 'action', 'other', 'Visage endormi', ['order' => 44, 'visible' => 0]],
            ['semiAwakeFace', 'action', 'other', 'Visage semi-ouvert', ['order' => 45, 'visible' => 0]],
            ['blankFace', 'action', 'other', 'Visage blanc', ['order' => 46, 'visible' => 0]],
            ['smilyFace', 'action', 'other', 'Visage Smiley', ['order' => 47, 'visible' => 0]],

            // Gestion des alarmes
            ['event_enable', 'action', 'select', 'Activer un réveil', ['order' => 50, 'visible' => 0]],
            ['event_disable', 'action', 'select', 'Désactiver un réveil', ['order' => 51, 'visible' => 0]],
            ['event_set_param', 'action', 'message', 'Modifier un réveil', ['order' => 52, 'visible' => 0]],
            ['event_create', 'action', 'message', 'Créer un réveil', ['order' => 53, 'visible' => 0]],
            ['event_delete', 'action', 'select', 'Supprimer un réveil', ['order' => 54, 'visible' => 0]],
            ['event_list', 'info', 'string', 'Liste des réveils (JSON)', ['order' => 55, 'visible' => 0]],
            ['next_open_time', 'info', 'string', 'Prochaine ouverture', ['order' => 56, 'visible' => 0]],
            ['next_close_time', 'info', 'string', 'Prochaine fermeture', ['order' => 57, 'visible' => 0]],

            // Bruit / Babyphone
            ['noise_threshold', 'info', 'numeric', 'Seuil alerte bruit', ['order' => 58, 'visible' => 0, 'min' => 0, 'max' => 250]],
            ['set_noise_threshold', 'action', 'slider', 'Régler seuil alerte bruit', ['order' => 59, 'visible' => 0, 'min' => 0, 'max' => 250, 'link' => 'noise_threshold']],
            ['noise_notification_subscribers', 'info', 'numeric', 'Nb abonnés bruit', ['order' => 60, 'visible' => 0]],

            // Apparence & diagnostic (logicalId v1.2.x conservés)
            ['background_color', 'info', 'string', 'Couleur app', ['order' => 61, 'visible' => 0]],
            ['background_color_rgb', 'info', 'string', 'Couleur app (RGB)', ['order' => 62, 'visible' => 0]],
            ['set_background_color', 'action', 'select', 'Changer couleur app', ['order' => 63, 'visible' => 0, 'listValue' => $colorList, 'link' => 'background_color']],
            ['nom', 'info', 'string', 'Nom', ['order' => 64, 'visible' => 0]],
            ['IP', 'info', 'string', 'Adresse IP', ['order' => 65, 'visible' => 0]],
            ['RSSI', 'info', 'numeric', 'Signal WiFi (RSSI)', ['order' => 66, 'visible' => 0, 'unit' => 'dBm']],
            ['day_reconnection_count', 'info', 'numeric', 'Reconnexions WiFi (jour)', ['order' => 67, 'visible' => 0]],
            ['day_disconnection_time', 'info', 'numeric', 'Temps hors ligne (jour)', ['order' => 68, 'visible' => 0, 'unit' => 's']],
            ['sd_status', 'info', 'numeric', 'Statut carte SD (0=OK)', ['order' => 69, 'visible' => 0]],
            ['firmware_version', 'info', 'string', 'Version du firmware', ['order' => 70, 'visible' => 0]],
            ['firmware_target', 'info', 'string', 'Firmware cible serveur', ['order' => 71, 'visible' => 0]],
            ['firmware_need_update', 'info', 'binary', 'Mise à jour firmware nécessaire', ['order' => 72, 'visible' => 0]],
            ['bluetooth_version', 'info', 'string', 'Version Bluetooth', ['order' => 73, 'visible' => 0]],
            ['bluetooth_need_update', 'info', 'binary', 'Mise à jour Bluetooth nécessaire', ['order' => 74, 'visible' => 0]],
            ['Remi_ID', 'info', 'string', 'Remi ID', ['order' => 75, 'visible' => 0]],
            ['Remi_unique_ID', 'info', 'string', 'ID unique du REMI', ['order' => 76, 'visible' => 0]],
            ['last_update', 'info', 'string', 'Dernière mise à jour', ['order' => 77, 'visible' => 0]],
        ];

        $linksToApply = [];

        foreach ($cmds as $c) {
            list($logical, $type, $subtype, $name, $opts) = array_pad($c, 5, []);
            $cmd = $this->getCmd(null, $logical);

            if (!is_object($cmd)) {
                $cmd = new JeeRemiCmd();
                $cmd->setName($this->getUniqueCmdName($name));
                $cmd->setEqLogic_id($this->getId());
                $cmd->setLogicalId($logical);
                $cmd->setType($type);
                $cmd->setSubType($subtype);
                if (isset($opts['order'])) {
                    $cmd->setOrder($opts['order']);
                }
                if (isset($opts['visible'])) {
                    $cmd->setIsVisible($opts['visible']);
                }
                if (isset($opts['historized'])) {
                    $cmd->setIsHistorized($opts['historized']);
                }
                if (isset($opts['min'])) {
                    $cmd->setConfiguration('minValue', $opts['min']);
                }
                if (isset($opts['max'])) {
                    $cmd->setConfiguration('maxValue', $opts['max']);
                }
                if (isset($opts['unit'])) {
                    $cmd->setUnite($opts['unit']);
                }
                if (isset($opts['listValue'])) {
                    $cmd->setConfiguration('listValue', $opts['listValue']);
                }
                if ($subtype === 'message' && isset($opts['template'])) {
                    $cmd->setConfiguration('template', $opts['template']);
                }
                if (isset($opts['generic'])) {
                    $cmd->setGeneric_type($opts['generic']);
                }
                $this->saveCmdSafely($cmd, $logical);
            } else {
                $dirty = false;
                if (isset($opts['generic']) && $cmd->getGeneric_type() === '') {
                    $cmd->setGeneric_type($opts['generic']);
                    $dirty = true;
                }
                if ($dirty) {
                    $cmd->save();
                }
            }

            if (isset($opts['link'])) {
                $linksToApply[$logical] = $opts['link'];
            }
        }

        foreach ($linksToApply as $actionLogical => $infoLogical) {
            $actionCmd = $this->getCmd('action', $actionLogical);
            $infoCmd = $this->getCmd('info', $infoLogical);
            if (is_object($actionCmd) && is_object($infoCmd) && (string) $actionCmd->getValue() !== (string) $infoCmd->getId()) {
                $actionCmd->setValue($infoCmd->getId());
                $actionCmd->save();
            }
        }

        $this->refreshFaceListOption();
    }

    public function refreshFaceListOption() {
        $setFaceCmd = $this->getCmd('action', 'set_face');
        if (is_object($setFaceCmd)) {
            $listStr = self::getFaceListValue();
            if ($setFaceCmd->getConfiguration('listValue') !== $listStr) {
                $setFaceCmd->setConfiguration('listValue', $listStr);
                $setFaceCmd->save();
                $this->emptyCacheWidget();
            }
        }
    }

    public function prepareEventPayload($param, $value) {
        $payload = [];
        $param = strtolower(trim((string) $param));
        $value = trim((string) $value);

        switch ($param) {
            case 'enabled':
                $payload['enabled'] = in_array(strtolower($value), ['1', 'true', 'on', 'oui', 'yes'], true);
                break;

            case 'volume':
                $payload['volume'] = max(0, min(100, (int) $value));
                break;

            case 'name':
                $payload['name'] = $value;
                break;

            case 'music_path':
                $payload['music_path'] = $value;
                break;

            case 'duration':
            case 'length_min':
                $payload['length_min'] = max(0, (int) $value);
                break;

            case 'time':
            case 'event_time':
                $h = null;
                $m = null;
                if (strpos($value, ':') !== false) {
                    $parts = explode(':', $value);
                    if (count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                        $h = (int) $parts[0];
                        $m = (int) $parts[1];
                    }
                } elseif (strlen($value) === 4 && ctype_digit($value)) {
                    $h = (int) substr($value, 0, 2);
                    $m = (int) substr($value, 2, 2);
                }
                if ($h !== null && $m !== null && $h >= 0 && $h <= 23 && $m >= 0 && $m <= 59) {
                    $payload['event_time'] = [$h, $m];
                }
                break;

            case 'light':
            case 'brightness':
                $payload['brightness'] = max(0, min(100, (int) $value));
                break;

            case 'recurrence':
            case 'repeat':
                $days = explode(',', $value);
                if (count($days) === 7) {
                    $payload['recurrence'] = array_map(function ($d) {
                        return ((int) trim($d)) ? 1 : 0;
                    }, $days);
                }
                break;

            case 'face':
                $faceMap = self::getFaceMap();
                $faceId = $faceMap[$value] ?? (in_array($value, $faceMap, true) ? $value : null);
                if ($faceId !== null) {
                    $payload['face'] = [
                        '__type'    => 'Pointer',
                        'className' => 'Face',
                        'objectId'  => $faceId,
                    ];
                }
                break;
        }

        return $payload;
    }

    public function parseEventMessage($message) {
        $message = trim((string) $message);
        if ($message === '') {
            return [];
        }

        if (strpos($message, '=') !== false) {
            $payload = [];
            $pairs = explode(';', $message);
            foreach ($pairs as $pair) {
                $pair = trim($pair);
                if ($pair === '' || strpos($pair, '=') === false) {
                    continue;
                }
                list($k, $v) = explode('=', $pair, 2);
                $fragment = $this->prepareEventPayload($k, $v);
                if (!empty($fragment)) {
                    $payload = array_merge($payload, $fragment);
                }
            }
            return $payload;
        }

        if (strpos($message, ';') !== false) {
            list($key, $val) = explode(';', $message, 2);
            return $this->prepareEventPayload($key, $val);
        }

        if (preg_match('/^(\d{1,2}:\d{2}|\d{4})$/', $message)) {
            return $this->prepareEventPayload('time', $message);
        }

        return [];
    }

    public function syncMusics() {
        $id = $this->getLogicalId();
        $musics = self::callApi(function ($token) use ($id) {
            return JeeRemiApi::listMusics($token, $id);
        });

        if (!is_array($musics)) {
            return false;
        }

        $listValue = [];
        foreach ($musics as $music) {
            if (is_array($music) && isset($music['name'])) {
                $fileName = $music['name'];
                $filePath = !empty($music['path']) ? $music['path'] . '\\' : '';
                $listValue[] = ($filePath . $fileName) . '|' . pathinfo($fileName, PATHINFO_FILENAME);
            } elseif (is_string($music)) {
                $listValue[] = $music . '|' . pathinfo($music, PATHINFO_FILENAME);
            }
        }

        $listStr = implode(';', $listValue);
        $selectCmd = $this->getCmd('action', 'play_selectmusic');
        if (is_object($selectCmd) && $selectCmd->getConfiguration('listValue') !== $listStr) {
            $selectCmd->setConfiguration('listValue', $listStr);
            $selectCmd->save();
            $this->emptyCacheWidget();
        }

        $this->checkAndUpdateCmd('music_list', json_encode($musics, JSON_UNESCAPED_UNICODE));
        return true;
    }

    public function syncAlarmsFromApi() {
        $id = $this->getLogicalId();
        if ($id === '') {
            return false;
        }
        $alarms = self::callApi(function ($token) use ($id) {
            return JeeRemiApi::listAlarms($token, $id);
        });
        if (!is_array($alarms)) {
            return false;
        }
        $filteredAlarms = array_values(array_filter($alarms, function ($alarm) use ($id) {
            return isset($alarm['objectId'], $alarm['remi']['objectId']) && $alarm['remi']['objectId'] === $id;
        }));
        $this->syncAlarms($filteredAlarms);
        $this->updateAlarmActionLists($filteredAlarms);
        return true;
    }

    private function updateAlarmActionLists(array $alarms) {
        // Tous les réveils restent disponibles dans event_enable, event_disable et event_delete (compatibilité scénarios v1.2.4)
        $allList = [];
        foreach ($alarms as $alarm) {
            if (empty($alarm['objectId']) || empty($alarm['event_time']) || !is_array($alarm['event_time'])) {
                continue;
            }
            $hour = str_pad((string) ($alarm['event_time'][0] ?? 0), 2, '0', STR_PAD_LEFT);
            $minute = str_pad((string) ($alarm['event_time'][1] ?? 0), 2, '0', STR_PAD_LEFT);
            $name = trim((string) ($alarm['name'] ?? '')) ?: 'Réveil';
            $allList[] = $alarm['objectId'] . '|' . $hour . ':' . $minute . ' - ' . $name;
        }

        $listStr = implode(';', $allList);
        foreach (['event_enable', 'event_disable', 'event_delete'] as $logical) {
            $cmd = $this->getCmd('action', $logical);
            if (is_object($cmd) && $cmd->getConfiguration('listValue') !== $listStr) {
                $cmd->setConfiguration('listValue', $listStr);
                $cmd->save();
            }
        }
    }

    private function syncAlarms(array $alarms) {
        $faceMapInv = array_flip(self::getFaceMap());
        $currentAlarmIds = [];
        $summaryList = [];
        $structureChanged = $this->cleanupObsoleteCommands();

        foreach ($alarms as $alarm) {
            if (!empty($alarm['objectId'])) {
                $currentAlarmIds[] = $alarm['objectId'];
            }
        }

        foreach ($this->getCmd() as $cmd) {
            $lid = (string) $cmd->getLogicalId();
            if (strpos($lid, 'alarm_') === 0) {
                $alarmId = substr($lid, 6);
                if (!in_array($alarmId, $currentAlarmIds, true)) {
                    $cmd->remove();
                    $structureChanged = true;
                }
            }
        }

        usort($alarms, function ($a, $b) {
            $ta = (($a['event_time'][0] ?? 0) * 60) + ($a['event_time'][1] ?? 0);
            $tb = (($b['event_time'][0] ?? 0) * 60) + ($b['event_time'][1] ?? 0);
            if ($ta !== $tb) {
                return $ta <=> $tb;
            }
            return strcmp((string) ($a['objectId'] ?? ''), (string) ($b['objectId'] ?? ''));
        });

        $orderBase = 100;
        foreach ($alarms as $alarm) {
            if (empty($alarm['objectId']) || empty($alarm['event_time']) || !is_array($alarm['event_time'])) {
                continue;
            }

            $alarmId = $alarm['objectId'];
            $hour = str_pad((string) ($alarm['event_time'][0] ?? 0), 2, '0', STR_PAD_LEFT);
            $minute = str_pad((string) ($alarm['event_time'][1] ?? 0), 2, '0', STR_PAD_LEFT);
            $time = $hour . ':' . $minute;
            $name = trim((string) ($alarm['name'] ?? '')) ?: 'Réveil';
            $baseLabel = $time . ' – ' . $name;
            $state = !empty($alarm['enabled']) ? 1 : 0;

            $infoLogical = 'alarm_' . $alarmId;
            $infoCmd = $this->getCmd('info', $infoLogical);
            if (!is_object($infoCmd)) {
                $infoCmd = new JeeRemiCmd();
                $infoCmd->setEqLogic_id($this->getId());
                $infoCmd->setLogicalId($infoLogical);
                $infoCmd->setName($this->getUniqueCmdName($baseLabel));
                $infoCmd->setType('info');
                $infoCmd->setSubType('binary');
                $infoCmd->setIsVisible(1);
                $infoCmd->setIsHistorized(0);
                $infoCmd->setOrder($orderBase);
                $this->saveCmdSafely($infoCmd, $alarmId);
                $structureChanged = true;
            }
            $this->checkAndUpdateCmd($infoLogical, $state);

            $orderBase++;

            $alarmFaceId = $alarm['face']['objectId'] ?? null;
            $summaryList[] = [
                'id'         => $alarmId,
                'name'       => $name,
                'time'       => $time,
                'enabled'    => (bool) $state,
                'recurrence' => $alarm['recurrence'] ?? [],
                'volume'     => $alarm['volume'] ?? null,
                'brightness' => $alarm['brightness'] ?? null,
                'length_min' => $alarm['length_min'] ?? 0,
                'face'       => $faceMapInv[$alarmFaceId] ?? $alarmFaceId,
                'music_path' => $alarm['music_path'] ?? '',
            ];
        }

        $newJson = json_encode($summaryList, JSON_UNESCAPED_UNICODE);
        $eventListCmd = $this->getCmd('info', 'event_list');
        if (is_object($eventListCmd) && (string) $eventListCmd->execCmd() !== $newJson) {
            $structureChanged = true;
        }
        $this->checkAndUpdateCmd('event_list', $newJson);
        $this->computeNextOpenClose($alarms);

        if ($structureChanged) {
            $this->emptyCacheWidget();
        }
    }

    private function computeNextOpenClose(array $alarms) {
        $faceMapInv = array_flip(self::getFaceMap());
        $todayIdx = (int) date('N') - 1;
        $nowMin = ((int) date('G') * 60) + (int) date('i');

        $bestOpen = null;
        $bestOpenDelta = PHP_INT_MAX;
        $bestClose = null;
        $bestCloseDelta = PHP_INT_MAX;

        foreach ($alarms as $alarm) {
            if (empty($alarm['enabled']) || empty($alarm['event_time']) || !is_array($alarm['event_time'])) {
                continue;
            }
            $faceId = $alarm['face']['objectId'] ?? null;
            $faceName = $faceMapInv[$faceId] ?? '';
            if (!in_array($faceName, ['awakeFace', 'semiAwakeFace', 'sleepyFace'], true)) {
                continue;
            }

            $h = (int) ($alarm['event_time'][0] ?? 0);
            $m = (int) ($alarm['event_time'][1] ?? 0);
            $alarmMin = ($h * 60) + $m;
            $recurrence = (isset($alarm['recurrence']) && is_array($alarm['recurrence']) && count($alarm['recurrence']) === 7)
                ? array_map('intval', $alarm['recurrence'])
                : [0, 0, 0, 0, 0, 0, 0];

            $delta = null;
            if (array_sum($recurrence) > 0) {
                for ($offset = 0; $offset <= 7; $offset++) {
                    $dayIdx = ($todayIdx + $offset) % 7;
                    if ($recurrence[$dayIdx] !== 1) {
                        continue;
                    }
                    if ($offset === 0 && $alarmMin <= $nowMin) {
                        continue;
                    }
                    $delta = ($offset * 1440) + ($alarmMin - $nowMin);
                    break;
                }
            } else {
                $delta = ($alarmMin > $nowMin) ? ($alarmMin - $nowMin) : (1440 + $alarmMin - $nowMin);
            }

            if ($delta === null) {
                continue;
            }

            $formatted = $h . 'h' . str_pad((string) $m, 2, '0', STR_PAD_LEFT);
            if ($faceName === 'sleepyFace') {
                if ($delta < $bestCloseDelta) {
                    $bestCloseDelta = $delta;
                    $bestClose = $formatted;
                }
            } else {
                if ($delta < $bestOpenDelta) {
                    $bestOpenDelta = $delta;
                    $bestOpen = $formatted;
                }
            }
        }

        $this->checkAndUpdateCmd('next_open_time', $bestOpen ?? '--:--');
        $this->checkAndUpdateCmd('next_close_time', $bestClose ?? '--:--');
    }

    public function applyRemiInfo(array $info, $syncAlarmsOnEventChange = false) {
        $id = $this->getLogicalId();
        $this->handleSyncSuccess();
        $this->setCache('last_sync_ts', time());

        $colorMapInv = [
            '62,177,200'  => 'blue',
            '255,115,120' => 'pink',
            '254,219,0'   => 'yellow',
            '205,205,205' => 'grey',
        ];
        $bgColorKey = '62,177,200';
        if (isset($info['background_color']) && is_array($info['background_color']) && count($info['background_color']) === 3) {
            $bgColorKey = implode(',', array_map('intval', $info['background_color']));
        }
        $backgroundColor = $colorMapInv[$bgColorKey] ?? 'blue';

        $faceMapInv = array_flip(self::getFaceMap());
        $faceId = $info['face']['objectId'] ?? null;
        $currentFace = $faceMapInv[$faceId] ?? ($faceId ?: 'awakeFace');

        if (isset($info['temp']) && is_numeric($info['temp']) && (float) $info['temp'] > 0) {
            $temperature = round(((float) $info['temp'] - 50.0) / 5.0, 1);
            $this->checkAndUpdateCmd('temperature', $temperature);
        }

        if (isset($info['luminosity']) && is_numeric($info['luminosity'])) {
            $lum = (int) $info['luminosity'];
            $this->checkAndUpdateCmd('veilleuse', $lum);
            if ($lum > 0) {
                $this->setCache('last_veilleuse', $lum);
            }
        }

        if (isset($info['noise_notification_threshold']) && is_numeric($info['noise_notification_threshold'])) {
            $this->checkAndUpdateCmd('noise_threshold', (int) $info['noise_notification_threshold']);
        }

        if (isset($info['sd_status']) && is_numeric($info['sd_status'])) {
            $this->checkAndUpdateCmd('sd_status', (int) $info['sd_status']);
        }

        if (!empty($info['dataBundle'])) {
            $bundle = self::parseDataBundle($info['dataBundle']);
            if (isset($bundle['day_reconnection_count'])) {
                $this->checkAndUpdateCmd('day_reconnection_count', $bundle['day_reconnection_count']);
            }
            if (isset($bundle['day_disconnection_time'])) {
                $this->checkAndUpdateCmd('day_disconnection_time', $bundle['day_disconnection_time']);
            }
            // Compatibilité descendante v1.2.0 : créées/alimentées si remontées par l'API
            $optionalBundleMetrics = [
                'gettime_wayback_max_s' => ['Délai max récup. heure', 's'],
                'call_wayback_max_s'    => ['Délai max reconnexion', 's'],
                'gettime_shift_s'       => ['Décalage horaire', 's'],
            ];
            foreach ($optionalBundleMetrics as $metricKey => $meta) {
                if (isset($bundle[$metricKey])) {
                    $this->ensureDynamicMetricCmd($metricKey, $meta[0], $meta[1]);
                    $this->checkAndUpdateCmd($metricKey, $bundle[$metricKey]);
                }
            }
        }

        if (isset($info['current_bluetooth_version'])) {
            $this->checkAndUpdateCmd('bluetooth_version', (string) $info['current_bluetooth_version']);
        }
        if (isset($info['bluetooth_need_update'])) {
            $this->checkAndUpdateCmd('bluetooth_need_update', !empty($info['bluetooth_need_update']) ? 1 : 0);
        }

        $musicModeRaw = isset($info['musicMode']) ? (int) $info['musicMode'] : 0;
        $musicModeLabel = self::MUSIC_MODES[$musicModeRaw] ?? ('Mode ' . $musicModeRaw);

        $currentFw = $info['current_firmware_version'] ?? ($info['update_firmware_version'] ?? '');
        $targetFw  = $info['update_firmware_version'] ?? '';

        if (isset($info['luminosity']) && is_numeric($info['luminosity'])) {
            $this->checkAndUpdateCmd('veilleuse', (int) $info['luminosity']);
        }
        if (isset($info['light_min']) && is_numeric($info['light_min'])) {
            $this->checkAndUpdateCmd('light_min', (int) round(((float) $info['light_min']) * 10));
        }
        if (isset($info['volume']) && is_numeric($info['volume'])) {
            $this->checkAndUpdateCmd('volume', (int) $info['volume']);
        }

        $this->checkAndUpdateCmd('face', $currentFace);
        $this->checkAndUpdateCmd('Visage_num', self::FACE_NUM_MAP[$currentFace] ?? 0);
        $this->checkAndUpdateCmd('nom', (string) ($info['name'] ?? ''));
        $this->checkAndUpdateCmd('online', !empty($info['online']) ? 1 : 0);
        $this->checkAndUpdateCmd('alive', !empty($info['alive']) ? 1 : 0);
        $this->checkAndUpdateCmd('IP', (string) ($info['ipv4Address'] ?? ''));
        $this->checkAndUpdateCmd('RSSI', isset($info['rssi']) ? (int) $info['rssi'] : 0);
        $this->checkAndUpdateCmd('MusicPath', (string) ($info['musicPath'] ?? ''));
        $this->checkAndUpdateCmd('MusicMode', (string) $musicModeRaw);
        $this->checkAndUpdateCmd('music_mode_label', $musicModeLabel);
        $this->checkAndUpdateCmd('background_color', $backgroundColor);
        $this->checkAndUpdateCmd('background_color_rgb', $bgColorKey);
        $this->checkAndUpdateCmd('firmware_version', (string) $currentFw);
        $this->checkAndUpdateCmd('firmware_target', (string) $targetFw);
        $this->checkAndUpdateCmd('firmware_need_update', !empty($info['firmware_need_update']) ? 1 : 0);
        $this->checkAndUpdateCmd('Remi_unique_ID', (string) ($info['uniqueID'] ?? ''));
        $this->checkAndUpdateCmd('Remi_ID', $id);
        $this->checkAndUpdateCmd('last_update', date('d-m-Y H:i:s'));

        if (isset($info['noise_notification_subscribers']) && is_array($info['noise_notification_subscribers'])) {
            $this->checkAndUpdateCmd('noise_notification_subscribers', count($info['noise_notification_subscribers']));
        }

        if (isset($info['eventSaved'])) {
            $newEventSaved = (string) $info['eventSaved'];
            $prevEventSaved = (string) $this->getCache('last_event_saved', '');
            if ($newEventSaved !== $prevEventSaved) {
                $this->setCache('last_event_saved', $newEventSaved);
                if ($syncAlarmsOnEventChange && $prevEventSaved !== '') {
                    log::add('JeeRemi', 'debug', sprintf('[%s] eventSaved modifié (%s -> %s), resynchronisation alarmes...', $this->getName(), $prevEventSaved, $newEventSaved));
                    $this->syncAlarmsFromApi();
                }
            }
        }

        return true;
    }

    public function updateInfos($includeHeavy = false) {
        $id = $this->getLogicalId();
        if ($id === '') {
            return false;
        }

        if ($this->cleanupObsoleteCommands()) {
            $this->emptyCacheWidget();
        }

        $info = self::callApi(function ($token) use ($id) {
            return JeeRemiApi::remiInfo($token, $id);
        });

        if (!is_array($info)) {
            $this->handleSyncError('Impossible de joindre le REMI ' . $id . ' (' . JeeRemiApi::getLastError() . ')');
            return false;
        }

        if ($includeHeavy) {
            self::syncFaces();
            $this->refreshFaceListOption();
            $this->syncMusics();
        }

        $this->applyRemiInfo($info, false);
        $this->syncAlarmsFromApi();

        if ($includeHeavy) {
            $this->emptyCacheWidget();
        }

        return true;
    }

    private static function buildMiniFaceSvg($faceKey, $label, $rgb) {
        return '<div class="jeeremi-face-btn" data-face-key="' . htmlspecialchars($faceKey, ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">'
             . '<svg viewBox="0 0 180 220" xmlns="http://www.w3.org/2000/svg">'
             . '<path class="jeeremi-mini-dome" d="M 22,92 A 68,68 0 0,1 158,92 L 168,194 Q 169,212 151,212 L 29,212 Q 11,212 12,194 Z" fill="rgb(' . $rgb . ')"/>'
             . self::getFaceSvgElements($faceKey, true)
             . self::renderRemiClockSvg()
             . '</svg></div>';
    }

public function toHtml($_version = 'dashboard') {
        $useWidget = $this->getConfiguration('usePluginWidget', 1);
        if (in_array($useWidget, [0, '0', false], true)) {
            return parent::toHtml($_version);
        }

        $template = getTemplate('core', 'dashboard', 'JeeRemi', 'JeeRemi');
        if (empty($template)) {
            log::add('JeeRemi', 'error', 'Template core/template/dashboard/JeeRemi.html introuvable.');
            return parent::toHtml($_version);
        }

        $replace = $this->preToHtml($_version);
        if (!is_array($replace)) {
            return $replace;
        }
        $_version = jeedom::versionAlias($_version);

        $getVal = function ($logical, $default = '') {
            $cmd = $this->getCmd('info', $logical);
            if (!is_object($cmd)) {
                return $default;
            }
            $val = $cmd->execCmd();
            if ($val === null || $val === '') {
                return $default;
            }
            return $val;
        };
        $getId = function ($type, $logical) {
            $cmd = $this->getCmd($type, $logical);
            return is_object($cmd) ? $cmd->getId() : '';
        };

        $visual   = $this->getVisualState();
        $rgb      = $visual['rgb'];
        $online   = (int) $getVal('online', 0) === 1;
        $alive    = (int) $getVal('alive', 0) === 1;
        $sdStatus = (int) $getVal('sd_status', 0);

        $curVeilleuse  = (int) $getVal('veilleuse', 0);
        $lastVeilleuse = (int) $this->getCache('last_veilleuse', 0);
        if ($curVeilleuse > 0 && $lastVeilleuse !== $curVeilleuse) {
            $lastVeilleuse = $curVeilleuse;
            $this->setCache('last_veilleuse', $lastVeilleuse);
        }
        if ($lastVeilleuse <= 0) {
            $lastVeilleuse = 50;
        }

        $nextOpen  = trim((string) $getVal('next_open_time', '--:--'));
        $nextClose = trim((string) $getVal('next_close_time', '--:--'));
        $hasOpen   = ($nextOpen !== '' && $nextOpen !== '--:--');
        $hasClose  = ($nextClose !== '' && $nextClose !== '--:--');
        $scheduleDisplay = $hasOpen ? 'block' : ($hasClose ? 'block' : 'none');

        $facesMiniHtml = '';
        foreach (explode(';', self::getFaceListValue()) as $entry) {
            if (strpos($entry, '|') === false) {
                continue;
            }
            list($fKey, $fLabel) = explode('|', $entry, 2);
            $facesMiniHtml .= self::buildMiniFaceSvg($fKey, $fLabel, $rgb);
        }

        $musicOptionsHtml = '<option value="">-- Choisir une musique --</option>';
        $playSelCmd = $this->getCmd('action', 'play_selectmusic');
        if (is_object($playSelCmd)) {
            $listVal = (string) $playSelCmd->getConfiguration('listValue', '');
            foreach (explode(';', $listVal) as $item) {
                if (strpos($item, '|') === false) {
                    continue;
                }
                list($val, $lbl) = explode('|', $item, 2);
                $musicOptionsHtml .= '<option value="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '">'
                                  . htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') . '</option>';
            }
        }

        $curMusicMode = (int) $getVal('MusicMode', 0);
        $musicModeOptionsHtml = '';
        foreach (self::MUSIC_MODES as $mVal => $mLbl) {
            $sel = ($mVal === $curMusicMode) ? ' selected' : '';
            $musicModeOptionsHtml .= '<option value="' . $mVal . '"' . $sel . '>' . htmlspecialchars($mLbl, ENT_QUOTES, 'UTF-8') . '</option>';
        }

        $alarmsDrawerHtml = '';
        $eventListJson = (string) $getVal('event_list', '[]');
        $alarms = json_decode($eventListJson, true);
        if (is_array($alarms) && count($alarms) > 0) {
            foreach ($alarms as $al) {
                $aid = $al['id'] ?? '';
                if ($aid === '') {
                    continue;
                }
                $state    = !empty($al['enabled']) ? '1' : '0';
                $btnClass = ($state === '1') ? 'btn-success' : 'btn-default';
                $btnLabel = ($state === '1') ? 'ON' : 'OFF';
                $label    = htmlspecialchars(($al['time'] ?? '') . ' – ' . ($al['name'] ?? 'Réveil'), ENT_QUOTES, 'UTF-8');

                $alarmsDrawerHtml .= '<div class="jeeremi-alarm-item">'
                    . '<span>' . $label . '</span>'
                    . '<button type="button" class="btn btn-xs ' . $btnClass . ' jeeremi-alarm-toggle"'
                    . ' data-alarm-id="' . htmlspecialchars($aid, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-state="' . $state . '">'
                    . $btnLabel . '</button></div>';
            }
        } else {
            $alarmsDrawerHtml = '<div style="text-align:center;opacity:0.7;">Aucun réveil configuré</div>';
        }

        $replace['#refresh_id#']          = $getId('action', 'refresh');
        $replace['#veilleuse_id#']        = $getId('info', 'veilleuse');
        $replace['#veilleuse_val#']       = $curVeilleuse;
        $replace['#last_veilleuse_val#']  = $lastVeilleuse;
        $replace['#set_veilleuse_id#']    = $getId('action', 'set_veilleuse');
        $replace['#light_min_id#']        = $getId('info', 'light_min');
        $replace['#light_min_val#']       = (int) $getVal('light_min', 0);
        $replace['#set_light_min_id#']    = $getId('action', 'set_light_min');
        $replace['#noise_id#']            = $getId('info', 'noise_threshold');
        $replace['#noise_val#']           = (int) $getVal('noise_threshold', 0);
        $replace['#set_noise_id#']        = $getId('action', 'set_noise_threshold');
        $replace['#face_id#']             = $getId('info', 'face');
        $replace['#face_val#']            = htmlspecialchars($visual['face'], ENT_QUOTES, 'UTF-8');
        $replace['#set_face_id#']         = $getId('action', 'set_face');
        $replace['#bg_rgb_id#']           = $getId('info', 'background_color_rgb');
        $replace['#bg_rgb#']              = $rgb;
        $replace['#temp_id#']             = $getId('info', 'temperature');
        $replace['#temp_val#']            = htmlspecialchars((string) $getVal('temperature', '--'), ENT_QUOTES, 'UTF-8');
        $replace['#vol_id#']              = $getId('info', 'volume');
        $replace['#vol_val#']             = (int) $getVal('volume', 0);
        $replace['#set_vol_id#']          = $getId('action', 'set_volume');
        $replace['#play_selectmusic_id#'] = $getId('action', 'play_selectmusic');
        $replace['#stop_music_id#']       = $getId('action', 'stop_music');
        $replace['#music_mode_id#']       = $getId('info', 'MusicMode');
        $replace['#set_music_mode_id#']   = $getId('action', 'set_music_mode');
        $replace['#music_mode_options#']  = $musicModeOptionsHtml;
        $replace['#event_list_id#']       = $getId('info', 'event_list');
        $replace['#event_enable_id#']     = $getId('action', 'event_enable');
        $replace['#event_disable_id#']    = $getId('action', 'event_disable');
        $replace['#next_open_id#']        = $getId('info', 'next_open_time');
        $replace['#next_open#']           = htmlspecialchars($nextOpen, ENT_QUOTES, 'UTF-8');
        $replace['#next_close_id#']       = $getId('info', 'next_close_time');
        $replace['#next_close#']          = htmlspecialchars($nextClose, ENT_QUOTES, 'UTF-8');
        $replace['#schedule_display#']    = $scheduleDisplay;
        $replace['#online_id#']           = $getId('info', 'online');
        $replace['#online_class#']        = $online ? 'is-ok' : 'is-ko';
        $replace['#alive_id#']            = $getId('info', 'alive');
        $replace['#alive_class#']         = $alive ? 'is-ok' : 'is-ko';
        $replace['#sd_status_id#']        = $getId('info', 'sd_status');
        $replace['#sd_label#']            = ($sdStatus === 0) ? 'OK' : ('Erreur #' . $sdStatus);
        $replace['#sd_warn_display#']     = ($sdStatus > 0) ? 'block' : 'none';
        $replace['#ip_val#']              = htmlspecialchars((string) $getVal('IP', 'n/a'), ENT_QUOTES, 'UTF-8');
        $replace['#rssi_val#']            = htmlspecialchars((string) $getVal('RSSI', 'n/a'), ENT_QUOTES, 'UTF-8');
        $replace['#wifi_reco_val#']       = htmlspecialchars((string) $getVal('day_reconnection_count', '0'), ENT_QUOTES, 'UTF-8');
        $replace['#wifi_deco_val#']       = htmlspecialchars((string) $getVal('day_disconnection_time', '0'), ENT_QUOTES, 'UTF-8');
        $replace['#fw_val#']              = htmlspecialchars((string) $getVal('firmware_version', 'n/a'), ENT_QUOTES, 'UTF-8');
        $replace['#bt_val#']              = htmlspecialchars((string) $getVal('bluetooth_version', 'n/a'), ENT_QUOTES, 'UTF-8');
        $replace['#last_update_id#']      = $getId('info', 'last_update');
        $replace['#last_update_val#']     = htmlspecialchars((string) $getVal('last_update', ''), ENT_QUOTES, 'UTF-8');
        $replace['#faces_mini_html#']     = $facesMiniHtml;
        $replace['#music_options_html#']  = $musicOptionsHtml;
        $replace['#alarms_drawer_html#']  = $alarmsDrawerHtml;
        $replace['#clock_svg#']           = self::renderRemiClockSvg();
        $replace['#clock_hour#']          = date('G');
        $replace['#clock_min#']           = date('i');

        $html = template_replace($replace, $template);
        return $this->postToHtml($_version, $html);
    }

    public function dumpApiToLog() {
        $id = $this->getLogicalId();
        $remi = self::callApi(function ($token) use ($id) {
            return JeeRemiApi::remiInfo($token, $id);
        });
        $faces = self::callApi(function ($token) {
            return JeeRemiApi::listFaces($token);
        });
        $alarms = self::callApi(function ($token) use ($id) {
            return JeeRemiApi::listAlarms($token, $id);
        });
        $user = self::callApi(function ($token) {
            $userId = config::byKey('userId', 'JeeRemi', '');
            return $userId ? JeeRemiApi::userInfo($token, $userId) : false;
        });

        if (is_array($user)) {
            foreach (['username', 'email', 'sessionToken', 'password'] as $secretKey) {
                if (isset($user[$secretKey])) {
                    $user[$secretKey] = '***MASQUÉ***';
                }
            }
        }

        $ts = date('Y-m-d H:i:s');
        $lines = [
            "[$ts][DUMP] === DUMP API REMI $id ===",
            "[$ts][DUMP] Remi: " . json_encode($remi, JSON_UNESCAPED_UNICODE),
            "[$ts][DUMP] Faces: " . json_encode($faces, JSON_UNESCAPED_UNICODE),
            "[$ts][DUMP] User: " . json_encode($user, JSON_UNESCAPED_UNICODE),
        ];
        if (is_array($alarms) && count($alarms) > 0) {
            $lines[] = "[$ts][DUMP] EventSample: " . json_encode($alarms[0], JSON_UNESCAPED_UNICODE);
        }

        $logFile = log::getPathToLog('JeeRemi');
        @file_put_contents($logFile, implode("\n", $lines) . "\n", FILE_APPEND);
        return ['remi' => $remi, 'faces' => $faces];
    }

    private function handleSyncError($errorMsg) {
        $errors = (int) $this->getCache('consecutive_errors', 0) + 1;
        $this->setCache('consecutive_errors', $errors);

        if ($errors >= 3) {
            log::add('JeeRemi', 'error', sprintf('Échec persistant avec REMI %s (%d tentatives) : %s', $this->getName(), $errors, $errorMsg));
        } else {
            log::add('JeeRemi', 'warning', sprintf('Échec temporaire (%d/3) avec REMI %s : %s', $errors, $this->getName(), $errorMsg));
        }
    }

    private function handleSyncSuccess() {
        if ((int) $this->getCache('consecutive_errors', 0) > 0) {
            log::add('JeeRemi', 'info', 'Connexion rétablie avec REMI ' . $this->getName() . '.');
            $this->setCache('consecutive_errors', 0);
        }
    }
}
