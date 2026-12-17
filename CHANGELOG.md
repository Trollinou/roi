# Changelog

## [Unreleased]

*   **Synchronisation des avatars de profil EEA & PWA (`Avatar_Service.php`, `Profiles_Controller.php`, `Group_Service.php`, `Device_Auth_Service.php`, `Plugin.php`, `src/types/api/offline.ts`) :**
    *   Ajout de `avatar` (`ProfileAvatar | null`) sur chaque profil retourné par `GET /roi/v1/progression?scope=device`, stocké en méta `_roi_member_avatar` sur le CPT `adherent` (`register_post_meta()` avec `show_in_rest => true`).
    *   Nouvel endpoint `GET|POST /roi/v1/profiles/avatar` : `GET` authentifié par session/JWT WordPress (incluant les représentants légaux sans `X-Selected-Identity`, retournant `{ avatars }` indexé par `member_id` ou `{}` si vide), et `POST` acceptant `X-ROI-Device-Token` / `X-ROI-Device-Id` (éligible au *final flush* si autorisé) ou JWT WordPress avec validation stricte des champs (`piece`, `piece_color`, `piece_set`, `bg_color`, `updated_at`), contrôle de périmètre par adhérent (`accepted` / `forbidden`) et arbitrage LWW (*last-write-wins*) sur `updated_at` (`accepted` / `ignored_older`).
    *   Extension des contrats `roi-types` (`ProfileAvatar`, `OfflineAvatarPushItem`, `OfflineAvatarBatchResponse`, `ProfileAvatarsMapResponse`), mise à jour de la documentation (`docs/spec-roi-offline-api.md`, `README.md`) et ajout de la suite de tests PHPUnit `OfflineProfileAvatarTest.php`.
