<?php
/**
 * Bridge service consuming DAME season and active adherent filters with safe fallbacks.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Offline;

use WP_Term;

/**
 * Class Dame_Bridge_Service
 * Queries DAME public filters defined in docs/spec-dame-offline-season-contract.md
 * and falls back gracefully to WordPress taxonomy/meta lookups when filters are absent.
 */
class Dame_Bridge_Service {

	/**
	 * Returns current season metadata and valid season term IDs.
	 *
	 * @return array{id: int, name: string, slug: string, valid_season_ids: list<int>}
	 */
	public function get_current_season_info(): array {
		$filtered = apply_filters( 'dame_current_season_info', null );
		if ( is_array( $filtered ) && isset( $filtered['id'], $filtered['name'], $filtered['slug'], $filtered['valid_season_ids'] ) ) {
			$valid_ids = array_values(
				array_unique(
					array_filter(
						array_map( 'intval', (array) $filtered['valid_season_ids'] ),
						static fn( int $id ): bool => $id > 0
					)
				)
			);
			return array(
				'id'               => (int) $filtered['id'],
				'name'             => (string) $filtered['name'],
				'slug'             => (string) $filtered['slug'],
				'valid_season_ids' => $valid_ids,
			);
		}

		$current_id = (int) get_option( 'dame_current_season_tag_id', 0 );
		$name       = '';
		$slug       = '';

		if ( $current_id > 0 && taxonomy_exists( 'dame_saison_adhesion' ) ) {
			$term = get_term( $current_id, 'dame_saison_adhesion' );
			if ( $term instanceof WP_Term ) {
				$name = (string) $term->name;
				$slug = (string) $term->slug;
			}
		}

		$valid_ids = $this->resolve_fallback_valid_season_ids( $current_id );

		return array(
			'id'               => $current_id,
			'name'             => $name,
			'slug'             => $slug,
			'valid_season_ids' => $valid_ids,
		);
	}

