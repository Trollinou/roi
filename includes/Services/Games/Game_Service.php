<?php
/**
 * Chess Games persistence & idempotency service.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Games;

use ROI\API\REST\Permissions_Helper;
use ROI\DTO\Device_Context_DTO;
use WP_Error;
use WP_Post;

/**
 * Class Game_Service
 * Encapsulates roi_partie creation, _roi_game_client_uuid deduplication, and offline batch uploads.
 */
class Game_Service {

	/**
	 * Finds an existing roi_partie post ID by _roi_game_client_uuid (and optional member_id).
	 *
	 * @param string $client_uuid Client-generated UUID v4.
	 * @param int    $member_id   DAME adherent post ID.
	 * @return int|null Existing post ID or null.
	 */
	public function find_existing_game_by_client_uuid( string $client_uuid, int $member_id = 0 ): ?int {
		$uuid = sanitize_text_field( trim( $client_uuid ) );
		if ( '' === $uuid ) {
			return null;
		}

		$meta_query = array(
			array(
				'key'   => '_roi_game_client_uuid',
				'value' => $uuid,
			),
		);

		if ( $member_id > 0 ) {
			$meta_query[] = array(
				'key'   => '_roi_member_id',
				'value' => $member_id,
				'type'  => 'NUMERIC',
			);
		}

		$found = get_posts(
			array(
				'post_type'      => 'roi_partie',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => $meta_query,
			)
		);

		if ( ! empty( $found ) ) {
			return (int) $found[0];
		}

		return null;
	}

