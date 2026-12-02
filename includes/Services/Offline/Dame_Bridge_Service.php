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
							'value' => $activated_by_user_id,
							'type'  => 'NUMERIC',
						),
						array(
							'key'   => '_dame_linked_wp_user',
							'value' => $activated_by_user_id,
							'type'  => 'NUMERIC',
						),
						array(
							'key'   => '_dame_user_id',
							'value' => $activated_by_user_id,
							'type'  => 'NUMERIC',
						),
					),
				)
			);
			foreach ( $user_linked_posts as $pid ) {
				$candidate_ids[] = (int) $pid;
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
