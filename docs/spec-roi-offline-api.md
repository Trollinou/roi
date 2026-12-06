# Spécification Technique Backend — Évolutions API REST & Données du Plugin `ROI` pour `EEA`

> **Destinataire** : Équipe Backend / Plugin WordPress `ROI`  
> **Contexte & Architecture globale** : [design-learning-offline-pwa.md](./design-learning-offline-pwa.md)  
> **Stack cible** : WordPress 7.1, PHP 8.4 (`declare(strict_types=1);`), PHPStan Level 8, WPCS (`phpcs`), ZÉRO Composer en prod  
> **Périmètre** : `roi` (PHP + `src/types/api/`), coordination minimale avec `dame`

---

## 1. Objet, Périmètre & Principes Directeurs

La PWA autonome hors-ligne **EEA** (*École d'Échecs Autonome*, servie sous `https://mon_site/eea/`) s'appuie sur le backend WordPress `ROI` pour l'activation sécurisée des appareils (`club` ou `individual`), le contrôle des mises à jour via manifeste léger, le téléchargement incrémental du catalogue et la remontée par lots des progressions et parties jouées hors-ligne.

### Principes retenus
1. **Zéro breaking change pour `dame-pwa`** : tous les contrats REST existants sous `/wp-json/roi/v1/*` restent 100 % rétro-compatibles avec les appels temps réel actuels de `dame-pwa`.
2. **Réutilisation et enrichissement avant tout** : plutôt que de dupliquer des endpoints métier, les **4 contrôleurs existants** (`Parcours_Controller`, `Contenu_Controller`, `Progression_Controller`, `Games_Controller`) sont enrichis pour supporter le contexte appareil hors-ligne et le traitement par lots (*batch*).
3. **Un seul nouveau contrôleur REST** : `ROI\API\REST\Devices_Controller` sous `/wp-json/roi/v1/devices/*` (cycle de vie des Device Tokens, codes d'appairage et manifeste différentiel).
4. **Détachement de la progression vis-à-vis des comptes WordPress** : introduction d'une table dédiée `{$wpdb->prefix}roi_progression` indexée par `member_id` (adhérent CPT `DAME`), avec migration rétro-compatible depuis `wp_usermeta`, permettant de suivre un enfant au club **même s'il ne possède aucun compte WordPress**.
5. **Alignement strict des droits Club** : l'activation d'un poste `club`, la génération de codes d'appairage et la révocation d'appareils reposent sur `Permissions_Helper::is_trainer_or_admin()` (`administrator` et `entraineur` uniquement, en cohérence avec `/progression/reset` et `/progression/assigner-cours`).

---

## 2. Schéma SQL, Métadonnées & Migrations (`ROI\Core\Activator`)

### 2.1. Nouvelles Tables SQL (`dbDelta()`)

À exécuter dans `ROI\Core\Activator::activate()` (et lors des montées de version contrôlées via l'option `roi_db_version`, alignée sur `ROI_VERSION`, enregistrée avec `'autoload' => false`).

#### Table 1 : `{$wpdb->prefix}roi_offline_devices`
```sql
CREATE TABLE {$wpdb->prefix}roi_offline_devices (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    device_uuid CHAR(36) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    mode VARCHAR(20) NOT NULL DEFAULT 'individual',
    device_name VARCHAR(120) NOT NULL,
    activated_by_user_id BIGINT(20) UNSIGNED NOT NULL,
    activation_email VARCHAR(190) NULL DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    allow_final_flush TINYINT(1) NOT NULL DEFAULT 0,
    last_catalog_version VARCHAR(64) NULL DEFAULT NULL,
    last_sync_at DATETIME NULL DEFAULT NULL,
    revoked_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY uq_device_uuid (device_uuid),
    UNIQUE KEY uq_token_hash (token_hash),
    KEY idx_status_mode (status, mode),
    KEY idx_activated_by (activated_by_user_id)
) {$charset_collate};
```

#### Table 2 : `{$wpdb->prefix}roi_offline_pairing_codes`
```sql
CREATE TABLE {$wpdb->prefix}roi_offline_pairing_codes (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    code_hash CHAR(64) NOT NULL,
    created_by_user_id BIGINT(20) UNSIGNED NOT NULL,
    mode VARCHAR(20) NOT NULL DEFAULT 'club',
    suggested_name VARCHAR(120) NULL DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL DEFAULT NULL,
    used_by_device_uuid CHAR(36) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY uq_code_hash (code_hash),
    KEY idx_expires_used (expires_at, used_at)
) {$charset_collate};
```

#### Table 3 : `{$wpdb->prefix}roi_progression`
Détache la progression du `wp_users.ID` pour l'ancrer sur l'adhérent `DAME` (`member_id`), tout en supportant nativement l'idempotence (`client_event_uuid`) et les réinitialisations entraîneur (`reset_at`).

```sql
CREATE TABLE {$wpdb->prefix}roi_progression (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id BIGINT(20) UNSIGNED NOT NULL,
    element_id BIGINT(20) UNSIGNED NOT NULL,
    validated_at DATETIME NULL DEFAULT NULL,
    time_spent INT(10) UNSIGNED NOT NULL DEFAULT 0,
    attempts SMALLINT(5) UNSIGNED NOT NULL DEFAULT 1,
    source VARCHAR(30) NOT NULL DEFAULT 'online',
    client_event_uuid CHAR(36) NULL DEFAULT NULL,
    reset_at DATETIME NULL DEFAULT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY uq_member_element (member_id, element_id),
    KEY idx_member_validated (member_id, validated_at),
    KEY idx_client_event_uuid (client_event_uuid)
) {$charset_collate};
```

> **Convention d'état dans `roi_progression`** :
> - Un élément est considéré **validé** si et seulement si `validated_at IS NOT NULL` et (`reset_at IS NULL OR validated_at >= reset_at`).
> - Lors d'un `POST /roi/v1/progression/reset`, la ligne existante est conservée avec `validated_at = NULL` et `reset_at = <UTC now>` (ou insérée avec `validated_at = NULL, reset_at = <UTC now>` si un cours entier est réinitialisé), permettant d'arbitrer les synchronisations hors-ligne antérieures au reset.

### 2.2. Migration Rétro-Compatible (`wp_usermeta` -> `roi_progression`)
- **Migration idempotente à l'activation / tâche de migration (`Activator::migrate_usermeta_progression()`)** :
  - Parcourir les `wp_usermeta` dont `meta_key LIKE '_roi_element_valide_member_%'` et insérer les validations dans `roi_progression` (`INSERT IGNORE`) en extrayant `member_id` depuis le suffixe de la clé.
  - Parcourir également les entrées héritées `meta_key = '_roi_element_valide'` (utilisateurs WP connectés sans en-tête `X-Selected-Identity` préfixé `member_`) et les migrer vers `roi_progression` uniquement lorsque le compte WP possède un lien adhérent direct univoque résolu par `Dame_Bridge_Service::get_direct_member_id_for_user( $user_id, false )` (historique multi-saisons autorisé en migration) :
    1. Méta utilisateur `_dame_adherent_id`.
    2. Méta post unique `_dame_wp_user_id` / `_dame_linked_wp_user` / `_dame_user_id`.
    3. Repli sur `_dame_email === user_email`, en excluant strictement les fiches où cet email apparaît en représentant légal (`_dame_legal_rep_1_email`, `_dame_legal_rep_2_email`) et en désambiguïsant par le nom complet normalisé (sans accents) en cas d'email partagé au sein d'un foyer.
  - **Migration one-shot des identités virtuelles (`Progression_Service::migrate_legacy_virtual_usermeta()`, déclenchée une fois sur `init` via l'option `roi_virtual_progression_migrated_v1` avec `'autoload' => false`)** :
    - Migre les anciennes entrées `_roi_element_valide_wp_virtual`, `_roi_element_valide` et `_roi_element_valide_rep_*` vers `roi_progression` pour tout utilisateur disposant d'un adhérent direct résolu (`$require_active = false`), puis supprime les clés virtuelles/parentales migrées de `wp_usermeta`.
  - **Règle d'isolation & suivi entraîneur (`Group_Service::obtenir_progression_groupe()`)** :
    - Les comptes privilégiés sans fiche adhérent active fonctionnent en mode **accès libre sans écriture** (aucune ligne écrite ni en base SQL ni dans `wp_usermeta`), tandis que les représentants légaux non adhérents (`rep_*`) reçoivent HTTP `403` sur les endpoints Apprentissage (aucune fuite vers les profils des enfants).
    - Le tableau de suivi entraîneur exclut les lignes fantômes `(Admin)` / `(Parent)` et inclut automatiquement les adhérents dont la progression provient uniquement de `roi_progression` (sync `EEA`).
- **Bénéfice immédiat** : lorsqu'un enfant sans compte WordPress progresse sur un PC du club, ses données sont enregistrées sur son `member_id`. Le jour où ses parents créent un compte WordPress lié à son email, il retrouve automatiquement 100 % de sa progression dans `dame-pwa` et sur son appareil personnel `EEA`. De même, un compte WP préexistant (ex. administrateur également adhérent et représentant légal) retrouve son historique `_roi_element_valide` sans le mélanger avec celui de ses enfants.

### 2.3. Post Meta & Option de Catalogue
1. **Idempotence des parties (`_roi_game_client_uuid`)** :
   - Enregistrer `_roi_game_client_uuid` via `register_post_meta( 'roi_partie', '_roi_game_client_uuid', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'auth_callback' => ... ] )`.
2. **Versionnement global du catalogue (`roi_offline_catalog_meta`)** :
   - Enregistrer/mettre à jour avec **`'autoload' => false`** :
     ```php
     update_option(
         'roi_offline_catalog_meta',
         array(
             'catalog_version' => $hash, // ex. substr( hash( 'sha256', ... ), 0, 16 )
             'updated_at'      => gmdate( 'c' ),
             'content_index'   => array( /* element_id => modified_utc */ ),
             'courses_index'   => array( /* course_id  => modified_utc */ ),
         ),
         false
     );
     ```
   - `Parcours_Controller::delete_parcours_cache()` déclenche l'invalidation/recalcul paresseux de ce manifeste en parallèle de `wp_cache_delete(..., 'roi_chess')`.

---

## 3. Authentification Transverse (`X-ROI-Device-Token`) & Contrôle d'Accès

### 3.1. DTO & Service d'Authentification Appareil
- Créer `ROI\DTO\Device_Context_DTO` (`readonly class`) :
  - `device_uuid: string`
  - `mode: string` (`'club'` | `'individual'`)
  - `status: string` (`'active'` | `'revoked'` | `'expired'`)
  - `allow_final_flush: bool`
  - `activated_by_user_id: int`
  - `activation_email: string`
- Créer `ROI\Services\Offline\Device_Auth_Service` :
  - Lit l'en-tête `X-ROI-Device-Token` (et `X-ROI-Device-Id`, optionnel si omis mais rejeté en `403` si fourni et différent de `device_uuid`) de la `WP_REST_Request`.
  - Calcule `hash('sha256', $raw_token)` et interroge `{$wpdb->prefix}roi_offline_devices` via `$wpdb->prepare` (avec mise en cache courte dans `wp_cache_*` groupe `roi_chess`, invalidée immédiatement lors d'une révocation).
  - Vérifie l'état de l'appareil et les droits associés :
    - Si `status === 'revoked'` -> retourne `WP_Error( 'roi_device_revoked', ..., [ 'status' => 403, 'allow_final_flush' => false ] )`.
    - Si mode `'individual'` et que le compte activateur / l'adhésion associée n'est plus actif (fin de saison ou rôle apprentissage retiré) -> retourne `WP_Error( 'roi_subscription_expired', ..., [ 'status' => 403, 'allow_final_flush' => (bool) $row->allow_final_flush ] )`.
    - Cas spécifique du **final flush** : si `allow_final_flush === true` et que l'endpoint appelé est `POST /progression`, `POST /games` ou `POST /profiles/avatar`, autoriser uniquement cet ultime envoi avant que le client ne purge ses données.

### 3.2. Évolution de `ROI\API\REST\Permissions_Helper`

| Méthode | Comportement existant (conservé) | Comportement enrichi pour `EEA` |
| :--- | :--- | :--- |
| `check_apprentissage_access( ?WP_REST_Request $request = null )` | Vérifie `is_user_logged_in()` + rôle dans `get_allowed_roles()`. | Si l'utilisateur n'est pas connecté par session/JWT et que `X-ROI-Device-Token` est présent, délègue à `Device_Auth_Service::authenticate_request( $request )`. Retourne `true` si appareil actif (ou `WP_Error` `403` typé). |
| `check_entraineur_access()` | Vérifie rôle `administrator` ou `entraineur`. | **Refuse systématiquement** les requêtes authentifiées uniquement par `X-ROI-Device-Token` (un jeton d'appareil ne donne jamais accès aux actions d'administration/reset entraîneur). |
| `can_access_member_in_context( int $member_id, ?Device_Context_DTO $device )` | Vérifie `can_access_member( $member_id )` pour un `WP_User`. | - Si `$device->mode === 'club'` : vérifie que `$member_id` appartient aux adhérents actifs de la saison courante.<br>- Si `$device->mode === 'individual'` : vérifie que `$member_id` est rattaché à `$device->activation_email` (`_dame_email`, `_dame_legal_rep_1_email`, `_dame_legal_rep_2_email`) ou à `$device->activated_by_user_id` (`_dame_adherent_id`). |
| `is_privileged_role()` | — | Vérifie si l'utilisateur connecté possède un rôle de `PRIVILEGED_ROLES` (`['administrator', 'entraineur', 'staff', 'editor']`). |
| `is_free_access_privileged_user()` | — | Retourne `true` si `is_privileged_role()` et `Dame_Bridge_Service::get_direct_member_id_for_user( get_current_user_id(), true ) === 0` (compte encadrant/admin sans fiche adhérent active). |

---

## 4. Spécification des Enrichissements sur les Contrôleurs Existants

### 4.1. `Parcours_Controller` (`GET /wp-json/roi/v1/parcours`)
- **Permission** : `check_apprentissage_access( $request )`.
- **Nouveau paramètre optionnel** (`args`) :
  - `include_all_audiences` (`boolean`, défaut `false`) : ignoré (refusé silencieusement ou erreur `403`) si l'appelant n'est ni `is_trainer_or_admin()` ni un appareil en mode `club`.
- **Comportement enrichi** :
  - En mode `club` avec `include_all_audiences=1`, retourne **tous les cours publiés** (sans filtrer pour un seul adhérent), en incluant les champs déjà présents dans `get_raw_courses()` : `audience_type`, `target_groups`, `target_members`, `modified`, `playlist` (avec `id`, `titre`, `type`, `modified`). Cela permet au client `EEA` de calculer localement `coursAssignes` et `coursTroncCommun` lors du changement de profil enfant hors-ligne.
  - Ajoute l'en-tête HTTP de réponse `X-ROI-Catalog-Version: <hash>`.
  - En mode `individual` (sans `include_all_audiences`), si `X-Selected-Identity` est fourni ou résolu depuis les profils de l'email d'activation, réutilise le filtrage existant.
  - **En session WP (`null === $device`, `dame-pwa`)** :
    - Si `X-Selected-Identity` cible un `member_{id}` explicite : vérifie `can_access_member( $id )` puis `Dame_Bridge_Service::is_member_active( $id, true )` (retourne `403 adherent_inactive` si l'adhérent n'est pas actif sur la saison en cours).
    - Si `X-Selected-Identity` est absent, égal à `wp_virtual` ou préfixé `rep_` : résout `get_direct_member_id_for_user( $user_id, true )`. S'il vaut `0`, retourne le catalogue complet aux rôles privilégiés (`is_privileged_role()`, mode accès libre) et rejette les autres comptes en `403 adherent_required`.

### 4.2. `Contenu_Controller` (`GET /wp-json/roi/v1/contenu/{id}` et `GET /wp-json/roi/v1/contenu`)
- **Permission** : `check_apprentissage_access( $request )`.
- **Enrichissement de `GET /contenu/{id}`** :
  - Pour les leçons (`roi_lecon`), extrait et ajoute le champ `media_urls: string[]` dans la réponse JSON en utilisant **`ROI\Services\Html_Processor`** (`WP_HTML_Tag_Processor`, jamais de regex) sur `contenu_html` (balises `<img src>` et `<source src>`).
- **Nouvelle route batch sur le même contrôleur** : `GET /wp-json/roi/v1/contenu?ids=12,15,18`
  - **Validation déclarative `args`** :
    - `ids` (`string` ou `array<int>`, requis, `1` à `50` IDs entiers positifs uniques maximum par appel).
  - **Implémentation** : utilise `_prime_post_caches( $ids, true, true )` pour charger posts, métadonnées et termes en une seule passe sans requêtes N+1, puis réutilise un helper privé commun `build_contenu_payload( WP_Post $post ): array`.
  - **Réponse** : `{ items: ContenuResponse[], missing_ids: int[] }`.

### 4.3. `Progression_Controller` (`GET|POST /wp-json/roi/v1/progression` & `/reset`)

#### A. `GET /wp-json/roi/v1/progression`
- **Session WP (`null === $device`, via `resolve_session_progression_context()`)** :
  - Prend en compte `member_id` (query param) et `X-Selected-Identity`.
  - Tout `member_{id}` explicite doit passer `can_access_member()` et `is_member_active( $id, true )` (sinon `403 adherent_inactive`).
  - Les identités absentes, `wp_virtual` ou `rep_*` sont redirigées vers `get_direct_member_id_for_user( $user_id, true )` ; si aucun adhérent actif n'est résolu : retourne `200 []` pour `is_privileged_role()` (mode accès libre) et `403 adherent_required` sinon.
- **Nouveau paramètre optionnel `scope=device`** (uniquement lorsque l'authentification est de type `X-ROI-Device-Token`) :
  - Retourne `{ profiles: OfflineMinimizedProfile[] }` contenant tous les profils autorisés pour l'appareil (`club` : tous les adhérents actifs sur la saison / fenêtre FFE `07-01` → `09-30` ; `individual` : les adhérents actifs liés à `activation_email` / `activated_by_user_id`) au format strictement minimisé RGPD :
    - `member_id`, `nom`, `prenom`, `display_name`, `groups` (`[{ id, name, slug }]`), `assigned_course_ids`, `elements_valides`, `reset_watermark_at`, `avatar` (`ProfileAvatar | null`, stocké en post meta `_roi_member_avatar` sur le CPT `adherent`).
  - `Progression_Service::obtenir_progression_membres_batch()` fusionne `roi_progression` avec les entrées `wp_usermeta` éligibles (`_roi_element_valide_member_{id}`, `_roi_element_valide` et `_roi_element_valide_wp_virtual` à lien direct univoque) tout en respectant le watermark `reset_watermark_at` (`validated_at >= reset_at`).
  - **Exclusion RGPD stricte** : aucune adresse email, téléphone, adresse postale, date de naissance ni représentant légal n'est exposé sur cet endpoint.

#### B. `POST /wp-json/roi/v1/progression`
- **Comportement session WP (`null === $device`)** : accepte `{ student_id?, course_id?, element_id?, element_ids?, time_spent?, attempts? }` et applique exactement la même résolution `resolve_session_progression_context()` que le `GET` :
  - Pour tout adhérent actif résolu (explicite ou redirigé depuis `wp_virtual`/`rep_*`), persiste uniquement dans `roi_progression` (`_roi_element_valide_member_{id}`).
  - Pour un compte privilégié sans fiche adhérent active (mode accès libre), retourne HTTP `200` `{ success: true, validated_count: 0, persisted: false, free_access: true }` **sans aucune écriture** en base ni dans `wp_usermeta`.
  - Pour un adhérent inactif ou un représentant légal non adhérent (`rep_*`), rejette en HTTP `403` (`adherent_inactive` / `adherent_required`).
- **Nouveau paramètre optionnel `events`** (`array` de `1` à `200` objets, validation déclarative WP 7.1) :
  ```json
  {
    "events": [
      {
        "client_event_uuid": "550e8400-e29b-41d4-a716-446655440000",
        "member_id": 45,
        "element_id": 128,
        "time_spent": 42,
        "attempts": 2,
        "source": "club",
        "validated_at_client": "2026-12-02T14:12:00Z"
      }
    ]
  }
  ```
- **Règles de fusion côté serveur (`Progression_Service::enregistrer_batch`)** :
  1. Vérifier `can_access_member_in_context( $event['member_id'], $device )` pour chaque événement. Si interdit -> résultat `forbidden`.
  2. Vérifier si `client_event_uuid` existe déjà dans `roi_progression` -> si oui, retourner `duplicate_ignored` (idempotence totale).
  3. Vérifier si une ligne `(member_id, element_id)` possède `reset_at !== NULL` et `validated_at_client < reset_at` -> rejeter la ré-application et retourner `stale_after_reset` (le client dépile quand même son outbox).
  4. Sinon, appliquer l'union additive : si non encore validé, insérer/mettre à jour `validated_at`, `time_spent`, `attempts`, `source`, `client_event_uuid` ; si déjà validé, conserver la première `validated_at` et agréger si nécessaire `time_spent`/`attempts` sans erreur, puis retourner `accepted` (ou `duplicate_ignored`).
  5. Purger `Group_Service::flush_group_progression_cache()` une seule fois en fin de lot si au moins une ligne a changé.

#### C. `POST /wp-json/roi/v1/progression/reset`
- Met à jour `validated_at = NULL, reset_at = <UTC now>` dans `roi_progression` (ainsi que la purge correspondante dans `wp_usermeta` pour compatibilité transitoire) afin que `reset_watermark_at` soit immédiatement opposable aux synchronisations hors-ligne ultérieures.

### 4.4. `Games_Controller` (`POST /wp-json/roi/v1/games`)
- **Refactorisation interne** : extraire la logique d'enregistrement d'une partie hors du contrôleur vers `ROI\Services\Games\Game_Service`.
- **Permission `POST`** : `check_apprentissage_access( $request )` (permet l'upload-only avec `X-ROI-Device-Token`). *Note : `GET /games` reste réservé à une session utilisateur WP/JWT (`dame-pwa`), les postes hors-ligne ne téléchargent pas les anciennes parties.*
- **Nouveaux paramètres optionnels (`args`)** :
  - `client_uuid` (`string` UUID v4) sur une soumission unitaire : vérifié sur `_roi_game_client_uuid` pour `member_id` avant création du post `roi_partie`. Si déjà présent, retourner `200` avec `{ success: true, id: $existing_id, status: 'duplicate_ignored' }`.
  - `games` (`array` de `1` à `50` objets `OfflineGamePushItem`) pour l'envoi groupé depuis `EEA`. Chaque élément valide `can_access_member_in_context()`, dédoublonne via `_roi_game_client_uuid` et retourne `{ results: Array<{ client_uuid, status, id? }> }`.

### 4.5. `Profiles_Controller` (`GET|POST /wp-json/roi/v1/profiles/avatar`)
- **Authentification & Permissions** :
  - **`GET /profiles/avatar`** (mode PWA / JWT WordPress) : `check_avatar_read_permissions()` vérifie `is_user_logged_in()` uniquement (sans exiger `X-Selected-Identity` ni rôle apprentissage, afin de servir `SelectPersonPage.vue` et les représentants légaux `rep_*` sur `ProfilePage.vue` ; rejette les jetons d'appareil `X-ROI-Device-Token` en `401`). Retourne `{ "avatars": { "<member_id>": ProfileAvatar | null } }` pour tous les adhérents actifs liés à l'utilisateur (fiches propres + enfants associés, ou `{}` si aucun).
  - **`POST /profiles/avatar`** (double mode EEA + PWA) : `check_avatar_write_permissions( $request )` accepte soit `X-ROI-Device-Token` / `X-ROI-Device-Id` (éligible au *final flush* si `allow_final_flush === true` ; `403 roi_device_revoked` / `roi_subscription_expired` sinon), soit une session / JWT WordPress (`is_user_logged_in()`, incluant les représentants légaux sans `X-Selected-Identity`).
- **Paramètre `avatars` (`POST`)** (`array` de `1` à `200` objets `{ member_id, avatar }`, validation déclarative WP 7.1 via `Avatar_Service::validate_avatars_batch_param`) :
  - `piece` : `pawn | knight | bishop | rook | queen | king`
  - `piece_color` : `white | black`
  - `piece_set` : `cburnett | merida | alpha | cardinal | dubrovny | fantasy | firi | maestro | tatiana | staunty`
  - `bg_color` : `blue | emerald | amber | rose | violet | cyan | orange | indigo | teal | pink`
  - `updated_at` : chaîne ISO-8601 UTC normalisée (`YYYY-MM-DDTHH:mm:ss.sssZ`, précision microseconde pour l'arbitrage).
- **Règles serveur (`Avatar_Service::enregistrer_batch`)** : contrôle de périmètre par entrée via `Permissions_Helper::can_access_member_in_context()` (mode EEA) ou `Permissions_Helper::can_access_member()` + `is_member_active()` (mode JWT) — retourne `{ member_id, status: "forbidden" }` en HTTP `200` sans bloquer le lot ; comparaison LWW (*last-write-wins*) sur `updated_at` (`accepted` si absent, plus récent ou retry identique ; `ignored_older` si plus ancien) ; stockage JSON dans la post meta `_roi_member_avatar` (enregistrée sur `adherent` via `register_post_meta()` avec `show_in_rest => true`).

---

## 5. Spécification du Nouveau Contrôleur `Devices_Controller` (`/wp-json/roi/v1/devices/*`)

Enregistré dans `ROI\Core\Plugin` sur `rest_api_init` uniquement. Validation déclarative complète dans `args`.

| Route | Méthode | Permission | Détails & Réponse |
| :--- | :--- | :--- | :--- |
| `/devices/activate` | `POST` | `check_apprentissage_access()` (session WP/JWT **uniquement**, pas de Device Token) | Paramètres : `device_name` (string, requis), `requested_mode` (`'club'` \| `'individual'`, défaut `'individual'`). Si `'club'` demandé, vérifie `is_trainer_or_admin()` (sinon `403`). Génère `device_uuid` + `raw_token` (`roi_dt_` + 64 hex), stocke `hash('sha256', $raw_token)`, retourne `{ device_uuid, device_token, mode, allowed_member_ids }` (le token en clair n'est jamais redonné ensuite). |
| `/devices/pair` | `POST` | `__return_true` + **rate-limit strict par IP** (max 5 essais / 15 min via `get_transient`/`set_transient`) | Paramètres : `pairing_code` (8 caractères alphanumériques, requis), `device_name` (string, requis). Vérifie `code_hash`, `used_at IS NULL`, `expires_at > UTC now`. Marque consommé atomiquement (`UPDATE ... WHERE used_at IS NULL` + vérification `$wpdb->rows_affected === 1`), crée le device en mode `club` et retourne `{ device_uuid, device_token, mode: 'club' }`. |
| `/devices/manifest` | `GET` | `Device_Auth_Service` (`X-ROI-Device-Token`) | Paramètre optionnel : `since_catalog` (string). Réponse `< 5 Ko` : `{ device_status, allow_final_flush, mode, current_season, min_required_app_version, server_catalog_version, server_time_utc, delta: { full_reset_required, changed_course_ids, changed_content_ids, deleted_content_ids, media_urls_count, estimated_payload_kb } }`. Met à jour `last_sync_at` et `last_catalog_version` uniquement après confirmation côté client (ou paramètre `ack_catalog` / en-tête lors du pull final). |
| `/devices` | `GET` | `check_entraineur_access()` | Liste paginée des postes enregistrés (sans `token_hash`) pour l'écran admin WP. |
| `/devices/(?P<uuid>[a-f0-9-]+)` | `DELETE` | `check_entraineur_access()` | Révoque le poste (`status = 'revoked'`, `revoked_at = UTC now`, `allow_final_flush` optionnel), purge la clé cache appareil dans `roi_chess`. |
| `/devices/pairing-codes` | `POST` | `check_entraineur_access()` | Génère un code court à 8 caractères sans ambiguïté visuelle (`ABCDEFGHJKLMNPQRSTUVWXYZ23456789`), TTL `15` minutes, stocke uniquement `hash('sha256', $code)`, retourne `{ code, expires_at }`. |
| `/devices/catalog/force-reset` | `POST` | `check_entraineur_access()` | Incrémente `catalog_epoch`, purge le ring buffer des 20 snapshots dans `roi_offline_catalog_meta` et recalcule la version catalogue pour forcer `delta.full_reset_required = true` au prochain `/devices/manifest`. |

---

## 6. Interface d'Administration WordPress (`includes/Admin/Offline_Devices_Page.php`)

- **Chargement conditionnel** : instanciée uniquement sous `if ( is_admin() )`.
- **Contrôle d'accès** : visible et exécutable uniquement par `Permissions_Helper::is_trainer_or_admin()` (`manage_options` ou capacité dédiée des rôles `administrator` / `entraineur`) + vérification `check_admin_referer()` sur chaque action POST.
- **Fonctionnalités de la page** (`ROI > Appareils Hors-Ligne`) :
  1. **Carte « Partager & Installer EEA »** : affiche l'URL `home_url( '/' . trim( (string) apply_filters( 'dame_pwa_eea_slug', 'eea' ), '/' ) . '/' )` avec bouton *Copier*, accompagnée d'un **QR Code** généré localement (zéro appel API externe) prêt à imprimer pour la salle du club.
  2. **Générateur de code d'appairage Club** : champ optionnel `Nom suggéré du poste` (ex. `"PC Salle 2"`), bouton *Générer un code (15 min)* affichant le code en gros caractères.
  3. **Tableau des appareils activés** : colonnes *Nom*, *Mode* (`Club` / `Individuel`), *Activé par*, *Dernière synchro*, *Version catalogue*, *Statut*, et bouton *Révoquer* (avec case à cocher *Autoriser un dernier envoi de progression avant verrouillage* pour les fins de vie non critiques).
  4. **Réglage version minimale EEA** : champ `min_required_eea_version` stocké dans une option `'autoload' => false`.
- **Conformité UI** : **zéro CSS inline** (`<style>` ou `style="..."` interdits) ; styles compilés via SCSS dans `src/scss/` et échappement systématique (`esc_html`, `esc_attr`, `esc_url`).

---

## 7. Contrats TypeScript `roi-types` (`src/types/api/offline.ts`)

Créer `roi/src/types/api/offline.ts` (rigoureusement isolé de tout runtime DOM ou WordPress) et le réexporter depuis `roi/src/types/index.ts`.

```typescript
import type { ContenuResponse } from './contenu';
import type { PgnString } from '../chess';

export type OfflineDeviceMode = 'club' | 'individual';
export type OfflineDeviceStatus = 'active' | 'revoked' | 'expired';

export interface DeviceActivateRequest {
	device_name: string;
	requested_mode?: OfflineDeviceMode;
}

export interface DeviceActivateResponse {
	device_uuid: string;
	device_token: string;
	mode: OfflineDeviceMode;
	allowed_member_ids: number[];
}

export interface DevicePairRequest {
	pairing_code: string;
	device_name: string;
}

export interface DeviceManifestResponse {
	device_status: OfflineDeviceStatus;
	allow_final_flush: boolean;
	mode: OfflineDeviceMode;
	current_season: string;
	min_required_app_version: string;
	server_catalog_version: string;
	server_time_utc: string;
	delta: {
		full_reset_required: boolean;
		changed_course_ids: number[];
		changed_content_ids: number[];
		deleted_content_ids: number[];
		media_urls_count: number;
		estimated_payload_kb: number;
	};
}

export type ProfileAvatarPiece = 'pawn' | 'knight' | 'bishop' | 'rook' | 'queen' | 'king';
export type ProfileAvatarPieceColor = 'white' | 'black';
export type ProfileAvatarPieceSet =
	| 'cburnett'
	| 'merida'
	| 'alpha'
	| 'cardinal'
	| 'dubrovny'
	| 'fantasy'
	| 'firi'
	| 'maestro'
	| 'tatiana'
	| 'staunty';
export type ProfileAvatarBgColor =
	| 'blue'
	| 'emerald'
	| 'amber'
	| 'rose'
	| 'violet'
	| 'cyan'
	| 'orange'
	| 'indigo'
	| 'teal'
	| 'pink';

export interface ProfileAvatar {
	piece: ProfileAvatarPiece;
	piece_color: ProfileAvatarPieceColor;
	piece_set: ProfileAvatarPieceSet;
	bg_color: ProfileAvatarBgColor;
	updated_at: string; // ISO-8601 UTC
}

export interface OfflineMinimizedProfile {
	member_id: number;
	nom: string;
	prenom: string;
	display_name: string;
	groups: Array< { id: number; name: string; slug: string } >;
	assigned_course_ids: number[];
	elements_valides: number[];
	reset_watermark_at: string | null;
	avatar?: ProfileAvatar | null;
}

export interface OfflineAvatarPushItem {
	member_id: number;
	avatar: ProfileAvatar;
}

export interface OfflineAvatarPushRequest {
	avatars: OfflineAvatarPushItem[];
}

export type OfflineAvatarPushStatus = 'accepted' | 'ignored_older' | 'forbidden';

export interface OfflineAvatarBatchResponse {
	results: Array< {
		member_id: number;
		status: OfflineAvatarPushStatus;
	} >;
}

export interface ProfileAvatarsMapResponse {
	avatars: Record< string, ProfileAvatar | null >;
}

export interface OfflineProgressPushItem {
	client_event_uuid: string;
	member_id: number;
	element_id: number;
	time_spent?: number;
	attempts?: number;
	source?: 'club' | 'offline';
	validated_at_client: string; // ISO-8601 UTC
}

export interface OfflineProgressBatchResponse {
	results: Array< {
		client_event_uuid: string;
		status: 'accepted' | 'duplicate_ignored' | 'stale_after_reset' | 'forbidden';
	} >;
}

export interface OfflineGamePushItem {
	client_uuid: string;
	member_id: number;
	difficulty_level: number;
	hints_count: number;
	takebacks_count: number;
	duration: number;
	pgn: PgnString;
	played_at_client: string; // ISO-8601 UTC
}

export interface OfflineGamesBatchResponse {
	results: Array< {
		client_uuid: string;
		status: 'accepted' | 'duplicate_ignored' | 'forbidden';
		id?: number;
	} >;
}

export interface ContenuBatchResponse {
	items: Array< ContenuResponse & { media_urls?: string[] } >;
	missing_ids: number[];
}
```

---

## 8. Cartographie des Fichiers & Coordination avec `DAME`

### 8.1. Fichiers PHP / TS impactés dans `roi`

| Fichier | Action | Responsabilité |
| :--- | :--- | :--- |
| `includes/Core/Activator.php` | Modifier | Création `dbDelta` des 3 tables (`roi_offline_devices`, `roi_offline_pairing_codes`, `roi_progression`) + migration idempotente `usermeta`. |
| `includes/DTO/Device_Context_DTO.php` | Créer | DTO `readonly` représentant un appareil authentifié par Device Token. |
| `includes/Services/Offline/Device_Auth_Service.php` | Créer | Résolution/hachage `X-ROI-Device-Token`, cache `roi_chess`, révocation/expiration. |
| `includes/Services/Offline/Catalog_Manifest_Service.php` | Créer | Calcul du `catalog_version`, diff `since_catalog`, estimation poids & extraction `media_urls` via `Html_Processor`. |
| `includes/API/REST/Permissions_Helper.php` | Modifier | Support optionnel `X-ROI-Device-Token` dans `check_apprentissage_access()` + `can_access_member_in_context()`. |
| `includes/API/REST/Devices_Controller.php` | Créer | Endpoints `/devices/activate`, `/devices/pair`, `/devices/manifest`, gestion admin `/devices` & `/pairing-codes`. |
| `includes/API/REST/Parcours_Controller.php` | Modifier | Support Device Token, `include_all_audiences=1`, en-tête `X-ROI-Catalog-Version`, invalidation manifeste dans `delete_parcours_cache()`. |
| `includes/API/REST/Contenu_Controller.php` | Modifier | Support Device Token, `media_urls` via `Html_Processor`, endpoint batch `GET /contenu?ids=...`. |
| `includes/Services/Progression/Progression_Service.php` | Modifier | Persistance sur `roi_progression` (avec repli `wp_usermeta`), `enregistrer_batch()`, `reset_watermark_at`. |
| `includes/Services/Progression/Group_Service.php` | Modifier | Lecture unifiée depuis `roi_progression` + projection minimisée RGPD `scope=device` (incluant `avatar`). |
| `includes/Services/Progression/Avatar_Service.php` | Créer | Validation stricte des avatars, résolution LWW sur `updated_at` et persistance `_roi_member_avatar`. |
| `includes/API/REST/Profiles_Controller.php` | Créer | Endpoints `GET /profiles/avatar` (JWT) et `POST /profiles/avatar` (EEA Device Token + JWT). |
| `includes/API/REST/Progression_Controller.php` | Modifier | Support Device Token, `GET ?scope=device`, `POST` batch `events[]`, `reset_at` sur `/reset`. |
| `includes/Services/Games/Game_Service.php` | Créer | Service métier extrait de `Games_Controller` + dédoublonnage `_roi_game_client_uuid`. |
| `includes/API/REST/Games_Controller.php` | Modifier | Délégation vers `Game_Service`, support Device Token sur `POST`, `client_uuid` et batch `games[]`. |
| `includes/Admin/Offline_Devices_Page.php` | Créer | Page admin WP (QR Code `/eea/`, codes d'appairage, révocation, `min_required_eea_version`). |
| `src/types/api/offline.ts` & `src/types/index.ts` | Créer / Modifier | Contrats TypeScript partagés `roi-types`. |

### 8.2. Contrat minimal attendu du plugin parent `DAME`
L'équipe `ROI` s'appuiera sur les données `DAME` (CPT `adherent`, taxonomie `dame_group`, saison courante). Si `DAME` ne fournit pas encore de helper public dédié, convenir avec l'équipe `DAME` d'un filtre/helper léger retournant :
1. L'identifiant/libellé de la **saison courante** active.
2. La liste des IDs d'`adherent` **actifs sur la saison courante** (avec leurs groupes `dame_group`), afin d'éviter de télécharger dans `EEA` des adhérents archivés d'anciennes saisons.

---

## 9. Critères d'Acceptation & Plan de Tests `ROI`

### 9.1. Contrôles QA Obligatoires
Avant toute fusion sur la branche principale :
- `vendor/bin/phpstan analyze --debug --memory-limit=2G` (0 erreur au Level 8).
- `vendor/bin/phpcs` (0 erreur WPCS après éventuel `phpcbf`).
- `npm run typecheck` (`tsc --noEmit` sur `src/types/`).
- `npm test` (suite Vitest du dépôt `roi`).
- Vérification conjointe de `npm run type-check` dans `dame-pwa` après mise à jour de `roi-types`.

### 9.2. Scénarios de Tests PHPUnit à Couvrir
1. **Activation & Rôles** :
   - Un compte `membre` ne peut activer qu'un device `individual` (refus `403` s'il demande `club`).
   - Un compte `entraineur` ou `administrator` peut activer `club` ou `individual` et générer un code d'appairage.
   - Un rôle `staff` ou `editor` ne peut pas générer de code d'appairage ni révoquer un appareil (`403`).
2. **Code d'appairage & Rate-limiting** :
   - Un code d'appairage est strictement à usage unique (le 2e appel échoue en `400`/`403`) et expire après 15 min.
   - 6 tentatives erronées consécutives depuis la même IP déclenchent `429 Too Many Requests`.
3. **Isolation des Scopes & RGPD** :
   - Un Device Token `individual` ne peut ni lire ni écrire pour un `member_id` dont l'email n'est pas lié ; `GET /progression?scope=device` ne renvoie jamais d'email, téléphone, adresse ni date de naissance.
   - `POST /progression/reset` et `GET /games` refusent systématiquement les requêtes authentifiées par Device Token (`403`).
4. **Adhérent sans compte WordPress & Migration** :
   - Enregistrement et lecture de progression via `POST/GET /progression` pour un `member_id` sans `wp_user` associé.
   - Migration idempotente de `wp_usermeta` (`_roi_element_valide_member_{id}`) vers `roi_progression`.
5. **Idempotence Batch & Watermark Reset** :
   - Renvoi du même `client_event_uuid` -> `duplicate_ignored` sans double écriture.
   - Événement avec `validated_at_client < reset_at` -> `stale_after_reset` (la progression reste réinitialisée).
   - Renvoi d'une partie avec même `client_uuid` -> `duplicate_ignored`, un seul post `roi_partie` créé.
6. **Révocation & Final Flush** :
   - Un appareil révoqué (`allow_final_flush = 0`) reçoit `403 roi_device_revoked` sur `/manifest`, `/progression`, `/games`, `/profiles/avatar`, `/parcours` et `/contenu`.
   - Un appareil expiré avec `allow_final_flush = 1` peut effectuer un dernier `POST /progression` / `POST /games` / `POST /profiles/avatar` avant verrouillage.
7. **Avatars de Profils EEA & JWT (`OfflineProfileAvatarTest.php`)** :
   - `GET /progression?scope=device` expose `avatar: null` par défaut puis l'objet `ProfileAvatar` persisté.
   - `POST /profiles/avatar` valide les listes autorisées (`piece`, `piece_color`, `piece_set`, `bg_color`, ISO-8601 UTC), isole les membres hors périmètre en HTTP `200` (`status: 'forbidden'`), arbitre les écritures en LWW (`accepted` / `ignored_older`) et respecte l'authentification appareil + *final flush*.
   - `GET|POST /profiles/avatar` en mode JWT WordPress (incluant un représentant légal `subscriber` sans `X-Selected-Identity`, la sérialisation `{ "avatars": {} }` et la synchronisation croisée avec `GET /progression?scope=device`).
