<?php
require_once dirname(__FILE__) . '/../api/urbanhello_api_wrapper.php';

class JeeRemiCmd extends cmd {

    public function execute($_options = []) {
        $eq = $this->getEqLogic();
        if (!is_object($eq)) {
            throw new Exception('Équipement JeeRemi introuvable.');
        }

        $remiId = $eq->getLogicalId();
        $logical = $this->getLogicalId();

        try {
            switch ($logical) {
                case 'refresh':
                    return $eq->updateInfos(true);

                case 'refresh_musics':
                    return $eq->syncMusics();

                case 'set_veilleuse':
                    $value = max(0, min(100, (int) ($_options['slider'] ?? 0)));
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $value) {
                        return JeeRemiApi::setLuminosity($token, $remiId, $value);
                    });
                    if ($result === false) {
                        throw new Exception('Échec réglage veilleuse : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('veilleuse', $value);
                    if ($value > 0) {
                        $eq->setCache('last_veilleuse', $value);
                    }
                    return $result;

                case 'set_light_min':
                    $sourceValue = max(0, min(100, (int) ($_options['slider'] ?? 0)));
                    $apiValue = (int) round(($sourceValue / 100) * 10);
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $apiValue) {
                        return JeeRemiApi::setNightLuminosity($token, $remiId, $apiValue);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de régler la luminosité nuit : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('light_min', $apiValue * 10);
                    return $result;

                case 'set_volume':
                    $value = max(0, min(100, (int) ($_options['slider'] ?? 0)));
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $value) {
                        return JeeRemiApi::setVolume($token, $remiId, $value);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de régler le volume : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('volume', $value);
                    return $result;

                case 'set_noise_threshold':
                    $value = max(0, min(250, (int) ($_options['slider'] ?? 0)));
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $value) {
                        return JeeRemiApi::setNoiseThreshold($token, $remiId, $value);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de régler le seuil de bruit : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('noise_threshold', $value);
                    return $result;

                case 'set_music_mode':
                    if (!isset($_options['select']) || $_options['select'] === '') {
                        throw new Exception('Aucun mode de lecture sélectionné.');
                    }
                    $mode = max(0, min(3, (int) $_options['select']));
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $mode) {
                        return JeeRemiApi::setMusicMode($token, $remiId, $mode);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de changer le mode de lecture : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('MusicMode', (string) $mode);
                    $eq->checkAndUpdateCmd('music_mode_label', JeeRemi::MUSIC_MODES[$mode] ?? ('Mode ' . $mode));
                    return $result;

                case 'set_background_color':
                    $color = $_options['select'] ?? '';
                    if (!isset(JeeRemi::COLOR_MAP[$color])) {
                        throw new Exception('Couleur invalide : ' . $color);
                    }
                    $rgb = JeeRemi::COLOR_MAP[$color];
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $rgb) {
                        return JeeRemiApi::setBackgroundColor($token, $remiId, $rgb);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de changer la couleur : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('background_color', $color);
                    $eq->checkAndUpdateCmd('background_color_rgb', implode(',', $rgb));
                    return $result;

                case 'awakeFace':
                case 'sleepyFace':
                case 'semiAwakeFace':
                case 'blankFace':
                case 'smilyFace':
                case 'set_face':
                    $face = ($logical === 'set_face') ? ($_options['select'] ?? '') : $logical;
                    if ($face === '') {
                        throw new Exception('Aucun visage sélectionné.');
                    }
                    $faceMap = JeeRemi::getFaceMap();
                    if (!isset($faceMap[$face])) {
                        JeeRemi::syncFaces();
                        $faceMap = JeeRemi::getFaceMap();
                    }
                    if (!isset($faceMap[$face])) {
                        throw new Exception('Le visage "' . $face . '" n\'est pas disponible sur ce compte UrbanHello.');
                    }

                    $result = JeeRemi::callApi(function ($token) use ($remiId, $face, $faceMap) {
                        return JeeRemiApi::setFace($token, $remiId, $face, $faceMap);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de changer le visage : ' . JeeRemiApi::getLastError());
                    }

                    $actualFace = $eq->syncFaceFromApi();
                    if ($actualFace !== false) {
                        if ($actualFace !== $face) {
                            log::add('JeeRemi', 'warning', sprintf(
                                '[%s] Visage demandé "%s" non retenu par l\'API UrbanHello (visage réellement actif : "%s").',
                                $eq->getName(),
                                $face,
                                $actualFace
                            ));
                        }
                    } else {
                        $eq->checkAndUpdateCmd('face', $face);
                        $eq->checkAndUpdateCmd('Visage_num', JeeRemi::FACE_NUM_MAP[$face] ?? 0);
                    }
                    return $result;

                case 'play_music':
                case 'play_selectmusic':
                    $track = ($logical === 'play_selectmusic')
                        ? (string) ($_options['select'] ?? '')
                        : (string) ($_options['message'] ?? '');
                    if ($track === '') {
                        throw new Exception('Aucune musique spécifiée.');
                    }
                    $result = JeeRemi::callApi(function ($token) use ($remiId, $track) {
                        return JeeRemiApi::playMusic($token, $remiId, $track);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de lancer la musique : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('MusicPath', $track . ':play');
                    return $result;

                case 'stop_music':
                    $result = JeeRemi::callApi(function ($token) use ($remiId) {
                        return JeeRemiApi::stopMusic($token, $remiId);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible d\'arrêter la musique : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('MusicPath', 'pause:0');
                    return $result;

                case 'event_enable':
                case 'event_disable':
                    if (empty($_options['select'])) {
                        throw new Exception('Aucun réveil sélectionné.');
                    }
                    $enabled = ($logical === 'event_enable');
                    $alarmId = (string) $_options['select'];
                    $result = JeeRemi::callApi(function ($token) use ($alarmId, $enabled) {
                        return JeeRemiApi::setAlarmEnabled($token, $alarmId, $enabled);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de modifier l\'état du réveil : ' . JeeRemiApi::getLastError());
                    }
                    $eq->checkAndUpdateCmd('alarm_' . $alarmId, $enabled ? 1 : 0);
                    $eq->updateInfos(false);
                    return $result;

                case 'event_set_param':
                    $title = trim((string) ($_options['title'] ?? ''));
                    $message = trim((string) ($_options['message'] ?? ''));
                    $alarmId = preg_replace('/^alarm_/', '', $title);
                    if ($alarmId === '') {
                        throw new Exception('ID de réveil manquant dans le titre.');
                    }
                    $payload = $eq->parseEventMessage($message);
                    if (empty($payload)) {
                        throw new Exception('Format invalide pour event_set_param.');
                    }
                    $result = JeeRemi::callApi(function ($token) use ($alarmId, $payload) {
                        return JeeRemiApi::updateEvent($token, $alarmId, $payload);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de modifier le réveil : ' . JeeRemiApi::getLastError());
                    }
                    $eq->updateInfos(false);
                    return $result;

                case 'event_create':
                    $name = trim((string) ($_options['title'] ?? '')) ?: 'Réveil';
                    $message = trim((string) ($_options['message'] ?? ''));
                    $payload = $eq->parseEventMessage($message);

                    if (empty($payload['event_time'])) {
                        throw new Exception('Heure obligatoire pour créer un réveil (ex: "07:30" ou "time=07:30;volume=50").');
                    }

                    $defaults = [
                        'name'       => $name,
                        'enabled'    => true,
                        'recurrence' => [0, 0, 0, 0, 0, 0, 0],
                        'brightness' => 50,
                        'volume'     => 50,
                        'length_min' => 0,
                    ];
                    $finalPayload = array_merge($defaults, $payload);
                    if (empty($finalPayload['name'])) {
                        $finalPayload['name'] = $name;
                    }

                    $result = JeeRemi::callApi(function ($token) use ($remiId, $finalPayload) {
                        return JeeRemiApi::createEvent($token, $remiId, $finalPayload);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de créer le réveil : ' . JeeRemiApi::getLastError());
                    }
                    $eq->updateInfos(false);
                    return $result;

                case 'event_delete':
                    if (empty($_options['select'])) {
                        throw new Exception('Aucun réveil sélectionné à supprimer.');
                    }
                    $alarmId = (string) $_options['select'];
                    $result = JeeRemi::callApi(function ($token) use ($alarmId) {
                        return JeeRemiApi::deleteEvent($token, $alarmId);
                    });
                    if ($result === false) {
                        throw new Exception('Impossible de supprimer le réveil : ' . JeeRemiApi::getLastError());
                    }
                    $eq->updateInfos(false);
                    return $result;

                default:
                    throw new Exception('Commande non gérée : ' . $logical);
            }
        } catch (Exception $e) {
            log::add('JeeRemi', 'error', sprintf('[%s] Erreur commande %s : %s', $eq->getName(), $logical, $e->getMessage()));
            throw $e;
        }
    }
}
