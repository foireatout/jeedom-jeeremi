# Plugin JeeRemi pour Jeedom

## Description

Le plugin **JeeRemi** permet d'intégrer et de contrôler les réveils connectés **REMI** de la marque **UrbanHello** directement depuis votre installation Jeedom, avec un moteur **100 % PHP (sans aucune dépendance Python)**.

Avec ce plugin, vous pouvez :
- **Piloter vos REMI depuis un widget Dashboard dédié** (visuel fidèle avec halo de veilleuse dynamique, affichage de l'heure sans zéro à gauche avant 10 h comme sur l'appareil, sélecteur visuel de visages, tiroirs Musique, Réveils et Réglages, alertes carte SD et diagnostics WiFi/Firmware au survol).
- **Recevoir les mises à jour en temps réel** grâce au service LiveQuery intégré (démon WebSocket PHP), avec **repli automatique toutes les 15 minutes** (`cron15`) si le service est arrêté ou si le cloud UrbanHello est momentanément indisponible.
- **Contrôler la luminosité** de la veilleuse et de l'écran de nuit (`light_min`).
- **Gérer le volume, la lecture et le mode musical** des pistes stockées sur l'appareil.
- **Changer l'expression du visage** affiché (éveillé, endormi, semi-ouvert, blanc, Smiley).
- **Activer, désactiver, créer, modifier ou supprimer les réveils programmés** et afficher les prochains horaires d'ouverture et de fermeture.
- **Surveiller la température de la pièce, le seuil d'alerte bruit, l'état en ligne, la carte SD et les versions firmware/Bluetooth.**

---

## Installation et configuration

