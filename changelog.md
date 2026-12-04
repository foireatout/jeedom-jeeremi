# 1.3.1 (04/12/2026)
  - Correction d'un bug sur la veilleuse depuis la version 1.3.0
# 1.3.0 (01/12/2026)
- **Refonte du moteur 100 % PHP (abandon de Python) :** suppression complète des scripts Python, de l'environnement virtuel (`python_venv`) et des dépendances système/APT. Les appels API UrbanHello sont désormais exécutés nativement en PHP/cURL, avec nettoyage automatique de l'ancien dossier `python_venv` lors de la mise à jour.
- **Ajout d'un service temps réel (démon LiveQuery PHP) :** connexion WebSocket persistante à Parse LiveQuery pour recevoir instantanément les mises à jour de vos REMI sur Jeedom.
  - Backoff progressif (30 s à 300 s) avec jitter pour ne pas solliciter abusivement l'infrastructure UrbanHello lors de ses pics de charge (`502`/`504`/timeout).
  - Logs explicites distinguant une indisponibilité de l'endpoint UrbanHello d'une erreur locale.
  - Verrouillage automatique du démon tant que l'identifiant et le mot de passe ne sont pas renseignés.
- **Fonctionnement hybride garanti sans démon :** le plugin reste 100 % utilisable même démon arrêté grâce au polling REST `cron15` (qui assure aussi un rattrapage automatique si aucune trame temps réel n'est reçue depuis plus de 20 minutes) et à `cronDaily` (synchronisation quotidienne des musiques et visages).
- **Migration transparente depuis la v1.2.4 :** conservation stricte de tous les `logicalId` et IDs de commandes existants, réutilisation du `sessionToken` déjà enregistré et maintien de l'ensemble des réveils dans les listes `event_enable`/`event_disable` pour préserver vos scénarios.
- **Nouveau widget Dashboard dédié :**
  - Visuel SVG du REMI respectant sa couleur, avec halo lumineux dynamique lié à la veilleuse.
  - Affichage de l'heure fidèle au REMI physique (pas de zéro à gauche avant 10 h, deux-points fixes sans centrage).
  - Sélecteur visuel de visages (popover), tiroirs Musique, Réveils et Réglages (écran nuit + seuil bruit), alerte carte SD et badges Online/Alive avec diagnostic détaillé au survol.
- **Page de configuration améliorée :** conservation du bouton **Tester la connexion** (test à blanc sans écraser la configuration) et remplacement de Synchroniser par **Sauvegarder, synchroniser et lancer** (valide, enregistre, synchronise les REMI et démarre le démon en un clic).
- **Corrections et nouvelles commandes :**
  - Correction de la formule de calcul de la température (`(temp - 50) / 5`).
  - Ajout du visage Smiley (`smilyFace`, `Visage_num = 5`) et détection dynamique des visages.
  - Ajout des commandes `set_music_mode`, `music_mode_label`, `refresh_musics`, `event_create`, `event_delete`, `next_open_time`, `next_close_time`, `noise_threshold`, `set_noise_threshold`, `background_color_rgb`, `set_background_color`, `sd_status`, `firmware_target`, `bluetooth_version`, `bluetooth_need_update`.
  - Évolution de `event_set_param` (support du format multi-paramètres `clé=valeur;clé2=valeur2`, des clés `duration`/`length_min` et de `smilyFace`) et passage de `event_list` au format JSON.

# 1.2.4 (09/09/2026)
- Optimisation API & Session : mise en cache et réutilisation persistante du jeton de session et suppression des connexions systématiques (`login`) lors des crons et exécutions de commandes.
- Gestion des erreurs : tolérance aux déconnexions nocturnes et micro-coupures de l'API avec seuil de 3 échecs consécutifs avant émission d'un log Jeedom.
- Performances Jeedom : bascule des mises à jour d'état sur `checkAndUpdateCmd` pour réduire drastiquement les écritures en base de données et les événements superflus.
- Correction de l'identifiant pour le visage blanc (`blankFace`)
- Suppression de la requête HTTP redondante lors de la récupération de l'expression du visage.
- Ajout de délais d'expiration stricts (timeouts) sur les commandes musicales en Python.

# 1.2.3 (14/01/2026)
- Correction d'un bug mineur sur remi_unique_id
- Nettoyage de code
- Création de la commande "event_set_param" permettant de modifier un event (reveil/alarm): voir README

# 1.2.0 (13/01/2026)
Création des commandes:
- music_list (info / other) : Liste des musiques sur le stockage du REMI.
- play_selectmusic (action / liste) : Joue une musique listée 
- event_list (info / other) : Liste des reveils programmés sur REMI (HH:MM - Nom: 0=disable,1=enable)
- noise_notification_subscribers (info / numeric) : Nombre d'appareils abonné aux notifications en cas de bruit détecté.
- event_enable (action / list) : Active un reveil sélectionné dans la liste
- event_disable (action / list) : Désactive un reveil sélectionné dans la liste
- set_face (action / list) : Appliquer un visage sélectionné dans la liste
- gettime_wayback_max_s (info / numeric) : Si remonté par l'API, délai max avant récupération de l'heure
- call_wayback_max_s (info / numeric) : Si remonté par l'API, délai max avant reconnexion
- gettime_shift_s (info / numeric) : Si remonté par l'API, décalage de temps
- day_reconnection_count (info / numeric) : Si remonté par l'API, nombre de reconnexions du jour
- day_disconnection_time (info / numeric) : Si remonté par l'API, nombre de déconnexions du jour
- alarm_XXXXX (info / binary) : Il s'agit des events/reveils paramétrés. 0=disable, 1=enable

# 1.1.8 (12/01/2026)
Correction d'un bug impectant la lecture et arret des musiques.

# 1.1.7 (17/12/2025)
light_min et set_light_min sont désormais en % (0-100) avec un pas de 10 (0,10,20,30,...).
La valeure saisie est arrondie pour être transmis à l'api.

# 1.1.6 (17/12/2025)
Ajout de la récupération du paramètre light_min: Luminosité de l'écran de REMI dans le noir (0-10)
Ajout du réglage du paramètre light_min: Régler la luminosité de l'écran de REMI dans le noir (0-10)

# 1.1.5 (17/12/2025)
Exclusion de la sauvegarde du dossier python_venv

# 1.1.4 (15/12/2025)
Amélioration: Gestion des erreurs de l'API UrbanHello
En cas de difficulté de communication avec l'API d'UrbanHello, 
l'erreur est capturée et mise en log debug.X

# 1.1.3 (11/12/2025)
Correction: L'équipement était renommé à chaque synchro.
Il peut désormais être renommé sans que ce soit écrasé.

# 1.1.2 (11/12/2025)
Correction: mauvais format de données sur certains nouveaux champs.
Modification de l'affichage des équipements sur la page du plugin.
Commandes crées dans un ordre précis.
Affichage des commandes/infos dans l'ordre.

# 1.1 (11/12/2025)
Ajout des commandes:
- background_color
- Remi_unique_ID
- firmware_need_update
- firmware_version

Modification du comportement à la création
- REMI est crée avec sa couleur paramétrée

# 1.0 (05/12/2025)
Création du plugin et des commandes