*   **API REST Hors-Ligne pour EEA (`includes/API/REST/`, `includes/Services/Offline/`, `includes/Core/Activator.php`, `src/types/api/offline.ts`) :**
    *   **Schéma SQL & Migration (`Activator.php`, `Plugin.php`, `Dame_Bridge_Service.php`)** : Création via `dbDelta()` des tables `{$wpdb->prefix}roi_offline_devices`, `{$wpdb->prefix}roi_offline_pairing_codes` et `{$wpdb->prefix}roi_progression` (versionnée via `roi_db_version` alignée automatiquement sur `ROI_VERSION` avec `autoload => false`), migration idempotente depuis `wp_usermeta` (`_roi_element_valide_member_*` et `_roi_element_valide` pour les comptes WP à lien adhérent direct résolu via `Dame_Bridge_Service::get_direct_member_id_for_user()`, incluant le repli `_dame_email` hors `_dame_legal_rep_*_email` avec désambiguïsation par nom sans accents), et enregistrement de la méta `_roi_game_client_uuid` sur `roi_partie`.
    *   **Authentification Appareil & Contrat DAME (`Device_Context_DTO.php`, `Device_Auth_Service.php`, `Dame_Bridge_Service.php`, `Permissions_Helper.php`)** : Support de `X-ROI-Device-Token` (et `X-ROI-Device-Id` optionnel avec contrôle d'incohérence `403`), isolation stricte des scopes `club` / `individual` (fenêtre FFE `07-01` → `09-30`), refus des jetons d'appareil sur les routes entraîneur/`GET /games`, et gestion du *final flush* en cas d'expiration/révocation contrôlée.
    *   **Contrôleur `/roi/v1/devices/*` & Manifeste (`Devices_Controller.php`, `Catalog_Manifest_Service.php`)** : Endpoints `/devices/activate`, `/devices/pair` (rate-limit IP 5/15 min `429` + consommation atomique), `/devices/manifest` (ring buffer de 20 snapshots dans `roi_offline_catalog_meta`), `/devices`, `DELETE /devices/{uuid}`, `/devices/pairing-codes`, et `/devices/catalog/force-reset`.
    *   **Enrichissements rétro-compatibles (`Parcours_Controller.php`, `Contenu_Controller.php`, `Progression_Controller.php`, `Progression_Service.php`, `Group_Service.php`, `Games_Controller.php`, `Game_Service.php`)** : `include_all_audiences=1` + `X-ROI-Catalog-Version`, `GET /contenu?ids=...` (max 50) + `media_urls` extraites via `WP_HTML_Tag_Processor`, `GET /progression?scope=device` (projection minimisée RGPD `{ profiles }` avec fusion batch `roi_progression` + `wp_usermeta` hérité sous contrôle du watermark `reset_watermark_at`), résolution automatique du `member_id` direct sur les sessions WP sans `X-Selected-Identity`, `POST /progression` batch `events[]` (max 200) idempotent avec arbitrage `reset_at`, et `POST /games` batch `games[]` (max 50) dédoublonné par `_roi_game_client_uuid`.
    *   **Administration WordPress & Manifeste (`Offline_Devices_Page.php`, `Devices_Controller.php`, `Menu.php`, `src/scss/admin-offline-devices.scss`, `src/ts/admin-offline-devices.ts`)** : Page `ROI > Appareils Hors-Ligne` avec bloc partage `/eea/` + QR Code SVG généré localement, générateur de codes Club 15 min, révocation des postes et bouton de resynchronisation complète du catalogue ; `min_required_app_version` dans `/devices/manifest` est déduit automatiquement de la constante `DAME_PWA_VERSION` (filtrable via `roi_min_required_eea_version`, repli `'1.0.0'`).
    *   **Contrats `roi-types`, Tests & Documentation** : Nouveaux types dans `src/types/api/offline.ts` (`media_urls?` sur `ContenuLeconResponse`), suites de tests PHPUnit (`phpunit.xml.dist`, `tests/phpunit/` dont non-régression migration/fusion `wp_usermeta` et comptes parent/admin/adhérent dans `OfflineProgressionAndGamesTest.php`) et Vitest (`tests/offline/QrCodeSvg.test.ts`), spécification TDD inter-plugin `DAME` dans `docs/spec-dame-offline-season-contract.md`, et mise à jour de `README.md`, `USING.md`, `docs/spec-roi-offline-api.md` et `docs/design-learning-offline-pwa.md`.
*   **Alignement strict par profil adhérent actif, mode accès libre admin & migration des clés virtuelles (`Dame_Bridge_Service`, `Permissions_Helper`, `Progression_Controller`, `Parcours_Controller`, `Progression_Service`, `Group_Service`, `Plugin`, `Activator`) :**
    *   **Contrôle par adhérent actif & redirection (`Dame_Bridge_Service.php`, `Permissions_Helper.php`, `Progression_Controller.php`, `Parcours_Controller.php`)** : ajout de `$require_active = true` sur `get_direct_member_id_for_user()` (saison courante + recouvrement FFE), vérification systématique `is_member_active()` (`403 adherent_inactive` / `adherent_required`) alignée sur `GET`/`POST /progression` (avec prise en charge de `member_id` en `GET`) et `GET /parcours`, redirection de `wp_virtual`/`rep_*` vers l'adhérent direct actif, et mode accès libre sans écriture en base (`persisted: false`, `free_access: true`) pour les rôles privilégiés (`PRIVILEGED_ROLES`) sans fiche adhérent active.
    *   **Migration & suivi entraîneur (`Progression_Service.php`, `Group_Service.php`, `Plugin.php`, `Activator.php`)** : inclusion de `_roi_element_valide_wp_virtual` dans `merge_legacy_usermeta_into_batch()`, migration one-shot `migrate_legacy_virtual_usermeta()` (`roi_virtual_progression_migrated_v1`, `'autoload' => false`) des anciennes entrées virtuelles/parentales vers `roi_progression`, passage de `$require_active = false` dans `Activator::migrate_usermeta_progression()`, suppression des lignes fantômes `(Admin)`/`(Parent)` du suivi entraîneur avec inclusion des membres présents dans `roi_progression`, tests PHPUnit dédiés (`OfflineProgressionAndGamesTest.php`, `WpTestHarness.php`) et mise à jour de `USING.md` et `docs/spec-roi-offline-api.md`.
*   **Qualité & Packaging (`eslint.config.js`, `includes/Services/Progression/Group_Service.php`, `includes/API/REST/Parcours_Controller.php`) :**
    *   Exclusion de `assets/js/**` dans `eslint.config.js` et normalisation via `array_values()` de `groups` et `members` (`list<int>`) pour `$restricted_courses` dans `Group_Service::obtenir_progression_groupe()` afin de valider PHPStan et `npm run package`.
    *   Correction WPCS (`Universal.ControlStructures.DisallowLonelyIf.Found`) dans `Parcours_Controller.php` en aplatissant `else { if ... }` en `elseif`.

## [1.12.1] - 2026-11-28

*   **Exercice Type 9 (Parkour) — Renommage des libellés (`includes/Enums/Exercice_Type.php`, `includes/Metaboxes/Exercice/Types/TypeParcours.php`, `README.md`, `USING.md`) :**
    *   Remplacement du libellé « Parcours » par « Parkour » dans l'interface back-office et la documentation.

## [1.12.0] - 2026-11-23

*   **Éditeur FEN (`FenEditor`) — Lecture directe de la position & synchronisation des formes (`src/components/FenEditor/FenEditor.tsx`) :**
    *   **Position live à la validation** : Ajout de `getLivePlacementFen()` et factorisation de `buildDiagramData()` pour `getDiagram()` et `handleApply()`, garantissant la lecture directe de la position réelle sur `BoardCore` (`getPlacementFen()`) sans risque de repli sur la position de départ.
    *   **Synchronisation des formes (`shapes`)** : `drawable.onChange` synchronise désormais les cercles et flèches avec `BoardCore.setShapes()` afin d'éviter leur effacement lors des manipulations ultérieures de pièces.

*   **Blocs Gutenberg — Migration `apiVersion: 3` & Support Natif Iframe (`eg-chessboard` 1.9.0) :**
    *   **Passage en `apiVersion: 3`** (`src/blocks/chessboard/block.json`, `src/blocks/diagramme/block.json`, `src/blocks/pgn/block.json`) avec conservation de `style` / `editorStyle` dans `block.json` pour l'injection native dans l'iframe `editor-canvas` (et restriction de `style` sur `diagramme` et `pgn` à `file:./chessboard-style.css` côté public).
    *   **Styles du shell parent éditeur** (`includes/Blocks/Manager.php`) : Enqueue de `roi-public-chessboard-style`, `diagramme/index.css` et `pgn/index.css` sur `enqueue_block_editor_assets` afin que les portails `<Modal>` (`FenEditor`, `PgnEditor`) et la palette `<InspectorControls>` restent stylés hors iframe.
    *   **Harmonisation `Edit` & Nettoyage Iframe** (`src/blocks/*/edit.tsx`, `src/hooks/useChessBoard.ts`, `src/components/Chessboard/RoiChessboard.tsx`) : Racine unique `<div {...useBlockProps()}>` sur les trois blocs, remplacement de `window.wp.data` par `useDispatch('core/block-editor')`, suppression du relai manuel d'événements iframe dans `useChessBoard.ts` (désormais géré nativement par `BoardAdapter`), et résolution de `ownerDocument.defaultView` pour `ResizeObserver`, `requestAnimationFrame`, `scroll` et `resize`.
    *   **Tests unitaires** (`tests/chessboard/GutenbergApiV3.test.ts`) : Couverture de `apiVersion: 3`, présence des règles CSS `eg-chessboard` + `cburnett` dans les bundles et non-régression du nettoyage de `useChessBoard.ts`.

## [1.11.10] - 2026-11-22

*   **Exercice Type 15 (Jugement final) — Saisie simplifiée par 3 PGN commentés (`includes/Metaboxes/Exercice/Types/TypeJugementFinal.php`, `src/admin-exercice-builder/types/type-15.ts`, `src/scss/admin/_exercice-builder.scss`) :**
    *   **Déduction automatique de la FEN et du PGN résultat** : Suppression des champs redondants « Position de départ (FEN) » et « Explication Finale (PGN) ». La saisie se concentre désormais sur les 3 scénarios PGN commentés (avec `[FEN "..."]` et shapes) et le choix radio de la bonne réponse.
    *   **Validation & Résumé en temps réel** : Vérification de la cohérence des balises `[FEN "..."]` entre les 3 scénarios, déduction automatique de `fen_depart`, `couleur_joueur` (modifiable manuellement si besoin) et `pgn_explication` (repris depuis le scénario sélectionné comme bonne réponse), avec rétrocompatibilité pour les exercices existants.

*   **Éditeur Gutenberg Leçons (`roi_lecon`) — Visibilité du Niveau & Ordre des Chapitres (`src/admin-fen-editor.tsx`, `src/types/globals.d.ts`) :**
    *   **Ouverture forcée des panneaux latéraux** : `LeconSettingsPanel` vérifie et ouvre automatiquement les panneaux `roi-lecon-settings/roi-lecon-settings-panel` (« Niveau de la Leçon ») et `taxonomy-panel-roi_chapitre` (« Chapitres ») via `isEditorPanelOpened` / `toggleEditorPanelOpened`, garantissant la visibilité du sélecteur `SelectControl` (`_roi_lecon_niveau`) malgré le verrouillage non-repliable CSS.
    *   **Ordre canonique des Chapitres** : Remplacement du sélecteur hiérarchique natif de Gutenberg pour `roi_chapitre` via le filtre `editor.PostTaxonomyType` par un composant `RoiChapitreSelector` (`RadioControl`) qui préserve l'ordre strict (`Matérialité`, `Activité des Pièces`, `Sécurité du Roi`, `Structure de Pions`, `Combination`) sans remonter le chapitre coché en tête de liste.

## [1.11.9] - 2026-11-22

*   **Exercice Type 11 (Class'échecs) — Inversion de l'ordre de saisie (`includes/Metaboxes/Exercice/Types/TypeClassEchecs.php`, `src/admin-exercice-builder/types/type-11.ts`) :**
    *   Inversion de la consigne par défaut et des libellés de saisie dans le back-office WordPress : les positions sont désormais renseignées de **la plus faible (1)** à **la plus forte (5)** (`Classez ces positions de la plus faible (1) à la plus forte (5).`).

## [1.11.8] - 2026-11-21

*   **Exercice Type 11 (Class'échecs) — Commentaire explicatif par diagramme & Import PGN Lichess (`src/types/exercises.ts`, `src/admin-exercice-builder/types/type-11.ts`, `src/admin-exercice-builder/utils/pgn-status.ts`, `src/admin-exercice-builder/utils/controls.ts`, `includes/Metaboxes/Exercice/Types/TypeClassEchecs.php`, `includes/Metaboxes/Exercice/Components/FenInput.php`) :**
    *   **Contrats TypeScript (`roi-types`)** : Définition de `ClassEchecsPositionItem` (`fen`, `couleur_joueur`, `shapes?`, `commentaire?`) et mise à jour de `ExerciceType11Config` (`consigne?`, `positions`).
    *   **Éditeur Back-office Type 11** : Ajout d'un champ `textarea` « Commentaire explicatif (affiché après validation) » pour chacune des 5 positions.
    *   **Extraction PGN Lichess** : Enrichissement de `extractFenOrientationAndShapes()` et `setupFenControl()` pour extraire le commentaire racine `{ ... }` ainsi que la balise `[Orientation "white"|"black"]` (prioritaire sur la couleur active du FEN) lors du collage d'un PGN complet dans le champ FEN.

## [1.11.7] - 2026-11-21

*   **Exercice Type 9 (Parcours) — Support de la variante `developpement` (`src/types/exercises.ts`, `src/admin-exercice-builder/types/type-9.ts`, `includes/Metaboxes/Exercice/Types/TypeParcours.php`) :**
    *   **Contrats TypeScript (`roi-types`)** : Ajout de `ParcoursVariante` (incluant `'developpement'`) et `ParcoursItemConfig`, et enrichissement de `ExerciceType9Config` avec `series?: ParcoursItemConfig[]`.
    *   **Éditeur Back-office Type 9** : Ajout de l'option `developpement - Développement (Destination cachée)` dans le sélecteur de variante de chaque parcours de la série.
    *   **Déduction & Validation des Cases** : Extraction dédiée via `deduceParcoursSquares()` supportant le format standard (`[%csl Be1,Gc6]`) et le format alternatif (`[%csl Bc6][%cal Be1d3,...]` sans cercle vert), sans appliquer la logique « boucle fermée » sur `'developpement'`.

## [1.11.6] - 2026-11-20

*   **`PgnEditor` & `eg-chessboard` — Correction « Copier la FEN actuelle » et Découpe PGN (`src/components/PgnEditor/PgnEditor.tsx`, `../eg-chessboard`) :**
    *   **Copie de la FEN affichée (`getViewingFen`)** : Remplacement de l'accès obsolète `api.game` / `api.board.state.fen` par `api.getViewingFen()`, garantissant la copie de la FEN complète correspondant exactement au coup affiché lors de la navigation dans l'historique.
    *   **Découpe PGN (« Couper avant » / « Couper après »)** : Ajout de `pruneBeforeCurrentPly()` et `pruneAfterCurrentPly()` dans `GameSession` / `BoardCore` et de deux boutons dédiés dans `PgnEditor`, permettant de tronquer un PGN avant ou après la position affichée tout en conservant les en-têtes `[SetUp "1"]` / `[FEN "..."]`, les variantes, les shapes (`[%cal]`, `[%csl]`) et les commentaires.

## [1.11.5] - 2026-11-17

*   **Mise à jour `eg-chessboard` v1.8.5 — Cycle de vie React 18, Stockfish Auto-Start, `normalizeCastlingUci` & Glyphes/Cercles (`src/components/Chessboard/`, `src/blocks/chessboard/edit.tsx`, `src/components/FenEditor/FenEditor.tsx`, `src/components/PgnEditor/PgnEditor.tsx`, `src/utils/board-factory.ts`, `src/admin-partie-viewer.ts`, `tests/chessboard/ChessboardGlyphs.test.ts`, `AGENTS.md`) :**
    *   **Déduplication des `useEffect` au Montage React 18** : Ajout de gardes de montage initial réinitialisés au démontage (`StrictMode`-safe) dans `<RoiChessboard />` et `src/blocks/chessboard/edit.tsx`, et ajout d'un `useEffect` dédié sur `stockfishConfig`. Passage direct du `diagram` initial au constructeur `BoardCore` dans `FenEditor.tsx`.
    *   **Démarrage Automatique Stockfish & Nettoyage `onBoardCreated`** : Passage direct de la configuration Stockfish désactivée au constructeur `BoardCore` dans `PgnEditor.tsx` (suppression de l'appel redondant `updateStockfishConfig` dans `onBoardCreated`) et résolution de `whiteMode`/`blackMode` selon `viewOnly` et `playerColor` dans `mountRoiBoard()`.
    *   **Normalisation Standard des Roques (`normalizeCastlingUci`)** : Ré-export de `normalizeCastlingUci` depuis `src/components/Chessboard/` et `src/utils/board-factory.ts`, et délégation dans `normalizeCastlingMoves()` de `src/admin-partie-viewer.ts`.
    *   **Tests de Non-Régression** : Ajout de tests unitaires dans `ChessboardGlyphs.test.ts` couvrant `normalizeCastlingUci` et la préservation des glyphes lors des appels à `drawCircle()`.

## [1.11.4] - 2026-11-08

*   **API REST & Enregistrement de Parties (`includes/API/REST/Games_Controller.php`) :**
    *   **Validation Étendue de `difficulty_level` (ELO Stockfish)** : Élargissement de la plage de validation du paramètre `difficulty_level` sur la route `POST /wp-json/roi/v1/games` à `[1, 4000]`. Permet la réception sans rejet HTTP 400 (`rest_invalid_param`) des parties d'échecs jouées contre le moteur Stockfish dans la PWA (`dame-pwa`), qui transmet le niveau sous forme de classement ELO réel (ex: 1320 à 3190 ELO), tout en préservant la compatibilité avec les niveaux simplifiés (1 à 8).

## [1.11.3] - 2026-11-08

*   **Intégration `eg-chessboard` — Support MultiPV, Tracé Délégé des Flèches & Immunité Coach Étendue (`src/types/chess.ts`, `src/utils/board-factory.ts`, `src/components/Chessboard/`, `src/blocks/chessboard/`, `src/admin-partie-viewer.ts`, `tests/chessboard/ChessboardGlyphs.test.ts`) :**
    *   **Contrats TypeScript Partagés (`roi-types`)** : Définition des types `HintBrush`, `StockfishHint` et `HintRequestOptions`, et enrichissement de `StockfishConfig` avec `hintMaxScoreDiffCp` et `drawHintArrows` dans la SSOT `src/types/chess.ts`.
    *   **Signature d'Événement Échiquéen & Event Bus** : Mise à jour de `onStockfishHint?: (bestMove: string, hints: StockfishHint[]) => void` sur `<RoiChessboard />` et `mountRoiBoard()` avec transmission complète du tuple `[bestMove, hints]`.
    *   **Délégation Native du Tracé des Flèches & Préservation au Clic** : Activation de `drawArrows: true` / `drawHintArrows: true` avec filtrage `maxScoreDiffCp: 50` dans le bloc Gutenberg `roi/chessboard` (`view.ts`, `ChessboardUiHelper.ts`) et dans la visionneuse de parties (`admin-partie-viewer.ts`). Grâce au correctif dans `eg-chessboard` distinguant formes programmatiques et dessins utilisateur, les flèches d'indice restent affichées lors de la sélection/désélection d'une pièce et ne s'effacent qu'au coup effectivement joué ou via `hideMoves()`.
    *   **Conseil Multi-Variantes en Administration** : Amélioration du bouton d'indice de la visionneuse de parties (`admin-partie-viewer.ts`) passant à `multiPv: 3`, avec affichage détaillé des variantes retenues (notation SAN et cases) dans la bannière de statut et fiabilisation des écouteurs d'événements.
    *   **Tests de Non-Régression** : Ajout d'un test unitaire dans `ChessboardGlyphs.test.ts` validant la propagation du tuple `(bestMove, hints)` et l'émission du `CustomEvent`.

## [1.11.2] - 2026-11-08

*   **Intégration `eg-chessboard` v1.8.2 — Mode Coach Bienveillant Natif, Arbitrage & Promotion PGN après Annulation (`src/types/chess.ts`, `src/utils/board-factory.ts`, `src/components/Chessboard/RoiChessboard.tsx`, `src/utils/tactics-helper.ts`, `src/blocks/chessboard/view.ts`, `src/blocks/chessboard/classes/ChessboardUiHelper.ts`, `src/scss/abstracts/_chessboard-layer.scss`, `tests/chessboard/`) :**
    *   **Mode Coach Bienveillant (`coachMode`, `coachUndo`, `coachProceed`)** : Enrichissement de `StockfishConfig` (`coachMode`, `drawAcceptanceThresholdPawns`, `minDrawMoves`) et exposition des types partagés `CoachAlertDetail`, `CoachAlertReason`, `TacticalAnalysisResult`, `GameTermination` et `GameTerminationReason` dans la SSOT `src/types/chess.ts` (`roi-types`).
    *   **Support Réactif dans `<RoiChessboard />` & `mountRoiBoard()`** : Prise en charge de la prop/option `coachMode`, synchronisation réactive de la position FEN initiale avec `session.pos`, et relais des nouveaux événements (`coach-alert`, `resign`, `draw-offer`, `draw-declined`, `check`, `checkmate`, `stalemate`, `draw`, `game-review-progress`).
    *   **Promotion Automatique en Ligne Principale PGN après `undoLastMove()` / `coachUndo()`** : Lorsqu'un coup est annulé puis rejoué, le nouveau coup est promu en tête (`children[0]`) de la ligne principale PGN tandis que le coup repris est conservé en sous-variante `( ... )`, garantissant la restitution intégrale de la partie dans `getPgn()` et dans le visualiseur d'administration (`admin-partie-viewer.ts`).
    *   **Moteur d'Analyse Tactique & Superposition CSS (`.cg-custom-svgs`)** : Ré-export de `analyzeMoveTactics` dans `src/utils/tactics-helper.ts` et élévation du calque `.cg-custom-svgs` à `z-index: 25` (`overflow: visible`) dans `_chessboard-layer.scss` pour afficher les badges tactiques au-dessus des pièces animées et déplacées.
    *   **Suite de Tests Automatisée** : Ajout de tests unitaires dans `ChessboardGlyphs.test.ts` et `ChessboardLayer.test.ts` validant l'interception Coach (`onCoachAlert`, `coachUndo`, `coachProceed`), la promotion en ligne principale PGN après annulation et le `z-index: 25` du calque des glyphes.

*   **Durcissement Sécurité & Conformité WPCS / PHP 8.4 / TypeScript (`includes/`, `src/`) :**
    *   **Contrôle CSRF & Autorisation AJAX (`includes/Metaboxes/Cours/Builder/Ajax_Handler.php`)** : Validation stricte de la valeur de retour de `check_ajax_referer` et ajout d'un contrôle de capabilité granulaire (`current_user_can('edit_cours') || current_user_can('edit_posts')`).
    *   **Vérification de Nonce & Métadonnées (`includes/Metaboxes/Lecon/Settings.php`, `includes/Metaboxes/Video/Settings.php`)** : Restriction de la sauvegarde par type de post (`roi_lecon`, `roi_video`) et vérification systématique de nonces valides sur les requêtes POST.
    *   **Sécurisation de la Restauration ISO (`includes/Admin/Backup/Importer.php`)** : Validation d'intégrité du fichier téléversé (`is_uploaded_file`, extension `.json`/`.gz`), liste blanche stricte des CPT importables (`roi_*`) et restriction des clés de métadonnées utilisateur restaurées (`_roi_element_valide*`) pour prévenir l'écrasement de posts tiers et l'élévation de privilèges.
    *   **Protection Anti-XSS DOM (`src/utils/escape.ts`, `src/admin-cours-builder/templates.ts`, `src/admin-exercice-builder/types/type-7.ts`, `type-1.ts`)** : Échappement systématique des chaînes interpolées dans le DOM (`escapeHtml`, `escapeAttr`) pour neutraliser tout risque d'injection scriptée lors de l'affichage de titres ou de PGN.
    *   **Validation Déclarative REST API (`includes/API/REST/Games_Controller.php`, `includes/API/REST/Progression_Controller.php`)** : Ajout de callbacks `validate_callback` typés et bornés sur l'ensemble des arguments (`difficulty_level` [1, 8], `student_id`, `element_ids`, pagination).
    *   **Éradication du CSS Inline (`includes/Admin/Columns.php`, `includes/Admin/Backup/Admin_Page.php`, `src/scss/admin/_cours-builder.scss`)** : Migration des attributs `style="..."` vers des classes CSS BEM dédiées (`.roi-column-student-pill`, `.roi-column-audience-students`, `.roi-warning-text`).


*   **Mise à niveau `eg-chessboard` (v1.7.4+) et Intégration des Glyphes Tactiques & Revues (`package.json`, `src/types/chess.ts`, `src/components/Chessboard/RoiChessboard.tsx`, `src/utils/board-factory.ts`, `src/utils/tactics-helper.ts`, `src/admin-partie-viewer.ts`, `src/blocks/chessboard/view.ts`, `tests/chessboard/ChessboardGlyphs.test.ts`) :**
    *   **Mise à jour Dépendance** : Alignement de `eg-chessboard` sur la version locale 1.7.4 (composant privé `file:../eg-chessboard`) embarquant `@lichess-org/chessground@^10.5.0` et validation stricte TypeScript.
    *   **Badges Tactiques & Glyphes d'Évaluation** : Intégration des méthodes `setGlyph()`, `getGlyph()`, `getGlyphs()`, `clearGlyphs()` et des types `TacticalGlyph` (`trapped`, `undefended`, `pin`, `checkable`), `AssessmentGlyph` (`!!`, `??`, `!`, `?`, `?!`, etc.) et `BoardGlyph`.
    *   **Moteur d'Analyse Tactique Dédié (`src/utils/tactics-helper.ts`)** : Détection algorithmique des pièces clouées devant le Roi (`pin`), des pièces piégées (`trapped`), des pièces sous attaque non protégées (`undefended`) et des cases de destination délivrant un échec (`checkable`).
    *   **Affichage Automatique lors de la Revue de Partie** : Exploitation de l'affichage automatique des badges de jugement de coup sur la case d'arrivée lors de la navigation dans l'historique analysé (`viewHistory(ply)`, boutons suivant/précédent, clic dans la liste des coups) et nettoyage des glyphes en mode « Avant le coup ».
    *   **Composants & Factory Réactifs** : Support de la prop `glyphs` dans `<RoiChessboard />` et des options `glyphs` dans `mountRoiBoard()`.
    *   **Suite de Tests Automatisée** : Ajout de la suite `tests/chessboard/ChessboardGlyphs.test.ts` (9 tests unitaires) validant l'attribution des glyphes, la détection des motifs tactiques, l'intégration DOM et la compatibilité des protocoles URL du worker Stockfish.

*   **Correction CI/QA & Robustesse Multiplateforme (`.github/workflows/qa.yml`, `scripts/test-unit.cjs`, `tests/chessboard/ChessboardLayer.test.ts`, `includes/`) :**
    *   **Ordonnancement & Détection du Workflow GitHub Actions** : Déplacement de l'étape `Production Build` avant `Unit Tests` dans `qa.yml` pour garantir la disponibilité des feuilles de style compilées, et fiabilisation de la condition PHPUnit (`phpunit.xml` / `phpunit.xml.dist`).
    *   **Auto-Guérison des Tests Unitaires (`beforeAll`)** : Ajout d'un hook de compilation CSS automatique si les assets sous `build/` sont absents au lancement de Vitest.
    *   **Compatibilité Windows de `scripts/test-unit.cjs`** : Prise en charge automatique de l'extension `.cmd` et de `shell: true` sur plateforme Win32 lors du spawn du binaire `vitest`.
    *   **Normalisation PHPCS (PSR-2/PSR-12)** : Suppression des lignes vides surnuméraires en fin de fichier dans `Roster_Service.php`, `Partie.php`, les constructeurs d'exercices et `roi.php`.

## [1.11.1] - 2026-10-29

## [1.11.0] - 2026-10-26

*   **Suite de Tests de Non-Régression Ciblés / Smoke Tests (Piste 4 — `tests/chessboard/ChessboardLayer.test.ts`, `vitest.config.mjs`, `scripts/test-unit.cjs`, `scripts/package.cjs`, `package.json`) :**
    *   **Automatisation de la Validation des Couches & Empilement (Stacking Context)** : Couverture automatisée validant la présence de `isolation: isolate;`, du ratio carré (`aspect-ratio: 1 / 1`), de `pointer-events: none !important;` sur les calques SVG d'annotations/flèches, et de `pointer-events: auto !important;` (`z-index: 1000`) sur le dialogue de promotion.
    *   **Tests de Non-Obstruction des Pièces & Clics** : Simulation d'événements de clic sur les pièces en présence de calques SVG superposés, vérifiant l'absence d'interception parasite.
    *   **Validation des Cycles de Vie DOM & Event Bus** : Validation de l'échafaudage automatique (`.roi-board-frame`, `.main-wrap`, `.fit-container`), du branchement/débranchement de l'Event Bus (`on()`, `off()`), de la propagation des `CustomEvent`, de la synchronisation réactive (FEN, orientation, shapes) et du nettoyage atomique lors de `destroy()`.
    *   **Intégration Pré-Packaging** : Intégration de l'exécution de la suite de tests (`npm test` via Vitest / Happy-DOM) dans le script de release `scripts/package.cjs` et dans la commande standard `npm test`.

*   **Factory Vanilla Unifiée `mountRoiBoard()` & Éradication du Polling DOM (Piste 3 — `src/utils/board-factory.ts`, `src/admin-partie-viewer.ts`, `src/admin-exercice-builder/types/type-2.ts`, `type-6.ts`, `type-8.ts`, `type-9.ts`, `type-12.ts`, `src/admin-exercice-builder/utils/pgn-viewer.ts`) :**
    *   **Suppression Intégrale des Boucles de Polling `setInterval`** : Élimination de toutes les boucles d'attente active (50ms) éparpillées dans l'administration des exercices et le visualiseur de parties, remplacées par une initialisation synchrone et déterministe via le helper centralisé `mountRoiBoard()`.
    *   **Scaffolding DOM & Isolation Automatique** : Injection automatique du conteneur parent `.roi-board-frame`, des classes de style (`main-wrap`, `fit-container`, thème et jeu de pièces) et raccordement transparent du `ResizeObserver` avec redimensionnement géométrique (`redraw(true)` et `clearDomBounds`).
    *   **Gestion Déclarative des Événements & Stockfish** : Intégration d'un Event Bus (`on()`, `off()`, propagation de `CustomEvent`), injection automatique de la configuration globale Stockfish (`roiChessConfig`), et gestion unifiée du cycle de vie (`destroy()`).
    *   **Nettoyage Métaboxe Partie (`includes/Metaboxes/Partie.php`)** : Suppression de l'enfilement redondant de `roi-public-chessboard-view` et de son filtre de dépendances hacké, localisation directe de la configuration du moteur d'échecs sur `roi-admin-partie-viewer`.

*   **Composant React Unifié `<RoiChessboard />` (Piste 2 — `src/components/Chessboard/RoiChessboard.tsx`, `index.ts`, `roi/diagramme`, `roi/pgn`) :**
    *   **Encapsulation Standardisée de `BoardCore`** : Création d'un composant React réutilisable intégrant nativement la classe `.roi-board-frame`, l'orchestration du `ResizeObserver` (recalcul des `bounds` / `redraw(true)`), la purge des `clearDomBounds` et le nettoyage des instances au démontage.
    *   **Refactorisation Gutenberg `roi/diagramme` & `roi/pgn`** : Remplacement de l'initialisation manuelle de `new BoardCore()` et des balisages JSX avec styles inline par `<RoiChessboard />`, garantissant une synchronisation réactive parfaite (`fen`, `pgn`, `shapes`, `orientation`, `viewOnly`) et une maintenance simplifiée.
    *   **Contrôle Réactif & Événements** : Exposition de l'instance sous-jacente `BoardCore` via `forwardRef` et le callback `onBoardCreated`, tout en relayant les actions utilisateur (`onMove`, `onTurnChange`, `onSquareClick`, `onShapesChange`).

*   **Standardisation de l'Isolation des Couches Échiquier (Piste 1 — `src/scss/abstracts/_chessboard-layer.scss`, `src/scss/components/_chessboard-frame.scss`, `_partie-viewer.scss`, `_fen-editor.scss`, `_pgn-editor.scss`, `_pgn-viewer.scss`, `src/blocks/chessboard/style.scss`) :**
    *   **Contexte d'Empilement Hermétique (`isolation: isolate`)** : Création du mixin centralisé `roi-chessboard-layer` et de la classe conteneur `.roi-board-frame`, garantissant que les contextes d'empilement internes (coordonnées, pièces, SVG) ne fuient jamais dans l'admin WordPress, les modales ou les blocs parents.
    *   **Hiérarchie Stricte des Calques & Résolution des Conflits de Clic** : Normalisation des `z-index` internes (`cg-board`: 1, `coords`: 2, `piece`: 4 à 9, `svg`/annotations: 5 avec `pointer-events: none !important;`, dialogues de promotion: 1000 avec `pointer-events: auto !important;`), empêchant définitivement les calques SVG d'intercepter les clics ou de masquer les pièces.
    *   **Pérennisation Géométrique & Dé-duplication CSS** : Verrouillage du ratio carré (`aspect-ratio: 1 / 1`) et suppression du hack historique `padding-bottom: 100%`, éliminant les dizaines de règles `!important` dupliquées dans le visualiseur de parties, l'éditeur FEN, l'éditeur PGN et les aperçus d'exercices.

## [1.10.0] - 2026-10-19

*   **Fonctionnalités d'Analyse Stockfish Entraîneurs (« Bilan », « Éval direct », « Conseil ») dans la Revue de Parties (`includes/Metaboxes/Partie.php`, `src/admin-partie-viewer.ts`, `src/blocks/chessboard/view.ts`, `src/scss/admin/_partie-viewer.scss`) :**
    *   **Éval direct (Live Analysis)** : Bouton bascule activant l'évaluation continue Stockfish sur la position courante (`boardAPI.startLiveAnalysis()`), jauge bicolore verticale responsive avec ratio dynamique Blancs/Noirs calculé via `computeEvalBarPercentage()`, badge textuel de score formaté (`+1.4`, `-0.8`, `M2`), variante principale PV tronquée aux 5 meilleurs coups et tracé dynamique de la flèche verte sur l'échiquier.
    *   **Conseil (Hint)** : Bouton intelligent à la demande réutilisant instantanément le meilleur coup archivé dans le rapport si un Bilan est déjà calculé, ou déclenchant `boardAPI.requestHint({ multiPv: 2, movetime: 1500 })` avec messages temporaires d'état et tracé de flèche verte sur l'échiquier.
    *   **Bilan post-mortem complet (Game Review)** : Analyse asynchrone coup par coup (`boardAPI.reviewGame({ depth: 12, signal, onProgress })`) avec annulation par `AbortController`, barre de progression dynamique, calcul des précisions Blancs/Noirs, dénombrement par pastilles de jugement (`!!`, `★`, `✓`, `•`, `?!`, `?`, `??`, `✗`), pastilles d'évaluation sur l'historique des coups SAN (`#roi-moves-list`), fiche didactique du coup analysé avec comparaison du coup joué et du meilleur coup suggéré (`setShapes`), et boutons de bascule « Avant le coup » / « Après le coup ».
    *   **Event Bus & Intégration DOM** : Propagation des événements Stockfish (`evaluation`, `stockfish-hint`, `engine-status`) depuis `view.ts` via des écouteurs personnalisés `boardAPI.on(...)` et des `CustomEvent` natifs, configuration déclarative Stockfish (`data-use-stockfish="true"`, `stockfishWasmUrl` / `stockfishWorkerUrl`), et éradication complète du CSS inline au profit des Design Tokens WordPress.
    *   **Restauration Géométrique de l'Échiquier** : Suppression de `fit-container` sur `<section class="main-wrap">` dans `Partie.php` (qui provoquait l'effondrement de la hauteur calculée de `.main-board` à 0px), définition stricte des dimensions 350x350px et `aspect-ratio: 1 / 1` dans `_partie-viewer.scss`, et déclenchement du redimensionnement dynamique (`boardAPI.redraw(true)` et `resize` event) à l'initialisation du visualiseur.
    *   **Tableau Structuré des Coups PGN (3 Coups / 6 Ply par Ligne)** : Refonte de `renderMovesList()` sous forme de grille CSS (`.roi-moves-grid`) alignant rigoureusement les colonnes (numéro de coup, coup Blancs + pastille, coup Noirs + pastille), avec défilement automatique fluide (`scrollIntoView`) sur le coup actif et surbrillance thématique.
    *   **Ergonomie & Ordonnancement des Contrôles** : Relocalisation de la barre de navigation (`«`, `‹`, `›`, `»`) et de l'indicateur de coup (`#roi-move-info`) directement sous l'échiquier (en alignement parfait à 350px), suppression du bandeau supérieur distant pour une interface plus ergonomique, et support de la navigation par touches fléchées du clavier (`ArrowLeft` / `ArrowRight` / `ArrowUp` / `ArrowDown`).
    *   **Correction de l'Interception de Clics (Calque SVG `cg-custom-below`)** : Résolution de l'inopérance des boutons de navigation sous l'échiquier causée par le calque SVG Chessground `<svg class="cg-custom-below">` et autres conteneurs SVG (`.cg-shapes-below`, `.cg-shapes`, `.cg-custom-svgs`) dépourvus de `pointer-events: none`, application stricte de `pointer-events: none !important;` sur tous les SVG Chessground (`src/blocks/chessboard/style.scss`, `_partie-viewer.scss`), confinement géométrique du conteneur d'échiquier (`overflow: hidden !important; contain: paint; z-index: 1;`), élévation prioritaire du contexte d'empilement des contrôles (`z-index: 50` à `70`) avec `pointer-events: auto !important;`, et neutralisation des comportements formulaire par défaut (`e.preventDefault()`).

*   **Enregistrement des parties PWA & Résolution d'identité (`includes/API/REST/Games_Controller.php`, `src/types/api/games.ts`) :**
    *   **Assouplissement de la route `POST /roi/v1/games`** : `member_id` rendu optionnel (`default => 0`, validation `>= 0`), avec déduction automatique de l'identité via l'en-tête `X-Selected-Identity` (formats `member_123` ou numérique) ou le compte utilisateur WordPress (`_dame_adherent_id`).
    *   **Gestion des permissions Adhérent & Admin/Entraîneur** : Autorisation de sauvegarde pour les administrateurs et entraîneurs lorsqu'aucun adhérent n'est rattaché (`member_id = 0`), et génération dynamique du titre de la partie à partir de l'identité du joueur résolue.
    *   **Correction du décalage de fuseau horaire (GMT+4 / +2h)** : Résolution de la double conversion de fuseau horaire lors de la génération du titre de publication et enregistrement explicite de `post_date_gmt` en UTC (`time()` / `gmdate()`) et `post_date` en heure locale (`wp_date()`).


*   **Correction de l'affichage de l'échiquier dans le visualiseur de parties (`Metaboxes/Partie.php`, `Assets.php`, `src/blocks/chessboard/view.ts`, `src/admin-partie-viewer.ts`, `style.scss`) :**
    *   **Résolution du blocage de chargement JS** : Découplage de la dépendance dure `@wordpress/interactivity` (`wp-interactivity`) inexistante dans le runtime admin classique, permettant le chargement effectif de `chessboard-view.js` et `admin-partie-viewer.js`.
    *   **Restauration géométrique et visuelle de l'échiquier** : Application de `position: absolute; inset: 0; width: 100%; height: 100%;` sur `.chessboard-mount-element` afin d'éviter une hauteur nulle lors du calcul des dimensions par Chessground, injection des classes `.piece-set-cburnett .board-theme-brown .fit-container` sur `.main-wrap`, et enfilement de la feuille de style d'administration (`admin-style.css`) sur le CPT `roi_partie`.

*   **Suppression de `eg-chessboard.css` déprécié (`includes/Admin/Assets.php`, `webpack.config.js`, `scripts/build-css.js`) :**
    *   **Éradication du Bundle `eg-chessboard.css`** : Suppression de la génération Webpack (`CopyWebpackPlugin`) de `build/chessboard/eg-chessboard.css` et de son enfilement dans `Assets.php` (`roi-admin-chessboard-style`), au profit de l'utilisation exclusive de `eg-chessboard/base.css` et du style de pièces `eg-chessboard/pieces/cburnett.css` (embarqué également dans les feuilles de style des blocs via `scripts/build-css.js`).

*   **Optimisation Globale en 3 Lots (Backend/REST/Cache, Refactorisation Modulaire SRP < 500 lignes, et Frontend Suivi / SCSS) :**
    *   **Lot 1 — Backend, API REST, Performances SQL/Cache & Sécurité :**
        *   **Parser JSON Centralisé (`Exercice_Config_DTO`)** : Extraction de `Exercice_Config_DTO::parse_raw_config()` et `decode_nested_json()` comme source unique de décodage des configurations d'exercices dans `Contenu_Controller`, `Metaboxes\Exercice\Manager` et `Admin\Backup\Importer`.
        *   **Sécurité REST & Prévention IDOR (`Permissions_Helper`, `Games_Controller`)** : Centralisation des contrôles d'accès (`is_trainer_or_admin()`, `check_entraineur_access()`, `can_access_member()`) et vérification systématique du rattachement parent/adhérent lors de l'enregistrement et de la lecture des parties d'échecs.
        *   **Éradication du Goulot SQL sur `_roi_pgn` (`Games_Controller`)** : Remplacement de la `meta_query` SQL non indexée sur `_roi_pgn` par une comparaison PHP rapide sur les 5 dernières parties du joueur et suppression de la duplication du PGN brut dans `post_content`.
        *   **Élimination des Requêtes N+1 & Object Cache de Groupe (`Group_Service`, `Progression_Service`, `Roster_Service`)** : Pré-chargement groupé des posts et taxonomies (`_prime_post_caches`, `get_the_terms`), mise en cache déterministe de la progression de groupe (`roi_group_prog_v{ver}_{hash}` dans `roi_chess`) et remplacement de la réinitialisation destructive par des suppressions ciblées `delete_user_meta($student_id, $meta_key, $entry)`.
        *   **Isolation Admin & CPT Headless (`Plugin.php`, `CPT\*`)** : Relocalisation des déclarations `register_post_meta()` dans les classes CPT respectives, instanciation des `Metaboxes\*` strictement isolée sous `if ( is_admin() )`, et désactivation de l'exposition publique (`public => false`, `publicly_queryable => false`) des CPT consommés par la PWA.
    *   **Lot 3 — Refactorisation Modulaire SRP (100% des fichiers sous le seuil de 500 lignes) :**
        *   **Backend PHP** : Extraction de `Roster_Service` (`includes/Services/Progression/Roster_Service.php`) depuis `Group_Service.php` et factorisation de `Progression_Controller.php` (`parse_student_target()`, enregistrement déclaratif des routes).
        *   **Blocs & Composants TypeScript/React** : Extraction de `ChessboardInspector.tsx` et `ChessboardUiHelper.ts` pour le bloc `roi/chessboard`, de `fenParser.ts` et `FenControlsPanel.tsx` pour `FenEditor`, de `updateType14Visibility` dans `type-14-options.ts`, de `pgn-status.ts` depuis `controls.ts`, et de `StudentCardCourseRow.tsx` depuis `StudentCard.tsx`.
    *   **Lot 2 — Optimisation Frontend Application Suivi, Éradication du CSS Inline & Conformité Linter :**
        *   **Rafraîchissement Ciblage REST (`SuiviApp.tsx`)** : Séparation de `fetchProgressions()` et du chargement initial du catalogue (`fetchData()`), évitant de re-télécharger l'intégralité de `/parcours` à chaque validation ou assignation de cours.
        *   **Module SCSS Dédié & Rendu Virtuel (`src/scss/admin/_suivi.scss`, `Suivi_Page.php`)** : Externalisation intégrale de tous les styles inline (`style={{ ... }}`) des 10 composants de `src/suivi/` et de `src/blocks/chessboard/edit.tsx` vers des classes BEM normées, ajout de `content-visibility: auto; contain-intrinsic-size: 0 320px;` sur `.roi-student-card`, suppression de `backdrop-filter: blur(...)` sur la modale de fin de partie et isolation matérielle Safari (`isolation: isolate; transform: translateZ(0);`).
        *   **Zéro Avertissement QA (`ESLint`, `PHPCS`, `PHPStan`)** : Résolution intégrale des 62 avertissements ESLint et des avertissements PHPCS sur l'ensemble du dépôt.

*   **Intégration Continue & Chaîne QA GitHub Actions (`.github/workflows/qa.yml`) :**
    *   **Architecture Double Job Parallèle** : Découpage optimisé pour le forfait gratuit GitHub en deux jobs concurrents (`php-qa` et `front-qa`) avec annulation des exécutions obsolètes (`concurrency: cancel-in-progress`).
    *   **Pipeline PHP 8.4** : Validation PHPStan (niveau 7, `--debug`, 2G), PHPCS (standards WordPress complets WPCS 3.4) et vérification PHPUnit sous PHP 8.4 avec extensions légères sans imagick et cache Composer optimisé.
    *   **Pipeline Frontend Node 24 LTS** : Typage TypeScript strict (`npm run typecheck`), linting ESLint (`npm run lint`), build complet des blocs et styles (`npm run build`) avec résolution et mise en cache de la dépendance locale `eg-chessboard`.

*   **Intégration du Moteur Unifié Stockfish 19 (`eg-chessboard` v1.7.1, `src/blocks/chessboard/view.ts`, `src/types/chess.ts`, `includes/Chess/ChessEngine.php`) :**
    *   **Architecture Mono-Moteur Stockfish 19 WebAssembly** : Exploitation directe du moteur unifié WebAssembly (1.84 Mo, sans prérequis COOP/COEP) de `eg-chessboard`, remplaçant et supprimant l'ancien gestionnaire double-worker obsolète (`src/blocks/chessboard/classes/stockfishManager.ts`).
    *   **Contrats de Configuration & ELO Déterministe (`StockfishConfig`)** : Configuration fine du bot adverse (`whiteMode` / `blackMode` en `'elo'`, `'bot'` ou `'hint'`), calibrage de recherche déterministe par nœuds via `getNodesForElo(elo)` et extension de la plage ELO jusqu'à 3190 sur le bloc, l'éditeur Gutenberg et le store Interactivity API.
    *   **Écouteurs d'Événements & Analyse Continue** : Prise en charge des nouveaux événements émis par `BoardCore` (`@evaluation`, `@engine-status`, `@stockfish-hint`, `@game-review-progress`), activation de l'analyse temps réel (`startLiveAnalysis()`) avec préemption automatique pour les coups du bot, et calcul de la barre d'évaluation visuelle via `computeEvalBarPercentage()`.
    *   **Typage & Contrats SSOT (`src/types/chess.ts`)** : Ajout des interfaces et types isolés `StockfishConfig`, `StockfishMode`, `StockfishSearchLimit`, `StockfishEvaluation`, `EngineStatus`, `MoveJudgement`, `MoveAnalysisReport` et `GameReviewReport` exportés via `roi-types`.

## [1.9.2] - 2026-10-13

*   **Optimisation du Chargement des Assets & Performance (PageSpeed / DevTools Coverage) :**
    *   **Stratégie de Chargement Différé (WP 6.3+)** : Ajout systématique de `['strategy' => 'defer', 'in_footer' => true]` sur l'ensemble des scripts frontend et d'administration (`includes/Chess/ChessEngine.php`, `includes/Admin/Assets.php`, `includes/Admin/Suivi_Page.php`, `includes/Admin/Backup/Admin_Page.php`, `includes/Metaboxes/Partie.php`).
    *   **Résolution Déterministe des Dépendances & Versions (`.asset.php`)** : Lecture dynamique des métadonnées de build pour `roi-public-chessboard-view` au lieu d'une dépendance statique rigide.
    *   **Isolation Contextuelle Strictes** : Vérification contextuelle du type d'écran (`post.php` / `post-new.php`), post-types ciblés (`roi_exercice`, `roi_cours`, `roi_lecon`, `roi_video`, `roi_partie`), hooks spécifiques de sous-menus d'administration (`roi-suivi-eleves`, `roi-backup-restore`), et chargement à la demande par bloc (`block.json` / `viewScriptModule`) ou shortcode (`[chess_board]`).

## [1.9.1] - 2026-10-11

*   **Correction du Rendu & Harmonisation FenEditor (`src/components/FenEditor/`, `src/scss/components/_fen-editor.scss`, `_modal.scss`) :**
    *   **Résolution du Débordement Horizontal & Troncature** : Éradication de la rigidité des colonnes (`flex-shrink: 0`) et application systématique de `box-sizing: border-box` sur l'ensemble des conteneurs de `FenEditor` pour éliminer la barre de défilement horizontal et le décalage masquant le titre de la modale.
    *   **Harmonisation Modulaire BEM avec PgnEditor** : Structuration de la colonne de contrôles en sections homogènes (`.fen-editor-section`, `.fen-editor-title`), champ d'import compact (`.fen-import-row`, `.fen-import-textarea`, `.fen-import-btn`) et bouton d'action principal (`.fen-editor-apply-btn`).
    *   **Contrôle de Hauteur & Éradication du CSS Inline** : Suppression intégrale des attributs `style={{ ... }}` inline dans `FenEditor.tsx` et `PiecePalette.tsx` au profit des Design Tokens SCSS, et compacité des espacements verticaux sous l'échiquier pour garantir l'affichage complet de la légende d'annotations sans scroll forcé.
    *   **Harmonisation des Modales d'Administration** : Alignement de la largeur maximale de `.roi-modal-container` à 840px (parité FEN/PGN).

## [1.9.0] - 2026-10-04

*   **Refonte SCSS Modulaire, Éradication du CSS Inline & Harmonisation Thèmes WordPress (`src/scss/`, `src/blocks/`, `includes/Metaboxes/`) :**
    *   **Architecture SCSS & Design Tokens WordPress (`src/scss/abstracts/`)** : Mise en place des variables et tokens basés sur les Custom Properties WordPress (`var(--wp--preset--*)`, `--wp-admin-theme-color`, `--wp--style--block-gap`) avec des valeurs de repli robustes permettant une adaptation immédiate aux thèmes FSE et classiques.
    *   **Pipeline de Compilation Sass & RTL (`scripts/build-css.js`, `webpack.config.js`)** : Compilation Sass compressée et génération automatique des variantes RTL (`assets/css/admin-style.css`, `assets/css/admin-style-rtl.css`, et feuilles de styles dans `build/`).
    *   **Externalisation Intégrale des Styles Inline (`includes/Metaboxes/Cours/Builder.php`, `Partie.php`, `TypeEchecEval.php`, `TypePosiPlan.php`)** : Suppression des balises `<style>` embarquées et des attributs `style="..."` au profit de classes BEM normées (`roi-cours-builder-col--*`, `roi-playlist-item--*`, `roi-t10-question-card`, etc.).
    *   **Intégration Hybride `eg-chessboard` (SCSS Modulaire & CSS Pré-compilé)** : Adoption de `@use 'eg-chessboard/scss/base'` dans `src/blocks/chessboard/style.scss` et adaptation de `scripts/build-css.js` avec `NodePackageImporter` Dart Sass, allégeant la feuille de style du bloc et assurant la compatibilité avec les surcharges SCSS et les imports CSS modulaires du package.
    *   **Migration des Composants React & Blocs Gutenberg** : Conversion de l'ensemble des fichiers `.css` sources vers des modules SCSS compilés (`FenEditor.scss`, `PgnEditor.scss`, `src/blocks/chessboard/style.scss`), déclaration des types TypeScript globaux pour `*.scss` et élimination des doublons de styles.

*   **Modernisation WordPress 7.1 & Performance Backend (`roi.php`, `Plugin.php`, `Group_Service.php`, `Columns.php`, `Ajax_Handler.php`) :**
    *   **Options API & Autoload WP 7.1** : Configuration explicite `'autoload' => false` lors de l'enregistrement des réglages et imports de sauvegarde pour préserver la mémoire du bootstrap.
    *   **Cycle de vie & Lazy Loading REST** : Encapsulation stricte de l'instanciation des contrôleurs REST au sein du hook `rest_api_init` et extraction des écouteurs d'invalidation de cache dans des méthodes statiques.
    *   **Schémas Déclaratifs REST API** : Déclaration systématique des arguments REST (`validate_callback`, `sanitize_callback`, typage, descriptions) sur les contrôleurs de contenu, parties et progression.
    *   **Object Cache WordPress (`wp_cache_*`)** : Mise en cache déterministe sous le groupe `roi_chess` pour les métadonnées d'élèves suivis, le décompte des cours assignés et les éléments de cours, avec invalidation granulaire lors des mutations.

*   **Pipeline Qualité, Linting & Packaging (`scripts/package.cjs`, `eslint.config.js`, `src/`) :**
    *   **Contrôle Qualité Pré-Packaging** : Automatisation de la validation QA complète (`typecheck`, `lint`, `phpstan`) avant la génération de l'archive de production dans `scripts/package.cjs`.
    *   **Conformité TypeScript & ESLint** : Nettoyage des imports inutilisés, résolution des conflits de règles Prettier/ESLint et typage strict sans avertissement sur l'ensemble de `src/`.
    *   **Migration Interactivity API & Script Modules (`src/blocks/chessboard/`, `src/blocks/diagramme/`, `src/blocks/pgn/`, `webpack.config.js`) :**
        *   Activation globale de `"interactivity": true` et basculement vers `viewScriptModule` sur les 3 blocs Gutenberg d'échecs (`roi/chessboard`, `roi/diagramme` et `roi/pgn`).
        *   **Bloc Diagramme (`roi/diagramme`)** : Création du module réactif `src/blocks/diagramme/view.ts` (`roi/diagramme`), montage automatique de l'échiquier statique avec formes/flèches graphiques (`data-wp-init="callbacks.mountDiagramme"`) et encapsulation propre du contexte FEN/orientation.
        *   **Bloc PGN (`roi/pgn`)** : Création du module réactif `src/blocks/pgn/view.ts` (`roi/pgn`), montage de l'étude PGN (`data-wp-init="callbacks.mountPgn"`) et barre de navigation interactive (début, précédent, suivant, fin, retournement) pilotée par les actions réactives (`data-wp-on--click="actions.*"`).
        *   **Bloc Échiquier Jouable (`roi/chessboard`)** : Store réactif `@wordpress/interactivity` (actions de sélection de couleur, cadence, ELO, partie, retournement) et encapsulation du cycle de vie de `BoardCore` (`eg-chessboard`) via `data-wp-init="callbacks.mountBoard"`.
        *   **Hydratation d'État Native WordPress 7.1 (`wp_interactivity_state`)** : Transmission et hydratation serveur de la configuration globale (`stockfishWorkerUrl`, `defaultFen`, `supportedCadences`, `minElo`, `maxElo`, `defaultElo`) consommée directement par le store réactif frontend.
    *   **Block Bindings API & Métadonnées Typées (`includes/Blocks/Bindings_Manager.php`, `Exercice.php`, `Partie.php`, `Cours.php`) :**
        *   Enregistrement des sources de liaison personnalisées `roi/post-meta` et `roi/exercice-config` pour lier dynamiquement les blocs aux métadonnées des CPT et extraire les positions FEN/PGN à la volée.
        *   Déclaration formelle `register_post_meta()` avec `show_in_rest` sur les CPT `roi_exercice`, `roi_partie` et `roi_cours` pour la compatibilité native avec la source `core/post-meta`.
    *   **Service de Traitement HTML Haute Performance (`ROI\Services\Html_Processor`) :**
        *   Encapsulation de `WP_HTML_Tag_Processor` pour injecter en toute sécurité les directives `data-wp-*` et contextes d'interactivité sans manipulation par expressions régulières.
    *   **Conformité SSOT & Validation Cross-Projet :**
        *   Isolation stricte des types TypeScript partagés (`src/types/index.ts` / `roi-types`) validée conjointement avec `dame-pwa` (`vue-tsc` à 0 erreur).

*   **Éradication Complète du JavaScript Embarqué & Migration TypeScript 100% :**
    *   **Migration du Visualiseur de Parties Admin (`src/admin-partie-viewer.ts`, `Partie.php`, `webpack.config.js`) :** Portage intégral en TypeScript strict avec typage des interfaces `boardAPI` et du DOM, suppression du fichier legacy dans `assets/js/admin-partie-viewer.js` et chargement du script compilé depuis `build/chessboard/admin-partie-viewer.js` avec son fichier de dépendances `.asset.php`.
    *   **Externalisation de la Metabox Audience (`src/admin-cours-builder/audience.ts`, `Audience.php`, `main.ts`) :** Création d'un module TypeScript dédié pour le basculement d'affichage et le filtrage en direct des élèves avec écouteurs d'événements standards, et suppression complète des attributs inline (`onchange`, `oninput`, `onkeydown`) ainsi que du bloc `<script>` inline dans `Audience.php`.
    *   **Externalisation de la Confirmation de Restauration (`src/admin-backup.ts`, `Admin_Page.php`, `Backup.php`, `webpack.config.js`) :** Création d'un module TypeScript pour intercepter la soumission du formulaire de restauration via `data-confirm-message`, enregistrement et mise en file d'attente propres via `admin_enqueue_scripts` et suppression de la balise `<script>` inline.

*   **Assurance Qualité & Conformité Stricte (PHPStan Level 7, WPCS & Directives Globales) :**
    *   **Correction de Typage Enum PHPStan (`includes/Blocks/Bindings_Manager.php`) :** Résolution de l'appel de méthode invalide sur `Exercice_Type` (`label()` au lieu de `get_label()`), portant l'analyse PHPStan 2.x à 0 erreur sur 67 fichiers.
    *   **Formatage & Alignements WPCS (`ChessEngine.php`, `Partie.php`, `Exercice.php`, `Html_Processor.php`, `Backup.php`) :** Harmonisation automatique des tableaux associatifs et opérateurs via PHPCBF, renommage du paramètre réservé PHP `$namespace` en `$store_namespace`, ajout des points finaux sur les commentaires inline et justification de la directive de sécurité sur `$_FILES`.
    *   **Mise à jour des Directives Globales & QA (`AGENTS.md`) :** Intégration des paramètres de commande fiabilisés pour l'environnement sandbox/CLI (`vendor/bin/phpstan analyze --debug --memory-limit=2G` et auto-correction préalable par `vendor/bin/phpcbf`).

## [1.8.1] - 2026-10-01

*   **Optimisation des Styles & Import Granulaire `eg-chessboard` (`webpack.config.js`, `src/admin-fen-editor.js`, `FenEditor.jsx`, `PgnEditor.jsx`, blocs `chessboard`, `diagramme`, `pgn`) :**
    *   **Passage à l'import CSS granulaire :** Remplacement de l'import global tout-en-un par `eg-chessboard/base.css` et le jeu de pièces standard du projet (`eg-chessboard/pieces/cburnett.css`).
    *   **Allègement du Bundle CSS (`eg-chessboard.css`) :** Optimisation de la compilation Webpack réduisant la taille du fichier `build/chessboard/eg-chessboard.css` de 466.8 kB à 117.6 kB (-75%).
*   **QA, Sécurité & Cycle de Vie (`Activator.php`, `uninstall.php`, `type-1.js`, `chessUtils.js`) :**
    *   **Conformité ESLint / Prettier :** Résolution des erreurs de formatage ternaire (`type-1.js`), ajout des accolades obligatoires (`curly`) et documentation JSDoc `@return` dans `chessUtils.js`.
    *   **Enregistrement CPT Vidéo à l'activation :** Ajout de `Video::register()` dans `Activator.php` pour la génération des règles de réécriture lors de l'activation.
    *   **Désinstallation Complète :** Purge des métadonnées utilisateur de progression (`_roi_%`) et des transients de cache (`_transient_roi_%`) dans `uninstall.php`.
*   **Refactorisation Modulaire Frontend (React / Vanilla JS) :**
    *   **Application Suivi des élèves (`src/suivi/`) :** Découpage modulaire en sous-composants spécialisés (`StudentModalHeader.jsx`, `StudentModalStats.jsx`, `StudentModalCurriculum.jsx`, `StudentDetailCourseCard.jsx`, `StudentDetailItemRow.jsx`, `StudentCard.jsx`, `SuiviFilters.jsx`, `suiviHelpers.js`), allégeant `StudentDetailModal.jsx` de 890 à 292 lignes et `SuiviApp.jsx` de 838 à 445 lignes.
    *   **Constructeur de Cours (`src/admin-cours-builder/`) :** Séparation des responsabilités en modules dédiés (`templates.js`, `sidebar-sync.js`, `drag-drop.js`), réduisant `main.js` de 551 à 270 lignes.
    *   **Constructeur d'Exercices Type 14 (`src/admin-exercice-builder/types/`) :** Extraction de `type-14-options.js`, réduisant `type-14.js` de 823 à 380 lignes.
*   **Refactorisation Backend PHP & Performance (`ROI\Admin\Backup\`, `Group_Service.php`) :**
    *   **Découpage SRP du module de Sauvegarde / Restauration :** Scission de `Backup.php` (730 lignes) en trois classes spécialisées `Exporter.php`, `Importer.php`, `Admin_Page.php` coordonnées par une façade `Backup.php` (~120 lignes).
    *   **Optimisation des Requêtes SQL de Groupe (`Group_Service.php`) :** Pré-chargement par lot des métas utilisateurs et cours (`update_meta_cache( 'user', ... )` et `update_meta_cache( 'post', ... )`) éliminant le problème des requêtes N+1 sur les grands effectifs d'élèves.
*   **Mise à jour des Directives Projet (`AGENTS.md`, `ARCHITECTURE.md`) :**
    *   Ajustement pragmatique du seuil d'alerte de complexité à ~500 lignes fondé sur le principe de responsabilité unique (SRP) et l'utilisation de Custom Hooks en React pour éviter le sur-découpage artificiel.

## [1.8.0] - 2026-09-27

*   **Correction et Robustesse de la Restauration des Sauvegardes & Hydratation des Exercices (`Backup.php`, `Manager.php`, `Exercice_Config_DTO.php`, `Builder.php`, `Contenu_Controller.php`) :**
    *   **Préservation Directe des Métadonnées JSON :** Réinjection brute dans `$wpdb->postmeta` pour les configurations JSON (`_roi_exercice_config`, `_roi_cours_playlist`) afin d'éviter les altérations d'échappement (`wp_unslash`) ou la sérialisation PHP involontaire lors de la restauration.
    *   **Hydratation Robuste des Métaboxes & REST API :** Gestion universelle des formats (JSON imbriqué, chaîne sérialisée PHP, `wp_unslash`) dans `Manager.php`, `Exercice_Config_DTO.php` et `Contenu_Controller.php`, garantissant le chargement instantané et fiable des composants React `FenInput` et `PgnInput`.
    *   **Purge et Invalidation du Cache :** Nettoyage automatique des caches de posts (`clean_post_cache`, `wp_cache_delete`, `wp_cache_flush`) lors de la restauration pour un rafraîchissement immédiat de l'interface d'administration.
*   **Passage aux Prérequis WordPress 7.1 & PHP 8.4 Strict (`roi.php`, `phpcs.xml`, `phpstan.neon`) :**
    *   Rehaussement du prérequis WordPress à la version 7.1 (`Requires at least: 7.1` et `minimum_wp_version: 7.1`).
    *   Déclaration stricte `declare(strict_types=1);` appliquée systématiquement sur 100% des fichiers PHP.
    *   Niveau d'analyse statique PHPStan rehaussé au niveau 7 (`level: 7`) avec zéro erreur.
    *   Conformité PHPCS totale validée sur l'ensemble du projet sans règles de contournement.
*   **Optimisations Modernes WordPress 7.1 :**
    *   **Amorçage Groupé du Cache REST & Termes (`Parcours_Controller.php`) :** Extension de `_prime_post_caches( $ids, true, true )` pour précharger en requêtes groupées les objets, métadonnées et termes associés des éléments de cours/parcours.
    *   **Blocs Gutenberg & Block Bindings API (`src/blocks/chessboard`, `diagramme`, `pgn`) :** Déclaration du support `"blockBindings": true` dans les fichiers `block.json` pour la liaison de blocs native tout en conservant `apiVersion: 2` garantissant la stabilité des composants React/Chessground.

## [1.7.0] - 2026-09-20

*   **Sauvegarde et Restauration ISO Complète (`Backup.php`, `CHANGELOG.md`) :**
    *   **Préservation Stricte des Identifiants (IDs) :** Réinjection directe dans `$wpdb->posts`, `$wpdb->terms` et `$wpdb->term_taxonomy` avec réalignement automatique des `AUTO_INCREMENT`, garantissant une synchronisation ISO parfaite entre la production et la qualification sans corruption des références d'IDs dans les playlists de cours (`_roi_cours_playlist`) ni des progressions d'élèves.
    *   **Préservation Intégrale des Métadonnées JSON & Restauration Fiable :**
        *   Correction de la restauration des métadonnées de posts : réinjection directe sans altération par `wp_unslash()` (qui supprimait les antislashs d'échappement des configurations JSON, des balises PGN et des formes `[%cal ...]`).
        *   Normalisation systématique des configurations d'exercices (`_roi_exercice_config`) et playlists (`_roi_cours_playlist`) en chaînes JSON valides, avec décodage multi-niveaux récursif (empêchant toute corruption issue d'un double échappement ou d'une sérialisation PHP).
        *   Désérialisation et hydratation robuste dans la metabox d'exercice (`Manager.php`), le DTO (`Exercice_Config_DTO.php`) et l'API REST (`Contenu_Controller.php`) prenant en compte de manière transparente les tableaux PHP, chaînes sérialisées ou JSON multi-échappés, garantissant le peuplement immédiat de l'ensemble des champs `FenInput` et `PgnInput`.
        *   Purge explicite des caches WordPress (`wp_cache_delete` sur `posts` et `post_meta`, `clean_post_cache`, `wp_cache_flush`) lors de la restauration pour garantir que les données rafraîchies soient immédiatement servies.
    *   **Couverture Intégrale des Données :** Prise en compte de tous les CPTs (`roi_lecon`, `roi_exercice`, `roi_cours`, `roi_video`, `roi_partie`), de la taxonomie `roi_chapitre` avec ses métadonnées de couleurs (`_roi_chapitre_couleur`), des réglages du plugin (`roi_apprentissage_allowed_roles`), et des progressions utilisateurs (`_roi_element_valide*`).
    *   **Rétrocompatibilité :** Prise en charge transparente des sauvegardes historiques au format JSON standard et décompression universelle (`gzcompress`/`gzuncompress`, `gzencode`/`gzdecode`, JSON brut).

*   **Refonte du Constructeur Type 5 (Posi'Plan) vers Étude PGN Complète (`TypePosiPlan.php`, `type-5.js`, `README.md`, `USING.md`) :**
    *   **Saisie PGN unifiée (`PgnInput`) :** Remplacement des étapes manuelles par la saisie d'une étude PGN complète intégrant le choix initial à 3 branches (1 branche principale + 2 variantes explorables) et les embranchements de la ligne principale.
    *   **Aperçu interactif temps réel :** Intégration de l'échiquier d'aperçu dynamique (`createPgnPreviewViewer`) avec navigation et affichage des commentaires.
    *   **Rétrocompatibilité :** Conversion automatique des anciens formats JSON basés sur `etapes` lors de l'édition.

*   **Centralisation & Déduplication des Utilitaires de Notation (`chessUtils.js`, `controls.js`, `FenEditor.jsx`, `type-9.js`, `README.md`) :**
    *   **Extraction mutualisée des formes PGN (`extractShapesFromComments`) :** Centralisation du parsing des balises `[%csl ...]`, `[%cal ...]`, `[%cpl ...]` et du nettoyage de texte, éliminant les duplications de regex dans `controls.js` (`extractFenOrientationAndShapes`) et `FenEditor.jsx`.
    *   **Noms des pièces et libellés français (`ROLE_NAMES_FR`, `getPieceLabel`) :** Centralisation du dictionnaire de traduction des pièces en français dans `chessUtils.js` et déduplication dans `type-9.js`.

## [1.6.6] - 2026-09-19

*   **Options de Réponses Dynamiques & QCM Unifié pour le Type 14 (Cap ou pas cap ?) (`TypeCapOuPasCap.php`, `type-14.js`, `README.md`) :**
    *   **Gestionnaire d'options de réponses partagé :** Possibilité de configurer librement la liste des options de réponses possibles pour le QCM Simple (1 question) et le QCM Multiple (N questions) (ex: `['BLANC', 'NOIR', 'ÉGALE']`, `['0', '1', '2', '3']` ou `['OUI', 'NON']` par défaut).
    *   **Sélecteurs radio dynamiques par diagramme :** Mise à jour en temps réel des boutons radio de sélection de réponse attendue sur chacun des 5 mini-PGN en fonction des options déclarées.
    *   **Rétrocompatibilité totale :** Préservation intégrale et automatique du comportement pour l'ensemble des exercices existants (formats booléens `true`/`false`, `qcm_bonne_reponse` et chaînes).

*   **Optimisation des Performances REST & Mise en Cache Transients (`Parcours_Controller.php`, `Chapitre_Taxonomy.php`) :**
    *   **Élimination du problème N+1 :** Préchauffage global des métadonnées et états de publication de l'ensemble des éléments de playlist en une seule requête SQL via `_prime_post_caches()`.
    *   **Mise en cache Transients (`roi_parcours_raw_courses`) :** Stockage du catalogue de cours pré-calculé et invalidation automatique lors des hooks `save_post_*`, `deleted_post`, `trash_post` et modifications de la taxonomie `roi_chapitre`.
    *   **Centralisation de l'ordre strict des chapitres :** Définition de `Chapitre_Taxonomy::ORDER_MAP` et de la méthode `get_chapter_order()` pour garantir le tri obligatoire (Matérialité, Activité des Pièces, Sécurité du Roi, Structure de Pions, Combination) de manière cohérente dans l'API REST et les listes d'administration.

*   **Chargement Conditionnel des Assets Front-end (`ChessEngine.php`) :**
    *   **Enregistrement dynamique :** Remplacement de l'inclusion globale inconditionnelle des scripts et styles de l'échiquier (`chessboard-view.js`, `style.css`) au profit d'un enregistrement au hook `init` (`register_assets`).
    *   **Enqueue contextuel :** Injection exclusive lors du rendu effectif du bloc Gutenberg ou du shortcode `[chess_board]`.

*   **Refactoring & Modularisation PSR-4 (`Progression_Controller.php`, `Builder.php`) :**
    *   **Services de progression (`ROI\Services\Progression\`) :** Extraction de `Progression_Service.php` (logique d'enregistrement et de calcul individuel) et de `Group_Service.php` (matrice de progression de groupe, gestion des élèves suivis, assignation de cours, réinitialisation) réduisant la classe `Progression_Controller` de 1073 lignes à ~500 lignes.
    *   **Composants du constructeur de cours (`ROI\Metaboxes\Cours\Builder\`) :** Extraction de `Ajax_Handler.php` (recherche asynchrone d'éléments) et de `Playlist_Cleaner.php` (purge automatique des éléments supprimés dans les playlists), réduisant `Builder.php` de 643 lignes à 393 lignes.
    *   **Correction Warning PHP `template.php:1327` :** Sécurisation du réordonnancement des métaboxes latérales (`ordonner_metaboxes_side`) et ajout d'un filtre d'assainissement automatique sur `get_user_option("meta-box-order_{$screen->id}")` et `get_user_metadata` dans `Assets.php` pour immuniser l'administration WordPress contre les usermeta corrompus ou au format chaîne de caractères.

*   **Nettoyage CSS & Constante Globale (`roi.php`, `admin-style.css`, `Manager.php`) :**
    *   **Constante `ROI_PLUGIN_URL` :** Définition dans `roi.php` et harmonisation dans l'ensemble des modules d'administration et métaboxes.
    *   **Déport CSS des modales :** Élimination des balises `<style>` et styles inline dans le gestionnaire d'exercices au profit de classes dédiées dans `assets/css/admin-style.css`.

## [1.6.5] - 2026-09-17

*   **Refonte du Constructeur d'Exercice Type 13 (Ouvre'boîte) en Série de 6 Mini-PGN (`TypeOuvreBoite.php`, `type-13.js`) :**
    *   **Structure Série de 6 Mini-PGN :** Passage d'une configuration statique mono-diagramme à une séquence de 6 Mini-PGN.
    *   **Intégration `PgnInput` & Aperçu Interactif :** Chaque carte dispose d'un champ de saisie PGN avec support des annotations `[%cal]`, de la branche principale (bonne réponse et son explication) et des variantes (mauvais coups et explications d'erreur), accompagné de son visualiseur de prévisualisation interactif en temps réel.
    *   **Synchronisation JSON :** Sérialisation automatique dans `roi_config_json` sous la structure `{ consigne, exercices: [ { pgn: '...' }, ... ] }`.

*   **Smart Paste & Auto-Ingestion PGN sur les composants `FenInput` (`controls.js`) :**
    *   **Détection automatique au collage direct (`paste` / `input`) :** Permet de coller directement un export PGN complet de Lichess (avec métadonnées et annotations `[%cal]` / `[%csl]`) dans n'importe quel champ de saisie `FenInput` sans devoir ouvrir la modale `FenEditor`.
    *   **Extraction instantanée :** Extraction automatique de la FEN propre, détection du trait et synchronisation de l'orientation, et extraction de l'ensemble des flèches et cercles dans les formes graphiques (`shapes`).
    *   **Feedback visuel :** Animation discrète de confirmation verte sur le champ et le badge de formes pour confirmer la prise en compte immédiate.

*   **Notation Française dans les Prévisualisations PGN et l'Éditeur (`chessUtils.js`, `pgn-viewer.js`, `PgnEditor.jsx`) :**
    *   **Traduction des Coups et Variantes Alternatives :** Conversion automatique en notation française (R, D, T, F, C au lieu de K, Q, R, B, N) des coups affichés dans la liste de la branche active, des boutons de sélection de variantes dans le composant de prévisualisation `PgnPreviewViewer`, et dans la modale d'édition interactive `PgnEditor`.

*   **Rendu Immédiat des Formes PGN dans la Prévisualisation (`pgn-viewer.js`) :**
    *   **Affichage instantané des flèches et cercles (`[%cal]` / `[%csl]`) :** Correction d'un défaut de synchronisation SVG lors du collage direct d'un PGN dans les constructeurs d'exercices (Type 14, Type 3, Type 4, Type 7).
    *   **Transmission initiale et rafraîchissement différé :** Passage des formes initiales dans `boardConfig.drawable.shapes` et déclenchement d'un `window.requestAnimationFrame()` après instanciation pour forcer le recalcul géométrique (`redraw`) dès la stabilisation du layout DOM sans nécessiter de modification textuelle ultérieure.

## [1.6.4] - 2026-09-16

*   **Extension des Variantes du Type 14 (Cap ou pas cap ?) (`Exercice_Type.php`, `TypeCapOuPasCap.php`, `type-14.js`, `README.md`) :**
    *   **Nouvelle Variante « Clic / Sélection » (`clic`) :** Permet la sélection/cerclage de pièces ou cases directement sur l'échiquier. Trois sous-modes supportés :
        *   *Cases cibles (`cibles`)* : Validation stricte des cases annotées dans le tag `[%csl ...]` du PGN (pièces non protégées, attaques ou défenses du coup joué). Support des repères visuels d'observation (cercle jaune/orange `[%csl Y...]` maintenu visible pendant la réflexion sans être compté parmi les cibles, et révélation complète de toutes les flèches d'attaque et de défense à la résolution).
        *   *Prises possibles & Meilleur coup (`prises_meilleur_coup`)* : Déroulement en 2 étapes (identification au clic de toutes les prises possibles des deux camps annotées dans `[%csl ...]`, puis exécution sur l'échiquier de la meilleure prise indiquée en vert).
        *   *Différentiel de matériel (`materiel`)* : Validation d'inventaire libre sur les pièces excédentaires et gestion du cas d'égalité matérielle.
    *   **Nouvelle Variante « Reconstitution / Setup » (`setup`) :** Reconstitution de position sur échiquier vierge à l'aide d'une palette de 12 pièces :
        *   *Mémorisation (`memoire`)* : Carte flash à mémoriser puis masquer, avec champ conseil optionnel au verso et bouton pour revoir la position.
        *   *Description textuelle (`texte`)* : Description textuelle de la position à reproduire.
    *   **Support des Multi-coups dans la Variante Move (`move`) :** Prise en charge automatique des variantes de coups multiples du PGN (`1. Nd5+ (1. Bh4+)`) pour les exercices du type *Quels sont les échecs possibles ?*.
    *   **Enrichissement des Colonnes d'Administration :** Affichage contextuel de la variante et de son sous-mode dans la liste des exercices (ex: `Clic (Cibles)`, `Clic (Matériel)`, `Setup (Mémoire)`).


## [1.6.3] - 2026-09-15

*   **Filtrage des Éléments Non Assignés dans le Constructeur de Cours (`Builder.php`, `main.js`) :**
    *   **Option « Non assignés uniquement » cochée par défaut :** Ajout d'une case à cocher sous la barre de filtres du panneau « Catalogue des leçons & exercices » pour masquer automatiquement les leçons, exercices et vidéos déjà assignés à d'autres cours.
    *   **Filtrage Dynamique AJAX (`roi_search_cours_items`) :** Prise en compte des paramètres `unassigned` et `course_id` pour exclure via `post__not_in` les IDs d'éléments présents dans les playlists des cours publiés actifs (hors cours en cours d'édition).
    *   **Règle d'Affichage du Cours Actif :** Maintien strict de l'exclusion des éléments déjà présents dans la playlist du cours en cours de construction (colonne de droite), que la case soit cochée ou non.


*   **Nouvelle Variante « Notation » pour le Type 14 (Cap ou pas cap ?) (`Exercice_Type.php`, `TypeCapOuPasCap.php`, `type-14.js`, `README.md`) :**
    *   **Ajout de la variante `notation` :** Permet la création d'exercices d'apprentissage du repérage et de la notation des pièces en notation française (`Tc2`, `Dd4`, `c3`, etc.).
    *   **Déduction automatique des cibles :** L'auteur renseigne la consigne générale et la position FEN de chaque diagramme ; les pièces et leurs coordonnées sont extraites et validées automatiquement sans saisie redondante.
    *   **Interface d'administration réactive :** Masquage automatique des blocs de saisie de réponses spécifiques aux variantes QCM/Move lors de la sélection de la variante Notation.

*   **Colonnes Type et Variante dans la Liste d'Exercices (`Columns.php`, `Exercice_Type.php`, `Exercice_Config_DTO.php`, `Manager.php`) :**
    *   **Nouvelles Colonnes d'Administration (`edit.php?post_type=roi_exercice`) :** Ajout des colonnes **Type** et **Variante** insérées immédiatement avant la colonne **Niveau** pour une meilleure visibilité et organisation du catalogue d'exercices.
    *   **Uniformisation & Détection des Variantes Globales :** Prise en charge des sous-types/variantes globales pour le *Type 14 (Cap ou pas cap ? : QCM Multiple, QCM Oui/Non, Move, Notation)* et le *Type 12 (Qui-suis-je ? : Pièces, Cases)* avec gestion automatique des rétrocompatibilités, affichage d'un tiret (`—`) pour les types sans variante globale (y compris le Type 9 dont les variantes sont locales à chaque diagramme de la série), et persistance de la post meta `_roi_exercice_variante`.
    *   **Tri et Filtrage d'Administration :** Activation du tri par type d'exercice et ajout d'un menu déroulant de filtrage par type dans la barre d'outils de la liste des exercices.

*   **Refonte du Type 12 (Qui-suis-je ?) en Série de 6 Cartes avec Variantes (`TypeQuiSuisJe.php`, `type-12.js`) :**
    *   **Série de 6 Cartes :** Transformation de la structure d'exercice en une série standardisée de 6 cartes avec gestion de consigne globale.
    *   **Variante Pièces (`pieces`) :** Saisie multiligne des indices et sélection de la pièce blanche cible via une palette visuelle en notation française (R, D, T, F, C, P) avec support des notations complètes (`Da1`, `Tf4`).
    *   **Variante Cases (`cases`) :** Saisie multiligne des indices et placement de la case attendue via l'éditeur FEN avec cercle vert, prévisualisation statique et déduction automatique de la case cible.

## [1.6.2] - 2026-09-14

*   **Horodatage et Invalidation de Cache dans l'API REST (`Contenu_Controller.php`, `Parcours_Controller.php`) :**
    *   **Date de Modification sur le Contenu (`/roi/v1/contenu/<id>`) :** Ajout du champ `modified` (`$post->post_modified`) dans la réponse JSON pour permettre aux clients (PWA) de détecter instantanément les mises à jour d'exercices, leçons et vidéos.
    *   **Horodatage des Éléments de Playlist (`/roi/v1/parcours`) :** Ajout du champ `modified` sur chaque élément de playlist de cours pour autoriser la synchronisation différentielle et l'invalidation sélective du cache client.

## [1.6.1] - 2026-09-13

*   **Correction de la Prévisualisation Vidéo YouTube (`admin-video-settings.js`, `admin-style.css`) :**
    *   **Positionnement & Rendu du Lecteur IFrame :** Application du positionnement absolu (`position: absolute; top: 0; left: 0; width: 100%; height: 100%;`) sur le point de montage `#roi_yt_iframe_mount` et via CSS sur `#roi_video_player_container iframe`. Résout le problème du carré noir d'aperçu causé par le calcul de hauteur à 0px dans le conteneur responsive à ratio 16:9.
    *   **Fiabilisation de l'API YouTube :** Initialisation asynchrone sécurisée avec promesse singleton (`ytApiPromise`) et utilisation de l'hôte `https://www.youtube-nocookie.com`.

*   **Réorganisation et Modernisation des Menus d'Administration (`Menu.php`, `Main.php`, `Suivi_Page.php`) :**
    *   **Ordonnancement Strict des Sous-menus :** Tri maîtrisé des sous-menus sous l'élément parent principal avec suppression de l'entrée dupliquée native de WordPress :
        1. *Suivi des élèves* (`roi-suivi-eleves`)
        2. *Tous les cours* (`edit.php?post_type=roi_cours`)
        3. *Toutes les leçons* (`edit.php?post_type=roi_lecon`)
        4. *Toutes les vidéos* (`edit.php?post_type=roi_video`)
        5. *Tous les exercices* (`edit.php?post_type=roi_exercice`)
        6. *Toutes les parties* (`edit.php?post_type=roi_partie`)
        7. *Sauvegarde / Restauration* (`roi-backup-restore`)
        8. *Réglage* (`roi-settings`)
    *   **Renommage « Configuration » en « Réglage » :** Modification du libellé de menu et du titre de page d'administration dans `Main.php`.
    *   **Renommage du Menu Principal en « ROI » :** Personnalisation du libellé visible dans la barre latérale WordPress (`menu_title: 'ROI'`) tout en préservant le titre de page sous-jacent.
    *   **Robustesse du Chargement de Suivi des Élèves :** Détection dynamique et résiliente du hook d'administration WordPress (`$hook_suffix`, `roi_page_roi-suivi-eleves`, paramètre `$_GET['page']`) dans `Suivi_Page.php` pour garantir l'injection sans rupture des bundles React du tableau de bord d'entraînement quel que soit le libellé du menu parent.

## [1.5.1] - 2026-09-09

*   **Refonte du Constructeur d'Exercice Type 6 (Associ'Plan) (`TypeAssociPlan.php`, `type-6.js`) :**
    *   **Architecture à 4 PGN Purs :** Remplacement de la saisie fragmentée (FEN, orientation, description, PGN) par 4 champs PGN standardisés (`paire_pgn_0` à `3`) dotés du bouton d'ouverture de la modale `PgnEditor` et de la validation syntaxique en temps réel (calqué sur le Type 3 ABCDaire).
    *   **Mini-Aperçus Dynamiques :** Intégration de 4 échiquiers d'aperçu synchrones (`cburnett` / `brown`, coordonnées activées, lecture seule) reflétant automatiquement la position de départ (`[FEN "..."]`), l'orientation déduite du trait et les formes géométriques (`[%csl]`, `[%cal]`).
    *   **Format JSON Épuré :** Schéma de configuration simplifié `{ paires: [ { pgn: "..." }, ... ] }` enregistré dans `roi_exercice_config`.

## [1.5.0] - 2026-09-07

*   **Refonte et Stabilisation des Blocs Gutenberg Diagramme & PGN (`diagramme`, `pgn`, `useChessBoard.js`, `FenEditor`, `PgnEditor`) :**
    *   **Architecture en Modales Dédiées (`@wordpress/components`) :** Remplacement de l'édition inline dans le canevas Gutenberg par des fenêtres modales isolées (`<Modal>`) portées directement sur `document.body` à l'identique du constructeur d'Exercice. Résout définitivement les conflits de référentiel géométrique, les décalages de drag & drop des pièces vers l'extérieur de l'échiquier et rétablit une séparation claire entre l'aperçu du bloc et l'interface d'édition.
    *   **Suppression du Redimensionnement Différé / Saut de l'Échiquier :** Neutralisation de l'animation de zoom native des modales Gutenberg (`scale(0.9) -> scale(1)`) via une transition en fondu propre (`roiModalFadeIn`, `transform: none !important`), verrouillage synchrone des dimensions de l'échiquier à 380px et élimination des `setTimeout` de recalcul différé dans `useChessBoard.js`. L'échiquier s'affiche instantanément à sa taille finale sans saccade ni saut visuel.
    *   **Fluidité du Glisser-Déposer & Synchronisation Événements :** Pont automatique des événements de souris/toucher (`pointerdown`, `mousemove`, `mouseup`) et invalidation ciblée du cache géométrique `clearDomBounds()` au début du déplacement.
    *   **Correction de la Boîte de Promotion :** Restauration de l'alignement horizontal (`flex-direction: row`) et des styles des pièces de promotion dans `FenEditor.css`.
    *   **Compatibilité & Assets :** Feuilles de style déclarées (`editorStyle`, `style`) avec `apiVersion: 2` préservé et duplication automatisée de `chessboard-style.css` via Webpack pour l'éditeur et le front-office.

*   **Nouveau Type de Contenu Vidéo Pédagogique (`roi_video`) :**
    *   **CPT `roi_video` & Taxonomie (`Video.php`, `Manager.php`, `Chapitre_Taxonomy.php`) :** Création du CPT dédié aux vidéos YouTube avec rattachement natif à la taxonomie `roi_chapitre` et icône Dashicons `dashicons-video-alt3`.
    *   **Metabox Paramètres Vidéo (`Settings.php`) :** Saisie de l'URL YouTube, extraction automatique de l'identifiant YouTube (11 caractères), durée indicative, niveau (1 à 4) et lecteur d'aperçu intégré dans l'administration.
    *   **Constructeur de Cours & Playlist (`Builder.php`, `main.js`) :** Prise en charge complète du type `roi_video` dans le catalogue AJAX, les filtres par niveau/chapitre, la playlist par glisser-déposer avec badge distinctif « Vidéo », et le nettoyage automatique en cas de suppression.
    *   **API REST & Progression (`Contenu_Controller.php`, `Progression_Controller.php`) :** Exposition des champs `video_url`, `video_id`, `duree` et validation de la progression d'étape vidéo par les élèves et les entraîneurs.
    *   **Colonnes Admin & Suivi (`Columns.php`, `StudentDetailModal.jsx`, `Backup.php`, `uninstall.php`) :** Prise en compte dans les colonnes d'administration triables, l'export/import JSON, la désinstallation complète et les badges du tableau de bord de suivi.

*   **Assignation de Cours Ciblés & Gestion des Groupes (`Audience.php`, `Parcours_Controller.php`, `Progression_Controller.php`, `SuiviApp.jsx`, `StudentDetailModal.jsx`) :**
    *   **Metabox d'Audience (`Audience.php`) :** Ajout d'une metabox sur l'écran d'édition des cours (`roi_cours`) pour définir la portée (`all` : Tronc commun, `restricted` : Cours assigné ciblé) et sélectionner les groupes cibles (`dame_group`) ou les élèves nominatifs (`adherent`). Intègre un champ de recherche/filtrage textuel instantané insensible aux accents (ex: « maelle » trouve « Maëlle ») et le tri plaçant les élèves sélectionnés en tête de liste pour une sélection rapide.
    *   **Recherche Insensible aux Accents dans le Suivi (`SuiviApp.jsx`, `AddStudentModal.jsx`) :** Normalisation Unicode NFD appliquée aux barres de recherche d'élèves et de candidats au suivi.
    *   **Filtrage Dynamique REST (`GET /roi/v1/parcours`) :** Les élèves ne voient que les cours du tronc commun et les cours qui leur sont spécifiquement assignés (individuellement ou via leur groupe d'entraînement). Les cours assignés comportent les indicateurs `is_assigned: true` et `unlocked_by_assignment: true`. Les entraîneurs/administrateurs accèdent à l'intégralité du catalogue avec les métadonnées de ciblage.
    *   **Tableau des Cours & Onglets d'Audience (`Columns.php`) :** Ajout des onglets de vues au sommet de la table d'administration des cours (`views_edit-roi_cours`) : « Tous les cours », « 📚 EEF » (Méthode École d'Échecs à la Française) et « 📌 Cours assignés » avec décomptes dynamiques. Filtrage natif `pre_get_posts`, sélecteur déroulant dans `restrict_manage_posts`, et nouvelle colonne « Audience » affichant le badge `📚 EEF` pour les cours classiques ou le badge `📌 Assigné` avec les badges des groupes et la liste des élèves ciblés.
    *   **Assignation Directe depuis le Suivi (`POST /roi/v1/progression/assigner-cours`) :** Permet aux entraîneurs d'assigner ou de retirer un cours en 1 clic directement depuis la fiche détaillée de l'élève (`StudentDetailModal`).
    *   **Filtre de Groupe dans le Tableau de Bord :** Ajout d'un menu déroulant de sélection par groupe dans la barre d'outils du suivi et affichage des badges de groupe sur chaque carte élève.
    *   **Correction de l'Erreur React #310 (« Rendered more hooks than during previous render ») (`SuiviApp.jsx`) :** Repositionnement du hook `useMemo` de calcul de `availableGroups` au sommet du composant principal au même titre que `groupStats` (avant les conditions d'affichage précoce `if (loading)` et `if (error)`), éliminant l'écart de nombre de hooks lors du passage de l'état de chargement à l'affichage des données.

*   **Validation Manuelle & Entraînement Club (`Progression_Controller.php`, `StudentDetailModal.jsx`, `SuiviApp.jsx`, `AddStudentModal.jsx`) :**
    *   **Réutilisation & Extension de `POST /roi/v1/progression` :** Prise en charge du paramètre `student_id` pour les entraîneurs/administrateurs (`check_entraineur_permissions`), avec validation granulaire par `element_id` ou de l'ensemble d'un cours via `course_id`.
    *   **Traçabilité Club :** Enregistrement des validations manuelles avec `source: 'club'`, `time_spent: 0`, `attempts: 1`. Affichage du badge `Club` sur les éléments validés dans la vue détaillée.
    *   **Bouton d'Action Réversible « Effectuer » / « Réinitialiser » :** Sur chaque ligne d'exercice/leçon non complétée, affichage d'un bouton vert « Effectuer » pour valider la réalisation au club en un clic, qui bascule automatiquement en « ↺ Réinitialiser » dès validation.
    *   **Validation Complète de Cours :** Ajout du bouton vert « ✓ Valider le cours » dans l'en-tête de chaque cours de la modale détaillée et d'un raccourci rapide « ✓ » sur la carte générale de l'élève.
    *   **Ajout d'Élève au Suivi (« ＋ Ajouter un élève ») & Fiabilisation du Rattachement :** Intégration d'un bouton dans le bandeau supérieur ouvrant une modale interactive (`AddStudentModal`). Affichage enrichi des candidats avec date de naissance et nom du représentant légal (`legal_rep`). Résolution rigoureuse du compte utilisateur WP par compte propre, métadonnées ou emails des représentants légaux (suppression du fallback erroné `post_author`).
    *   **Retrait d'un Élève du Suivi :** Ajout de la route REST `POST /roi/v1/progression/retirer-eleve` et d'un bouton « 🗑 Retirer de la liste de suivi » dans le pied de page de la modale détaillée avec confirmation explicite.
    *   **Liens Directs de Vérification :** Rendu cliquable de tous les identifiants affichés (`Adhérent #ID` vers `/wp-admin/post.php?post=ID`, `Compte WP #ID` et `Rattaché à : ... (#ID)` vers `/wp-admin/user-edit.php?user_id=ID`).
    *   **Dédoublonnage des Comptes Parents :** Masquage automatique de la clé brute historique `_roi_element_valide` sur les comptes conteneurs parentaux dès lors que des profils de membres adhérents (`_roi_element_valide_member_*`) sont suivis.
    *   **Persistance des Élèves avec 0 Élément Validé :** Maintien dans le tableau de bord des élèves ayant une identité suivie même sans exercice complété (ex: après réinitialisation totale ou nouvel ajout).

## [1.4.7] - 2026-08-31

*   **Suivi Approfondi des Élèves & Chronométrage des Exercices (`Progression_Controller.php`, `StudentDetailModal.jsx`, `SuiviApp.jsx`, `Suivi_Page.php`) :**
    *   **Vue Détaillée par Élève (Modale Interactive) :** Déclenchement au clic sur la Card d'un élève ou via le lien `🔍 Détails`. Affiche le taux global, le temps cumulé, des filtres rapides (*Tous / Validés / À faire*), ainsi que l'arborescence complète organisée par Niveau, Chapitre et Cours avec accordéons repliables.
    *   **Alignement Structuré (Grille CSS) :** Présentation en colonnes parfaitement alignées (Type & Titre avec décodage d'entités HTML, Statut & Date de complétion, Chronomètre & Moyenne du groupe, Bouton d'action).
    *   **Mesure & Comparaison des Temps :** Enregistrement du temps passé (`time_spent`) et des tentatives dans `_roi_element_valide_{identity}`. Calcul dynamique des moyennes du groupe et affichage d'indicateurs visuels de vitesse (⚡ *Rapide*, *Moyenne*, ⏱ *Plus long*).
    *   **Réinitialisation Granulaire :** Support du paramètre `element_id` sur la route `POST /roi/v1/progression/reset` permettant à l'entraîneur de réinitialiser un exercice/leçon individuel sans réinitialiser tout le cours.
    *   **Robustesse du Défilement & Cache Busting :** Défilement vertical fluide de la modale (`overflow-y: auto`, `min-height: 0`) et cache-busting automatique des assets via `filemtime`.

*   **Mutualisation de Stockfish & Allègement du Plugin (`ChessEngine.php`, `view.jsx`, `webpack.config.js`) :**
    *   **Délégation à DAME-PWA :** Suppression des binaires physiques locaux `stockfish.js` et `stockfish.wasm` (~7.3 Mo) dans `assets/js/` ainsi que des tâches de copie Webpack associées.
    *   **Suppression du Contrôleur REST :** Élimination de `Stockfish_Controller.php` et de la route `/wp-json/roi/v1/stockfish-wasm` au profit de la gestion native des MIME types WASM par DAME-PWA.
    *   **Résolution Dynamique du Web Worker :** Consommation du filtre `dame_pwa_stockfish_worker_url` en PHP avec transmission au front-end via `wp_localize_script('roi-public-chessboard-view', 'roiChessConfig')` et attribut HTML `data-stockfish-worker-url`.

## [1.4.6] - 2026-08-30

*   **Aperçus PGN & Filtrage des Shapes d'Annotation (`controls.js`, `FenEditor.jsx`) :**
    *   **Isolation Stricte des Annotations Racine :** Correction de la réapparition des formes graphiques (`[%csl ...]`, `[%cal ...]`) de l'ensemble de la partie sur l'échiquier d'aperçu initial lors du collage d'un PGN (Exercices Type 4 et Type 3). L'extraction via `parsePgn` filtre et n'affiche désormais que les formes de la position de départ (`game.comments` à la racine avant tout coup).
    *   **Alignement de l'Éditeur FEN (`parsePgnOrFen`) :** Application du même filtrage strict sur l'import de PGN dans la modale d'édition FEN / Diagramme.


## [1.4.5] - 2026-08-30

*   **Composants Auteur PGN & Validation (`PgnInput.php`, `controls.js`, `type-3.js`, `type-4.js`) :**
    *   **Contrôle Visuel de Validité PGN (`updatePgnStatus`, `checkPgnStatus`) :** Ajout d'un bandeau de statut temps réel sous chaque champ de saisie PGN (vert pour séquence valide avec coups, jaune si position seule sans coup solution détecté, rouge si format invalide).
    *   **Aperçus Dynamiques Statiques (`extractFenOrientationAndShapes`) :** Extraction robuste des positions FEN personnalisées (y compris partielles), orientation dynamique selon le trait et restitution visuelle des formes et flèches initiales (`[%csl ...]`, `[%cal ...]`).
    *   **Synchronisation et Cohérence UI :** Intégration homogène dans les constructeurs Type 3 (ABCDaire Tactique) et Type 4 (La Partie dont tu es le Héros).

## [1.4.4] - 2026-08-30

*   **Exercice Type 4 La Partie dont tu es le Héros (`TypePartieHeros.php`, `type-4.js`, `Contenu_Controller.php`) :**
    *   **Refonte du Constructeur Auteur (Étude PGN Unique) :** Simplification radicale de la saisie via un champ `PgnInput` unique (textarea 8 lignes et modale d'édition interactive PGN) pour accueillir une étude PGN complète avec annotations de flèches `[%cal ...]` et variantes.
    *   **Aperçu Visuel Statique Épuré :** Restriction de l'extraction des formes (`[%cal ...]`, `[%csl ...]`) au seul commentaire initial avant le coup 1 dans `type-4.js` et `type-3.js`, évitant d'afficher toutes les flèches des coups futurs sur la position de départ.
    *   **Sécurisation API REST (`GET /roi/v1/contenu/<id>`) :** Prise en charge universelle du format de configuration (tableau PHP, chaîne JSON, unslashed ou fallback `raw_json`).
    *   **Contrat JSON Épuré :** Format standard `{ consigne: "...", pgn: "..." }` allégeant la saisie entraîneur et déléguant l'analyse interactive au moteur PWA runtime.

*   **Exercice Type 3 ABCDaire Tactique — Série de 4 Mini-PGN (`TypeABCDaire.php`, `type-3.js`, `main.js`) :**
    *   **Refonte du Constructeur Auteur (Série de 4 PGN) :** Remplacement de l'ancien constructeur à échiquier unique par une saisie en série de 4 Mini-PGN avec `PgnInput` (zone de texte et bouton modal d'édition interactive PGN).
    *   **Support direct des exports PGN (Lichess, etc.) :** Possibilité de coller directement un PGN complet (contenant les en-têtes `[SetUp "1"] [FEN "..."]`, les coups, commentaires et annotations de shapes `[%csl ...] [%cal ...]`).
    *   **Aperçus Visuels Statiques avec Shapes :** Intégration de 4 échiquiers d'aperçu non-interactifs affichant la position de départ avec orientation automatique selon le trait initial de la FEN (`cburnett` / `brown`) et restitution en direct des formes annotées (`[%csl ...]`, `[%cal ...]`).
    *   **Synchronisation du Contrat JSON :** Format standard `{ consigne: "Trouver le meilleur coup.", exercices: [ { pgn: "..." }, ... ] }` avec rétrocompatibilité sur les anciens enregistrements FEN.

## [1.4.3] - 2026-08-25

*   **Gestion des Playlists de Cours & Intégrité des Données (`Builder.php`, `Parcours_Controller.php`) :**
    *   **Nettoyage Automatique des Playlists :** Ajout des écouteurs `wp_trash_post` et `before_delete_post` pour purger automatiquement les leçons et exercices supprimés ou mis à la corbeille de l'ensemble des cours (`_roi_cours_playlist`).
    *   **Filtrage Dynamique API REST (`GET /roi/v1/parcours`) :** Sécurisation de l'endpoint pour ne retourner que les éléments de playlist effectivement publiés (`publish`), évitant tout lien orphelin ou erreur de chargement dans la PWA.
    *   **Décodage Sécurisé du JSON de Configuration (`Contenu_Controller.php`, `Parcours_Controller.php`) :** Ajout d'un fallback `wp_unslash()` garantissant le décodage sans faille des configurations JSON d'exercices et de playlists même en présence d'antislashes d'échappement en base de données.

*   **Standardisation des Thèmes & Aperçus d'Exercices (`eg-chessboard` v1.6.4, `type-2.js`, `type-8.js`, `TypePopEchecs.php`, `TypeVisionChecs.php`) :**
    *   **Jeu de Pièces & Plateau par Défaut :** Standardisation des styles universels par défaut sur `cburnett` (pièces) et `brown` (fond bois classique).
    *   **Restauration Visuelle des Pièces dans les Aperçus :** Injection des classes de conteneur `.main-wrap`, `.fit-container`, `.piece-set-cburnett` et `.board-theme-brown` sur les conteneurs d'aperçu statique des constructeurs Type 2 (Pop'Echecs) et Type 8 (Vision'checs), résolvant le masquage des sprites de pièces.

*   **Exercice Type 2 Pop'Echecs — Série de 4 Diagrammes (`TypePopEchecs.php`, `type-2.js`) :**
    *   **Saisie en Série de 4 Diagrammes :** Refonte de l'interface d'administration pour permettre la configuration d'une série de 4 diagrammes avec consignes individuelles et FEN/shapes dédiés pour chaque position.
    *   **Aperçus Visuels Directs :** Intégration de 4 plateaux de prévisualisation non-interactifs synchronisés avec les contrôles FEN et shapes.
    *   **Standard d'Architecture Découplé (CMS / Runtime) :** Établissement du modèle d'architecture où ROI stocke les données échiquéennes pures (FEN + Shapes, ou PGN avec annotations) et les consignes de l'auteur, tandis que le moteur client PWA interprète le diagramme (détection automatique de la pièce via le cercle bleu, masquage/révélation des shapes et orientation selon le trait).

*   **Constructeur d'Exercices Admin (`src/admin-exercice-builder/main.js`) :**
    *   **Fiabilisation de la Validation des Champs Obligatoires (`checkRequiredFields`) :** Correction du blocage intempestif de la sauvegarde (`lockPostSaving`) lors de l'édition d'exercices existants (notamment lors de la modification de FEN sur le Type 9 Parcours) en vérifiant l'état Gutenberg (`getEditedPostAttribute`, `getCurrentPost`) et les métaboxes classiques du DOM (`#roi_chapitrediv`, `tax_input[roi_chapitre]`, `#post-title-0`, `.editor-post-title__input`). Ajout d'écouteurs d'événements `change` sur les sélecteurs de chapitre pour synchroniser dynamiquement la validation.

*   **Architecture, Typage Strict PHP 8.4 & Optimisations Backend :**
    *   **Enums Typés PHP 8.4 dans les Métaboxes (`Manager.php`) :** Remplacement de la génération HTML statique des 16 types d'exercices et des niveaux de difficulté par les Enums typés `\ROI\Enums\Exercice_Type::cases()` et `\ROI\Enums\Exercice_Niveau::cases()`. Validation stricte lors de la sauvegarde et du filtre `wp_insert_post_data` via `Exercice_Type::tryFrom()` et `Exercice_Niveau::tryFrom()`.
    *   **Centralisation des CPT & Taxonomies (`CPT\Manager`) :** Création de la classe `\ROI\CPT\Manager` centralisant l'initialisation modulaire des Custom Post Types (`Lecon`, `Exercice`, `Cours`, `Partie`) et de la taxonomie `Chapitre_Taxonomy`, avec refactorisation du point d'entrée `Plugin.php`.
    *   **Optimisation des Requêtes SQL Anti-doublons (`Games_Controller.php`) :** Ajout de `'no_found_rows' => true` et `'cache_results' => false` lors de la vérification de doublons PGN afin de supprimer la surcharge SQL `SQL_CALC_FOUND_ROWS` sur les requêtes d'existence.
    *   **Endpoint REST Paginé de Consultation des Parties (`GET /roi/v1/games`) :** Ajout de la route `GET /roi/v1/games` avec pagination (`page`, `per_page`), filtrage optionnel par `member_id`, contrôle d'accès unifié `Permissions_Helper::check_apprentissage_access()` et retour structuré des métadonnées de pagination.
*   **Outillage & Automatisation du Versioning :**
    *   **Script de Synchronisation Multi-fichiers (`scripts/version-sync.cjs`) :** Création du script Node.js natif synchronisant la version sémantique sur l'en-tête `roi.php`, la constante `ROI_VERSION`, le fichier `package.json`, l'ensemble des fichiers `block.json` Gutenberg (`chessboard`, `diagramme`, `pgn`) et effectuant la bascule automatique de la section `[Unreleased]` du `CHANGELOG.md` vers la version ciblée.
    *   **Commande npm :** Intégration de la commande `npm run version-sync` dans `package.json`.

*   **Correctifs de Navigation & d'Interactivité PGN (`PgnViewer`, `PgnEditor` & Bloc Gutenberg `roi/pgn`) :**
    *   **Visualiseur de parties admin (`assets/js/admin-partie-viewer.js`) :** Remplacement de la lecture erronée de `boardAPI.boardState` par l'API publique `boardAPI.getHistoryViewerState()`, et simplification des actions de navigation avec les méthodes natives `boardAPI.viewNext()`, `boardAPI.viewPrevious()`, `boardAPI.viewStart()`, `boardAPI.stopViewingHistory()`.
    *   **Déblocage des événements de clic (Calques SVG Chessground) :** Correction des styles CSS dans `src/blocks/chessboard/style.css`, `src/components/PgnEditor/PgnEditor.css` et `assets/css/admin-style.css` en appliquant `pointer-events: none !important;` et `position: absolute;` sur l'ensemble des calques vectoriels (`.cg-custom-below`, `.cg-shapes-below`, `.cg-custom-svgs`, `.cg-shapes`, `cg-auto-pieces`) pour éviter le masquage et l'interception intempestive des clics au-dessus des boutons de navigation.
    *   **Priorité d'empilement `z-index` :** Élévation du contexte d'empilement des barres et boutons de navigation (`.pgn-navigation-bar`, `.pgn-nav-btn`) avec `position: relative; z-index: 10/11; pointer-events: auto !important;` directement dans `PgnEditor.jsx`, `PgnEditor.css` et `admin-style.css`.
    *   **Enregistrement des feuilles de style du bloc Gutenberg PGN (`src/blocks/pgn/block.json` & `index.js`) :** Déclaration de `"editorStyle": "file:./index.css"` et `"style": "file:./index.css"` dans `block.json`, import des CSS nécessaires dans `index.js` et `admin-fen-editor.js`, et confinement du plateau de prévisualisation (`overflow: hidden; position: relative`).
    *   **Boutons de prévisualisation du bloc PGN (`src/blocks/pgn/edit.js`) :** Ajout des écouteurs `onClick` reliés à l'instance `EgBoardCore` pour permettre la navigation dans le PGN en mode prévisualisation.
*   **Correctifs d'Intégration `eg-chessboard` (FenEditor & PgnEditor) :**
    *   **Résolution de la récursion infinie (`RangeError: Maximum call stack size exceeded`) :** Ajout d'une garde de comparaison FEN (`positionRef`) dans `syncPositionFromBoard` et sécurisation du `useEffect` d'orientation dans `FenEditor.jsx`.
    *   **Restauration des SVG vectoriels des pièces (`pieceSet` & `boardTheme`) :** Application des classes de conteneur `.piece-set-cburnett` et `.board-theme-brown` sur le wrapper `.main-wrap` et sur la palette de pièces `PiecePalette.jsx`.
    *   **Normalisation du DOM Chessground & Enfilement CSS :** Imbrication directe de l'élément de référence Chessground dans `.main-board` (alignée sur le composant React officiel d'`eg-chessboard`), enfilement de la feuille de style `admin-fen-editor.css` dans `Assets.php` et fiabilisation du calcul des `bounds` / `redraw(true)` via `ResizeObserver` dans `useChessBoard.js`.

## [1.4.1] - 2026-08-18

*   **Intégration Réactive & Simplification `eg-chessboard` :**
    *   **Front-end Échiquier (`src/blocks/chessboard/view.jsx`) :** Exploitation de l'état unifié `getState()` (`turnColor`, `isCheck`, `isGameOver`) dans `updateStatus()` pour éliminer les appels impératifs redondants. Mise à jour de `newEmit()` pour écouter l'événement `turn-change` et le payload enrichi `Move` (`val.turnColor`, `val.ply`), assurant une synchronisation parfaite des pendules et du moteur Stockfish.
    *   **Éditeur PGN (`src/components/PgnEditor/PgnEditor.jsx`) :** Simplification de la méthode `syncPositionData()` en lisant directement `state.ply` exposé par `getState()` pour la mise à jour des plies lors des navigations et ajouts de coups.
    *   **Bloc Éditeur Gutenberg (`src/blocks/chessboard/edit.jsx`) :** Suppression du contournement par `Proxy` sur `boardStateRef` au profit du callback natif `onStateChange` synchronisant `setBoardState()` via `getState()`.

## [1.4.0] - 2026-08-14

*   **Conformité Qualité & Standards de Code (PHPCS / WPCS) :**
    *   **Nettoyage & Correction globale (100% PHPCS) :** Résolution complète des 182 erreurs et 17 avertissements signalés par `composer lint` sur 57 fichiers (0 erreur, 0 avertissement).
    *   **Configuration WPCS (`phpcs.xml`) :** Intégration du standard officiel WordPress avec configuration du text domain `roi`, version minimale de WordPress ciblée à 6.7 et exclusion des dossiers compilés (`/build/`).
    *   **Exclusion sur Mesure du Nommage WP :** Désactivation de la règle `WordPress.Files.FileName` dans `phpcs.xml` pour préserver le standard d'architecture PSR-4 / PascalCase requis par le projet.
    *   **Sécurisation & Échappement :** Échappement systématique des sorties HTML (`esc_html`, `esc_attr`, `esc_textarea`, cast d'index `(int)`), assainissement et découplage sécurisé des entrées `$_POST` avec `wp_unslash()`, et annotations ciblées `phpcs:ignore` pour les accès intentionnels et sécurisés par le contexte (REST API / Gutenberg).
    *   **Internationalisation & Commentaires :** Ajout des commentaires traducteurs `/* translators: ... */` pour toutes les chaînes `sprintf`, correction des fonctions dépréciées (`gmdate()`, `wp_json_encode()`), et harmonisation de la ponctuation de l'ensemble des commentaires inline.
    *   **Sécurisation de la Désinstallation (`uninstall.php`) :** Préparation et échappement sécurisé des identifiants SQL, renommage de la variable `$taxonomy` en `$roi_taxonomy` pour éviter d'écraser la globale WP et ajout d'annotations de suppression ciblées pour les requêtes directes SQL de désinstallation.

*   **Refactorisation des Éditeurs (`FenEditor` & `PgnEditor`) — Architecture, Colocation & Hooks :**
    *   **Colocation de Composants :** Restructuration de `FenEditor` et `PgnEditor` dans des sous-répertoires dédiés `src/components/FenEditor/` et `src/components/PgnEditor/` intégrant des barrels d'export `index.js` pour maintenir une rétrocompatibilité d'import totale.
    *   **Extraction des CSS :** Suppression des balises `<style>` intégrées et déportation du code CSS dans `FenEditor.css` et `PgnEditor.css`.
    *   **Composants UI Partagés (Dumb Components) :** Isolation du bloc d'annotations couleur dans `DrawingLegend` (`src/components/DrawingLegend/`) et de la palette de pièces/gomme dans `PiecePalette` (`src/components/FenEditor/PiecePalette.jsx`).
    *   **Externalisation Logique Métier :** Externalisation de la fonction pure `ensurePgnFenHeader` vers l'utilitaire `src/utils/chessUtils.js`.
    *   **Custom Hook `useChessBoard` :** Création du Hook personnalisé `src/hooks/useChessBoard.js` orchestrant l'instanciation de `BoardCore`, le suivi dynamique du redimensionnement via `ResizeObserver` et le nettoyage propre au démontage.
    *   **Sécurité des API Impératives & ESLint 9 :** Maintien rigoureux des méthodes `forwardRef` / `useImperativeHandle` (`redrawBoard`, `getDiagram`, `setDiagram`), préservation de la JSDoc originale et validation 100% conforme à ESLint 9 / Prettier.

*   **Éditeur PGN (`PgnEditor.jsx`) — Support des Variantes PGN & Modes Métiers :**
    *   **Prise en charge des Sous-Variantes :** Intégration complète du moteur d'arborescence PGN de `eg-chessboard` (v1.3.5+). Possibilité de créer, naviguer, promouvoir (`promoteVariation`) et supprimer (`deleteVariation`) des branches de sous-variantes à tout demi-coup de l'historique.
    *   **Mode Lecteur vs Mode Éditeur :** Ajout d'une barre de commutation permettant d'alterner entre le *Mode Lecteur* (`readOnly: true` : navigation sans altération et formes éphémères) et le *Mode Éditeur* (`readOnly: false` : création de sous-variantes et persistance des annotations).
    *   **Panneau d'Arborescence & Navigation :** Affichage dynamique de la liste des sous-variantes à la position courante, compteur réactif de demi-coups (`Coup X / Y`) et bouton d'accès direct au coup en direct (`⏭️`).

## 1.3.6 - 2026-08-09

*   **Exercices — Type 8 (Vision'checs) — Refonte 4 Diagrammes & Aperçus Visuels :**
    *   **Structure à 4 Diagrammes :** Évolution du Type 8 (Vision'checs) pour gérer 4 diagrammes par exercice au lieu d'une position unique. Suppression de la saisie manuelle de description, des cases départ/arrivée, de la solution SAN et du plateau de saisie de coup.
    *   **Coups attendus & Annotations visuelles :** Le ou les coups attendus sont désormais matérialisés directement par des flèches bleues (`brush: "blue"`) dessinées sur le diagramme via `FenEditor`, complétées par d'autres formes visuelles d'explication (cercles, flèches).
    *   **Aperçus statiques non-interactifs (`TypeVisionChecs.php` & `type-8.js`) :** Ajout d'un plateau d'échiquier d'aperçu sous chaque `FenInput` (Diagrammes 1 à 4) en mode `viewOnly: true` pour valider visuellement la position et les annotations sans interaction possible.
    *   **Orientation dynamique selon le trait FEN :** L'orientation de chaque plateau d'aperçu est automatiquement déterminée d'après le trait de sa FEN (`getActiveColorFromFen`), positionnant les Blancs en bas pour le trait aux Blancs (`w`) et les Noirs en bas pour le trait aux Noirs (`b`).
    *   **Correction de l'orientation dans le Builder :** Utilisation systématique de `getOrientationColor()` dans les handlers du builder (Types 8, 2 et 3) au lieu de la lecture brute du libellé textuel `"Blanc"` / `"Noir"`, résolvant l'affichage d'un échiquier inversé.
    *   **Contrat JSON REST API (`Contenu_Controller.php`) :** L'endpoint REST `/wp-json/roi/v1/contenu/<id>` (et `/exercice/<id>`) expose désormais la clé `config.diagrammes` (tableau des 4 diagrammes `{ fen, couleur_joueur, shapes }`) pour consommation par la PWA.

*   **Exercices — Type 1 (100 Commandements) Multi-QCM :**
    *   **Support des séries de QCM :** Évolution de l'exercice de Type 1 (100 Commandements) pour gérer une série de plusieurs QCMs par exercice (au lieu d'un QCM unique).
    *   **Back-Office WordPress (`Type100Commandements.php`) :** Ajout d'une interface d'administration dynamique permettant d'ajouter et de supprimer des QCMs avec numérotation et ré-indexation automatique. Prise en charge de la rétrocompatibilité (conversion automatique des anciens exercices avec QCM unique vers la structure multi-QCM).
    *   **Constructeur JS (`type-1.js`) :** Mise à jour du script du builder pour sérialiser le tableau `qcms` dans le JSON de configuration (`#roi_config_json`), et gestion de la ré-indexation dynamique des champs et boutons radio de sélection de la bonne réponse.
    *   **API REST (`Contenu_Controller.php`) :** L'endpoint REST `/wp-json/roi/v1/contenu/<id>` expose désormais la clé `config.qcms` contenant le tableau des QCMs (chacun composé d'une `question`, d'un tableau `reponses` de 3 choix et de l'index de la `bonne_reponse`).

## 1.3.5 - 2026-08-08

*   **Améliorations de l'Éditeur & du Constructeur de Cours (`roi_cours`) :**
    *   **Ordonnancement et Rendu des Metaboxes :** Renommage de la metabox `#pageparentdiv` en *"Ordre des cours"*, masquage du sous-libellé *"Ordre"* et suppression du menu déroulant hiérarchique parent par l'ajustement `'hierarchical' => false` dans `includes/CPT/Cours.php`.
    *   **Positionnement Réactif :** Alignement strict de la colonne latérale dans l'ordre : *Publier* → *Ordre des cours* → *Niveau du cours* → *Chapitres*.
    *   **Design Harmonisé des Éléments de Playlist :** Alignement du rendu visuel des cartes de la Playlist sur celui du Catalogue (affichage complet des badges de niveau `Niv. X`, de type `LEÇON`/`EXERCICE`, de la couleur thématique du chapitre et de la croix de suppression).
    *   **Formatage Anti-Rupture (`&nbsp;` & `nowrap`) :** Utilisation d'un espace insécable entre `Niv.` et son numéro (`Niv.&nbsp;X`) et application de `white-space: nowrap; flex-shrink: 0;` sur les badges pour éviter tout saut de ligne involontaire lorsque le titre de l'élément s'étale sur plusieurs lignes.
    *   **Tri Multi-Critères par Défaut (Liste Admin) :** Implémentation du filtre SQL `posts_clauses` dans `includes/Admin/Columns.php` appliquant le tri par défaut : *Niveau croissant* → *Ordre de progression du Chapitre* → *Ordre (`menu_order` croissant)*.
    *   **Prise en charge REST API de Gutenberg (`_roi_lecon_niveau`) :** Résolution du bug de réinitialisation du niveau à `1` dans l'éditeur de Leçon en déclarant `'custom-fields'` dans les supports du CPT et en sortant l'instanciation des gestionnaires de métadonnées (`Settings`, `Manager`, `Builder`) du bloc `if (is_admin())` dans `includes/Core/Plugin.php`.


*   **Gestionnaire Unifié de Diagramme (`FenInput` & `FenEditor`) :**
    *   **Refonte `FenInput` :** Conversion du composant en gestionnaire de Diagramme complet (`FEN + Shapes`). Remplacement du menu déroulant d'orientation par un champ non modifiable calculé dynamiquement d'après le trait de la FEN ("Blanc" ou "Noir") et ajout d'un badge de synthèse des formes (`"X ◯ - Y ➔"`). Réinitialisation automatique des formes à `"0 ◯ - 0 ➔"` lors de la saisie directe d'une FEN texte.
    *   **Orientation Automatique `FenEditor` :** Suppression du sélecteur d'orientation dans `FenEditor`. L'échiquier pivote désormais automatiquement en fonction du trait (Blancs ou Noirs) pour offrir une vue toujours orientée côté apprenant.
    *   **Paires d'API Diagramme (`getDiagram` / `setDiagram`) :** Prise en charge native et exposition des méthodes `getDiagram()` et `setDiagram(diagram)` sur `FenEditor` et `FenInput` pour la lecture/écriture unifiée de l'objet `{ fen, orientation, shapes }`.
    *   **Correction de la Persistance des Formes :** Correction de l'extraction des formes dans `FenEditor` pour préserver intégralement les cercles (◯) et les flèches (➔) dessinés par l'utilisateur lors de la validation (`handleApply`) et intégration du stockage des formes dans le Builder Type 2 (`Pop'Echecs`).
    *   **Ajustement UX/UI :** Réduction des espacements verticaux sous le titre *OPTIONS DE POSITION* dans `FenEditor`.

*   **Refactorisation Maintenabilité, Performances & Conformité `AGENTS.md` :**
    *   **Optimisation des Performances SQL/Hooks :** Suppression de l'exécution en boucle des méthodes `Roles::add_capabilities_to_roles()` et `Chapitre_Taxonomy::seed_terms()` sur l'action `init` lors de chaque requête HTTP. Migration exclusive dans l'hook d'activation `Activator::activate`.
    *   **Enregistrement des CPTs & Réécriture :** Inscription préalable des CPTs et taxonomies avant le `flush_rewrite_rules()` lors de l'activation du plugin.
    *   **Plage des Niveaux de Difficulté (1 à 4) :** Ajustement des niveaux de difficulté de 1 à 4 (suppression des niveaux 5 et 6). Les boucles, validations et l'Enum PHP 8.4 `Exercice_Niveau` sont restreints entre 1 et 4.
    *   **Typage Strict & Enums PHP 8.4 :** Création des Backed Enums `Exercice_Type` (16 types), `Chapitre_Couleur` (codes Hex) et `Exercice_Niveau` (1 à 4), ainsi que du DTO `readonly` `Exercice_Config_DTO`.
    *   **Compatibilité PSR-4 & Linux :** Maintien du dossier `includes/Chess/` en PascalCase et alignement des instructions `include` dans `ChessEngine.php` (`includes/Chess/templates/chessboard.php`). Création du template d'affichage de l'échiquier.
    *   **API REST Standardisée :** Migration de l'enregistrement des contrôleurs REST vers le hook natif `rest_api_init`. Création de `Permissions_Helper` pour la centralisation de l'autorisation d'accès au module Apprentissage et utilisation de `wp_date()`.
    *   **Assets & Packaging :** 
        *   Lecture dynamique des dépendances et des versions à partir des fichiers `.asset.php` générés par Webpack.
        *   Suppression du fichier JS legacy obsolète `assets/js/admin-script.js`.
        *   Maintien strict des noms originaux des bibliothèques Web Workers `stockfish.js` et `stockfish.wasm` dans `assets/js/`.
        *   Normalisation des handles scripts/styles avec le préfixe `roi-`.
        *   Création de `.eslintrc.json` (ES2021), alignement de `phpstan.neon` (PHP 8.4 Level 6) et correction de `.distignore` pour inclure la documentation de production (`README.md`, `CHANGELOG.md`, `USING.md`).
    *   **Désinstallation Propre :** Nettoyage complet des options (`roi_plugin_version`, `roi_apprentissage_allowed_roles`) et de tous les CPTs (`roi_lecon`, `roi_exercice`, `roi_cours`, `roi_partie`) dans `uninstall.php`.

*   **Nettoyage & Santé du Code (Code Health Improvement) :**
    *   **Suppression du code mort :** Retrait de la fonction obsolète `roi_chess_pieces_shortcodes_filter()` dans `roi.php` qui appelait une classe `\ROI\Shortcodes\Shortcodes` inexistante, ainsi que du bouchon de test associé dans `tests/phpstan/bootstrap.php`.
    *   **Architecture & Conformité PSR-4 :** Suppression du fichier procédural orphelin `includes/cron.php`, non inclus et non référencé dans le plugin.
    *   **Typage Strict :** Ajout de la déclaration `declare(strict_types=1);` dans `uninstall.php` et `tests/phpstan/bootstrap.php`.

*   **Intégration & Refactoring `eg-chessboard` v1.3.1 :**
    *   **Modes Métiers Typés (`mode`) :** Prise en charge des modes `'editor'`, `'study'` et `'game'` sur toutes les instances d'échiquiers du plugin.
    *   **Composants Métiers (`FenEditor` & `PgnEditor`) :** Configuration de `mode: "editor"` dans `FenEditor` (déplacement libre, tolérance FEN constructeur, persistance automatique des formes et détection universelle des promotions sur 1ère/8ème rangée) et `mode: "study"` dans `PgnEditor` (synchronisation native des formes PGN `[%cal]`/`[%cpl]` et navigation dans les sous-variantes).
    *   **Blocs Gutenberg & Admin Builder :** Attribution de `mode: 'editor'` pour le bloc diagramme et les modales FEN/sélecteurs, `mode: 'study'` pour le bloc PGN, et `mode: 'game'` pour le bloc d'affichage front-end `chessboard` et les solveurs d'exercices (`type-2`, `type-3`, `type-8`).
    *   **Exercices Visuels (Type 3) :** Activation de `preserveShapesOnPositionChange: true` sur le Builder d'exercice Type 3 pour maintenir affichées les formes cibles/consignes pendant l'exécution des coups.
    *   **Interface & Promotion :** Mise à jour de la modale de promotion 1:1 (`PromotionDialog`) et harmonisation de la palette CSS.

*   **Améliorations Éditeur FEN (`FenEditor`) :**
    *   **Orientation dynamique :** Rotation réactive de l'échiquier lors du changement d'orientation (Blancs / Noirs) afin d'afficher la couleur sélectionnée en bas de l'écran.
    *   **Zone d'importation FEN :** Ajout d'un champ de saisie et d'un bouton de chargement placés au-dessus de la palette de pièces.
    *   **Déplacement libre multi-couleurs :** Activation du mode libre (`freeMode: true`) dans l'état `BoardCore` pour permettre le déplacement sans restriction de tour de toutes les pièces blanches et noires.
    *   **Fenêtre de promotion interactive :** Écoute de `onStateChange` et affichage de l'overlay de promotion (`PromotionDialog`) lors de la pose ou du déplacement d'un pion sur la 1ère ou 8ème rangée.
    *   **Dimensionnement Container Queries (`cqw`) :** Ajout de `container-type: inline-size;` sur le conteneur principal de l'échiquier pour assurer l'affichage et les proportions exactes des boutons de promotion.

*   **Migration de `chess.js` vers `chessops` :**
    *   Remplacement complet de la dépendance `chess.js` par `chessops` dans tout le plugin.
    *   Utilisation de la fonction utilitaire native `getFinalFenFromPgn` exposée par `eg-chessboard` v1.2.0+.
    *   Mise à jour des scripts d'administration (`admin-fen-editor.js`, `type-4.js`), des métadonnées du bloc `roi/chessboard` (`block.json`) et de la documentation.

*   **Nouveau Type d'Exercice (Type 10 : Echec'éval) :**
    *   **Back-office PHP :** Création de `TypeEchecEval.php` (`ROI\Metaboxes\Exercice\Types\TypeEchecEval`) et enregistrement dans `Manager.php` pour la configuration de la FEN de départ, la couleur du joueur, le thème, les questions dynamiques (types `yesno` et `evaluation`, réponses attendues et explications), la séquence de coups à jouer et l'explication PGN finale.
    *   **Administration JS :** Création de `type-10.js` pour la gestion dynamique des questions d'évaluation, la sélection réactive du type de réponse et des options attendues, l'interaction avec la modale FEN `openFenEditor` (FEN et `shapes`) et la synchronisation temps réel du contrat JSON. Retrait de `'10'` de `visualTypes`, mise à jour de `main.js` et compilation du bundle d'assets.


*   **Nouveau Type d'Exercice (Type 16 : Destination finale) :**
    *   **Back-office PHP :** Création de `TypeDestinationFinale.php` (`ROI\Metaboxes\Exercice\Types\TypeDestinationFinale`) et enregistrement dans `Manager.php` pour la saisie de la consigne, de la position FEN de départ, de la couleur du joueur, de la liste ordonnée des étapes textuelles et de la solution PGN finale.
    *   **Administration JS :** Création de `type-16.js` pour la gestion dynamique du tableau d'étapes textuelles, l'interaction avec la modale FEN `openFenEditor` et la synchronisation en temps réel du contrat JSON. Retrait de `'16'` de `visualTypes`, mise à jour de `main.js` et compilation du bundle d'assets.

*   **Nouveau Type d'Exercice (Type 15 : Jugement final) :**
    *   **Back-office PHP :** Création de `TypeJugementFinal.php` (`ROI\Metaboxes\Exercice\Types\TypeJugementFinal`) et enregistrement dans `Manager.php` pour la saisie de la consigne, de la position FEN, de la couleur du joueur, des 3 scénarios PGN (avec sélection de la bonne réponse) et de la solution PGN finale.
    *   **Administration JS :** Création de `type-15.js` pour la gestion des 3 scénarios, l'interaction avec la modale FEN `openFenEditor` et la synchronisation du contrat JSON. Intégration dans `main.js` et compilation des assets.

*   **Nouveau Type d'Exercice (Type 14 : Cap ou pas cap ?) :**
    *   **Back-office PHP :** Création de `TypeCapOuPasCap.php` (`ROI\Metaboxes\Exercice\Types\TypeCapOuPasCap`) et enregistrement dans `Manager.php` pour la saisie de la consigne, du type de réponse (`qcm` ou `move`) et de 5 diagrammes (FEN, couleur du joueur, options QCM avec boutons radio et explications, coup SAN et explication d'erreur).
    *   **Administration JS :** Création de `type-14.js` pour la gestion de l'état local des 5 diagrammes (`{ fen, couleur_joueur, shapes, qcm_choix, qcm_bonne_reponse, move_san, move_explication }`), l'interaction avec la modale FEN `openFenEditor`, la bascule dynamique d'affichage des blocs QCM / Move et la synchronisation en temps réel du JSON de configuration. Mise à jour de `main.js` et compilation du bundle d'assets.

*   **Nouveau Type d'Exercice (Type 13 : Ouvre'boîte) :**
    *   **Back-office PHP :** Création de `TypeOuvreBoite.php` (`ROI\Metaboxes\Exercice\Types\TypeOuvreBoite`) et enregistrement dans `Manager.php` pour la saisie d'une position FEN, de la couleur du joueur, de la question, de 3 choix de réponses (texte, coup SAN, explication) et de l'index de la bonne réponse.
    *   **Administration JS :** Création de `type-13.js` pour la gestion de la position FEN et des tracés `shapes`, l'interaction avec la modale FEN `openFenEditor` et la synchronisation en temps réel du contrat JSON de configuration. Retrait de `'13'` du tableau `visualTypes`, mise à jour de `main.js` et compilation du bundle d'assets.

*   **Nouveau Type d'Exercice (Type 12 : Qui-suis-je ?) :**
    *   **Back-office PHP :** Création de `TypeQuiSuisJe.php` (`ROI\Metaboxes\Exercice\Types\TypeQuiSuisJe`) et enregistrement dans `Manager.php` pour la saisie des indices et la configuration des 3 types de réponse (Pièce, Case, QCM).
    *   **Administration JS :** Création de `type-12.js` pour la gestion dynamique des indices, la bascule d'affichage des blocs de réponse, la sélection interactive sur échiquier vide (`EgBoardCore`) et la synchronisation automatique de la configuration JSON. Intégration dans `main.js` et compilation du bundle d'assets.

*   **Nouveau Type d'Exercice (Type 11 : Class'échecs) :**
    *   **Back-office PHP :** Création de `TypeClassEchecs.php` (`ROI\Metaboxes\Exercice\Types\TypeClassEchecs`) et enregistrement dans `Manager.php` pour la saisie de la consigne et de 5 positions ordonnées.
    *   **Administration JS :** Création de `type-11.js` pour la gestion de l'état local des 5 positions (`{ fen, couleur_joueur, shapes }`), l'interaction avec la modale FEN `openFenEditor` et la synchronisation automatique du champ JSON de configuration. Mise à jour de `main.js` pour intégrer l'initialisation et la visibilité du Type 11.

## 1.3.3 - 2026-07-27

*   **Intégration Native & Refactoring `eg-chessboard` v1.2.0 :**
    *   Élimination complète de tous les hacks, contournements de typage et accès aux membres privés (`board.state`, `game.constructor`, `drawable.shapes`).
    *   Suppression du monkey-patching `updateCommentAndShapes` au profit de l'option native `preserveShapesOnPositionChange: true`.
    *   Utilisation directe des méthodes publiques officielles `redraw(true)`, `getPlacementFen()`, `getFinalFenFromPgn()`, `getCurrentComment()`, `getShapes()` et `destroy()`.

## 1.3.2 - 2026-07-22

*   **Nouveaux Types d'Exercices :**
    *   Implémentation du type 9 : Parcours (avec variante standard, pacman et stealth).
    *   Intégration du type 8 : Vision'checs dans l'éditeur de position.
*   **Persistance de l'Éditeur FEN (`FenEditor`) :**
    *   Correction du bug de perte des annotations / tracés de formes (shapes) lors de la pose d'une pièce ou d'un déplacement (drag-and-drop) en ignorant l'effacement automatique de Chessground via le suivi du bouton de souris pressé.

## 1.3.1 - 2026-07-19

*   **Nouveau Types d'Exercices :** 
    *   Implénetation du type 7 : La MArche du Héros.

## 1.3.0 - 2026-07-18

*   **Alignement Visuel & UX des Éditeurs :** 
    *   Uniformisation de `PgnEditor` avec `FenEditor` : retrait de la barre d'outils de dessin au clic gauche au profit du dessin au clic droit/drag natif.
    *   Ajout d'un encart d'information "Annotations" explicatif sous l'échiquier (sans aide textuelle superflue).
    *   Désélection automatique et sortie du mode édition vers le mode prévisualisation lors du clic sur le bouton "Appliquer" ou "Valider" pour les deux blocs Gutenberg (`roi/diagramme` et `roi/pgn`).
*   **Ajustements de l'Éditeur PGN (`roi/pgn`) :**
    *   Déplacement du bloc "Importer un PGN" vers la colonne de droite, au-dessus du PGN en direct.
    *   Déplacement de la barre de navigation sous l'échiquier (dans les deux modes d'édition et de prévisualisation).
    *   Déplacement du bouton "Copier la FEN actuelle" juste au-dessus du bouton de validation.
    *   Boîte d'importation améliorée pour auto-détecter et charger aussi bien une FEN (créant un SetUp = 1) qu'un PGN standard.
    *   Épuration de la prévisualisation Gutenberg du bloc (plus de texte superflu, affichage uniquement de l'échiquier et de la barre de boutons).
*   **Corrections de bugs de navigation et d'entêtes (Upstream/BoardCore) :**
    *   Correction de la perte des entêtes PGN (headers) et de la FEN initiale lors des ajouts de commentaires ou tracés de formes dans `BoardCore`.
    *   Correction du bug empêchant la navigation en arrière dans l'historique d'un PGN basé sur une FEN personnalisée.
*   **Blocs Gutenberg Diagramme & PGN :** Création et intégration de deux nouveaux blocs natifs :
    *   **Diagramme ROI (`roi/diagramme`)** : permettant d'intégrer des échiquiers statiques configurés via une position FEN et une orientation données, avec l'éditeur `window.RoiFenEditor`.
    *   **Partie PGN ROI (`roi/pgn`)** : pour l'affichage de parties complètes au format PGN à l'aide de l'éditeur `window.RoiPgnEditor`.
*   **Enregistrement PHP standardisé :** Création de `\ROI\Blocks\Manager` pour l'enregistrement propre et natif des configurations `block.json` depuis le dossier de build.
*   **Mise à jour Webpack :** Intégration des points d'entrée et gestion des copies des métadonnées de blocs.
*   **Éditeur de position FEN (Administration) :** Intégration d'un éditeur graphique React autonome pour configurer la FEN de départ d'un exercice directement depuis la metabox via une fenêtre modale.
*   **Découplage complet de Gutenberg :** Création d'un point d'entrée webpack isolé (`src/admin-fen-editor.js` et `eg-chessboard.css`) pour l'administration. L'éditeur FEN et `eg-chessboard` sont 100% indépendants du bloc Gutenberg `chessboard`, permettant de modifier ou supprimer le bloc sans casser l'administration.
*   **Plateau de travail épuré :** Remplacement de l'ancien plateau d'exercice par une instanciation directe et propre de `EgBoardCore` sans les surcharges Gutenberg (pendules, captures matérielles, etc.).
*   **Optimisation de l'agencement responsive :** Restructuration fixe de la modale (flexbox) et adaptation automatique de l'échiquier sur les écrans de faible hauteur (`@media (max-height: 750px)`) pour éliminer définitivement les barres de défilement et libérer de l'espace.
*   **Synchronisation de l'orientation :** Répercussion automatique de l'orientation sélectionnée dans la modale vers le champ d'orientation principal de l'exercice lors de la sauvegarde.
*   **Correctifs d'Assurance Qualité (QA) :** Résolution complète de 9 avertissements PHPStan et mise en place d'un linter ESLint (conforme à `AGENTS.md`).
*   **16 Types d'exercices :** Configuration complète de la liste avec 16 types d'exercices distincts.
*   **Champs de niveau et de chapitre :** Ajout des métadonnées de niveau (1 à 6), chapitre et couleur de chapitre dans la Metabox de l'exercice et sauvegarde sécurisée.
*   **Ordonnancement :** Ajout d'un champ numérique pour l'ordre d'affichage dans le chapitre.
*   **Triage dans l'API REST :** Les exercices retournés par l'API REST globale de listing sont triés selon l'ordre d'affichage et la réponse est allégée (sans la configuration JSON lourde).
*   **API REST Exercice individuel :** Modification de la clé de retour `title` en `titre` pour la faire correspondre à celle de l'API de liste (`obtenir_liste_exercices`).
*   **Suivi des progressions :** Création du contrôleur dédié `includes/REST/Progression.php` gérant la route `POST /wp-json/roi/v1/progression` (enregistrement d'une réussite par l'adhérent connecté sous la clé `_roi_exercice_reussi`) et la route `GET /wp-json/roi/v1/progression/groupe` (consultation groupée des réussites d'exercices réservée aux entraîeurs/administrateurs).
*   **API REST Parcours :** Création du contrôleur `Parcours_Controller` pour exposer la route `GET /roi/v1/parcours` permettant d'obtenir l'arborescence complète des cours, playlists, chapitres, couleurs de chapitre et niveaux.
*   **Tri multi-critères :** Implémentation d'un tri strict sur le parcours par Niveau (ascendant), puis par Chapitre (ordre personnalisé de progression), et enfin par Ordre (menu_order ascendant).
*   **Correction et uniformisation de la progression :**
    - Ajout du point d'accès `GET /roi/v1/progression` permettant à l'élève de récupérer les éléments validés.
    - Uniformisation des rôles : Remplacement du rôle `'adherent'` obsolète par `'membre'` dans les vérifications et requêtes de progression.
    - Élargissement des permissions : Autorisation d'accès aux profils `membre`, `administrator`, `entraineur` et `staff`.
*   **Configuration du Plugin :**
    - Création d'une page de configuration d'administration (sous Apprentissage > Configuration) pour sélectionner les rôles autorisés à accéder au module d'apprentissage (`roi_apprentissage_allowed_roles`).
    - Enregistrement de l'endpoint REST public `/roi/v1/config` renvoyant les rôles autorisés.
    - Modification de la méthode `obtenir_progression_groupe` pour récupérer tous les comptes utilisateurs ayant un rôle autorisé à la place du rôle unique `membre`.
    - Sécurisation de tous les endpoints REST (Parcours, Contenu, Progression) pour valider l'accès selon les rôles autorisés configurés.
*   **API REST & Tableau de Suivi (Isolation par Identité) :**
    - Prise en charge du header HTTP `X-Selected-Identity` pour stocker et lire la progression des leçons et exercices de manière étanche par profil (ex: `_roi_element_valide_{identity_id}`).
    - Amélioration de `obtenir_progression_groupe` pour lire toutes les progressions d'identités associées à chaque utilisateur et renvoyer des lignes séparées pour le tableau de suivi.
    - Ajout d'une clé de réponse `display_id` contenant le vrai ID adhérent (ou l'ID WP pour les profils virtuels admin) pour un affichage propre dans l'interface de suivi.
    - Mise à jour de la réinitialisation de progression (`reset_progression_cours`) pour décoder l'ID d'identité composite et vider uniquement sa progression isolée.

## 1.2.0 - 2026-06-15

*   **Migration vers `eg-chessboard` :** Remplacement complet de l'ancien dépôt `gutemberg-chessboard` par la bibliothèque partagée moderne `eg-chessboard` (basée sur Chessground et chess.js), déclarée comme dépendance locale (`file:`).
*   **Compilation WordPress intégrée :** Le bloc Gutenberg et son script de visualisation front-end sont désormais compilés localement via `@wordpress/scripts` dans `build/chessboard/`.
*   **Intégration Stockfish duale :** Support des configurations de moteurs d'analyse indépendants pour les blancs et les noirs, avec détection de la triple répétition de position.
*   **Nettoyage & Standardisation :** Renommage du bloc en `roi/chessboard`, des classes CSS en `.chessboard-block` et du textdomain de traduction en `roi`. Suppression de l'ancien sous-dossier `includes/chess/dist/` et du script obsolète `update-chessboard.cjs`.

## 1.1.1 - 2026-06-04

*   **Réorganisation des Metaboxes Partie :** Déplacement des métadonnées vers un panneau latéral (`side`) et intégration du visualiseur de PGN interactif en zone centrale (`normal`).
*   **Lecteur PGN Interactif :** Ajout de boutons de navigation pas-à-pas et d'une liste cliquable des coups.
*   **Correction du rendu Chessground :** Suppression des styles en ligne forçant la hauteur, rétablissant le ratio carré 1:1 de Chessground.
*   **Compatibilité et décodage PGN :** Intégration du décodage automatique des entités HTML et de la normalisation des espacements pour éviter les erreurs de parsing avec `chess.js`.

## 1.1.0 - 2026-06-04

*   **Refonte complète en POO :** Conversion de l'intégralité du code procédural du plugin vers une architecture orientée objet standardisée (classes sous le namespace `ROI\`, SPL autoloader natif, typage strict PHP 8.4).
*   **Découpage granulaire :** Séparation des Custom Post Types dans des fichiers de classe individuels (`Lecon`, `Exercice`, `Cours`, `Partie`), isolation de l'intégration du moteur d'échecs (`ChessEngine`), et centralisation des modules dans une classe principale de bootstrap (`Plugin`).
*   **Scripts npm multiplateformes :** Remplacement de `package.sh` par un script Node.js cross-platform (`package.cjs`) pour assurer le packaging sous Windows, macOS et Linux.
*   **Standardisation des assets :** Renomage des fichiers JS publics selon les normes `{contexte}-{composant}.js`.
*   **Contrôle anti-doublons (API) :** Implémentation d'une détection anti-doublons sur le endpoint `POST /roi/v1/games` bloquant les soumissions identiques (basé sur le couple Adhérent / PGN).
*   **Metabox Partie dédiée :** Création de la classe modulaire `Partie` pour afficher de manière structurée les métadonnées de jeu (Adhérent avec lien cliquable, ELO Stockfish, Aides, Oups, Durée formatée et PGN).
*   **Refactoring des Metaboxes :** Découpage de l'ancienne classe monolithique `Admin/Metaboxes.php` en classes isolées et typées (`Lecon.php`, `Exercice.php`, `Cours.php`) sous `includes/Metaboxes/` et migration des notices administratives vers `Admin/Menu.php`.
*   **Éditeur classique et CPT :** Désactivation de Gutenberg (`show_in_rest => false`) sur les CPT `roi_lecon`, `roi_exercice`, `roi_cours` et `roi_partie` pour restaurer l'éditeur classique, et masquage de l'éditeur de texte principal (`supports`) sur le CPT `roi_cours`.

## 1.0.7 - 2026-06-04


*   **CPT Parties (`roi_partie`) :** Enregistrement d'un nouveau type de contenu personnalisé pour stocker les parties jouées.
*   **API REST de sauvegarde :** Ajout d'une route `POST /roi/v1/games` sécurisée permettant de sauvegarder les parties terminées (ID adhérent, difficulté ELO, nombre d'aides et d'annulations, PGN, durée en secondes et date de fin de partie).
*   **Intégration et mode hors-ligne :** Gestion de la fin de partie définitive et mise en file d'attente locale (`localStorage`) avec synchronisation automatique au retour de la connexion réseau.

## 1.0.6 - 2026-06-03

*   **Remplacement complet de l'échiquier :**
    *   Remplacement de la bibliothèque `cm-chessboard` obsolète par le bloc moderne `gutemberg-chessboard` basé sur **Chessground** (l'échiquier Lichess) et **chess.js**.
    *   **Contrôles frontend visiteurs intégrés** : Ajout de boutons réactifs sous l'échiquier (Nouvelle partie, Retourner le plateau, Annuler le coup).
    *   **Mise en place d'un dialogue de configuration** : Permet au visiteur de choisir sa couleur et de régler sa force ELO au lancement d'une partie avec Stockfish.
    *   **Mode libre (Free Move)** : Ajout d'une option permettant aux blancs et aux noirs de jouer librement sans validation de tour stricte dans l'éditeur et sur le site (pratique pour l'élaboration de leçons).
    *   **Barre d'évaluation & Stockfish** : Intégration directe du moteur Stockfish avec barre d'évaluation dynamique.

