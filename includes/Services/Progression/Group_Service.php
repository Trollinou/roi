<?php
/**
 * Trainer and Group Progression Service.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Progression;

use ROI\DTO\Device_Context_DTO;
use ROI\Services\Offline\Dame_Bridge_Service;
use WP_Post;
use WP_User;
use WP_User_Query;
use WP_Error;

/**
 * Class Group_Service
 * Handles business logic for group monitoring, students tracking, course assignments and reset.
 */
class Group_Service {

	/**
	 * Récupère la matrice de progression de tous les élèves suivis.
	 *
	 * @param array<string> $allowed_roles Roles allowed to be viewed in progress.
	 * @return array<int, array<string, mixed>>
	 */
	public function obtenir_progression_groupe( array $allowed_roles ): array {
		$cache_key = 'roi_group_prog_v' . self::get_cache_version() . '_' . md5( (string) wp_json_encode( $allowed_roles ) );
		$cached    = wp_cache_get( $cache_key, 'roi_chess' );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$query = new WP_User_Query(
			array(
				'role__in' => $allowed_roles,
				'orderby'  => 'display_name',
				'order'    => 'ASC',
			)
		);

		$users  = (array) $query->get_results();
		$groupe = array();

		// Pré-chargement des cours assignés (restreints) pour identifier les cours affectés par élève.
		$restricted_courses_query = get_posts(
			array(
				'post_type'      => 'roi_cours',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'   => '_roi_cours_audience_type',
						'value' => 'restricted',
					),
				),
			)
		);

		if ( ! empty( $restricted_courses_query ) ) {
			update_meta_cache( 'post', wp_list_pluck( $restricted_courses_query, 'ID' ) );
		}

		$restricted_courses = array();
		foreach ( $restricted_courses_query as $c_post ) {
			$raw_groups  = get_post_meta( $c_post->ID, '_roi_cours_target_groups', true );
			$c_groups    = ( is_string( $raw_groups ) && '' !== $raw_groups ) ? ( json_decode( $raw_groups, true ) ? json_decode( $raw_groups, true ) : array() ) : array();
			$raw_members = get_post_meta( $c_post->ID, '_roi_cours_target_members', true );
			$c_members   = ( is_string( $raw_members ) && '' !== $raw_members ) ? ( json_decode( $raw_members, true ) ? json_decode( $raw_members, true ) : array() ) : array();

			$restricted_courses[] = array(
				'id'      => (int) $c_post->ID,
				'groups'  => array_values( array_map( 'intval', (array) $c_groups ) ),
				'members' => array_values( array_map( 'intval', (array) $c_members ) ),
			);
		}

		if ( ! empty( $users ) ) {
			update_meta_cache( 'user', wp_list_pluck( $users, 'ID' ) );
		}

		// Première passe : collecter uniquement les clés d'adhérents (member_*) et les IDs issus de roi_progression.
		$user_prog_keys   = array();
		$all_adherent_ids = array();
		$bridge           = new Dame_Bridge_Service();

		foreach ( $users as $user ) {
			if ( ! ( $user instanceof WP_User ) ) {
				continue;
			}
			$user_meta = get_user_meta( $user->ID );
			if ( ! is_array( $user_meta ) ) {
				continue;
			}

			$progression_keys = array();
			$has_member_keys  = false;
			$has_bare_default = false;

			foreach ( $user_meta as $key => $val ) {
				$key_str = (string) $key;
				if ( str_starts_with( $key_str, '_roi_element_valide_member_' ) ) {
					$adh_id = Progression_Service::extract_member_id_from_meta_key( $key_str );
					if ( $adh_id > 0 ) {
						$has_member_keys    = true;
						$progression_keys[] = $key_str;
						$all_adherent_ids[] = $adh_id;
					}
				} elseif ( '_roi_element_valide' === $key_str ) {
					$has_bare_default = true;
				}
			}

			// Fallback historique uniquement si l'utilisateur a _roi_element_valide sans clé member_* et qu'il est lié à un adhérent.
			if ( ! $has_member_keys && $has_bare_default ) {
				$direct_adh_id = $bridge->get_direct_member_id_for_user( (int) $user->ID, false );
				if ( $direct_adh_id > 0 ) {
					$progression_keys[] = '_roi_element_valide_member_' . $direct_adh_id;
					$all_adherent_ids[] = $direct_adh_id;
				}
			}

			if ( ! empty( $progression_keys ) ) {
				$user_prog_keys[ $user->ID ] = array_values( array_unique( $progression_keys ) );
			}
		}

		global $wpdb;
		$prog_table = $wpdb->prefix . 'roi_progression';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_member_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT member_id FROM %i WHERE validated_at IS NOT NULL',
				$prog_table
			)
		);
		if ( is_array( $table_member_ids ) ) {
			foreach ( $table_member_ids as $tmid ) {
				$mid = (int) $tmid;
				if ( $mid > 0 ) {
					$all_adherent_ids[] = $mid;
				}
			}
		}

		// Pré-chargement groupé des posts adhérents, de leurs métadonnées et de leurs termes dame_group (élimine le N+1).
		$unique_adherent_ids = array_values( array_unique( $all_adherent_ids ) );
		if ( ! empty( $unique_adherent_ids ) ) {
			_prime_post_caches( $unique_adherent_ids, true, true );
		}

		$progression_service = new Progression_Service();
		$table_progress_map  = ! empty( $unique_adherent_ids )
			? $progression_service->obtenir_progression_membres_batch( $unique_adherent_ids )
			: array();
		$seen_member_ids     = array();

		foreach ( $users as $user ) {
			if ( ! ( $user instanceof WP_User ) || empty( $user_prog_keys[ $user->ID ] ) ) {
				continue;
			}

			$progression_keys = $user_prog_keys[ $user->ID ];

			foreach ( $progression_keys as $key ) {
				$key_member_id = Progression_Service::extract_member_id_from_meta_key( $key );
				if ( $key_member_id <= 0 || isset( $seen_member_ids[ $key_member_id ] ) ) {
					continue;
				}

				$adh_post = get_post( $key_member_id );
				if ( ! $adh_post instanceof WP_Post || 'adherent' !== $adh_post->post_type ) {
					continue;
				}

				$seen_member_ids[ $key_member_id ] = true;
				$groupe[]                          = $this->build_member_group_entry(
					$key_member_id,
					$user->ID . '__' . $key,
					$table_progress_map[ $key_member_id ] ?? array(
						'elements_valides'   => array(),
						'details'            => array(),
						'reset_watermark_at' => null,
					),
					$restricted_courses,
					array(
						'id'           => (int) $user->ID,
						'display_name' => (string) $user->display_name,
					)
				);
			}
		}

		// Ajouter les adhérents présents dans roi_progression sans clé usermeta associée (ex: sync EEA ou lien direct).
		foreach ( $unique_adherent_ids as $mid ) {
			if ( isset( $seen_member_ids[ $mid ] ) ) {
				continue;
			}
			$adh_post = get_post( $mid );
			if ( ! $adh_post instanceof WP_Post || 'adherent' !== $adh_post->post_type ) {
				continue;
			}
			$seen_member_ids[ $mid ] = true;
			$groupe[]                = $this->build_member_group_entry(
				$mid,
				'member_' . $mid,
				$table_progress_map[ $mid ] ?? array(
					'elements_valides'   => array(),
					'details'            => array(),
					'reset_watermark_at' => null,
				),
				$restricted_courses,
				null
			);
		}

		wp_cache_set( $cache_key, $groupe, 'roi_chess', 300 );

		return $groupe;
	}

	/**
	 * Builds a normalized group progression row for a DAME adherent.
	 *
	 * @param int                                  $adherent_id        DAME adherent post ID.
	 * @param string                               $row_id             Composite row identifier.
	 * @param array{
	 *     elements_valides: list<int>,
	 *     details: array<int, array{date: string, time_spent: ?int, attempts: ?int, source: string}>,
	 *     reset_watermark_at: ?string
	 * }                                           $prog_data          Member progression data.
	 * @param array<int, array{id: int, groups: list<int>, members: list<int>}> $restricted_courses Restricted course metadata.
	 * @param array{id: int, display_name: string}|null $parent_user   Optional linked WP user summary.
	 * @return array<string, mixed>
	 */
	private function build_member_group_entry(
		int $adherent_id,
		string $row_id,
		array $prog_data,
		array $restricted_courses,
		?array $parent_user
	): array {
		$adh_post   = get_post( $adherent_id );
		$first_name = (string) get_post_meta( $adherent_id, '_dame_first_name', true );
		$adh_prenom = '' !== $first_name ? $first_name : (string) get_post_meta( $adherent_id, '_dame_prenom', true );
		$last_name  = (string) get_post_meta( $adherent_id, '_dame_last_name', true );
		$birth_name = (string) get_post_meta( $adherent_id, '_dame_birth_name', true );
		$adh_nom    = '' !== $last_name ? $last_name : ( '' !== $birth_name ? $birth_name : (string) get_post_meta( $adherent_id, '_dame_nom', true ) );

		$nom          = ! empty( $adh_nom ) ? $adh_nom : '';
		$prenom       = ! empty( $adh_prenom ) ? $adh_prenom : '';
		$display_name = trim( $prenom . ' ' . $nom );

		if ( '' === $display_name && $adh_post instanceof WP_Post ) {
			$display_name = (string) $adh_post->post_title;
			$prenom       = $display_name;
		}
		if ( '' === $nom && '' === $prenom ) {
			$prenom = $display_name;
		}

		$student_groups      = array();
		$assigned_course_ids = array();

		if ( taxonomy_exists( 'dame_group' ) ) {
			$terms = get_the_terms( $adherent_id, 'dame_group' );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				foreach ( $terms as $t ) {
					if ( $t instanceof \WP_Term ) {
						$student_groups[] = array(
							'id'   => (int) $t->term_id,
							'name' => html_entity_decode( (string) $t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
							'slug' => (string) $t->slug,
						);
					}
				}
			}
		}

		$group_ids = array_column( $student_groups, 'id' );
		foreach ( $restricted_courses as $rc ) {
			if ( in_array( $adherent_id, $rc['members'], true ) || ! empty( array_intersect( $group_ids, $rc['groups'] ) ) ) {
				$assigned_course_ids[] = $rc['id'];
			}
		}

		return array(
			'id'                  => $row_id,
			'display_id'          => $adherent_id,
			'identity_type'       => 'member',
			'parent_user'         => $parent_user,
			'nom'                 => $nom,
			'prenom'              => $prenom,
			'display_name'        => $display_name,
			'groups'              => $student_groups,
			'assigned_course_ids' => $assigned_course_ids,
			'elements_valides'    => array_values( array_unique( $prog_data['elements_valides'] ) ),
			'details'             => (object) $prog_data['details'],
		);
	}

	/**
	 * Réinitialise la progression d'un élève pour un cours ou un élément.
	 *
	 * @param int      $student_id WordPress User ID.
	 * @param string   $meta_key   Progression meta key.
	 * @param int|null $course_id  Course ID.
	 * @param int|null $element_id Element ID.
	 * @return bool True if reset performed.
	 */
	public function reset_progression_cours(
		int $student_id,
		string $meta_key,
		?int $course_id = null,
		?int $element_id = null
	): bool {
		$playlist_ids = array();

		if ( null !== $element_id && $element_id > 0 ) {
			$playlist_ids[] = $element_id;
		} elseif ( null !== $course_id && $course_id > 0 ) {
			$playlist_meta = get_post_meta( $course_id, '_roi_cours_playlist', true );
			if ( is_string( $playlist_meta ) && '' !== $playlist_meta ) {
				$decoded = json_decode( $playlist_meta, true );
				if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
					foreach ( $decoded as $item ) {
						if ( isset( $item['id'] ) ) {
							$playlist_ids[] = (int) $item['id'];
						}
					}
				}
			}
		}

		if ( empty( $playlist_ids ) ) {
			return false;
		}

		$member_id   = Progression_Service::extract_member_id_from_meta_key( $meta_key );
		$reset_table = false;
		if ( $member_id > 0 ) {
			$reset_table = ( new Progression_Service() )->reset_member_elements( $member_id, $playlist_ids );
		}

		$deleted_any = false;
		if ( $student_id > 0 ) {
			$meta_entries = get_user_meta( $student_id, $meta_key, false );
			if ( is_array( $meta_entries ) ) {
				foreach ( $meta_entries as $entry ) {
					if ( is_array( $entry ) && isset( $entry['element_id'] ) ) {
						$elem_id = (int) $entry['element_id'];
						if ( in_array( $elem_id, $playlist_ids, true ) ) {
							delete_user_meta( $student_id, $meta_key, $entry );
							$deleted_any = true;
						}
					}
				}
			}
		}

		if ( $deleted_any || $reset_table ) {
			self::flush_group_progression_cache();
		}

		return true;
	}

	/**
	 * Returns strictly GDPR-minimized profiles with merged progression and reset watermarks
	 * for an authenticated offline EEA device (GET /progression?scope=device).
	 *
	 * @param Device_Context_DTO $device Authenticated device context.
	 * @return list<array{
	 *     member_id: int,
	 *     nom: string,
	 *     prenom: string,
	 *     display_name: string,
	 *     groups: list<array{id: int, name: string, slug: string}>,
	 *     assigned_course_ids: list<int>,
	 *     elements_valides: list<int>,
	 *     reset_watermark_at: ?string,
	 *     avatar: ?array{piece: string, piece_color: string, piece_set: string, bg_color: string, updated_at: string}
	 * }>
	 */
	public function obtenir_profils_appareil( Device_Context_DTO $device ): array {
		$bridge     = new Dame_Bridge_Service();
		$groups_map = $bridge->get_active_members_groups_map( true );

		if ( $device->is_club() ) {
			$member_ids = array_map( 'intval', array_keys( $groups_map ) );
		} else {
			$linked_ids = $bridge->get_active_member_ids_for_individual(
				$device->activated_by_user_id,
				$device->activation_email
			);
			$member_ids = array();
			foreach ( $linked_ids as $lid ) {
				if ( isset( $groups_map[ $lid ] ) ) {
					$member_ids[] = $lid;
				}
			}
		}

		if ( empty( $member_ids ) ) {
			return array();
		}

		sort( $member_ids, SORT_NUMERIC );
		_prime_post_caches( $member_ids, true, false );

		$restricted_courses_query = get_posts(
			array(
				'post_type'      => 'roi_cours',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'   => '_roi_cours_audience_type',
						'value' => 'restricted',
					),
				),
			)
		);

		if ( ! empty( $restricted_courses_query ) ) {
			update_meta_cache( 'post', wp_list_pluck( $restricted_courses_query, 'ID' ) );
		}

		$restricted_courses = array();
		foreach ( $restricted_courses_query as $c_post ) {
			if ( ! $c_post instanceof WP_Post ) {
				continue;
			}
			$raw_groups  = get_post_meta( $c_post->ID, '_roi_cours_target_groups', true );
			$c_groups    = ( is_string( $raw_groups ) && '' !== $raw_groups ) ? json_decode( $raw_groups, true ) : array();
			$raw_members = get_post_meta( $c_post->ID, '_roi_cours_target_members', true );
			$c_members   = ( is_string( $raw_members ) && '' !== $raw_members ) ? json_decode( $raw_members, true ) : array();

			$restricted_courses[] = array(
				'id'      => (int) $c_post->ID,
				'groups'  => is_array( $c_groups ) ? array_map( 'intval', $c_groups ) : array(),
				'members' => is_array( $c_members ) ? array_map( 'intval', $c_members ) : array(),
			);
		}

		$progress_map = ( new Progression_Service() )->obtenir_progression_membres_batch( $member_ids );
		$avatars_map  = ( new Avatar_Service() )->get_avatars_batch( $member_ids );
		$profiles     = array();

		foreach ( $member_ids as $member_id ) {
			$adh_post   = get_post( $member_id );
			$first_name = (string) get_post_meta( $member_id, '_dame_first_name', true );
			$prenom     = '' !== $first_name ? $first_name : (string) get_post_meta( $member_id, '_dame_prenom', true );
			$last_name  = (string) get_post_meta( $member_id, '_dame_last_name', true );
			$birth_name = (string) get_post_meta( $member_id, '_dame_birth_name', true );
			$nom        = '' !== $last_name ? $last_name : ( '' !== $birth_name ? $birth_name : (string) get_post_meta( $member_id, '_dame_nom', true ) );

			$display_name = trim( $prenom . ' ' . $nom );
			if ( '' === $display_name && $adh_post instanceof WP_Post ) {
				$display_name = (string) $adh_post->post_title;
				$prenom       = $display_name;
			}

			$student_groups      = $groups_map[ $member_id ] ?? array();
			$group_ids           = array_column( $student_groups, 'id' );
			$assigned_course_ids = array();

			foreach ( $restricted_courses as $rc ) {
				if ( in_array( $member_id, $rc['members'], true ) || ! empty( array_intersect( $group_ids, $rc['groups'] ) ) ) {
					$assigned_course_ids[] = $rc['id'];
				}
			}

			$prog = $progress_map[ $member_id ] ?? array(
				'elements_valides'   => array(),
				'reset_watermark_at' => null,
			);

			// Strict GDPR projection: never expose email, phone, address, birth date, or legal rep.
			$profiles[] = array(
				'member_id'           => $member_id,
				'nom'                 => $nom,
				'prenom'              => $prenom,
				'display_name'        => $display_name,
				'groups'              => $student_groups,
				'assigned_course_ids' => $assigned_course_ids,
				'elements_valides'    => $prog['elements_valides'],
				'reset_watermark_at'  => $prog['reset_watermark_at'],
				'avatar'              => $avatars_map[ $member_id ] ?? null,
			);
		}

		return $profiles;
	}

	/**
	 * Roster service instance.
	 *
	 * @var Roster_Service|null
	 */
	private ?Roster_Service $roster_service = null;

	/**
	 * Get lazy-loaded Roster_Service instance.
	 *
	 * @return Roster_Service
	 */
	private function get_roster_service(): Roster_Service {
		if ( null === $this->roster_service ) {
			$this->roster_service = new Roster_Service();
		}
		return $this->roster_service;
	}

	/**
	 * Récupère les adhérents DAME non suivis.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function obtenir_candidats_eleves(): array {
		return $this->get_roster_service()->obtenir_candidats_eleves();
	}

	/**
	 * Ajoute un élève dans la liste de suivi.
	 *
	 * @param int $adherent_id Adhérent post ID.
	 * @return array<string, mixed>|WP_Error
	 */
	public function ajouter_eleve_suivi( int $adherent_id ): array|WP_Error {
		return $this->get_roster_service()->ajouter_eleve_suivi( $adherent_id );
	}

	/**
	 * Supprime le suivi d'un élève.
	 *
	 * @param int    $user_id  WordPress user ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public function retirer_eleve_suivi( int $user_id, string $meta_key ): void {
		$this->get_roster_service()->retirer_eleve_suivi( $user_id, $meta_key );
	}

	/**
	 * Assigne ou désassigne un cours à un adhérent.
	 *
	 * @param int    $adherent_id Adhérent ID.
	 * @param int    $cours_id    Cours ID.
	 * @param string $action      'assign' or 'unassign'.
	 * @return array<string, mixed>|WP_Error
	 */
	public function assigner_cours_eleve( int $adherent_id, int $cours_id, string $action = 'assign' ): array|WP_Error {
		return $this->get_roster_service()->assigner_cours_eleve( $adherent_id, $cours_id, $action );
	}

	/**
	 * Récupère les groupes dame_group actifs.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function obtenir_groupes_eleves(): array {
		return $this->get_roster_service()->obtenir_groupes_eleves();
	}

	/**
	 * Returns the current cache version for group progression.
	 *
	 * @return int
	 */
	public static function get_cache_version(): int {
		$ver = wp_cache_get( 'roi_group_prog_ver', 'roi_chess' );
		if ( false === $ver || ! is_numeric( $ver ) ) {
			$ver = 1;
			wp_cache_set( 'roi_group_prog_ver', $ver, 'roi_chess', 3600 );
		}
		return (int) $ver;
	}

	/**
	 * Invalidates the group progression cache deterministically.
	 *
	 * @return void
	 */
	public static function flush_group_progression_cache(): void {
		$ver = self::get_cache_version() + 1;
		wp_cache_set( 'roi_group_prog_ver', $ver, 'roi_chess', 3600 );
	}
}