	/**
	 * Returns sorted unique post IDs of active published adherents for the current season(s).
	 *
	 * @param bool $include_overlap Whether to include the FFE overlap window (07-01 to 09-30).
	 * @return list<int>
	 */
	public function get_active_member_ids( bool $include_overlap = true ): array {
		$filtered = apply_filters( 'dame_active_member_ids', null, $include_overlap );
		if ( is_array( $filtered ) ) {
			$ids = array_values(
				array_unique(
					array_filter(
						array_map( 'intval', $filtered ),
						static fn( int $id ): bool => $id > 0
					)
				)
			);
			sort( $ids, SORT_NUMERIC );
			return $ids;
		}

		$season_ids = $this->get_target_season_ids( $include_overlap );
		if ( empty( $season_ids ) ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $season_ids ), '%d' ) );
		$cache_key    = 'roi_dame_active_ids_' . md5( implode( ',', $season_ids ) );
		$cached       = wp_cache_get( $cache_key, 'roi_chess' );
		if ( is_array( $cached ) ) {
			return array_values( array_map( 'intval', $cached ) );
		}

		$sql = "SELECT DISTINCT p.ID
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			WHERE p.post_type = 'adherent'
			AND p.post_status = 'publish'
			AND tt.taxonomy = 'dame_saison_adhesion'
			AND tt.term_id IN ({$placeholders})
			ORDER BY p.ID ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		$raw_ids = $wpdb->get_col( $wpdb->prepare( $sql, ...$season_ids ) );
		$ids     = is_array( $raw_ids )
			? array_values( array_unique( array_filter( array_map( 'intval', $raw_ids ), static fn( int $id ): bool => $id > 0 ) ) )
			: array();

		wp_cache_set( $cache_key, $ids, 'roi_chess', 300 );

		return $ids;
	}

	/**
	 * Returns a map of active member IDs to their minimized dame_group terms.
	 *
	 * @param bool $include_overlap Whether to include the FFE overlap window (07-01 to 09-30).
	 * @return array<int, list<array{id: int, name: string, slug: string}>>
	 */
	public function get_active_members_groups_map( bool $include_overlap = true ): array {
		$filtered = apply_filters( 'dame_active_members_with_groups', null, $include_overlap );
		if ( is_array( $filtered ) ) {
			$normalized = array();
			foreach ( $filtered as $member_id => $groups ) {
				$mid = (int) $member_id;
				if ( $mid <= 0 ) {
					continue;
				}
				$group_list = array();
				if ( is_array( $groups ) ) {
					foreach ( $groups as $group ) {
						if ( is_array( $group ) && isset( $group['id'], $group['name'], $group['slug'] ) ) {
							$group_list[] = array(
								'id'   => (int) $group['id'],
								'name' => html_entity_decode( (string) $group['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
								'slug' => (string) $group['slug'],
							);
						}
					}
				}
				$normalized[ $mid ] = $group_list;
			}
			return $normalized;
		}

		$member_ids = $this->get_active_member_ids( $include_overlap );
		if ( empty( $member_ids ) ) {
			return array();
		}

		_prime_post_caches( $member_ids, false, true );

		$has_group_tax = taxonomy_exists( 'dame_group' );
		$map           = array();

		foreach ( $member_ids as $member_id ) {
			$group_list = array();
			if ( $has_group_tax ) {
				$terms = get_the_terms( $member_id, 'dame_group' );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						if ( $term instanceof WP_Term ) {
							$group_list[] = array(
								'id'   => (int) $term->term_id,
								'name' => html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
								'slug' => (string) $term->slug,
							);
						}
					}
				}
			}
			$map[ $member_id ] = $group_list;
		}

		return $map;
	}

	/**
	 * Checks whether a specific adherent is active in the current season(s).
	 *
	 * @param int  $member_id       Adherent post ID.
	 * @param bool $include_overlap Whether to include the FFE overlap window (07-01 to 09-30).
	 * @return bool
	 */
	public function is_member_active( int $member_id, bool $include_overlap = true ): bool {
		if ( $member_id <= 0 ) {
			return false;
		}

		$filtered = apply_filters( 'dame_is_member_active', null, $member_id, $include_overlap );
		if ( is_bool( $filtered ) ) {
			return $filtered;
		}

		return in_array( $member_id, $this->get_active_member_ids( $include_overlap ), true );
	}

	/**
	 * Resolves the direct DAME adherent post ID linked to a WordPress user account
	 * (excluding legal-representative email links so parent accounts are not conflated with children).
	 *
	 * @param int  $user_id        WordPress user ID.
	 * @param bool $require_active Whether to restrict resolution to active adherents for the current season(s).
	 * @return int Positive adherent post ID when uniquely linked, or 0.
	 */
	public function get_direct_member_id_for_user( int $user_id, bool $require_active = true ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		$active_set = $require_active ? array_flip( $this->get_active_member_ids( true ) ) : array();
		$is_allowed = static fn( int $id ): bool => $id > 0 && ( ! $require_active || isset( $active_set[ $id ] ) );

		$direct_adh = (int) get_user_meta( $user_id, '_dame_adherent_id', true );
		if ( $is_allowed( $direct_adh ) ) {
			return $direct_adh;
		}

		$candidates = array_values(
			array_filter(
				$this->get_user_linked_adherent_posts( $user_id ),
				$is_allowed
			)
		);
		if ( 1 === count( $candidates ) ) {
			return $candidates[0];
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return 0;
		}

		$normalized_email = strtolower( trim( (string) $user->user_email ) );
		if ( '' === $normalized_email ) {
			return 0;
		}

		$email_matches = get_posts(
			array(
				'post_type'      => 'adherent',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'   => '_dame_email',
						'value' => $normalized_email,
					),
				),
			)
		);

		$email_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $email_matches ),
					$is_allowed
				)
			)
		);

		if ( empty( $email_ids ) ) {
			return 0;
		}

		if ( count( $email_ids ) > 1 ) {
			_prime_post_caches( $email_ids, true, false );
		} else {
			update_meta_cache( 'post', $email_ids );
		}

		// Exclude adherent posts where this email is also listed as a legal representative (children).
		$own_candidates = array();
		foreach ( $email_ids as $aid ) {
			$rep1 = strtolower( trim( (string) get_post_meta( $aid, '_dame_legal_rep_1_email', true ) ) );
			$rep2 = strtolower( trim( (string) get_post_meta( $aid, '_dame_legal_rep_2_email', true ) ) );
			if ( $rep1 !== $normalized_email && $rep2 !== $normalized_email ) {
				$own_candidates[] = $aid;
			}
		}

		if ( 1 === count( $own_candidates ) ) {
			return $own_candidates[0];
		}

		if ( empty( $own_candidates ) ) {
			return 0;
		}

		// Disambiguate by normalized full name (e.g. shared household email).
		return $this->match_adherent_by_user_name( $user, $own_candidates );
	}

	/**
	 * Disambiguates a pool of adherent post IDs matching a WP user's email by normalized name.
	 *
	 * @param \WP_User  $user         WordPress user.
	 * @param list<int> $adherent_ids Candidate adherent post IDs.
	 * @return int Unique matching adherent post ID or 0.
	 */
	private function match_adherent_by_user_name( \WP_User $user, array $adherent_ids ): int {
		$user_names = array();
		$full_name  = trim( (string) $user->first_name . ' ' . (string) $user->last_name );
		if ( '' !== $full_name ) {
			$user_names[] = $this->normalize_person_name( $full_name );
			$user_names[] = $this->normalize_person_name( trim( (string) $user->last_name . ' ' . (string) $user->first_name ) );
		}
		if ( '' !== trim( (string) $user->display_name ) ) {
			$user_names[] = $this->normalize_person_name( (string) $user->display_name );
		}
		$user_names = array_values( array_unique( array_filter( $user_names ) ) );

		if ( empty( $user_names ) ) {
			return 0;
		}

		$matched = array();
		foreach ( $adherent_ids as $aid ) {
			$first_name = (string) get_post_meta( $aid, '_dame_first_name', true );
			$prenom     = '' !== $first_name ? $first_name : (string) get_post_meta( $aid, '_dame_prenom', true );
			$last_name  = (string) get_post_meta( $aid, '_dame_last_name', true );
			$birth_name = (string) get_post_meta( $aid, '_dame_birth_name', true );
			$nom        = '' !== $last_name ? $last_name : ( '' !== $birth_name ? $birth_name : (string) get_post_meta( $aid, '_dame_nom', true ) );

			$adh_names = array();
			$adh_full  = trim( $prenom . ' ' . $nom );
			if ( '' !== $adh_full ) {
				$adh_names[] = $this->normalize_person_name( $adh_full );
			}
			$post = get_post( $aid );
			if ( $post instanceof \WP_Post && '' !== trim( (string) $post->post_title ) ) {
				$adh_names[] = $this->normalize_person_name( (string) $post->post_title );
			}

			if ( ! empty( array_intersect( $user_names, array_filter( $adh_names ) ) ) ) {
				$matched[] = $aid;
			}
		}

		return 1 === count( $matched ) ? $matched[0] : 0;
	}

	/**
	 * Normalizes a person's name (lowercase, accent-folded, single spaces) for comparison.
	 *
	 * @param string $name Raw name string.
	 * @return string Normalized name.
	 */
	private function normalize_person_name( string $name ): string {
		$clean = strtolower( remove_accents( trim( $name ) ) );
		return (string) preg_replace( '/\s+/', ' ', $clean );
	}

	/**
	 * Queries published adherent posts directly linked to a WordPress user ID.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return list<int>
	 */
	private function get_user_linked_adherent_posts( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$user_linked_posts = get_posts(
			array(
				'post_type'      => 'adherent',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'   => '_dame_wp_user_id',
						'value' => $user_id,
						'type'  => 'NUMERIC',
					),
					array(
						'key'   => '_dame_linked_wp_user',
						'value' => $user_id,
						'type'  => 'NUMERIC',
					),
					array(
						'key'   => '_dame_user_id',
						'value' => $user_id,
						'type'  => 'NUMERIC',
					),
				),
			)
		);

		return array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $user_linked_posts ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);
	}

	/**
	 * Resolves active adherent post IDs linked to an individual device's activator user/email.
	 *
	 * @param int    $activated_by_user_id WordPress user ID.
	 * @param string $activation_email     Normalized email address.
	 * @return list<int>
	 */
	public function get_active_member_ids_for_individual( int $activated_by_user_id, string $activation_email ): array {
		$candidate_ids = array();

		if ( $activated_by_user_id > 0 ) {
			$direct_adh = (int) get_user_meta( $activated_by_user_id, '_dame_adherent_id', true );
			if ( $direct_adh > 0 ) {
				$candidate_ids[] = $direct_adh;
			}

			foreach ( $this->get_user_linked_adherent_posts( $activated_by_user_id ) as $pid ) {
				$candidate_ids[] = $pid;
			}
		}

		$normalized_email = strtolower( trim( $activation_email ) );
		if ( '' !== $normalized_email ) {
			$email_linked_posts = get_posts(
				array(
					'post_type'      => 'adherent',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'     => array(
						'relation' => 'OR',
						array(
							'key'   => '_dame_email',
							'value' => $normalized_email,
						),
						array(
							'key'   => '_dame_legal_rep_1_email',
							'value' => $normalized_email,
						),
						array(
							'key'   => '_dame_legal_rep_2_email',
							'value' => $normalized_email,
						),
					),
				)
			);
			foreach ( $email_linked_posts as $pid ) {
				$candidate_ids[] = (int) $pid;
			}
		}

		$candidate_ids = array_values(
			array_unique(
				array_filter(
					$candidate_ids,
					static fn( int $id ): bool => $id > 0
				)
			)
		);

		if ( empty( $candidate_ids ) ) {
			return array();
		}

		$active_set = array_flip( $this->get_active_member_ids( true ) );
		$allowed    = array();

		foreach ( $candidate_ids as $candidate_id ) {
			if ( isset( $active_set[ $candidate_id ] ) ) {
				$allowed[] = $candidate_id;
			}
		}

		sort( $allowed, SORT_NUMERIC );

		return $allowed;
	}

	/**
	 * Resolves valid season IDs depending on whether overlap window is included.
	 *
	 * @param bool $include_overlap Whether to include overlap window (07-01 to 09-30).
	 * @return list<int>
	 */
	private function get_target_season_ids( bool $include_overlap ): array {
		$info = $this->get_current_season_info();
		if ( $include_overlap ) {
			return $info['valid_season_ids'];
		}

		return $info['id'] > 0 ? array( $info['id'] ) : array();
	}

	/**
	 * Fallback resolver for valid season IDs aligned on FFE 07-01 -> 09-30 overlap window.
	 *
	 * @param int $current_id Configured dame_current_season_tag_id option.
	 * @return list<int>
	 */
	private function resolve_fallback_valid_season_ids( int $current_id ): array {
		$md = (string) wp_date( 'm-d' );
		if ( $md >= '07-01' && $md <= '09-30' && taxonomy_exists( 'dame_saison_adhesion' ) ) {
			$year       = (int) wp_date( 'Y' );
			$season_ids = array();

			$term_prev = get_term_by( 'name', sprintf( 'Saison %d/%d', $year - 1, $year ), 'dame_saison_adhesion' );
			if ( $term_prev instanceof WP_Term ) {
				$season_ids[] = (int) $term_prev->term_id;
			}

			$term_curr = get_term_by( 'name', sprintf( 'Saison %d/%d', $year, $year + 1 ), 'dame_saison_adhesion' );
			if ( $term_curr instanceof WP_Term ) {
				$season_ids[] = (int) $term_curr->term_id;
			}

			if ( $current_id > 0 ) {
				$season_ids[] = $current_id;
			}

			if ( ! empty( $season_ids ) ) {
				return array_values( array_unique( $season_ids ) );
			}
		}

		return $current_id > 0 ? array( $current_id ) : array();
	}
}
