# Spécification Technique & TDD — Contrat Saison & Adhérents Actifs `DAME` pour `ROI` / `EEA`

> **Destinataire** : Équipe Backend / Plugin WordPress `DAME`  
> **Référence** : [spec-roi-offline-api.md](./spec-roi-offline-api.md) (Section 8.2 & Section 3.1)  
> **Stack cible** : WordPress 7.1, PHP 8.4 (`declare(strict_types=1);`), PHPStan Level 8, WPCS (`phpcs`), Object Cache (`wp_cache_*`), ZÉRO Composer en prod  
> **Périmètre** : Plugin `DAME` (`includes/Repositories/MemberRepository.php`, `includes/Core/Plugin.php`)

---

## 1. Contexte & Objectif

Dans le cadre de la PWA hors-ligne **EEA** (*École d'Échecs Autonome*), le plugin `ROI` expose des endpoints REST dédiés (`/wp-json/roi/v1/devices/manifest`, `/wp-json/roi/v1/progression?scope=device`, validation d'accès `Device_Auth_Service`). Pour fonctionner de manière fiable et conforme au RGPD sans embarquer les adhérents archivés des saisons précédentes, `ROI` doit pouvoir interroger `DAME` afin d'obtenir :

1. Les informations de la **saison courante** et des **saisons d'adhésion valides** (incluant la fenêtre de chevauchement **1er juillet → 30 septembre** déjà définie par `DAME\Services\Season_Service`).
2. La **liste des IDs d'`adherent` actifs** (`post_status = 'publish'`) sur les saisons valides, avec leurs **groupes `dame_group`** (`id`, `name`, `slug`), sans requêtes N+1.
3. La **vérification unitaire d'activité** d'un `member_id` (utilisée par `ROI` pour contrôler l'accès d'un poste `club` et détecter l'expiration `roi_subscription_expired` d'un appareil `individual`).