	/**
	 * Records a single chess game with optional _roi_game_client_uuid idempotency.
	 *
	 * @param array<string, mixed>    $payload        Normalized game payload.
	 * @param Device_Context_DTO|null $device         Authenticated device context or null.
	 * @param int                     $author_user_id Author WP user ID.
	 * @param string                  $fallback_name  Fallback player name if member_id is 0.
	 * @return array{success: bool, id: int, message: string, status: 'accepted'|'duplicate_ignored'}|WP_Error
	 */
	public function record_single_game(
		array $payload,
		?Device_Context_DTO $device,
		int $author_user_id,
		string $fallback_name = ''
	): array|WP_Error {
		$member_id        = isset( $payload['member_id'] ) ? (int) $payload['member_id'] : 0;
		$difficulty_level = isset( $payload['difficulty_level'] ) ? max( 1, (int) $payload['difficulty_level'] ) : 1;
		$hints_count      = isset( $payload['hints_count'] ) ? max( 0, (int) $payload['hints_count'] ) : 0;
		$takebacks_count  = isset( $payload['takebacks_count'] ) ? max( 0, (int) $payload['takebacks_count'] ) : 0;
		$duration         = isset( $payload['duration'] ) ? max( 0, (int) $payload['duration'] ) : 0;
		$pgn              = isset( $payload['pgn'] ) ? sanitize_textarea_field( (string) $payload['pgn'] ) : '';
		$game_date_raw    = isset( $payload['game_date'] ) ? sanitize_text_field( (string) $payload['game_date'] ) : '';
		$client_uuid      = isset( $payload['client_uuid'] ) ? sanitize_text_field( trim( (string) $payload['client_uuid'] ) ) : '';

		if ( '' === trim( $pgn ) ) {
			return new WP_Error(
				'invalid_pgn',
				__( 'La notation PGN est requise.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$player_name = $fallback_name;

		if ( $member_id > 0 ) {
			$member = get_post( $member_id );
			if ( ! $member instanceof WP_Post || 'adherent' !== $member->post_type ) {
				return new WP_Error( 'member_not_found', __( 'Membre non trouvé.', 'roi' ), array( 'status' => 404 ) );
			}
			if ( ! Permissions_Helper::can_access_member_in_context( $member_id, $device ) ) {
				return new WP_Error( 'rest_forbidden', __( 'Accès refusé pour ce membre.', 'roi' ), array( 'status' => 403 ) );
			}
			$player_name = (string) $member->post_title;
		} elseif ( null !== $device || ! Permissions_Helper::is_trainer_or_admin() ) {
			return new WP_Error( 'invalid_member', __( 'ID de membre invalide.', 'roi' ), array( 'status' => 400 ) );
		}

		if ( '' !== $client_uuid ) {
			$existing_id = $this->find_existing_game_by_client_uuid( $client_uuid, $member_id );
			if ( null !== $existing_id ) {
				return array(
					'success' => true,
					'id'      => $existing_id,
					'message' => __( 'Partie déjà enregistrée.', 'roi' ),
					'status'  => 'duplicate_ignored',
				);
			}
		} else {
			// Legacy deduplication: compare PGN on the 5 most recent games for this member.
			$recent_game_ids = get_posts(
				array(
					'post_type'      => 'roi_partie',
					'posts_per_page' => 5,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'     => array(
						array(
							'key'   => '_roi_member_id',
							'value' => $member_id,
							'type'  => 'NUMERIC',
						),
					),
				)
			);

			if ( ! empty( $recent_game_ids ) ) {
				update_meta_cache( 'post', $recent_game_ids );
				foreach ( $recent_game_ids as $recent_id ) {
					$existing_pgn = (string) get_post_meta( (int) $recent_id, '_roi_pgn', true );
					if ( trim( $existing_pgn ) === trim( $pgn ) ) {
						return array(
							'success' => true,
							'id'      => (int) $recent_id,
							'message' => __( 'Partie déjà enregistrée.', 'roi' ),
							'status'  => 'duplicate_ignored',
						);
					}
				}
			}
		}

		$timestamp = ( '' !== $game_date_raw && false !== strtotime( $game_date_raw ) )
			? (int) strtotime( $game_date_raw )
			: time();

		$post_date     = (string) wp_date( 'Y-m-d H:i:s', $timestamp );
		$post_date_gmt = (string) gmdate( 'Y-m-d H:i:s', $timestamp );
		$date_str      = (string) wp_date( 'd/m/Y H:i', $timestamp );
		$post_title    = sprintf( 'Partie de %s - %s', $player_name, $date_str );

		$post_id = wp_insert_post(
			array(
				'post_type'     => 'roi_partie',
				'post_status'   => 'publish',
				'post_title'    => $post_title,
				'post_content'  => '',
				'post_author'   => $author_user_id,
				'post_date'     => $post_date,
				'post_date_gmt' => $post_date_gmt,
			),
			true
		);

		if ( is_wp_error( $post_id ) || 0 === $post_id ) {
			return new WP_Error( 'db_error', __( 'Erreur lors de l\'enregistrement en base de données.', 'roi' ), array( 'status' => 500 ) );
		}

		update_post_meta( $post_id, '_roi_member_id', $member_id );
		update_post_meta( $post_id, '_roi_difficulty_level', $difficulty_level );
		update_post_meta( $post_id, '_roi_hints_count', $hints_count );
		update_post_meta( $post_id, '_roi_takebacks_count', $takebacks_count );
		update_post_meta( $post_id, '_roi_pgn', $pgn );
		update_post_meta( $post_id, '_roi_game_duration', $duration );
		update_post_meta( $post_id, '_roi_game_date', $post_date );

		if ( '' !== $client_uuid ) {
			update_post_meta( $post_id, '_roi_game_client_uuid', $client_uuid );
		}

		return array(
			'success' => true,
			'id'      => $post_id,
			'message' => __( 'Partie enregistrée avec succès.', 'roi' ),
			'status'  => 'accepted',
		);
	}

	/**
	 * Records a batch of up to 50 offline chess games with per-item status & _roi_game_client_uuid dedup.
	 *
	 * @param array<int, array<string, mixed>> $games          List of OfflineGamePushItem payloads.
	 * @param Device_Context_DTO|null          $device         Authenticated device context or null.
	 * @param int                              $author_user_id Author WP user ID.
	 * @return list<array{client_uuid: string, status: 'accepted'|'duplicate_ignored'|'forbidden', id?: int}>
	 */
	public function record_batch_games(
		array $games,
		?Device_Context_DTO $device,
		int $author_user_id
	): array {
		$results = array();

		foreach ( $games as $item ) {
			$client_uuid = isset( $item['client_uuid'] ) ? sanitize_text_field( trim( (string) $item['client_uuid'] ) ) : '';
			$member_id   = isset( $item['member_id'] ) ? (int) $item['member_id'] : 0;

			if ( '' === $client_uuid || $member_id <= 0 || ! Permissions_Helper::can_access_member_in_context( $member_id, $device ) ) {
				$results[] = array(
					'client_uuid' => $client_uuid,
					'status'      => 'forbidden',
				);
				continue;
			}

			$outcome = $this->record_single_game(
				array(
					'client_uuid'      => $client_uuid,
					'member_id'        => $member_id,
					'difficulty_level' => $item['difficulty_level'] ?? 1,
					'hints_count'      => $item['hints_count'] ?? 0,
					'takebacks_count'  => $item['takebacks_count'] ?? 0,
					'duration'         => $item['duration'] ?? 0,
					'pgn'              => $item['pgn'] ?? '',
					'game_date'        => $item['played_at_client'] ?? '',
				),
				$device,
				$author_user_id
			);

			if ( is_wp_error( $outcome ) ) {
				$results[] = array(
					'client_uuid' => $client_uuid,
					'status'      => 'forbidden',
				);
				continue;
			}

			$results[] = array(
				'client_uuid' => $client_uuid,
				'status'      => $outcome['status'],
				'id'          => $outcome['id'],
			);
		}

		return $results;
	}
}
