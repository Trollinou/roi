# Comment utiliser le plugin ROI

## Shortcodes

### Afficher les exercices

Pour afficher les exercices, utilisez le shortcode suivant:

`[roi_exercices]`

Ce shortcode affichera un sélecteur de difficulté et de catégorie, ainsi qu'un bouton pour commencer les exercices.

### Afficher un échiquier interactif

Pour afficher un échiquier interactif n'importe où sur votre site (article, page, widget), utilisez le shortcode :

`[chess_board]`

#### Attributs disponibles pour le shortcode :
- `fen` : Position de départ au format FEN (ex: `rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1`).
- `orientation` : Orientation de l'échiquier (`white` ou `black`).
- `playerColor` : Couleur jouable par l'utilisateur (`both`, `white`, ou `black`).
- `viewOnly` : Empêche le glisser-déposer des pièces si réglé sur `true` (par défaut).
- `useStockfish` : Active le jeu contre l'intelligence artificielle Stockfish (`true` ou `false`).
- `stockfishElo` : Force du CPU (de 1320 à 2800 ELO).
- `showEvaluationBar` : Affiche la barre d'avantage en temps réel (`true` ou `false`).
- `showThreats` : Affiche les menaces sous forme de flèches/cercles (`true` ou `false`).
- `coordinates` : Affiche les coordonnées des cases (`true` ou `false`).
- `freeMode` : Active le mode libre permettant de bouger toutes les pièces sans règle de tour de jeu (`true` ou `false`).

## Blocs Gutenberg

Le plugin fournit trois blocs Gutenberg pour l'éditeur de contenu de WordPress :

### 1. Bloc Échiquier Interactif (`roi/chessboard`)
Permet d'insérer un échiquier jouable en front-office avec plusieurs modes configurables via l'Inspecteur de bloc :
* **Démonstration :** Affichage d'une position statique.
* **Mode libre :** Déplacement libre des pièces pour analyse ou résolution de problèmes.
* **Partie vs IA Stockfish :** Jeu direct contre le moteur d'échecs (mutualisé via l'extension DAME-PWA) avec réglage du niveau ELO (1320 à 2800), barre d'évaluation et pendule de jeu.

### 2. Bloc Diagramme (`roi/diagramme`)
Permet d'insérer un diagramme d'échecs (position statique issue d'un format FEN) avec formes et flèches d'annotation :
* **Aperçu dans le canevas :** Affichage centré et fidèle de l'échiquier.
* **Édition en modale dédiée :** Cliquez sur l'échiquier ou sur le bouton « ✏️ Modifier le diagramme » pour ouvrir `RoiFenEditor` dans une modale isolée. Vous pouvez y déposer ou déplacer les pièces par glisser-déposer, vider l'échiquier, définir les roques et tracer des flèches/cases colorées.
* **Enregistrement :** Cliquez sur « Appliquer cette position » pour valider et fermer la modale.

### 3. Bloc Partie PGN (`roi/pgn`)
Permet d'afficher et de rejouer une partie d'échecs complète :
* **Navigation intégrée :** L'aperçu dans l'éditeur et l'affichage en front-office disposent d'une barre de navigation rapide (⏮ Début, ◀ Coup précédent, ▶ Coup suivant, ⏭ Fin de partie).
* **Édition en modale dédiée :** Le bouton « ✏️ Modifier la partie PGN » ouvre `RoiPgnEditor` pour charger ou coller une séquence PGN avec validation syntaxique instantanée.

## Types d'Exercices (Administration)

### Type 5 — Posi'Plan (Étude PGN avec Embranchements)
* **Configuration :** Saisie d'une consigne générale et d'une étude PGN complète (ex: export Lichess).
* **Principe :** Dès la position initiale, l'exercice propose un choix clé parmi 3 options (le bon plan sur la branche principale et 2 variantes explorables). Sur la branche principale, des moments de choix QCM successifs accompagnent l'apprenant jusqu'au plan final.
* **Édition :** Champ PGN dédié avec bouton d'ouverture de l'éditeur PGN et composant d'aperçu dynamique (`createPgnPreviewViewer`) avec navigation pas-à-pas et affichage des commentaires.

### Type 9 — Parkour (Série de 3)
* **Configuration :** Chaque exercice de type 9 permet de renseigner une série de 3 parkours indépendants.
* **Variantes supportées :**
  * `standard` (Parkour classique) : Relever le défi en rejoignant la case cible sans s'arrêter sur les cases rouges.
  * `pacman` (Gourmand) : Obligation de manger toutes les pièces adverses avant d'atteindre l'arrivée.
  * `stealth` (Pas vu, pas pris) : Se déplacer vers la case cible sans jamais s'arrêter sur une case surveillée par l'adversaire ou rouge.
  * `traces` (Mais qui a bien pu laisser ces traces ?) : Déduction de la pièce responsable des traces représentées par les formes géométriques. La pièce attendue est déduite automatiquement de la position FEN.
* **Édition :** Bouton FEN/Shapes ouvrant l'éditeur visuel `RoiFenEditor`, détection automatique des cases de départ (bleu) et d'arrivée (vert), et synchronisation automatique du JSON de configuration `roi_config_json`.

### Type 12 — Qui-suis-je ? (Série de 6)
* **Configuration :** Chaque exercice de type 12 configure une série de 6 cartes d'indices.
* **Variantes supportées :**
  * `pieces` (Pièces) : Déduire la pièce blanche attendue parmi les 6 pièces (Roi, Dame, Tour, Fou, Cavalier, Pion) à partir d'indices textuels multilignes. Sélection de la pièce attendue via une palette de boutons dédiée.
  * `cases` (Cases) : Déduire une case spécifique de l'échiquier à partir d'indices textuels multilignes. Placement de la case attendue via l'éditeur FEN avec un cercle vert, prévisualisation non-interactive et déduction automatique de la case cible.

## Rôles

Ce plugin ajoute les capacités suivantes au rôle "Entraineur":

*   Gestion des leçons
*   Gestion des exercices
*   Gestion des cours

## Sauvegarde et Restauration

Le module ROI propose un système complet de sauvegarde et de restauration garantissant l'intégrité et la duplication ISO (préservation stricte des identifiants d'origine) :