### Principe d'architecture : Zéro couplage de classes PHP
`ROI` ne possède aucune dépendance directe sur les classes `DAME\*` (son analyse statique PHPStan Level 8 s'exécute sans scanner le dépôt `dame`). Le contrat inter-plugin repose donc exclusivement sur **4 filtres WordPress publics** enregistrés par `DAME\Core\Plugin`.

---

## 2. Audit de l'Existant dans `DAME`

### 2.1. Déjà disponible (`DAME\Services\Season_Service`)
`includes/Services/Season_Service.php` implémente déjà toute la logique métier de saison :
- `Season_Service::get_current_season_id(): int` (lit l'option `dame_current_season_tag_id`)
- `Season_Service::get_current_season_term(): ?WP_Term` (taxonomie `dame_saison_adhesion`)
- `Season_Service::get_current_season_name(): string` (ex. `"Saison 2025/2026"`)
- `Season_Service::get_valid_membership_season_ids( ?DateTimeInterface $date = null ): array` (`array<int>`, gère automatiquement le chevauchement **1er juillet → 30 septembre** entre `N-1/N` et `N/N+1`)

### 2.2. Manquant (`DAME\Repositories\MemberRepository` & `DAME\Core\Plugin`)
`includes/Repositories/MemberRepository.php` ne fournit actuellement que :
- `find_by_ffe_id( string $ffe_id ): ?int`
- `count_active_members_by_season( int $season_term_id ): int` (simple compteur `int`, mono-saison, sans IDs ni groupes `dame_group`)
- `invalidate_member_cache( int $post_id ): void` (ne purge que `ffe_*` et `count_season_*`)

Il manque donc :
1. Les requêtes de lecture des IDs d'adhérents actifs multi-saisons et de leur mapping `dame_group`, mises en cache dans le groupe `dame_members`.
2. L'invalidation déterministe de ces caches sur toutes les mutations pertinentes.
3. L'exposition des 4 filtres WordPress publics dans `DAME\Core\Plugin`.

---

## 3. Contrat Public — Filtres WordPress Attendus

Chaque filtre est invoqué par `ROI` avec `null` comme valeur initiale.
- Si `DAME` est actif et implémente ce contrat, le filtre **doit toujours retourner une valeur typée non-`null`** (même si aucune saison n'est configurée ou si la liste est vide) afin que `ROI` distingue clairement une réponse métier vide d'un filtre non enregistré (`null` → repli natif côté `ROI`).

### 3.1. `dame_current_season_info`
```php
/**
 * @param array{id: int, name: string, slug: string, valid_season_ids: list<int>}|null $value Valeur initiale (null).
 * @return array{id: int, name: string, slug: string, valid_season_ids: list<int>}
 */
$season = apply_filters( 'dame_current_season_info', null );
```
- **Champs retournés** :
  - `id` (`int`) : `Season_Service::get_current_season_id()` (`0` si non configurée).
  - `name` (`string`) : `Season_Service::get_current_season_name()` (`''` si non configurée).
  - `slug` (`string`) : `$term->slug` (`''` si `$term === null`).
  - `valid_season_ids` (`list<int>`) : `Season_Service::get_valid_membership_season_ids()` (liste d'entiers positifs uniques, éventuellement `[]`).

### 3.2. `dame_active_member_ids`
```php
/**
 * @param list<int>|null $value           Valeur initiale (null).
 * @param bool           $include_overlap Inclure la fenêtre de chevauchement 1er juil. -> 30 sept. (défaut: true).
 * @return list<int>
 */
$member_ids = apply_filters( 'dame_active_member_ids', null, true );
```
- **Règles** :
  - Si `$include_overlap === true` : utilise `Season_Service::get_valid_membership_season_ids()`.
  - Si `$include_overlap === false` : utilise uniquement `[ Season_Service::get_current_season_id() ]` (si `> 0`, sinon `[]`).
  - Ne retourne que les `ID` distincts de posts `post_type = 'adherent'` et `post_status = 'publish'` rattachés à au moins un terme de la taxonomie `dame_saison_adhesion` présent dans les saisons résolues.
  - Tableau indexé (`list<int>`), trié par `ID ASC`, dédupliqué. Retourne `[]` si aucune saison valide.

### 3.3. `dame_active_members_with_groups`
```php
/**
 * @param array<int, list<array{id: int, name: string, slug: string}>>|null $value           Valeur initiale (null).
 * @param bool                                                              $include_overlap Défaut: true.
 * @return array<int, list<array{id: int, name: string, slug: string}>>
 */
$members_groups = apply_filters( 'dame_active_members_with_groups', null, true );
```
- **Règles** :
  - Les clés du tableau sont **exactement** les `member_id` (`int`) retournés par `dame_active_member_ids` (dans le même périmètre de saisons).
  - Un adhérent actif n'appartenant à aucun groupe `dame_group` **doit figurer** dans le tableau avec la valeur `array()`.
  - Chaque groupe est projeté strictement en `{ id: int, name: string, slug: string }` (trié par `name ASC` ou `term_id ASC`).
  - **Exigence RGPD & Performance** : aucune donnée personnelle (`email`, `téléphone`, `adresse`, `date de naissance`, `représentant légal`) ne doit apparaître dans cette structure ; le chargement des groupes doit s'effectuer **sans requêtes N+1** (`_prime_post_caches( $member_ids, false, true )` ou jointure SQL unique).

### 3.4. `dame_is_member_active`
```php
/**
 * @param bool|null $value           Valeur initiale (null).
 * @param int       $member_id       ID du post adherent.
 * @param bool      $include_overlap Défaut: true.
 * @return bool
 */
$is_active = apply_filters( 'dame_is_member_active', null, $member_id, true );
```
- **Règles** :
  - Retourne `false` immédiatement si `$member_id <= 0`.
  - Retourne `true` si et seulement si `$member_id` appartient à la liste des adhérents actifs résolue pour `$include_overlap` (réutilise le résultat mis en cache de `get_active_member_ids_by_seasons()`).

---

## 4. Spécification d'Implémentation Recommandée dans `DAME`

### 4.1. Enrichissement de `DAME\Repositories\MemberRepository`

Signatures cibles (`declare(strict_types=1);`, PHPStan Level 8) :

```php
/**
 * Returns active published adherent post IDs registered in any of the given seasons.
 *
 * @param array<int> $season_term_ids List of dame_saison_adhesion term IDs.
 * @return list<int> Sorted unique adherent post IDs.
 */
public function get_active_member_ids_by_seasons( array $season_term_ids ): array;

/**
 * Returns a map of active adherent post IDs to their dame_group terms.
 *
 * @param array<int> $season_term_ids List of dame_saison_adhesion term IDs.
 * @return array<int, list<array{id: int, name: string, slug: string}>>
 */
public function get_active_members_groups_map( array $season_term_ids ): array;

/**
 * Checks whether a specific adherent is active in any of the given seasons.
 *
 * @param int        $member_id       Adherent post ID.
 * @param array<int> $season_term_ids List of dame_saison_adhesion term IDs.
 * @return bool
 */
public function is_member_active_in_seasons( int $member_id, array $season_term_ids ): bool;

/**
 * Bumps the active-members cache version in the 'dame_members' object cache group.
 */
public static function bump_active_members_cache_version(): void;
```

#### Exigences SQL & Caching
- **Requête SQL** : `$wpdb->prepare()` obligatoire avec placeholders `%i` / `%d`, filtre explicite `tt.taxonomy = 'dame_saison_adhesion'` (important si un `term_id` était partagé), `p.post_type = 'adherent'`, `p.post_status = 'publish'`, `ORDER BY p.ID ASC`.
- **Clés Object Cache (groupe `'dame_members'`)** :
  - Utiliser un versionneur `active_members_cache_version` (entier stocké dans le groupe `'dame_members'`, défaut `1`).
  - Clé des IDs : `'active_ids_v' . $version . '_' . md5( implode( ',', $normalized_season_ids ) )` (TTL recommandé : `1800` s).
  - Clé du mapping groupes : `'active_groups_v' . $version . '_' . md5( implode( ',', $normalized_season_ids ) )` (TTL recommandé : `1800` s).
  - *Avantage* : `bump_active_members_cache_version()` invalide en O(1) toutes les combinaisons de saisons (mono-saison et chevauchement) sans devoir énumérer les clés.

### 4.2. Enregistrement & Invalidation dans `DAME\Core\Plugin`

1. **Enregistrer les 4 filtres publics** (priorité `10`) :
   - `add_filter( 'dame_current_season_info', ... )`
   - `add_filter( 'dame_active_member_ids', ..., 10, 2 )`
   - `add_filter( 'dame_active_members_with_groups', ..., 10, 2 )`
   - `add_filter( 'dame_is_member_active', ..., 10, 3 )`
2. **Invalidation déterministe du cache `dame_members`** sur tous les points de mutation :
   - `save_post_adherent` (hors autosave/révision) → `MemberRepository::invalidate_member_cache( $post_id )` + `MemberRepository::bump_active_members_cache_version()`
   - `deleted_post` / `transition_post_status` (lorsque `post_type === 'adherent'`) → `MemberRepository::invalidate_member_cache( $post_id )` + `MemberRepository::bump_active_members_cache_version()`
   - `set_object_terms` (lorsque `$taxonomy === 'dame_saison_adhesion' || $taxonomy === 'dame_group'`) → `MemberRepository::bump_active_members_cache_version()`
   - `edited_dame_group` / `delete_dame_group` → `MemberRepository::bump_active_members_cache_version()`
   - `update_option_dame_current_season_tag_id` → `MemberRepository::bump_active_members_cache_version()`

---

## 5. Plan TDD — Scénarios de Tests & Critères d'Acceptation

Les tests ci-dessous définissent le contrat exécutable à valider avant livraison à l'équipe `ROI`.

### T1 — Saison courante (`dame_current_season_info`)
- **T1.1 — Saison configurée hors chevauchement (ex. 2 décembre 2026)** :
  - *Given* : `dame_current_season_tag_id` pointe sur le terme `"Saison 2026/2027"` (`term_id = 42`, `slug = 'saison-2026-2027'`).
  - *When* : `apply_filters( 'dame_current_season_info', null )`.
  - *Then* : retourne `['id' => 42, 'name' => 'Saison 2026/2027', 'slug' => 'saison-2026-2027', 'valid_season_ids' => [42]]`.
- **T1.2 — Saison configurée en période de chevauchement (ex. 15 septembre 2026)** :
  - *Given* : termes `"Saison 2025/2026"` (`term_id = 41`) et `"Saison 2026/2027"` (`term_id = 42`, courant).
  - *When* : `apply_filters( 'dame_current_season_info', null )`.
  - *Then* : `valid_season_ids` contient `[41, 42]` (uniques).
- **T1.3 — Aucune saison configurée** :
  - *Given* : `dame_current_season_tag_id` est vide / `0`.
  - *When* : `apply_filters( 'dame_current_season_info', null )`.
  - *Then* : retourne `['id' => 0, 'name' => '', 'slug' => '', 'valid_season_ids' => []]` (jamais `null`).

### T2 — Liste des adhérents actifs (`dame_active_member_ids`)
- **T2.1 — Filtrage strict sur saison active** :
  - *Given* : Adhérent A (saison courante, `publish`), Adhérent B (saison N-2 uniquement, `publish`), Adhérent C (saison courante, `draft`), Adhérent D (saison courante, `trash`), Post E (`post_type = 'post'`, `publish`).
  - *When* : `apply_filters( 'dame_active_member_ids', null, true )` hors chevauchement.
  - *Then* : retourne exactement `[A]` (`list<int>`).
- **T2.2 — Chevauchement 1er juillet → 30 septembre (`$include_overlap`)** :
  - *Given* : Date entre 1er juil. et 30 sept. ; Adhérent A sur saison `N-1/N`, Adhérent B sur saison `N/N+1` (courante), Adhérent C sur les deux saisons, Adhérent D sur `N-2/N-1`.
  - *When* : `apply_filters( 'dame_active_member_ids', null, true )`.
  - *Then* : retourne `[A, B, C]` triés et sans doublon (D exclu).
  - *When* : `apply_filters( 'dame_active_member_ids', null, false )`.
  - *Then* : retourne `[B, C]` uniquement.
  - *Given* : Date au **1er octobre** (hors fenêtre de chevauchement FFE `07-01 → 09-30`) avec `$include_overlap = true`.
  - *Then* : retourne `[B, C]` uniquement (seule la saison courante `N/N+1` reste active).
- **T2.3 — Aucune saison valide** :
  - *When* : aucune saison configurée.
  - *Then* : retourne `[]` sans exécuter de requête SQL invalide (`IN ()` interdit).

### T3 — Adhérents actifs avec groupes (`dame_active_members_with_groups`)
- **T3.1 — Projection des groupes & adhérent sans groupe** :
  - *Given* : Adhérent A actif dans les groupes `['Débutants', 'Jeunes']`, Adhérent B actif sans aucun groupe `dame_group`, Adhérent C archivé dans le groupe `['Jeunes']`.
  - *When* : `apply_filters( 'dame_active_members_with_groups', null, true )`.
  - *Then* :
    - La clé `A` contient les 2 objets `{id: int, name: string, slug: string}`.
    - La clé `B` existe et vaut `[]`.
    - La clé `C` n'existe **pas**.
- **T3.2 — Absence de requêtes N+1** :
  - *Given* : 50 adhérents actifs répartis sur plusieurs groupes `dame_group`.
  - *When* : appel à `get_active_members_groups_map()` cache froid.
  - *Then* : nombre de requêtes SQL constant (`O(1)`, <= 3 requêtes), indépendant du nombre d'adhérents.

### T4 — Vérification unitaire (`dame_is_member_active`)
- **T4.1 — Cas nominaux et limites** :
  - Adhérent actif → `true`.
  - Adhérent archivé / `draft` / `trash` / ID inexistant / `0` / `-5` → `false`.
  - Adhérent de saison `N-1/N` en septembre : `true` si `$include_overlap = true`, `false` si `$include_overlap = false`.

### T5 — Cache Objet (`dame_members`) & Invalidation Déterministe
- **T5.1 — Cache hit** : un 2e appel identique à `get_active_member_ids_by_seasons()` ou `get_active_members_groups_map()` ne déclenche **aucune** requête SQL.
- **T5.2 — Mutation d'adhérent** : après ajout d'un nouvel adhérent actif ou passage en `trash`/`draft`, l'appel suivant retourne immédiatement la liste mise à jour.
- **T5.3 — Changement de taxonomie (`set_object_terms`)** : après ajout/retrait d'un terme `dame_saison_adhesion` ou `dame_group` sur un adhérent, le cache est invalidé et le mapping reflète immédiatement le changement.
- **T5.4 — Renommage / suppression de groupe (`edited_dame_group` / `delete_dame_group`)** : le nouveau `name`/`slug` apparaît immédiatement dans `dame_active_members_with_groups`.
- **T5.5 — Changement de saison courante (`update_option_dame_current_season_tag_id`)** : les listes d'adhérents actifs reflètent immédiatement la nouvelle saison.

### T6 — Conformité QA `DAME`
- `vendor/bin/phpstan analyze --debug --memory-limit=2G` : **0 erreur** (Level 8).
- `vendor/bin/phpcs` : **0 erreur** WPCS.
- Suite de tests unitaires/intégration `DAME` : **100 % vert**.

---

## 6. Consommation côté `ROI` (Information)

Côté `ROI`, le service `ROI\Services\Offline\Dame_Bridge_Service` consommera ces 4 filtres comme source principale :

```php
$season_info = apply_filters( 'dame_current_season_info', null );
$groups_map  = apply_filters( 'dame_active_members_with_groups', null, true );
$is_active   = apply_filters( 'dame_is_member_active', null, $member_id, true );
```

Si un filtre retourne `null` (version antérieure de `DAME` ou environnement isolé), `ROI` basculera automatiquement sur un repli natif lisant `dame_current_season_tag_id`, `dame_saison_adhesion` et `dame_group`. Dès que `DAME` exposera ces 4 filtres, `ROI` bénéficiera sans modification de la logique métier complète de chevauchement et du cache centralisé `dame_members`.
