<?php

class JeeRemiApi {

    const API_BASE_URL = 'https://remi2.urbanhello.com/parse';
    const PARSE_APP_ID = 'jf1a0bADt5fq';
    const REQUEST_TIMEOUT = 15;
    const CONNECT_TIMEOUT = 5;
    const MAX_GET_RETRIES = 3;
    const LIVEQUERY_TTL_SECONDS = 3600;

    public static $DEFAULT_FACE_MAP = [
        'awakeFace'     => 'fIjF0yWRxX',
        'sleepyFace'    => 'rnAltoFwYC',
        'semiAwakeFace' => '9faiiPGBVv',
        'blankFace'     => 'GDaZOVdRqj',
        'smilyFace'     => 'd712mdpZ0v',
    ];

    private static $ch = null;
    private static $lastHttpCode = 0;
    private static $lastParseCode = null;
    private static $lastError = '';

    public static function getLastHttpCode() {
        return self::$lastHttpCode;
    }

    public static function getLastParseCode() {
        return self::$lastParseCode;
    }

    public static function getLastError() {
        return self::$lastError;
    }

    public static function isSessionInvalid() {
        if (self::$lastParseCode === 209) {
            return true;
        }
        return in_array(self::$lastHttpCode, [401, 403], true);
    }

    private static function getCurlHandle() {
        if (self::$ch === null) {
            self::$ch = curl_init();
        }
        return self::$ch;
    }

    private static function resetCurlHandle() {
        self::$ch = null;
    }

    public static function rawGet($endpoint, $token, $query = null) {
        return self::request('GET', $endpoint, $token, null, $query);
    }

    private static function request($method, $endpoint, $token = null, $body = null, $query = null) {
        if (!function_exists('curl_init')) {
            self::$lastError = 'Extension PHP cURL manquante';
            log::add('JeeRemi', 'error', self::$lastError);
            return false;
        }

        self::$lastHttpCode = 0;
        self::$lastParseCode = null;
        self::$lastError = '';

        $url = self::API_BASE_URL . $endpoint;
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }

        $headers = [
            'X-Parse-Application-Id: ' . self::PARSE_APP_ID,
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($token !== null && $token !== '') {
            $headers[] = 'X-Parse-Session-Token: ' . $token;
        }

        $isGet = (strtoupper($method) === 'GET');
        $maxAttempts = $isGet ? self::MAX_GET_RETRIES : 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = self::getCurlHandle();
            curl_reset($ch);

            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_CUSTOMREQUEST  => strtoupper($method),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'JeeRemi/1.4 (Jeedom)',
            ]);

            if ($body !== null) {
                $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
            }

            $rawResponse = curl_exec($ch);
            $curlErrno   = curl_errno($ch);
            $curlError   = curl_error($ch);
            $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            self::$lastHttpCode = $httpCode;

            $networkFailed = ($curlErrno !== 0);
            if ($rawResponse === false) {
                $networkFailed = true;
            }
            if ($networkFailed) {
                self::resetCurlHandle();
                self::$lastError = sprintf('Serveur UrbanHello injoignable (cURL %d: %s)', $curlErrno, $curlError);
                if ($attempt < $maxAttempts) {
                    log::add('JeeRemi', 'debug', sprintf('Tentative %d/%d échouée (%s %s) : %s', $attempt, $maxAttempts, $method, $endpoint, self::$lastError));
                    usleep($attempt * 400000);
                    continue;
                }
                log::add('JeeRemi', 'warning', sprintf('Échec appel API %s %s : %s', $method, $endpoint, self::$lastError));
                return false;
            }

            $trimmed = ltrim((string) $rawResponse);
            $isHtml = false;
            if ($trimmed !== '') {
                if ($trimmed[0] === '<') {
                    $isHtml = true;
                } elseif (stripos($trimmed, '<!doctype') === 0) {
                    $isHtml = true;
                }
            }

            if (in_array($httpCode, [429, 500, 502, 503, 504], true)) {
                self::resetCurlHandle();
                self::$lastError = sprintf('Serveur UrbanHello temporairement indisponible (HTTP %d)', $httpCode);
                if ($attempt < $maxAttempts) {
                    log::add('JeeRemi', 'debug', sprintf('HTTP %d sur %s %s, nouvelle tentative %d/%d', $httpCode, $method, $endpoint, $attempt + 1, $maxAttempts));
                    usleep($attempt * 500000);
                    continue;
                }
                log::add('JeeRemi', 'warning', sprintf('%s sur %s %s', self::$lastError, $method, $endpoint));
                return false;
            }

            if ($isHtml) {
                self::resetCurlHandle();
                self::$lastError = sprintf('Réponse HTML inattendue du serveur UrbanHello (HTTP %d)', $httpCode);
                log::add('JeeRemi', 'warning', sprintf('%s sur %s %s', self::$lastError, $method, $endpoint));
                return false;
            }

            $decoded = ($rawResponse === '') ? [] : json_decode($rawResponse, true);

            $isHttpError = ($httpCode < 200);
            if ($httpCode >= 300) {
                $isHttpError = true;
            }
            if ($isHttpError) {
                if (is_array($decoded) && isset($decoded['code'])) {
                    self::$lastParseCode = (int) $decoded['code'];
                }
                $apiMsg = (is_array($decoded) && isset($decoded['error'])) ? $decoded['error'] : substr($trimmed, 0, 200);
                self::$lastError = sprintf('HTTP %d (Parse %s): %s', $httpCode, self::$lastParseCode ?? 'n/a', $apiMsg);

                $logLevel = self::isSessionInvalid() ? 'info' : 'warning';
                log::add('JeeRemi', $logLevel, sprintf('API %s %s -> %s', $method, $endpoint, self::$lastError));
                return false;
            }

            if ($rawResponse !== '' && json_last_error() !== JSON_ERROR_NONE) {
                self::$lastError = 'Réponse JSON invalide';
                log::add('JeeRemi', 'warning', sprintf('JSON invalide sur %s %s', $method, $endpoint));
                return false;
            }

            log::add('JeeRemi', 'debug', sprintf('API OK %s %s (HTTP %d)', $method, $endpoint, $httpCode));
            return is_array($decoded) ? $decoded : [];
        }

        return false;
    }

    public static function login($username, $password) {
        if ($username === null || $password === null) {
            self::$lastError = 'Identifiants vides';
            return false;
        }
        if (in_array('', [(string) $username, (string) $password], true)) {
            self::$lastError = 'Identifiants vides';
            return false;
        }
        return self::request('POST', '/login', null, [
            'username' => (string) $username,
            'password' => (string) $password,
        ]);
    }

    public static function userInfo($token, $userObjectId, $attribute = null) {
        if (empty($token) or empty($userObjectId)) {
            return false;
        }
        $data = self::request('GET', '/users/' . rawurlencode($userObjectId), $token);
        if ($data === false) {
            return false;
        }
        return ($attribute !== null) ? ($data[$attribute] ?? null) : $data;
    }

    public static function remiInfo($token, $remiId, $attribute = null) {
        if (empty($token) or empty($remiId)) {
            return false;
        }
        $data = self::request('GET', '/classes/Remi/' . rawurlencode($remiId), $token);
        if ($data === false) {
            return false;
        }
        return ($attribute !== null) ? ($data[$attribute] ?? null) : $data;
    }

    /**
     * Met à jour un objet Remi et maintient le canal LiveQuery actif (1h) pour une réactivité immédiate.
     */
    public static function updateRemi($token, $remiId, array $payload, $keepLiveQuery = true) {
        if (empty($token) or empty($remiId) or empty($payload)) {
            return false;
        }
        if ($keepLiveQuery && !isset($payload['livequery_connect_req_at'])) {
            $payload['livequery_connect_req_at'] = time() + self::LIVEQUERY_TTL_SECONDS;
        }
        return self::request('PUT', '/classes/Remi/' . rawurlencode($remiId), $token, $payload);
    }

    public static function setLuminosity($token, $remiId, $level) {
        $val = max(0, min(100, (int) $level));
        return self::updateRemi($token, $remiId, ['luminosity' => $val]);
    }

    public static function setNightLuminosity($token, $remiId, $level) {
        $val = max(0, min(10, (int) $level));
        return self::updateRemi($token, $remiId, ['light_min' => $val]);
    }

    public static function setVolume($token, $remiId, $level) {
        $val = max(0, min(100, (int) $level));
        return self::updateRemi($token, $remiId, ['volume' => $val]);
    }

    public static function setMusicMode($token, $remiId, $mode) {
        $val = max(0, min(3, (int) $mode));
        return self::updateRemi($token, $remiId, ['musicMode' => $val]);
    }

    public static function setNoiseThreshold($token, $remiId, $level) {
        $val = max(0, min(250, (int) $level));
        return self::updateRemi($token, $remiId, ['noise_notification_threshold' => $val]);
    }

    public static function setBackgroundColor($token, $remiId, array $rgb) {
        if (count($rgb) !== 3) {
            return false;
        }
        $clean = array_map(function ($c) {
            return max(0, min(255, (int) $c));
        }, array_values($rgb));
        return self::updateRemi($token, $remiId, ['background_color' => $clean]);
    }

    public static function listFaces($token) {
        if (empty($token)) {
            return false;
        }
        $data = self::request('GET', '/classes/Face', $token);
        if ($data === false) {
            return false;
        }
        return isset($data['results']) && is_array($data['results']) ? $data['results'] : [];
    }

    public static function setFace($token, $remiId, $faceNameOrId, array $faceMap = null) {
        $map = ($faceMap !== null && !empty($faceMap)) ? $faceMap : self::$DEFAULT_FACE_MAP;
        if (isset($map[$faceNameOrId])) {
            $faceId = $map[$faceNameOrId];
        } elseif (in_array($faceNameOrId, $map, true)) {
            $faceId = (string) $faceNameOrId;
        } elseif (preg_match('/^[A-Za-z0-9]{6,20}$/', (string) $faceNameOrId)) {
            $faceId = (string) $faceNameOrId;
        } else {
            self::$lastError = 'Visage inconnu : ' . $faceNameOrId;
            return false;
        }

        return self::updateRemi($token, $remiId, [
            'face' => [
                '__type'    => 'Pointer',
                'className' => 'Face',
                'objectId'  => $faceId,
            ],
        ]);
    }

    public static function getFace($token, $remiId, array $faceMap = null) {
        $remi = self::remiInfo($token, $remiId);
        if (!is_array($remi)) {
            return false;
        }
        $fid = $remi['face']['objectId'] ?? null;
        $map = ($faceMap !== null && !empty($faceMap)) ? $faceMap : self::$DEFAULT_FACE_MAP;
        $inv = array_flip($map);
        return $inv[$fid] ?? ($fid ?: 'UnknownFace');
    }

    public static function playMusic($token, $remiId, $filename) {
        return self::updateRemi($token, $remiId, [
            'musicPath' => ((string) $filename) . ':play',
        ]);
    }

    public static function stopMusic($token, $remiId) {
        return self::updateRemi($token, $remiId, [
            'musicPath' => 'pause:0',
        ]);
    }

    public static function listMusics($token, $remiId) {
        if (empty($token) or empty($remiId)) {
            return false;
        }
        $where = [
            'REMI' => [
                '__type'    => 'Pointer',
                'className' => 'Remi',
                'objectId'  => $remiId,
            ],
        ];
        $data = self::request('GET', '/classes/Music', $token, null, [
            'where' => json_encode($where),
            'limit' => 200,
        ]);
        if ($data === false) {
            return false;
        }

        $results = [];
        foreach ($data['results'] ?? [] as $music) {
            if (isset($music['name'])) {
                $results[] = [
                    'name' => $music['name'],
                    'path' => $music['path'] ?? '',
                ];
            }
        }
        usort($results, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $results;
    }

    public static function listAlarms($token, $remiId) {
        if (empty($token) or empty($remiId)) {
            return false;
        }
        $where = [
            'remi' => [
                '__type'    => 'Pointer',
                'className' => 'Remi',
                'objectId'  => $remiId,
            ],
        ];
        $data = self::request('GET', '/classes/Event', $token, null, [
            'where' => json_encode($where),
            'limit' => 100,
        ]);
        if ($data === false) {
            return false;
        }
        return isset($data['results']) && is_array($data['results']) ? $data['results'] : [];
    }

    public static function setAlarmEnabled($token, $alarmId, $enabled) {
        return self::updateEvent($token, $alarmId, [
            'enabled' => (bool) $enabled,
        ]);
    }

    public static function updateEvent($token, $eventId, array $payload) {
        if (empty($token) or empty($eventId) or empty($payload)) {
            return false;
        }
        return self::request('PUT', '/classes/Event/' . rawurlencode($eventId), $token, $payload);
    }

    public static function createEvent($token, $remiId, array $payload) {
        if (empty($token) or empty($remiId)) {
            return false;
        }
        $payload['remi'] = [
            '__type'    => 'Pointer',
            'className' => 'Remi',
            'objectId'  => $remiId,
        ];
        return self::request('POST', '/classes/Event', $token, $payload);
    }

    public static function deleteEvent($token, $eventId) {
        if (empty($token) or empty($eventId)) {
            return false;
        }
        return self::request('DELETE', '/classes/Event/' . rawurlencode($eventId), $token);
    }
}
