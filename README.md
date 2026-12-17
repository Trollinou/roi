# ROI - Ressources et Organisation pour l’Initiation aux échecs

**Version :** 1.11.2
**Auteur :** Etienne Gagnon
**Licence :** GPL v2 ou ultérieure
**WordPress Requis :** 7.1+
**PHP Requis :** 8.4+

## Description

Le plugin "ROI - Ressources et Organisation pour l’Initiation aux échecs" est un système de gestion de l'apprentissage (LMS) complet, conçu pour l'enseignement des échecs dans un environnement WordPress. Il fournit un cadre robuste pour la création, la gestion et la diffusion de leçons, d'exercices et de cours d'échecs. Le plugin inclut un bloc d'échiquier interactif sophistiqué, alimenté par Stockfish, `chessops` et **Chessground** (l'échiquier Lichess), permettant des démonstrations, des exercices libres et des parties joueur contre IA.

Ce plugin a été développé en suivant les meilleures pratiques de WordPress en matière de sécurité, de performance et de maintenabilité, et dispose d'une architecture orientée objet (POO) complète.


## Dépendances

Ce plugin nécessite que le plugin **DAME** soit installé et activé. Le plugin se désactivera automatiquement si la dépendance DAME n'est pas satisfaite.

## Installation

1.  **Télécharger le plugin :** Obtenez le fichier zip du plugin.
2.  **Téléverser sur WordPress :** Accédez à votre tableau de bord d'administration WordPress, allez dans `Extensions` > `Ajouter`, et cliquez sur `Téléverser une extension`.
3.  **Sélectionner et Installer :** Choisissez le fichier zip téléchargé et cliquez sur `Installer maintenant`.
4.  **Activer :** Une fois l'installation terminée, cliquez sur `Activer l'extension`.
5.  **Vérifier les dépendances :** Assurez-vous que le plugin **DAME** est installé et activé.

## Fonctionnalités Principales

### Système de Gestion de l'Apprentissage (LMS)

*   **Types de Publication Personnalisés :**
    *   **Leçons (`roi_lecon`) :** Créez des leçons d'échecs détaillées avec du texte, des images et des échiquiers intégrés.
    *   **Exercices (`roi_exercice`) :** Concevez des questions interactives à choix multiples ou vrai/faux, souvent accompagnées d'un échiquier pour le contexte.
    *   **Vidéos (`roi_video`) :** Intégrez des vidéos YouTube (Fédération, méthode EEF, ouvertures, tactiques) avec niveau (1 à 4), durée et lien direct.
    *   **Cours (`roi_cours`) :** Construisez des parcours d'apprentissage structurés en assemblant des leçons, des exercices et des vidéos dans un ordre précis.
    *   **Parties (`roi_partie`) :** Historique et enregistrement des parties d'échecs jouées par les membres depuis la PWA.
*   **API REST de Sauvegarde des Parties :** 
    *   Expose une route sécurisée `POST /wp-json/roi/v1/games` permettant d'enregistrer les détails d'une partie (ID de membre, difficulté, aides, annulations, PGN, durée et date de fin).
*   **Système de Difficulté Unifié :** Attribuez un niveau de difficulté (de "Très Facile" à "Expert") à tout le contenu, permettant un apprentissage filtré.
*   **Constructeur de Cours Visuel :** Une interface intuitive à double liste pour glisser-déposer des leçons et des exercices dans un cours.
*   **Ciblage & Assignation des Cours :** Définissez la portée de chaque cours soit pour l'ensemble des membres (Méthode EEF), soit restreinte à des groupes d'entraînement (`dame_group`) ou à des adhérents précis (`adherent`) avec recherche insensible aux accents.
*   **Onglets d'Audience & Colonne Dédiée (Administration) :** Onglets de filtrage rapide au sommet du tableau (*Tous les cours*, *📚 EEF*, *📌 Cours assignés*), colonne d'audience détaillée avec badges de groupes et d'élèves, et sélecteur déroulant de tri.
*   **Tableau de Bord Suivi Enseignant :** Application React moderne avec filtrage par groupe, prescription de cours en 1 clic, validation manuelle club et comparaison des temps de réflexion.
*   **Suivi de la Progression des Utilisateurs :** Les membres connectés peuvent marquer les leçons comme terminées. (Note : Les fonctionnalités de suivi complètes sont gérées par le plugin DAME).
*   **Interface d'Exercices Interactifs :** Un shortcode `[roi_exercices]` qui génère un système de quiz public avec des retours immédiats.

### Blocs Gutenberg

*   **Échiquier Interactif (`roi/chessboard`) :**
    *   **Modes Multiples :** Démonstration statique, Mode libre (Free Move), ou Partie vs IA Stockfish 19 WebAssembly avec force ELO réglable, Mode Coach Bienveillant (`coachMode`, `coachUndo`, `coachProceed`), arbitrage de fin de partie (abandon, offre de nulle), barre d'évaluation et pendule.
    *   **Badges Tactiques & Promotion PGN :** Affichage natif des glyphes tactiques (`pin`, `undefended`, `trapped`, `checkable`, `??`, `!!`, `!`) au premier plan (`.cg-custom-svgs` `z-index: 25`) et promotion automatique du coup rejoué en ligne principale PGN après une annulation (`undoLastMove()` / `coachUndo()`), en conservant le coup repris en sous-variante `( ... )`.
    *   **Éditeur Visuel :** Édition visuelle complète de la position avec validation FEN en temps réel.
    *   **Moteur Robuste :** Propulsé par `eg-chessboard` v1.8.2+, `chessops` pour la logique et `Chessground` 10.5+ pour le rendu tactile et réactif.
*   **Diagramme FEN (`roi/diagramme`) :**
    *   Aperçu épuré et centré du diagramme avec orientation dynamique selon le trait.
    *   Éditeur visuel dédié ouvert en modale isolée (`RoiFenEditor`) permettant de poser/déplacer les pièces par glisser-déposer, vider l'échiquier, définir les roques et dessiner flèches et surbrillances sans perturbation de layout.
*   **Lecteur / Éditeur PGN (`roi/pgn`) :**
    *   Aperçu interactif dans l'éditeur avec barre de navigation coup par coup (⏮, ◀, ▶, ⏭).
    *   Modale d'édition dédiée (`RoiPgnEditor`) avec import PGN, validation syntaxique temps réel, exécution des coups et enregistrement direct dans le bloc.

### Administration

*   **Sauvegarde et Restauration ISO du Contenu :** Une page d'administration dédiée pour exporter l'ensemble des données d'apprentissage (leçons, exercices, cours, vidéos, parties, chapitres, configurations et progressions) dans un fichier `.json.gz` et le restaurer en conservant strictement les identifiants d'origine (duplication ISO parfaite entre production et qualification). Intégration automatique au batch quotidien de sauvegarde par email de DAME.
*   **Appareils Hors-Ligne (EEA) :** Page d'administration dédiée (`ROI > Appareils Hors-Ligne`) pour partager l'URL `/eea/` avec QR Code SVG généré localement (prêt à imprimer, zéro appel externe), générer des codes d'appairage Club à usage unique (15 min), consulter/révoquer les postes enregistrés (avec option *final flush*) et forcer une resynchronisation complète du catalogue.
*   **Composants de Saisie Unifiés (`FenInput` & `PgnInput`) :**
    *   **Smart Paste PGN sur `FenInput` :** Possibilité de coller directement un export PGN complet Lichess dans n'importe quel champ FEN sans ouvrir l'éditeur modal. Extraction automatique de la FEN, de l'orientation et des formes graphiques (`[%cal]` / `[%csl]`) avec feedback visuel immédiat.
    *   **Gestionnaire de Séquences `PgnInput` & Prévisualisation Instantanée :** Zone de saisie rapide PGN avec validation de syntaxe en direct (`checkPgnStatus`), support des annotations et ouverture de la modale d'édition `RoiPgnEditor`. Affichage et synchronisation SVG instantanés des flèches et cercles dès le collage direct dans les prévisualisations interactives (Type 14, Type 3, Type 4, Type 7).
    *   **Type 2 (Pop'Echecs) :** Série de 4 diagrammes FEN avec pièce à placer (cercle bleu `[%csl B...]`). Possibilité de définir un cercle jaune (`[%csl Y...]`) sur une pièce d'étude persistant dès la phase de recherche.
    *   **Type 3 (ABCDaire Tactique) :** Série de 4 Mini-PGN contenant les variantes tactiques commentées et annotées, avec prévisualisation PGN interactive et navigation pas-à-pas des coups. Prise en charge d'un cercle jaune (`[%csl Y...]`) à la racine pour mettre en évidence la pièce d'étude dès la recherche.
    *   **Type 4 (La Partie dont tu es le Héros) :** Saisie d'une étude PGN complète avec embranchements QCM détectés par les flèches `[%cal ...]` et les variantes d'erreur. Prévisualisation interactive pas-à-pas avec coups et commentaires synchronisés.
    *   **Type 7 (La Marche du Héros) :** Définition de 3 séries de 5 cartes (mode 3x5) ou 5 séries de 3 cartes (mode 5x3). Détection automatique de l'orientation et prévisualisation PGN interactive individuelle par série.
    *   **Type 9 (Parkour) :** Configuration de séries de 3 parkours progressifs avec choix de variante (`standard`, `pacman`, `stealth`, `traces`), FEN de départ, case de départ/arrivée, formes/traces géométriques et déduction automatique de la pièce pour le mode traces.
    *   **Type 12 (Qui-suis-je ?) :** Configuration de séries de 6 cartes avec sélection de variante (`pieces` pour deviner une pièce blanche parmi 6 avec palette visuelle, ou `cases` pour deviner une case de l'échiquier via un cercle vert dans l'éditeur FEN) et saisie multiligne des indices.
    *   **Type 14 (Cap ou pas Cap ?) :** Configuration de séries de 5 Mini-PGN avec sélection de variante (`qcm_multiple`, `qcm_oui_non`, `move`, `notation`, `clic`, `setup`), gestionnaire d'options de réponses personnalisées (ex: OUI/NON, BLANC/NOIR/ÉGALE, 0/1/2/3), propositions globales ou question commune, sélection de sous-modes (`cibles` / `prises_meilleur_coup` / `materiel` pour Clic, `memoire` / `texte` pour Setup), support des multi-coups automatiques depuis les variantes PGN pour Move, déduction automatique des coordonnées cibles pour la notation française, et prévisualisation PGN interactive.
*   **Utilitaires Partagés de Notation & Parsing (`src/utils/chessUtils.js`) :**
    *   `toFrenchNotation(san)` : Traduction des coups SAN vers la notation française (`R, D, T, F, C`) pour l'affichage dans le visualiseur PGN d'administration (`pgn-viewer.js`) et l'éditeur modal (`PgnEditor.jsx`).
    *   `ensurePgnFenHeader(pgn, fen)` : Injection et normalisation des en-têtes `[SetUp "1"]` et `[FEN "..."]`.
    *   `extractShapesFromComments(commentsText)` : Extraction universelle des cercles et flèches `[%csl ...]`, `[%cal ...]`, `[%cpl ...]` utilisée par `controls.js` et `FenEditor.jsx`.
    *   `ROLE_NAMES_FR` & `getPieceLabel(roleOrChar)` : Dictionnaire et libellés normalisés des pièces en français.

## API REST

Le plugin expose plusieurs points de terminaison REST sous le namespace `/wp-json/roi/v1` :

### 1. Exercices
*   **Liste des exercices :** `GET /wp-json/roi/v1/exercices`
    *   **Description :** Récupère la liste de tous les exercices publiés, triés selon leur ordre d'affichage.
    *   **Format de réponse :**
        ```json
        [
          {
            "id": 123,
            "titre": "Mat en 2 coups",
            "type": 1,
            "niveau": 2,
            "chapitre": "Les bases",
            "couleur": "#ff0000"
          }
        ]
        ```
*   **Exercice individuel :** `GET /wp-json/roi/v1/exercice/<id>`
    *   **Description :** Récupère les détails d'un exercice spécifique.
    *   **Format de réponse :**
        ```json
        {
          "id": 123,
          "titre": "Mat en 2 coups",
          "type": 1,
          "niveau": 2,
          "chapitre": "Les bases",
          "couleur": "#ff0000",
          "config": { ... }
        }
        ```

### 2. Parties
*   **Enregistrer une ou plusieurs parties :** `POST /wp-json/roi/v1/games`
    *   **Description :** Enregistre une partie unitaire (session WP/JWT ou `X-ROI-Device-Token`) avec idempotence optionnelle `client_uuid` (`_roi_game_client_uuid`), ou un lot hors-ligne `games[]` (`1` à `50` parties).
    *   **Paramètres unitaires :** `member_id` (int), `difficulty_level` (int), `hints_count` (int), `takebacks_count` (int), `pgn` (string), `duration` (int), `game_date` (string), `client_uuid` (string, optionnel).
*   **Lister les parties :** `GET /wp-json/roi/v1/games` (session WP/JWT uniquement, refusé aux jetons d'appareil).

### 3. Contenus Pédagogiques (Exercices, Leçons, Vidéos)
*   **Contenu individuel :** `GET /wp-json/roi/v1/contenu/<id>`
    *   **Description :** Récupère les détails unifiés d'un exercice, d'une leçon (avec `media_urls` extraites via `WP_HTML_Tag_Processor`) ou d'une vidéo avec date de modification (`modified`) pour synchronisation client.
    *   **Format de réponse :**
        ```json
        {
          "id": 123,
          "titre": "Mat du couloir",
          "post_type": "roi_exercice",
          "chapitre_nom": "Tactique",
          "chapitre_couleur": "danger",
          "niveau": 1,
          "modified": "2026-09-14 11:55:00",
          "type": 3,
          "config": { ... }
        }
        ```
*   **Lot de contenus :** `GET /wp-json/roi/v1/contenu?ids=12,15,18` (`1` à `50` IDs uniques ; retourne `{ items, missing_ids }`).

### 4. Parcours & Progression
*   **Catalogue des cours :** `GET /wp-json/roi/v1/parcours`
    *   **Description :** Récupère la liste des cours et playlists ordonnés, filtrés automatiquement selon le profil et les groupes de l'élève (avec indicateurs `is_assigned`, `unlocked_by_assignment`, `modified` et en-tête HTTP `X-ROI-Catalog-Version`). En mode `club` (ou entraîneur/admin), `include_all_audiences=1` retourne tous les cours publiés avec leurs règles d'audience.
*   **Profils & progressions hors-ligne (`EEA`) :** `GET /wp-json/roi/v1/progression?scope=device`
    *   **Description :** Retourne `{ profiles: OfflineMinimizedProfile[] }` (projection minimisée RGPD : aucune adresse email, téléphone, date de naissance ni représentant légal, incluant l'avatar optionnel `avatar: ProfileAvatar | null`) depuis `{$wpdb->prefix}roi_progression` et `_roi_member_avatar`.
*   **Enregistrement par lots (`EEA`) :** `POST /wp-json/roi/v1/progression`
    *   **Description :** Supporte le mode unitaire (compatible adhérents sans compte WordPress via `member_id`) et le mode batch `events[]` (`1` à `200` événements) idempotent (`client_event_uuid`) avec arbitrage du watermark `reset_at` (`stale_after_reset`).
*   **Assigner ou retirer un cours :** `POST /wp-json/roi/v1/progression/assigner-cours`
    *   **Description :** Permet à un entraîneur d'assigner ou retirer un cours à un élève (`adherent_id`, `cours_id`, `action: 'assign' | 'unassign'`).
*   **Groupes d'entraînement :** `GET /wp-json/roi/v1/progression/groupes`
    *   **Description :** Récupère la liste des groupes d'entraînement (`dame_group`) avec le nombre d'élèves rattachés.

### 5. Appareils Hors-Ligne (`EEA`)
Authentification par en-tête `X-ROI-Device-Token` (et `X-ROI-Device-Id` optionnel si omis, rejeté en `403` si divergent) :
*   **Activer depuis session WP/JWT :** `POST /wp-json/roi/v1/devices/activate` (`individual` pour tout rôle autorisé, `club` réservé aux entraîneurs/administrateurs).
*   **Appairer un poste Club :** `POST /wp-json/roi/v1/devices/pair` (code court 8 caractères à usage unique, rate-limit strict IP 5 essais / 15 min → `429`).
*   **Manifeste différentiel léger :** `GET /wp-json/roi/v1/devices/manifest?since_catalog=...&ack_catalog=...` (`< 5 Ko`, delta calculé sur ring buffer de 20 snapshots).
*   **Synchronisation LWW des avatars de profil (`EEA` & `PWA`) :** `GET /wp-json/roi/v1/profiles/avatar` (JWT WordPress : retourne `{ avatars }` indexé par `member_id` pour l'utilisateur et ses membres associés) et `POST /wp-json/roi/v1/profiles/avatar` (authentifiée par `X-ROI-Device-Token` / `X-ROI-Device-Id` ou JWT WordPress, validation stricte des champs et arbitrage *last-write-wins* sur `updated_at`).
*   **Administration entraîneur/admin :** `GET /wp-json/roi/v1/devices`, `DELETE /wp-json/roi/v1/devices/{uuid}` (révocation avec `allow_final_flush`), `POST /wp-json/roi/v1/devices/pairing-codes` (TTL 15 min), et `POST /wp-json/roi/v1/devices/catalog/force-reset` (forçage `full_reset_required`).

## Comment Utiliser

### Création de Contenu

1.  Accédez au menu **ROI** dans le tableau de bord d'administration de WordPress.
2.  Sélectionnez **Leçons**, **Exercices**, ou **Cours** pour créer du nouveau contenu.
3.  Utilisez les champs personnalisés pour définir la difficulté et d'autres détails pertinents.
4.  Pour les cours, utilisez la meta box **Constructeur de Cours** pour assembler votre programme.

### Utilisation des Blocs Gutenberg

1.  **Bloc Échiquier (`roi/chessboard`) :**
    - Ajoutez le bloc "Échiquier" (ou "Gutenberg Chessboard").
    - Utilisez les contrôles de la barre latérale (Inspecteur) pour régler le mode de jeu (IA Stockfish, barre d'évaluation, pendule, orientation).
    - Le moteur Stockfish est mutualisé et fourni automatiquement par l'extension **DAME-PWA** via le filtre `dame_pwa_stockfish_worker_url`.
2.  **Bloc Diagramme (`roi/diagramme`) :**
    - Ajoutez le bloc "Diagramme d'échecs".
    - Cliquez sur l'échiquier ou sur le bouton « ✏️ Modifier le diagramme » pour ouvrir la modale d'édition `FenEditor`.
    - Ajustez la position (glisser-déposer, palette de pièces), ajoutez vos flèches/cases colorées, puis validez avec « Appliquer cette position ».
3.  **Bloc PGN (`roi/pgn`) :**
    - Ajoutez le bloc "Partie PGN".
    - Cliquez sur « ✏️ Modifier la partie PGN » pour charger votre fichier ou texte PGN dans la modale `PgnEditor`.
    - Naviguez directement dans la partie sur l'aperçu du bloc grâce aux boutons Début, Précédent, Suivant, Fin.

### Shortcodes

*   `[roi_exercices]`: Affiche le système d'exercices interactifs sur n'importe quelle page ou article.
*   `[chess_board fen="..." freeMode="true" ...]`: Affiche l'échiquier via shortcode.

## Développement et Structure des Fichiers

Le plugin est organisé dans les répertoires principaux suivants :

*   `/assets`: Contient les fichiers CSS (générés et minifiés avec RTL) et JS publics et d'administration de ROI.
*   `/src`: Contient les sources TypeScript/React des blocs Gutenberg (`roi/chessboard`, `roi/diagramme`, `roi/pgn`), des constructeurs d'exercices et de cours, de l'application de suivi, des types partagés (`src/types/`), ainsi que l'architecture modulaire SCSS (`src/scss/`).
*   `/build`: Contient les assets compilés des blocs Gutenberg et scripts d'administration (CSS, JS, `.asset.php`).
*   `/includes`: La logique principale du plugin, structurée selon le standard PSR-4 (namespace `ROI\`).
*   `/includes/Admin`: Fichiers relatifs à la zone d'administration de WordPress (metaboxes, menus, backup).
*   `/includes/Core`: Bootstrap, assets, rôles et activation/désactivation.
*   `/includes/CPT`: Fichiers de classes pour chaque Custom Post Type.
*   `/includes/Services`: Logique métier du plugin (complétion, handlers).
*   `/includes/Chess`: Intégration du moteur d'échecs (shortcodes, templates PHP).
*   `/roi.php`: Le fichier principal du plugin (contient l'autoloader SPL).

### Processus de Build & Qualité

Le build complet compile les blocs Gutenberg, les scripts d'administration en TypeScript et les modules SCSS (avec génération RTL) :
```bash
npm run build        # Compile blocks, JS TS et SCSS/CSS
npm run build:css    # Compile spécifiquement les modules SCSS et variantes RTL
npm run typecheck    # Vérification des types TypeScript
npm run lint         # Validation ESLint
npm test             # Suite de tests unitaires Vitest
vendor/bin/phpunit   # Suite de tests PHPUnit (API hors-ligne & progression)
```

## Changelog

### 1.1.1 - 2026-06-04
*   **Réorganisation des Metaboxes Partie :** Panneau latéral pour les données et zone centrale pour le lecteur interactif.
*   **Lecteur PGN Interactif :** Boutons pas-à-pas et liste cliquable des coups.
*   **Correction et robustesse :** Résolution du bug de hauteur de l'échiquier et décodage/normalisation du PGN.

### 1.1.0 - 2026-06-04
*   **Refonte complète en POO :** Logique globale réécrite sous namespace `ROI\`, SPL autoloader natif et typage strict PHP 8.4.
*   **Découpage granulaire :** Fichiers individuels par Custom Post Type, organisation par modules.
*   **Script de packaging :** Version Node.js multiplateforme pour le build et la compression.

### 1.0.7 - 2026-06-04
*   **CPT Parties (`roi_partie`) :** Enregistrement d'un nouveau type de contenu personnalisé pour stocker les parties jouées.
*   **API REST de sauvegarde :** Route `POST /roi/v1/games` sécurisée.

### 1.0.6 - 2026-06-03
*   **Remplacement complet de l'échiquier :** Intégration de `gutemberg-chessboard` basé sur **Chessground** et **chess.js**.

