<?php
/**
 * Catalog manifest versioning and incremental delta service for EEA offline sync.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Offline;

use ROI\API\REST\Parcours_Controller;
use ROI\Services\Html_Processor;
use WP_Post;

/**
 * Class Catalog_Manifest_Service
 * Maintains roi_offline_catalog_meta (autoload => false) with a 20-snapshot ring buffer
 * and supports explicit full-reset epoch bumps for base recovery.
 */
class Catalog_Manifest_Service {

	/**
	 * Option name storing catalog metadata and snapshot history.
	 */
	public const OPTION_NAME = 'roi_offline_catalog_meta';

	/**
	 * Maximum number of historical catalog snapshots retained for incremental diffing.
	 */
	public const MAX_HISTORY_SNAPSHOTS = 20;

	/**
	 * Returns current catalog metadata, rebuilding lazily if absent or marked dirty.
	 *
	 * @return array{
	 *     catalog_epoch: int,
	 *     catalog_version: string,
	 *     updated_at: string,
	 *     courses_index: array<int, string>,
	 *     content_index: array<int, string>,
	 *     media_counts: array<int, int>,
	 *     payload_sizes: array<int, int>,
	 *     history: array<string, array{courses_index: array<int, string>, content_index: array<int, string>}>,
	 *     dirty: bool
	 * }
	 */
	public function get_catalog_meta(): array {
		$stored = get_option( self::OPTION_NAME, false );
		if (
			is_array( $stored )
			&& empty( $stored['dirty'] )
			&& ! empty( $stored['catalog_version'] )
			&& isset( $stored['courses_index'], $stored['content_index'] )
		) {
			return $this->normalize_meta( $stored );
		}

		$existing_epoch   = is_array( $stored ) && isset( $stored['catalog_epoch'] ) ? max( 1, (int) $stored['catalog_epoch'] ) : 1;
		$existing_history = is_array( $stored ) && isset( $stored['history'] ) && is_array( $stored['history'] ) ? $stored['history'] : array();

		return $this->rebuild_catalog_meta( $existing_epoch, $existing_history );
	}

	/**
	 * Returns the current catalog version hash.
	 *
	 * @return string
	 */
	public function get_catalog_version(): string {
		$meta = $this->get_catalog_meta();
		return $meta['catalog_version'];
	}

	/**
	 * Marks catalog metadata dirty so the next manifest/parcours read rebuilds it
	 * while preserving snapshot history for incremental deltas.
	 *
	 * @return void
	 */
	public function invalidate_catalog_meta(): void {
		$stored = get_option( self::OPTION_NAME, false );
		if ( ! is_array( $stored ) ) {
			return;
		}

		$stored['dirty'] = true;
		update_option( self::OPTION_NAME, $stored, false );
	}

	/**
	 * Forces a full catalog reset across all offline devices by incrementing catalog_epoch,
	 * clearing snapshot history, flushing parcours cache, and rebuilding metadata immediately.
	 *
	 * @return array{catalog_version: string, catalog_epoch: int, updated_at: string}
	 */
	public function force_full_reset(): array {
		$stored     = get_option( self::OPTION_NAME, false );
		$next_epoch = ( is_array( $stored ) && isset( $stored['catalog_epoch'] ) )
			? max( 1, (int) $stored['catalog_epoch'] ) + 1
			: 2;

		delete_transient( Parcours_Controller::CACHE_KEY );
		$rebuilt = $this->rebuild_catalog_meta( $next_epoch, array() );

		return array(
			'catalog_version' => $rebuilt['catalog_version'],
			'catalog_epoch'   => $rebuilt['catalog_epoch'],
			'updated_at'      => $rebuilt['updated_at'],
		);
	}