Une fois le plugin installé depuis le Market Jeedom *(aucune installation de dépendance n'est nécessaire)* :

1. Ouvrez la page de configuration du plugin (**Plugins → Gestion des plugins → JeeRemi**).
2. Renseignez votre **identifiant (email)** et votre **mot de passe UrbanHello**.
3. Cliquez sur **Tester la connexion** pour vérifier vos identifiants sans modifier la configuration enregistrée (facultatif).
4. Cliquez sur **Sauvegarder, synchroniser et lancer**.

> Le plugin valide la connexion, enregistre vos identifiants, crée un équipement par réveil REMI associé à votre compte et démarre le service temps réel. Le service reste verrouillé tant que l'identifiant et le mot de passe ne sont pas renseignés.

Vos équipements apparaissent dans **Plugins → Communication → JeeRemi** avec la couleur configurée sur l'application UrbanHello. Vous pouvez les renommer librement sans que la synchronisation suivante n'écrase leur nom.

### Fonctionnement hybride (démon temps réel + repli classique)
- **Avec le service actif :** les changements effectués depuis l'application mobile ou le REMI remontent en direct sur Jeedom via WebSocket (`Parse LiveQuery`). En cas d'indisponibilité temporaire des serveurs UrbanHello (`502`/`504`/timeout), le service applique une attente progressive (de 30 s à 5 min) pour ne pas surcharger leur infrastructure.
- **Sans le service (mode classique) :** le plugin reste 100 % utilisable même si vous arrêtez le démon. La tâche planifiée `cron15` assure automatiquement le rafraîchissement toutes les 15 minutes (ainsi que le rattrapage si le démon est silencieux depuis plus de 20 minutes), et `cronDaily` actualise quotidiennement la liste des visages et des musiques.

### Mise à jour depuis la version 1.2.x
La migration vers la v1.3.0 est entièrement transparente :
- Tous les IDs de commandes existants sont conservés (vos scénarios, virtuels et historiques restent fonctionnels).
- L'ancien environnement Python (`resources/python_venv`) est supprimé automatiquement lors de la mise à jour.

---

## Fonctionnalités et commandes disponibles

### État, capteurs et rafraîchissement
- `online` (info / binary) : Le REMI est-il en ligne ?
- `alive` (info / binary) : Le REMI est-il actif sur le cloud UrbanHello ?
- `temperature` (info / numeric, °C) : Température relevée par le REMI.
- `last_update` (info / string) : Date et heure de la dernière mise à jour sur Jeedom.
- `refresh` (action / other) : Force un rafraîchissement complet depuis UrbanHello.

### Luminosité
- `veilleuse` (info / numeric, 0–100 %) : Niveau actuel de la veilleuse.
- `set_veilleuse` (action / slider, 0–100 %) : Règle la luminosité de la veilleuse.
- `light_min` (info / numeric, 0–100 %) : Luminosité de l'écran dans le noir (pas de 10).
- `set_light_min` (action / slider, 0–100 %) : Règle la luminosité de l'écran dans le noir (arrondie au pas de 10).

### Volume et musique
- `volume` (info / numeric, 0–100 %) : Volume actuel du REMI.
- `set_volume` (action / slider, 0–100 %) : Règle le volume.
- `music_list` (info / string) : Liste des musiques stockées sur la carte SD (JSON).
- `play_selectmusic` (action / select) : Lance la lecture d'une musique de la liste.
- `play_music` (action / message) : Lance la lecture du fichier MP3 indiqué dans le champ Message.
- `stop_music` (action / other) : Arrête la lecture en cours.
- `MusicPath` (info / string) : Fichier en cours de lecture ou chargé.
- `MusicMode` (info / string) : Code du mode de lecture (`0` = Normal, `1` = Piste unique, `2` = Répéter la piste, `3` = Répéter la playlist).
- `music_mode_label` (info / string) : Libellé lisible du mode de lecture.
- `set_music_mode` (action / select) : Change le mode de lecture musicale.
- `refresh_musics` (action / other) : Resynchronise la liste des musiques de la carte SD.

### Visages
- `face` (info / string) : Identifiant du visage affiché (`awakeFace`, `sleepyFace`, `semiAwakeFace`, `blankFace`, `smilyFace`).
- `Visage_num` (info / numeric) : Numéro du visage (`1` = Éveillé, `2` = Endormi, `3` = Semi-ouvert, `4` = Blanc, `5` = Smiley).
- `set_face` (action / select) : Applique un visage depuis la liste.
- `awakeFace` / `sleepyFace` / `semiAwakeFace` / `blankFace` / `smilyFace` (actions / other) : Actions directes pour chaque visage.

### Réveils (alarmes / events)
- `alarm_XXXXX` (info / binary) : État de chaque réveil programmé (`0` = désactivé, `1` = activé).
- `event_list` (info / string) : Liste détaillée des réveils programmés au format JSON.
- `next_open_time` (info / string) : Prochain horaire d'ouverture des yeux.
- `next_close_time` (info / string) : Prochain horaire de fermeture des yeux.
- `event_enable` (action / select) : Active un réveil sélectionné dans la liste.
- `event_disable` (action / select) : Désactive un réveil sélectionné dans la liste.
- `event_delete` (action / select) : Supprime un réveil sélectionné dans la liste.
- `event_create` (action / message) : Crée un nouveau réveil.
- `event_set_param` (action / message) : Modifie un ou plusieurs paramètres d'un réveil existant (voir détails ci-dessous).

### Bruit / Babyphone
- `noise_threshold` (info / numeric, 0–250) : Seuil actuel d'alerte sonore.
- `set_noise_threshold` (action / slider, 0–250) : Règle le seuil d'alerte sonore.
- `noise_notification_subscribers` (info / numeric) : Nombre d'appareils abonnés aux notifications de bruit.

### Apparence et diagnostic
- `background_color` (info / string) : Couleur du REMI configurée dans l'application (`blue`, `pink`, `yellow`, `grey`).
- `background_color_rgb` (info / string) : Couleur au format RGB (`R,G,B`).
- `set_background_color` (action / select) : Change la couleur du REMI dans l'application.
- `nom` (info / string) : Nom du REMI.
- `Remi_ID` (info / string) : Identifiant Parse du REMI chez UrbanHello.
- `Remi_unique_ID` (info / string) : Identifiant matériel unique du REMI.
- `IP` (info / string) : Adresse IP locale du REMI.
- `RSSI` (info / numeric, dBm) : Qualité du signal WiFi.
- `day_reconnection_count` (info / numeric) : Nombre de reconnexions WiFi du jour.
- `day_disconnection_time` (info / numeric, s) : Temps cumulé hors ligne sur la journée.
- `gettime_wayback_max_s`, `call_wayback_max_s`, `gettime_shift_s` (info / numeric, s) : Métriques réseau/horloge complémentaires (créées et mises à jour automatiquement si remontées par l'API).
- `sd_status` (info / numeric) : Statut de la carte SD (`0` = OK, autre valeur = anomalie).
- `firmware_version` (info / string) : Version installée du firmware.
- `firmware_target` (info / string) : Version cible proposée par UrbanHello.
- `firmware_need_update` (info / binary) : Indique si une mise à jour firmware est disponible.
- `bluetooth_version` (info / string) : Version du firmware Bluetooth.
- `bluetooth_need_update` (info / binary) : Indique si une mise à jour Bluetooth est disponible.

---

## Détails de `event_set_param`

Il s'agit d'une action de type **message** :
- **Titre :** identifiant du réveil (`alarm_xxxxx` ou `xxxxx`), visible dans la colonne *Logical ID* de la commande `alarm_`.
- **Message :** accepte un paramètre unique (`clé;valeur`), une heure directe (`07:30` ou `0730`), ou plusieurs paramètres combinés (`clé1=valeur1;clé2=valeur2`).

Clés prises en charge :
- `enabled` (`0`/`1`, `true`/`false`, `on`/`off`, `oui`/`yes`) : active ou désactive le réveil.
- `time` ou `event_time` (`HH:MM` ou `HHMM`) : modifie l'heure du réveil.
- `volume` (`0`–`100`) : règle le volume du réveil.
- `light` ou `brightness` (`0`–`100`) : règle la luminosité de la veilleuse.
- `name` (texte) : renomme le réveil.
- `music_path` (chemin issu de `music_list`) : modifie la musique jouée au déclenchement.
- `duration` ou `length_min` (minutes) : modifie la durée de l'événement.
- `recurrence` ou `repeat` (`lun,mar,mer,jeu,ven,sam,dim`, ex. `1,1,1,1,1,0,0`) : jours d'activation.
- `face` (`awakeFace`, `sleepyFace`, `semiAwakeFace`, `blankFace`, `smilyFace`) : visage affiché lors du réveil.

### Exemples
- **Exemple 1 (format simple) :** Titre `alarm_xxxxxx` / Message `enabled;1`
- **Exemple 2 (format simple) :** Titre `alarm_xxxxxx` / Message `recurrence;1,1,1,1,1,0,0`
- **Exemple 3 (multi-paramètres) :** Titre `alarm_xxxxxx` / Message `time=07:15;recurrence=1,1,1,1,1,0,0;face=awakeFace;enabled=1`