1. **Sauvegarde et Restauration Manuelle (`Apprentissage > Sauvegarde / Restauration`) :**
   * **Exportation (`.json.gz`) :** Génération d'une archive compressée contenant l'ensemble des contenus (leçons, exercices, cours, vidéos, parties d'échecs), de la taxonomie des chapitres avec leurs couleurs, des réglages du plugin (`roi_apprentissage_allowed_roles`) et des données de progression des élèves (`_roi_element_valide*`).
   * **Restauration ISO :** Réinjection directe dans la base de données avec conservation stricte des identifiants (`ID`, `term_id`, `term_taxonomy_id`) et réalignement de l'`AUTO_INCREMENT`, évitant toute rupture de références dans les cours (`_roi_cours_playlist`) ou les progressions.
2. **Sauvegarde Automatique Quotidienne (Batch DAME) :**
   * Lors du déclenchement du cron de sauvegarde quotidien par le module DAME (`dame_daily_backup_event`), l'archive `roi-apprentissage-backup-YYYY-MM-DD.json.gz` est automatiquement générée et jointe à l'email récapitulatif avec les sauvegardes DAME.

## Suivi des parties d'échecs (PWA)

Les parties jouées dans la PWA de Dame contre l'ordinateur sont automatiquement sauvegardées sous forme de publications de type **Partie** (`roi_partie`) pour les adhérents (les profils de représentants/parents ne sont pas enregistrés).

Chaque fiche de **Partie** contient :
* La date exacte de fin de partie.
* Le niveau ELO de l'ordinateur.
* Le nombre d'aides obtenues.
* Le nombre de retours en arrière (oups) effectués.
* La durée de la partie en secondes.
* Le PGN (historique de coups) complet.

Ces données sont transmises de manière sécurisée via l'API REST de sauvegarde (`POST /wp-json/roi/v1/games`). En cas de déconnexion réseau, la PWA stocke les parties localement et les synchronise automatiquement dès le retour en ligne.

## Suivi des progressions (PWA)

### 1. Consultation de sa progression (Élève / Membre)
* **Route :** `GET /wp-json/roi/v1/progression`
* **Sécurité :** Authentification requise. L'utilisateur connecté doit posséder l'un des rôles : `membre`, `entraineur`, `staff` ou `administrator`.
* **Header requis :** `X-Selected-Identity` contenant l'ID de l'identité active (ex: `member_123`).
* **Réponse JSON :** Un tableau d'IDs d'éléments (cours, leçons, exercices) validés par l'identité active : `[101, 105, 112]`.

### 2. Enregistrement d'une réussite (Élève / Membre ou Entraîneur Club)
* **Route :** `POST /wp-json/roi/v1/progression`
* **Paramètres Élève (autonome) :** `element_id` (int), `time_spent` (int, secondes écoulées - optionnel), `attempts` (int, nombre de tentatives - optionnel).
  * **Header requis :** `X-Selected-Identity` contenant l'ID de l'identité active (ex: `member_123`).
  * **Fonctionnement :** La réussite est ajoutée aux métadonnées de l'utilisateur sous la clé `_roi_element_valide_{identity_id}` pour isoler la progression de chaque membre de la famille. Si l'élément avait été validé sans durée, l'envoi ultérieur d'un temps met à jour l'entrée.
* **Paramètres Entraîneur (séance Club) :**
  * `student_id` (string/int, ex: `42___roi_element_valide_member_123`)
  * `element_id` (int, pour valider un exercice individuel via le bouton « Effectuer ») ou `course_id` (int, pour valider tous les exercices restants du cours via « Valider le cours ») ou `element_ids` (array).
  * **Sécurité :** Réservé aux entraîneurs et administrateurs (`check_entraineur_permissions`).
  * **Traçabilité :** Enregistré avec `source = 'club'`, `time_spent = 0`, `attempts = 1` sans chronométrage. Un badge `Club` s'affiche alors sur l'exercice dans le tableau de bord.

### 3. Consultation des progressions du groupe (Entraîneur)
* **Route :** `GET /wp-json/roi/v1/progression/groupe`
* **Sécurité :** Authentification requise. L'utilisateur connecté doit posséder le rôle `entraineur` ou `administrator`.
* **Fonctionnement :** Retourne les progressions de toutes les identités actives avec les métriques détaillées par élément (date de validation, temps passé, tentatives, source club/mobile) pour alimenter le tableau de bord et la vue détaillée de l'élève.
* **Réponse JSON :**
  ```json
  [
    {
      "id": "42___roi_element_valide_member_123",
      "display_id": 123,
      "nom": "Dupont",
      "prenom": "Jean",
      "display_name": "Jean Dupont",
      "elements_valides": [101, 105, 112],
      "details": {
        "101": { "date": "2026-08-30 17:20:00", "time_spent": 45, "attempts": 1, "source": "" },
        "105": { "date": "2026-09-06 14:00:00", "time_spent": 0, "attempts": 1, "source": "club" }
      }
    }
  ]
  ```

### 4. Réinitialisation de progression (Entraîneur)
* **Route :** `POST /wp-json/roi/v1/progression/reset`
* **Paramètres :** `student_id` (string/int), `course_id` (int, pour réinitialiser tout un cours) ou `element_id` (int, pour réinitialiser un seul exercice ou leçon de manière granulaire via le bouton « ↺ Réinitialiser »).
* **Sécurité :** Réservé aux entraîneurs et administrateurs.

### 5. Ajout d'un élève au suivi (Entraîneur & DAME)
* **Route Candidats :** `GET /wp-json/roi/v1/progression/candidats`
  * Retourne la liste des adhérents DAME (CPT `adherent`) qui ne sont pas encore suivis dans le tableau de bord.
* **Route Ajout :** `POST /wp-json/roi/v1/progression/ajouter-eleve`
  * **Paramètres :** `adherent_id` (int).
  * Associe l'adhérent au compte utilisateur correspondant (compte propre ou compte parent lié aux emails des représentants légaux) et initialise sa clé de suivi pour qu'il apparaisse immédiatement dans le tableau de bord.
* **Interface :** Bouton « ＋ Ajouter un élève » dans le bandeau supérieur de la page de suivi avec recherche textuelle, affichage de la date de naissance et du représentant légal.

### 6. Retrait d'un élève du suivi (Entraîneur)
* **Route :** `POST /wp-json/roi/v1/progression/retirer-eleve`
* **Paramètres :** `student_id` (string/int, ex: `42___roi_element_valide_member_123`).
* **Sécurité :** Réservé aux entraîneurs et administrateurs.
* **Fonctionnement :** Supprime la clé usermeta de suivi associée à cette identité pour la retirer du tableau de bord.
* **Interface :** Bouton « 🗑 Retirer de la liste de suivi » situé dans le pied de page de la modale détaillée de l'élève (avec confirmation explicite). Les badges `Adhérent #ID` et `Compte WP #ID` sont des liens directs cliquables vers les fiches DAME et profils WordPress pour vérification rapide.

## Arborescence des cours & Assignation (PWA & Entraîneurs)

### 1. Récupération des cours et playlists
* **Route :** `GET /wp-json/roi/v1/parcours`
* **Sécurité :** Authentification requise (`check_apprentissage_access`).
* **Header :** `X-Selected-Identity` (ex: `member_123`).
* **Filtrage d'audience :**
  - Les élèves (`membre`) reçoivent uniquement les cours du tronc commun (`audience_type: 'all'`) ainsi que les cours ciblés (`audience_type: 'restricted'`) affectés à leur identité adhérent ou à l'un de leurs groupes (`dame_group`).
  - Les cours assignés ciblés comportent `is_assigned: true` et `unlocked_by_assignment: true`.
  - Les entraîneurs et administrateurs reçoivent tous les cours avec les métadonnées complètes de ciblage.
* **Réponse JSON :** Un tableau de cours triés par Niveau (ascendant) > Chapitre (ordre personnalisé) > Ordre (menu_order ascendant) :
  ```json
  [
    {
      "id": 12,
      "titre": "Introduction aux pions",
      "niveau": 1,
      "playlist": [101, 105],
      "chapitre_nom": "Structure de Pions",
      "chapitre_couleur": "#FF0000",
      "ordre": 0,
      "is_assigned": false,
      "unlocked_by_assignment": false,
      "audience_type": "all",
      "target_groups": [],
      "target_members": []
    }
  ]
  ```

### 2. Assignation d'un cours à un élève (Entraîneur)
* **Route :** `POST /wp-json/roi/v1/progression/assigner-cours`
* **Paramètres :** `adherent_id` (int), `cours_id` (int), `action` (`'assign'` ou `'unassign'`).
* **Sécurité :** Réservé aux entraîneurs et administrateurs (`check_entraineur_permissions`).
* **Interface :** Bouton d'action rapide `＋ Assigner` / `📌 Désassigner` présent sur chaque ligne de cours dans la modale détaillée de l'élève (`StudentDetailModal`).
### 3. Ciblage depuis l'Édition du Cours (Metabox WordPress)
* Lors de la création ou l'édition d'un cours (`roi_cours`), le panneau latéral « **Audience & Assignation** » permet de choisir entre :
  - **Tous les membres** (tronc commun public pour le club).
  - **Cours assigné** (restreint à des groupes ciblés et/ou des élèves spécifiques).
* **Filtrage textuel des apprenants :** Un champ textuel dynamique *« Filtrer par nom... »* permet d'isoler instantanément un élève parmi la liste des adhérents sans avoir à faire défiler toute la liste. Les adhérents déjà assignés sont automatiquement remontés en haut de liste.

### 4. Visualisation & Onglets dans la Liste des Cours (Administration WordPress)
* Sur la page de gestion des cours (**ROI > Tous les cours**) :
  - **Onglets de filtrage rapide (en haut de table) :**
    - **Tous les cours** : Vue globale de tous les cours avec pagination.
    - **📚 EEF** *(Méthode École d'Échecs à la Française)* : Isole en 1 clic l'ensemble des cours du tronc commun public.
    - **📌 Cours assignés** : Isole les cours ciblés prescrits par les entraîneurs.
  - **Colonne « Audience » :**
    - Affiche le badge bleu `📚 EEF` pour les cours classiques.
    - Affiche le badge rouge `📌 Assigné` pour les cours ciblés, avec les étiquettes de groupes (`👥 Nom du groupe`) et les noms d'élèves (`👤 Nom` ou `👤 X élèves ℹ️` avec infobulle déroulante).
  - **Menu déroulant de filtre :** Sélecteur d'audience intégré à la barre d'outils de tri de WordPress (`restrict_manage_posts`).

### 5. Constructeur de Cours (Playlist & Catalogue des leçons, exercices et vidéos)
* Lors de l'édition d'un cours (`roi_cours`), le panneau **Constructeur de Cours** organise la séquence pédagogique en deux colonnes :
  - **Catalogue (colonne de gauche) :** Permet de rechercher des contenus par mot-clé, de filtrer par chapitre et par niveau de difficulté (1 à 4).
  - **Option « Non assignés uniquement » :** Case à cocher présente sous les filtres (activée par défaut) pour n'afficher que les exercices, leçons et vidéos qui ne sont pas encore assignés à un autre cours. Si elle est décochée, l'ensemble des éléments du chapitre/niveau redevient accessible.
  - **Contenu du cours / Playlist (colonne de droite) :** Glisser-déposer (Drag & Drop) pour ordonner la playlist. Les éléments présents dans la playlist du cours en cours d'édition restent masqués du catalogue de gauche en permanence.

## Constructeur d'Exercices — Type 9 : Parkour (Série de 3)

### Variantes disponibles
* **`standard` (Parkour classique) :** Déplacement de la case de départ (cercle bleu) à la case d'arrivée (cercle vert) en évitant les cases piégées (cercles rouges).
* **`pacman` (Manger toutes les pièces) :** Capturer l'ensemble des pièces adverses avant de rejoindre la case d'arrivée.
* **`stealth` (Pas vu, pas pris) :** Infiltrer la zone cible sans jamais poser le pied sur une case contrôlée par une pièce adverse.
* **`traces` (Retrouver la pièce) :** Retrouver la pièce d'après ses traces sur l'échiquier.

### Parkour en Boucle Fermée (Tour complet d'une pièce)
* **Configuration :** Pour créer un parkour en tour complet (ex: contourner une Dame ennemie avec un Cavalier), placez **uniquement un cercle bleu** sur la case de départ (`c3`). Ne placez aucun cercle vert.
* **Détection automatique :** Le constructeur déduit automatiquement `is_loop: true` et positionne la case d'arrivée sur la case de départ.
* **Validation mathématique (Winding Number) :** Le moteur suit l'enroulement angulaire ($\ge 360^\circ$) et le passage par les 4 quadrants autour de la pièce centrale. Un aller-retour frauduleux est automatiquement rejeté.

## Configuration & Restrictions d'accès

### 1. Réglages du Back-office
Les administrateurs peuvent configurer les rôles autorisés à accéder au module d'apprentissage depuis **ROI > Réglage** dans l'administration WordPress.

### 2. Récupération de la configuration (Public)
* **Route :** `GET /wp-json/roi/v1/config`
* **Sécurité :** Public.
* **Réponse JSON :**
  ```json
  {
    "apprentissage_allowed_roles": ["administrator", "staff", "entraineur", "editor", "membre"]
  }
  ```

### 3. Règle par profil adhérent & mode accès libre
* Les endpoints `parcours` et `progression` exigent un profil adhérent actif sur la saison en cours (fenêtre de recouvrement FFE incluse), alignant strictement PWA et EEA dans `wp_roi_progression`.
* Les comptes privilégiés (`administrator`, `entraineur`, `staff`, `editor`) sans fiche adhérent active basculent en mode accès libre (catalogue complet sans sauvegarde en base) ; s'ils disposent d'une fiche adhérent active, leur progression est automatiquement rattachée à celle-ci. Les représentants légaux non adhérents (`rep_*`) et anciens adhérents inactifs reçoivent un HTTP 403 (`adherent_required` / `adherent_inactive`).

## Mode Hors-Ligne & Appareils EEA

L'écran **ROI > Appareils Hors-Ligne** (accessible aux rôles `administrator` et `entraineur`) centralise la gestion des postes utilisant la PWA autonome **EEA** (`/eea/`).

### 1. Partager & Installer EEA (QR Code local)
* Affiche l'URL publique de l'application (`home_url( '/eea/' )`, personnalisable via le filtre `dame_pwa_eea_slug`) avec un bouton **Copier**.
* Génère localement un **QR Code SVG vectoriel** (zéro appel réseau externe) et fournit un bouton **Imprimer** mettant en page uniquement le QR Code et l'adresse pour affichage en salle du club.

### 2. Appairer un poste du Club sans mot de passe
* Dans **Générateur de code d'appairage Club**, saisissez éventuellement le nom suggéré du poste (ex. `PC Salle 2`) puis cliquez sur **Générer un code (15 min)**.
* Saisissez ce code court à 8 caractères (sans caractères ambigus `0/O/1/I`) dans l'écran d'activation de `EEA`. Il est strictement à usage unique et protégé contre le brute-force (max 5 essais erronés / 15 min par IP).

### 3. Révocation & Fin de saison
* Le tableau **Appareils enregistrés** permet de suivre la dernière synchronisation et la version de catalogue de chaque poste.
* Cliquer sur **Révoquer** invalide immédiatement le jeton (`403 roi_device_revoked`). Cochez *Autoriser un dernier envoi avant verrouillage* si vous souhaitez laisser un appareil sain remonter ses dernières validations avant sa purge locale.
* La résolution des adhérents actifs repose sur le contrat `DAME` (`docs/spec-dame-offline-season-contract.md`), incluant la fenêtre FFE de chevauchement de saison **`07-01` → `09-30`**.

### 4. Maintenance du catalogue
* **Version minimale requise de EEA** : déduite automatiquement de la constante `DAME_PWA_VERSION` du plugin `dame-pwa` (personnalisable via le filtre PHP `roi_min_required_eea_version`, repli `'1.0.0'`) et exposée par `GET /wp-json/roi/v1/devices/manifest`.
* **Forcer la resynchronisation complète du catalogue** : en cas d'incohérence détectée dans la base locale des appareils, ce bouton incrémente l'époque du catalogue (`catalog_epoch`) et purge l'historique différentiel afin d'imposer `full_reset_required: true` au prochain manifeste.