	/**
	 * Computes an incremental delta (or full_reset_required) from a client's since_catalog version.
	 *
	 * @param string|null $since_catalog Client's previously acknowledged catalog version.
	 * @return array{
	 *     full_reset_required: bool,
	 *     changed_course_ids: list<int>,
	 *     changed_content_ids: list<int>,
	 *     deleted_content_ids: list<int>,
	 *     media_urls_count: int,
	 *     estimated_payload_kb: int
	 * }
	 */
	public function compute_delta( ?string $since_catalog ): array {
		$meta             = $this->get_catalog_meta();
		$current_version  = $meta['catalog_version'];
		$courses_index    = $meta['courses_index'];
		$content_index    = $meta['content_index'];
		$media_counts     = $meta['media_counts'];
		$payload_sizes    = $meta['payload_sizes'];
		$since_normalized = null !== $since_catalog ? trim( $since_catalog ) : '';

		if ( '' !== $since_normalized && $since_normalized === $current_version ) {
			return array(
				'full_reset_required'  => false,
				'changed_course_ids'   => array(),
				'changed_content_ids'  => array(),
				'deleted_content_ids'  => array(),
				'media_urls_count'     => 0,
				'estimated_payload_kb' => 0,
			);
		}

		if ( '' === $since_normalized || ! isset( $meta['history'][ $since_normalized ] ) ) {
			$all_course_ids  = array_map( 'intval', array_keys( $courses_index ) );
			$all_content_ids = array_map( 'intval', array_keys( $content_index ) );
			sort( $all_course_ids, SORT_NUMERIC );
			sort( $all_content_ids, SORT_NUMERIC );

			return array(
				'full_reset_required'  => true,
				'changed_course_ids'   => $all_course_ids,
				'changed_content_ids'  => $all_content_ids,
				'deleted_content_ids'  => array(),
				'media_urls_count'     => $this->sum_for_ids( $media_counts, $all_content_ids ),
				'estimated_payload_kb' => $this->estimate_kb( $payload_sizes, $all_content_ids, count( $all_course_ids ) ),
			);
		}

		$previous         = $meta['history'][ $since_normalized ];
		$prev_courses     = $previous['courses_index'];
		$prev_contents    = $previous['content_index'];
		$changed_courses  = array();
		$changed_contents = array();
		$deleted_contents = array();

		foreach ( $courses_index as $course_id => $modified ) {
			$cid = (int) $course_id;
			if ( ! isset( $prev_courses[ $cid ] ) || $prev_courses[ $cid ] !== $modified ) {
				$changed_courses[] = $cid;
			}
		}

		// Also include courses whose removal happened since snapshot so clients refresh course list.
		foreach ( $prev_courses as $prev_course_id => $unused ) {
			$cid = (int) $prev_course_id;
			if ( ! isset( $courses_index[ $cid ] ) ) {
				$changed_courses[] = $cid;
			}
		}

		foreach ( $content_index as $content_id => $modified ) {
			$el_id = (int) $content_id;
			if ( ! isset( $prev_contents[ $el_id ] ) || $prev_contents[ $el_id ] !== $modified ) {
				$changed_contents[] = $el_id;
			}
		}

		foreach ( $prev_contents as $prev_content_id => $unused ) {
			$el_id = (int) $prev_content_id;
			if ( ! isset( $content_index[ $el_id ] ) ) {
				$deleted_contents[] = $el_id;
			}
		}

		$changed_courses  = array_values( array_unique( $changed_courses ) );
		$changed_contents = array_values( array_unique( $changed_contents ) );
		$deleted_contents = array_values( array_unique( $deleted_contents ) );

		sort( $changed_courses, SORT_NUMERIC );
		sort( $changed_contents, SORT_NUMERIC );
		sort( $deleted_contents, SORT_NUMERIC );

		return array(
			'full_reset_required'  => false,
			'changed_course_ids'   => $changed_courses,
			'changed_content_ids'  => $changed_contents,
			'deleted_content_ids'  => $deleted_contents,
			'media_urls_count'     => $this->sum_for_ids( $media_counts, $changed_contents ),
			'estimated_payload_kb' => $this->estimate_kb( $payload_sizes, $changed_contents, count( $changed_courses ) ),
		);
	}

	/**
	 * Scans published ROI courses and content posts, builds indexes & ring buffer, and stores with autoload=false.
	 *
	 * @param int                  $epoch            Catalog epoch.
	 * @param array<string, mixed> $existing_history Existing snapshot history.
	 * @return array{
	 *     catalog_epoch: int,
	 *     catalog_version: string,
	 *     updated_at: string,
	 *     courses_index: array<int, string>,
	 *     content_index: array<int, string>,
	 *     media_counts: array<int, int>,
	 *     payload_sizes: array<int, int>,
	 *     history: array<string, array{courses_index: array<int, string>, content_index: array<int, string>}>,
	 *     dirty: bool
	 * }
	 */
	private function rebuild_catalog_meta( int $epoch, array $existing_history ): array {
		$courses = get_posts(
			array(
				'post_type'      => 'roi_cours',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$contents = get_posts(
			array(
				'post_type'      => array( 'roi_lecon', 'roi_exercice', 'roi_video' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$courses_index = array();
		$content_index = array();
		$media_counts  = array();
		$payload_sizes = array();

		$course_ids = array();
		foreach ( $courses as $course ) {
			if ( $course instanceof WP_Post ) {
				$course_ids[] = (int) $course->ID;
			}
		}
		if ( ! empty( $course_ids ) ) {
			update_meta_cache( 'post', $course_ids );
		}

		foreach ( $courses as $course ) {
			if ( ! $course instanceof WP_Post ) {
				continue;
			}
			$cid                   = (int) $course->ID;
			$modified              = '' !== (string) $course->post_modified_gmt ? (string) $course->post_modified_gmt : (string) $course->post_modified;
			$audience_sig          = (string) get_post_meta( $cid, '_roi_cours_audience_type', true )
				. '|' . (string) get_post_meta( $cid, '_roi_cours_target_groups', true )
				. '|' . (string) get_post_meta( $cid, '_roi_cours_target_members', true )
				. '|' . (string) get_post_meta( $cid, '_roi_cours_playlist', true );
			$courses_index[ $cid ] = $modified . ':' . substr( hash( 'sha256', $audience_sig ), 0, 8 );
		}

		$content_ids = array();
		foreach ( $contents as $content ) {
			if ( $content instanceof WP_Post ) {
				$content_ids[] = (int) $content->ID;
			}
		}
		if ( ! empty( $content_ids ) ) {
			update_meta_cache( 'post', $content_ids );
		}

		$html_processor = new Html_Processor();
		foreach ( $contents as $content ) {
			if ( ! $content instanceof WP_Post ) {
				continue;
			}
			$el_id                   = (int) $content->ID;
			$modified                = '' !== (string) $content->post_modified_gmt ? (string) $content->post_modified_gmt : (string) $content->post_modified;
			$content_index[ $el_id ] = $modified;

			$html_bytes = strlen( (string) $content->post_content ) + strlen( (string) $content->post_title ) + 512;
			if ( 'roi_lecon' === $content->post_type ) {
				$urls                   = $html_processor->extract_media_urls( (string) $content->post_content );
				$media_counts[ $el_id ] = count( $urls );
				// Estimate average image transfer weight alongside HTML JSON payload.
				$html_bytes += count( $urls ) * 25600;
			} else {
				$media_counts[ $el_id ] = 0;
				$config_raw             = get_post_meta( $el_id, '_roi_exercice_config', true );
				if ( is_string( $config_raw ) ) {
					$html_bytes += strlen( $config_raw );
				}
			}

			$payload_sizes[ $el_id ] = $html_bytes;
		}

		$hash_source = wp_json_encode(
			array(
				'epoch'         => $epoch,
				'courses_index' => $courses_index,
				'content_index' => $content_index,
			)
		);
		$version     = substr( hash( 'sha256', false !== $hash_source ? $hash_source : (string) $epoch ), 0, 16 );

		$history = $this->normalize_history( $existing_history );
		unset( $history[ $version ] );
		$history[ $version ] = array(
			'courses_index' => $courses_index,
			'content_index' => $content_index,
		);

		$history_count = count( $history );
		while ( $history_count > self::MAX_HISTORY_SNAPSHOTS ) {
			array_shift( $history );
			--$history_count;
		}

		$meta = array(
			'catalog_epoch'   => $epoch,
			'catalog_version' => $version,
			'updated_at'      => gmdate( 'c' ),
			'courses_index'   => $courses_index,
			'content_index'   => $content_index,
			'media_counts'    => $media_counts,
			'payload_sizes'   => $payload_sizes,
			'history'         => $history,
			'dirty'           => false,
		);

		update_option( self::OPTION_NAME, $meta, false );

		return $meta;
	}

	/**
	 * Normalizes stored meta array types for PHPStan Level 8 safety.
	 *
	 * @param array<string, mixed> $stored Raw option data.
	 * @return array{
	 *     catalog_epoch: int,
	 *     catalog_version: string,
	 *     updated_at: string,
	 *     courses_index: array<int, string>,
	 *     content_index: array<int, string>,
	 *     media_counts: array<int, int>,
	 *     payload_sizes: array<int, int>,
	 *     history: array<string, array{courses_index: array<int, string>, content_index: array<int, string>}>,
	 *     dirty: bool
	 * }
	 */
	private function normalize_meta( array $stored ): array {
		return array(
			'catalog_epoch'   => isset( $stored['catalog_epoch'] ) ? max( 1, (int) $stored['catalog_epoch'] ) : 1,
			'catalog_version' => (string) ( $stored['catalog_version'] ?? '' ),
			'updated_at'      => (string) ( $stored['updated_at'] ?? gmdate( 'c' ) ),
			'courses_index'   => $this->normalize_string_map( $stored['courses_index'] ?? array() ),
			'content_index'   => $this->normalize_string_map( $stored['content_index'] ?? array() ),
			'media_counts'    => $this->normalize_int_map( $stored['media_counts'] ?? array() ),
			'payload_sizes'   => $this->normalize_int_map( $stored['payload_sizes'] ?? array() ),
			'history'         => $this->normalize_history( is_array( $stored['history'] ?? null ) ? $stored['history'] : array() ),
			'dirty'           => ! empty( $stored['dirty'] ),
		);
	}

	/**
	 * Normalizes snapshot history map.
	 *
	 * @param array<mixed, mixed> $raw Raw history array.
	 * @return array<string, array{courses_index: array<int, string>, content_index: array<int, string>}>
	 */
	private function normalize_history( array $raw ): array {
		$normalized = array();
		foreach ( $raw as $ver => $snap ) {
			if ( ! is_string( $ver ) || '' === $ver || ! is_array( $snap ) ) {
				continue;
			}
			$normalized[ $ver ] = array(
				'courses_index' => $this->normalize_string_map( $snap['courses_index'] ?? array() ),
				'content_index' => $this->normalize_string_map( $snap['content_index'] ?? array() ),
			);
		}
		return $normalized;
	}

	/**
	 * Normalizes an int-keyed string map.
	 *
	 * @param mixed $raw Raw map.
	 * @return array<int, string>
	 */
	private function normalize_string_map( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $k => $v ) {
			$out[ (int) $k ] = (string) $v;
		}
		return $out;
	}

	/**
	 * Normalizes an int-keyed int map.
	 *
	 * @param mixed $raw Raw map.
	 * @return array<int, int>
	 */
	private function normalize_int_map( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $k => $v ) {
			$out[ (int) $k ] = (int) $v;
		}
		return $out;
	}

	/**
	 * Sums integer map entries for the given IDs.
	 *
	 * @param array<int, int> $map Map keyed by ID.
	 * @param list<int>       $ids Target IDs.
	 * @return int
	 */
	private function sum_for_ids( array $map, array $ids ): int {
		$total = 0;
		foreach ( $ids as $id ) {
			$total += $map[ $id ] ?? 0;
		}
		return $total;
	}

	/**
	 * Estimates payload size in kilobytes for changed contents and courses.
	 *
	 * @param array<int, int> $payload_sizes Bytes map by content ID.
	 * @param list<int>       $content_ids   Changed content IDs.
	 * @param int             $course_count  Changed course count.
	 * @return int
	 */
	private function estimate_kb( array $payload_sizes, array $content_ids, int $course_count ): int {
		$bytes = $this->sum_for_ids( $payload_sizes, $content_ids ) + ( $course_count * 1024 );
		return $bytes > 0 ? (int) ceil( $bytes / 1024 ) : 0;
	}
}
