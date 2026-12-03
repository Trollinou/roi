<?php
/**
 * Student Progression Service.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Progression;

use ROI\API\REST\Permissions_Helper;
use ROI\DTO\Device_Context_DTO;
use ROI\Services\Offline\Dame_Bridge_Service;
use WP_Post;

/**
 * Class Progression_Service
 * Handles business logic for student exercise and lesson progression.
 */
class Progression_Service {

	/**
	 * Extracts a DAME member_id from a progression meta key (_roi_element_valide_member_{id}).
	 *
	 * @param string $meta_key Progression meta key.
	 * @return int Positive member ID or 0.
	 */
	public static function extract_member_id_from_meta_key( string $meta_key ): int {
		if ( 1 === preg_match( '/^_roi_element_valide_member_(\d+)$/', $meta_key, $matches ) ) {
			return (int) $matches[1];
		}
		return 0;
	}

	/**
	 * Enregistre la progression d'un élève pour une liste d'éléments.
	 *
	 * @param int        $user_id       WordPress user ID (may be 0 for DAME member without WP account).
	 * @param string     $meta_key      User meta key for the student/identity.
	 * @param array<int> $elements_todo List of post IDs to validate.
	 * @param int        $time_spent    Time spent in seconds.
	 * @param int        $attempts      Attempt count.
	 * @param bool       $is_trainer    Whether the validation is triggered by a trainer.
	 * @return int Number of newly validated items.
	 */
	public function enregistrer(
		int $user_id,
		string $meta_key,
		array $elements_todo,
		int $time_spent = 0,
		int $attempts = 1,
		bool $is_trainer = false
	): int {
		$member_id = self::extract_member_id_from_meta_key( $meta_key );
		if ( $member_id > 0 ) {
			return $this->enregistrer_for_member_table(
				$member_id,
				$elements_todo,
				$time_spent,
				$attempts,
				$is_trainer ? 'club' : 'online'
			);
		}

		if ( $user_id <= 0 ) {
			return 0;
		}

		$meta_entries    = get_user_meta( $user_id, $meta_key, false );
		$already_val_map = array();

		if ( is_array( $meta_entries ) ) {
			foreach ( $meta_entries as $entry ) {
				if ( is_array( $entry ) && isset( $entry['element_id'] ) ) {
					$already_val_map[ (int) $entry['element_id'] ] = $entry;
				}
			}
		}

		$validated_count = 0;
		$modified        = false;

		if ( count( $elements_todo ) > 1 ) {
			_prime_post_caches( array_values( array_unique( $elements_todo ) ), false, false );
		}

		foreach ( $elements_todo as $elem_id ) {
			$post = get_post( $elem_id );
			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'roi_exercice', 'roi_lecon', 'roi_video' ), true ) ) {
				continue;
			}

			if ( ! isset( $already_val_map[ $elem_id ] ) ) {
				$data = array(
					'element_id' => $elem_id,
					'date'       => current_time( 'mysql' ),
					'time_spent' => max( 0, $time_spent ),
					'attempts'   => max( 1, $attempts ),
				);
				if ( $is_trainer ) {
					$data['source'] = 'club';
				}
				add_user_meta( $user_id, $meta_key, $data, false );
				$already_val_map[ $elem_id ] = $data;
				++$validated_count;
				$modified = true;
			} elseif ( ! $is_trainer && $time_spent > 0 ) {
				$old_entry = $already_val_map[ $elem_id ];
				if ( empty( $old_entry['time_spent'] ) ) {
					$updated_entry               = $old_entry;
					$updated_entry['time_spent'] = $time_spent;
					if ( $attempts > 0 ) {
						$updated_entry['attempts'] = $attempts;
					}
					update_user_meta( $user_id, $meta_key, $updated_entry, $old_entry );
					$already_val_map[ $elem_id ] = $updated_entry;
					$modified                    = true;
				}
			}
		}

		if ( $modified ) {
			Group_Service::flush_group_progression_cache();
		}

		return $validated_count;
	}

	/**
	 * Récupère les IDs d'éléments validés pour un utilisateur et une clé d'identité.
	 *
	 * @param int    $user_id  WordPress user ID.
	 * @param string $meta_key User meta key.
	 * @return list<int> List of validated element IDs.
	 */
	public function obtenir( int $user_id, string $meta_key ): array {
		$member_id = self::extract_member_id_from_meta_key( $meta_key );
		if ( $member_id > 0 ) {
			$batch      = $this->obtenir_progression_membres_batch( array( $member_id ) );
			$from_table = $batch[ $member_id ]['elements_valides'] ?? array();
			$reset_at   = $batch[ $member_id ]['reset_watermark_at'] ?? null;
			$reset_ts   = null !== $reset_at ? strtotime( $reset_at ) : false;

			$merged = $from_table;
			if ( $user_id > 0 ) {
				$meta_entries = get_user_meta( $user_id, $meta_key, false );
				if ( is_array( $meta_entries ) ) {
					foreach ( $meta_entries as $entry ) {
						if ( is_array( $entry ) && isset( $entry['element_id'] ) ) {
							$elem_id = (int) $entry['element_id'];
							if ( $elem_id <= 0 ) {
								continue;
							}
							if ( false !== $reset_ts ) {
								$entry_ts = isset( $entry['date'] ) ? strtotime( (string) $entry['date'] ) : false;
								if ( false !== $entry_ts && $entry_ts < $reset_ts ) {
									continue;
								}
							}
							$merged[] = $elem_id;
						}
					}
				}
			}

			return array_values( array_unique( $merged ) );
		}

		if ( $user_id <= 0 ) {
			return array();
		}

		$meta_entries = get_user_meta( $user_id, $meta_key, false );
		$elements     = array();

		if ( is_array( $meta_entries ) ) {
			foreach ( $meta_entries as $entry ) {
				if ( is_array( $entry ) && isset( $entry['element_id'] ) ) {
					$elem_id = (int) $entry['element_id'];
					if ( $elem_id > 0 ) {
						$elements[] = $elem_id;
					}
				}
			}
		}

		return array_values( array_unique( $elements ) );
	}

	/**
	 * Fetches validated element IDs for a DAME member directly from roi_progression.
	 *
	 * @param int $member_id DAME adherent post ID.
	 * @return list<int>
	 */
	public function obtenir_pour_membre( int $member_id ): array {
		if ( $member_id <= 0 ) {
			return array();
		}

		$batch = $this->obtenir_progression_membres_batch( array( $member_id ) );
		return $batch[ $member_id ]['elements_valides'] ?? array();
	}

	/**
	 * Batch-loads progression elements, details, and reset_watermark_at for a list of DAME members.
	 *
	 * @param list<int> $member_ids DAME adherent post IDs.
	 * @return array<int, array{
	 *     elements_valides: list<int>,
	 *     details: array<int, array{date: string, time_spent: ?int, attempts: ?int, source: string}>,
	 *     reset_watermark_at: ?string
	 * }>
	 */
	public function obtenir_progression_membres_batch( array $member_ids ): array {
		$clean_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $member_ids ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);

		if ( empty( $clean_ids ) ) {
			return array();
		}

		$result = array();
		foreach ( $clean_ids as $mid ) {
			$result[ $mid ] = array(
				'elements_valides'   => array(),
				'details'            => array(),
				'reset_watermark_at' => null,
			);
		}

		global $wpdb;
		$table        = $wpdb->prefix . 'roi_progression';
		$placeholders = implode( ',', array_fill( 0, count( $clean_ids ), '%d' ) );
		$sql          = "SELECT member_id, element_id, validated_at, time_spent, attempts, source, reset_at
			FROM %i
			WHERE member_id IN ({$placeholders})
			ORDER BY id ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $table, ...$clean_ids ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return $result;
		}

		$max_reset_ts = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$mid     = (int) ( $row['member_id'] ?? 0 );
			$elem_id = (int) ( $row['element_id'] ?? 0 );
			if ( $mid <= 0 || $elem_id <= 0 || ! isset( $result[ $mid ] ) ) {
				continue;
			}

			$validated_at = isset( $row['validated_at'] ) ? (string) $row['validated_at'] : '';
			$reset_at     = isset( $row['reset_at'] ) ? (string) $row['reset_at'] : '';

			if ( '' !== $reset_at ) {
				$rts = strtotime( $reset_at . ' UTC' );
				if ( false !== $rts && ( ! isset( $max_reset_ts[ $mid ] ) || $rts > $max_reset_ts[ $mid ] ) ) {
					$max_reset_ts[ $mid ] = $rts;
				}
			}

			$is_validated = ( '' !== $validated_at ) && ( '' === $reset_at || $validated_at >= $reset_at );
			if ( $is_validated ) {
				$result[ $mid ]['elements_valides'][]  = $elem_id;
				$result[ $mid ]['details'][ $elem_id ] = array(
					'date'       => $validated_at,
					'time_spent' => isset( $row['time_spent'] ) ? (int) $row['time_spent'] : null,
					'attempts'   => isset( $row['attempts'] ) ? (int) $row['attempts'] : null,
					'source'     => isset( $row['source'] ) ? (string) $row['source'] : '',
				);
			}
		}

		$this->merge_legacy_usermeta_into_batch( $result, $clean_ids, $max_reset_ts );

		foreach ( $result as $mid => $entry ) {
			$result[ $mid ]['elements_valides'] = array_values( array_unique( $entry['elements_valides'] ) );
			if ( isset( $max_reset_ts[ $mid ] ) ) {
				$result[ $mid ]['reset_watermark_at'] = gmdate( 'c', $max_reset_ts[ $mid ] );
			}
		}

		return $result;
	}

	/**
	 * Merges legacy wp_usermeta progression entries (_roi_element_valide_member_* and
	 * unambiguous direct-linked _roi_element_valide) into a batch result map.
	 *
	 * @param array<int, array{
	 *     elements_valides: list<int>,
	 *     details: array<int, array{date: string, time_spent: ?int, attempts: ?int, source: string}>,
	 *     reset_watermark_at: ?string
	 * }> $result Batch result map passed by reference.
	 * @param list<int>       $clean_ids    Sanitized positive member IDs.
	 * @param array<int, int> $max_reset_ts Map of member_id => max reset UTC timestamp.
	 * @return void
	 */
	private function merge_legacy_usermeta_into_batch( array &$result, array $clean_ids, array $max_reset_ts ): void {
		global $wpdb;

		$meta_keys = array_map(
			static fn( int $mid ): string => '_roi_element_valide_member_' . $mid,
			$clean_ids
		);
		$key_ph    = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );

		$sql_meta = "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ({$key_ph})";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$member_rows = $wpdb->get_results(
			$wpdb->prepare(
				$sql_meta, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				...$meta_keys
			)
		);

		if ( is_array( $member_rows ) ) {
			foreach ( $member_rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->meta_key, $row->meta_value ) ) {
					continue;
				}
				$mid = self::extract_member_id_from_meta_key( (string) $row->meta_key );
				if ( $mid > 0 && isset( $result[ $mid ] ) ) {
					$this->append_legacy_entry_to_member_result( $result[ $mid ], $row->meta_value, $max_reset_ts[ $mid ] ?? null );
				}
			}
		}

		// Also merge _roi_element_valide and legacy _roi_element_valide_wp_virtual for WP users directly linked to one of the requested adherents.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$default_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s)",
				'_roi_element_valide',
				'_roi_element_valide_wp_virtual'
			)
		);

		if ( is_array( $default_rows ) && ! empty( $default_rows ) ) {
			$bridge          = new Dame_Bridge_Service();
			$user_member_map = array();

			foreach ( $default_rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->user_id, $row->meta_value ) ) {
					continue;
				}
				$uid = (int) $row->user_id;
				if ( $uid <= 0 ) {
					continue;
				}
				if ( ! array_key_exists( $uid, $user_member_map ) ) {
					$user_member_map[ $uid ] = $bridge->get_direct_member_id_for_user( $uid, false );
				}
				$mid = $user_member_map[ $uid ];
				if ( $mid > 0 && isset( $result[ $mid ] ) ) {
					$this->append_legacy_entry_to_member_result( $result[ $mid ], $row->meta_value, $max_reset_ts[ $mid ] ?? null );
				}
			}
		}
	}

	/**
	 * Appends a single deserialized wp_usermeta entry into a member's batch result if valid and not stale.
	 *
	 * @param array{
	 *     elements_valides: list<int>,
	 *     details: array<int, array{date: string, time_spent: ?int, attempts: ?int, source: string}>,
	 *     reset_watermark_at: ?string
	 * } $member_result Member result entry passed by reference.
	 * @param mixed    $raw_meta_value Serialized or array usermeta value.
	 * @param int|null $reset_ts       Reset watermark timestamp or null.
	 * @return void
	 */
	private function append_legacy_entry_to_member_result( array &$member_result, mixed $raw_meta_value, ?int $reset_ts ): void {
		$entry = maybe_unserialize( $raw_meta_value );
		if ( ! is_array( $entry ) || ! isset( $entry['element_id'] ) ) {
			return;
		}

		$elem_id = (int) $entry['element_id'];
		if ( $elem_id <= 0 ) {
			return;
		}

		$raw_date = isset( $entry['date'] ) ? (string) $entry['date'] : '';
		if ( null !== $reset_ts && '' !== $raw_date ) {
			$entry_ts = strtotime( $raw_date );
			if ( false !== $entry_ts && $entry_ts < $reset_ts ) {
				return;
			}
		}

		if ( ! isset( $member_result['details'][ $elem_id ] ) ) {
			$member_result['elements_valides'][]  = $elem_id;
			$member_result['details'][ $elem_id ] = array(
				'date'       => $raw_date,
				'time_spent' => isset( $entry['time_spent'] ) ? (int) $entry['time_spent'] : null,
				'attempts'   => isset( $entry['attempts'] ) ? (int) $entry['attempts'] : null,
				'source'     => isset( $entry['source'] ) ? (string) $entry['source'] : 'online',
			);
		}
	}

	/**
	 * Processes an offline progression batch with idempotency (client_event_uuid)
	 * and reset watermark arbitration (stale_after_reset).
	 *
	 * @param array<int, array<string, mixed>> $events Batch of offline progression events (1..200).
	 * @param Device_Context_DTO|null          $device Authenticated device context, or null for WP session.
	 * @return list<array{client_event_uuid: string, status: 'accepted'|'duplicate_ignored'|'stale_after_reset'|'forbidden'}>
	 */
	public function enregistrer_batch( array $events, ?Device_Context_DTO $device ): array {
		global $wpdb;

		$table   = $wpdb->prefix . 'roi_progression';
		$results = array();
		$now_utc = gmdate( 'Y-m-d H:i:s' );

		$elem_ids = array();
		foreach ( $events as $ev ) {
			if ( isset( $ev['element_id'] ) && is_numeric( $ev['element_id'] ) ) {
				$elem_ids[] = (int) $ev['element_id'];
			}
		}
		if ( count( $elem_ids ) > 1 ) {
			_prime_post_caches( array_values( array_unique( $elem_ids ) ), false, false );
		}

		$modified_any = false;

		foreach ( $events as $event ) {
			$uuid       = isset( $event['client_event_uuid'] ) ? sanitize_text_field( (string) $event['client_event_uuid'] ) : '';
			$member_id  = isset( $event['member_id'] ) ? (int) $event['member_id'] : 0;
			$element_id = isset( $event['element_id'] ) ? (int) $event['element_id'] : 0;
			$time_spent = isset( $event['time_spent'] ) ? max( 0, (int) $event['time_spent'] ) : 0;
			$attempts   = isset( $event['attempts'] ) ? max( 1, (int) $event['attempts'] ) : 1;
			$raw_source = isset( $event['source'] ) ? sanitize_key( (string) $event['source'] ) : ( ( $device && $device->is_club() ) ? 'club' : 'offline' );
			$source     = in_array( $raw_source, array( 'club', 'offline', 'online' ), true ) ? $raw_source : 'offline';
			$client_iso = isset( $event['validated_at_client'] ) ? (string) $event['validated_at_client'] : '';

			if ( '' === $uuid || $member_id <= 0 || $element_id <= 0 || ! Permissions_Helper::can_access_member_in_context( $member_id, $device ) ) {
				$results[] = array(
					'client_event_uuid' => $uuid,
					'status'            => 'forbidden',
				);
				continue;
			}

			// 1. Idempotency check on client_event_uuid.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing_uuid_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE client_event_uuid = %s LIMIT 1',
					$table,
					$uuid
				)
			);
			if ( ! empty( $existing_uuid_id ) ) {
				$results[] = array(
					'client_event_uuid' => $uuid,
					'status'            => 'duplicate_ignored',
				);
				continue;
			}

			$client_ts  = '' !== $client_iso ? strtotime( $client_iso ) : false;
			$client_ts  = false !== $client_ts ? $client_ts : time();
			$client_sql = gmdate( 'Y-m-d H:i:s', $client_ts );

			// 2. Existing (member_id, element_id) row check.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing_row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, validated_at, time_spent, attempts, reset_at FROM %i WHERE member_id = %d AND element_id = %d LIMIT 1',
					$table,
					$member_id,
					$element_id
				),
				ARRAY_A
			);

			if ( is_array( $existing_row ) ) {
				$reset_at_str = isset( $existing_row['reset_at'] ) ? (string) $existing_row['reset_at'] : '';
				if ( '' !== $reset_at_str ) {
					$reset_ts = strtotime( $reset_at_str . ' UTC' );
					if ( false !== $reset_ts && $client_ts < $reset_ts ) {
						$results[] = array(
							'client_event_uuid' => $uuid,
							'status'            => 'stale_after_reset',
						);
						continue;
					}
				}

				$existing_validated_at = isset( $existing_row['validated_at'] ) ? (string) $existing_row['validated_at'] : '';
				$already_active        = ( '' !== $existing_validated_at ) && ( '' === $reset_at_str || $existing_validated_at >= $reset_at_str );

				if ( $already_active ) {
					$new_time_spent = max( 0, (int) ( $existing_row['time_spent'] ?? 0 ) ) + $time_spent;
					$new_attempts   = max( 1, (int) ( $existing_row['attempts'] ?? 1 ) ) + $attempts;

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						array(
							'time_spent' => $new_time_spent,
							'attempts'   => $new_attempts,
							'updated_at' => $now_utc,
						),
						array( 'id' => (int) $existing_row['id'] ),
						array( '%d', '%d', '%s' ),
						array( '%d' )
					);
				} else {
					// Re-validated after reset_at.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						array(
							'validated_at'      => $client_sql,
							'time_spent'        => $time_spent,
							'attempts'          => $attempts,
							'source'            => $source,
							'client_event_uuid' => $uuid,
							'updated_at'        => $now_utc,
						),
						array( 'id' => (int) $existing_row['id'] ),
						array( '%s', '%d', '%d', '%s', '%s', '%s' ),
						array( '%d' )
					);
				}

				$modified_any = true;
				$results[]    = array(
					'client_event_uuid' => $uuid,
					'status'            => 'accepted',
				);
				continue;
			}

			// 3. New row insert.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$table,
				array(
					'member_id'         => $member_id,
					'element_id'        => $element_id,
					'validated_at'      => $client_sql,
					'time_spent'        => $time_spent,
					'attempts'          => $attempts,
					'source'            => $source,
					'client_event_uuid' => $uuid,
					'reset_at'          => null,
					'updated_at'        => $now_utc,
				),
				array( '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
			);

			$modified_any = true;
			$results[]    = array(
				'client_event_uuid' => $uuid,
				'status'            => 'accepted',
			);
		}

		if ( $modified_any ) {
			Group_Service::flush_group_progression_cache();
		}

		return $results;
	}

	/**
	 * Marks a member's elements as reset in roi_progression with reset_at watermark.
	 *
	 * @param int        $member_id    DAME adherent post ID.
	 * @param array<int> $element_ids  Element post IDs to reset.
	 * @param string|null $reset_at_utc Optional UTC datetime string (Y-m-d H:i:s).
	 * @return bool True if at least one element was processed.
	 */
	public function reset_member_elements( int $member_id, array $element_ids, ?string $reset_at_utc = null ): bool {
		if ( $member_id <= 0 || empty( $element_ids ) ) {
			return false;
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'roi_progression';
		$now_utc = $reset_at_utc ?? gmdate( 'Y-m-d H:i:s' );
		$did_any = false;

		foreach ( $element_ids as $elem_id ) {
			$eid = (int) $elem_id;
			if ( $eid <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (member_id, element_id, validated_at, time_spent, attempts, source, client_event_uuid, reset_at, updated_at)
					VALUES (%d, %d, NULL, 0, 1, 'online', NULL, %s, %s)
					ON DUPLICATE KEY UPDATE validated_at = NULL, reset_at = VALUES(reset_at), updated_at = VALUES(updated_at)",
					$table,
					$member_id,
					$eid,
					$now_utc,
					$now_utc
				)
			);
			$did_any = true;
		}

		return $did_any;
	}

	/**
	 * Migrates legacy wp_usermeta entries (_roi_element_valide_wp_virtual, _roi_element_valide,
	 * and _roi_element_valide_rep_*) into {$wpdb->prefix}roi_progression for directly linked adherents.
	 *
	 * @return int Number of newly migrated progression rows.
	 */
	public function migrate_legacy_virtual_usermeta(): int {
		global $wpdb;

		$table    = $wpdb->prefix . 'roi_progression';
		$rep_like = $wpdb->esc_like( '_roi_element_valide_rep_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta}
				WHERE meta_key IN (%s, %s) OR meta_key LIKE %s",
				'_roi_element_valide_wp_virtual',
				'_roi_element_valide',
				$rep_like
			)
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return 0;
		}

		$bridge          = new Dame_Bridge_Service();
		$user_member_map = array();
		$keys_to_delete  = array();
		$migrated_count  = 0;
		$now_utc         = gmdate( 'Y-m-d H:i:s' );

		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->user_id, $row->meta_key, $row->meta_value ) ) {
				continue;
			}

			$uid      = (int) $row->user_id;
			$meta_key = (string) $row->meta_key;
			if ( $uid <= 0 || '' === $meta_key ) {
				continue;
			}

			if ( ! array_key_exists( $uid, $user_member_map ) ) {
				$user_member_map[ $uid ] = $bridge->get_direct_member_id_for_user( $uid, false );
			}

			$member_id = $user_member_map[ $uid ];
			if ( $member_id <= 0 ) {
				continue;
			}

			$entry = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $entry ) || ! isset( $entry['element_id'] ) ) {
				continue;
			}

			$elem_id = (int) $entry['element_id'];
			if ( $elem_id <= 0 ) {
				continue;
			}

			$post = get_post( $elem_id );
			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'roi_exercice', 'roi_lecon', 'roi_video' ), true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE member_id = %d AND element_id = %d LIMIT 1',
					$table,
					$member_id,
					$elem_id
				)
			);

			if ( empty( $existing_id ) ) {
				$raw_date     = isset( $entry['date'] ) ? (string) $entry['date'] : '';
				$parsed_ts    = '' !== $raw_date ? strtotime( $raw_date ) : false;
				$validated_at = false !== $parsed_ts ? gmdate( 'Y-m-d H:i:s', $parsed_ts ) : $now_utc;
				$time_spent   = isset( $entry['time_spent'] ) ? max( 0, (int) $entry['time_spent'] ) : 0;
				$attempts     = isset( $entry['attempts'] ) ? max( 1, (int) $entry['attempts'] ) : 1;
				$raw_source   = isset( $entry['source'] ) ? sanitize_key( (string) $entry['source'] ) : 'online';
				$source       = in_array( $raw_source, array( 'club', 'offline', 'online' ), true ) ? $raw_source : 'online';

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$table,
					array(
						'member_id'         => $member_id,
						'element_id'        => $elem_id,
						'validated_at'      => $validated_at,
						'time_spent'        => $time_spent,
						'attempts'          => $attempts,
						'source'            => $source,
						'client_event_uuid' => null,
						'reset_at'          => null,
						'updated_at'        => $now_utc,
					),
					array( '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
				);
				++$migrated_count;
			}

			if ( '_roi_element_valide_wp_virtual' === $meta_key || str_starts_with( $meta_key, '_roi_element_valide_rep_' ) ) {
				$keys_to_delete[ $uid . ':' . $meta_key ] = array(
					'user_id'  => $uid,
					'meta_key' => $meta_key,
				);
			}
		}

		foreach ( $keys_to_delete as $pair ) {
			delete_user_meta( $pair['user_id'], $pair['meta_key'] );
		}

		if ( $migrated_count > 0 || ! empty( $keys_to_delete ) ) {
			Group_Service::flush_group_progression_cache();
		}

		return $migrated_count;
	}

	/**
	 * Records element validations directly into {$wpdb->prefix}roi_progression for a DAME member.
	 *
	 * @param int        $member_id     DAME adherent post ID.
	 * @param array<int> $elements_todo Element IDs to validate.
	 * @param int        $time_spent    Time spent in seconds.
	 * @param int        $attempts      Attempt count.
	 * @param string     $source        Source label ('online', 'club', 'offline').
	 * @return int Number of newly validated items.
	 */
	private function enregistrer_for_member_table(
		int $member_id,
		array $elements_todo,
		int $time_spent,
		int $attempts,
		string $source
	): int {
		global $wpdb;
		$table = $wpdb->prefix . 'roi_progression';

		if ( count( $elements_todo ) > 1 ) {
			_prime_post_caches( array_values( array_unique( $elements_todo ) ), false, false );
		}

		$validated_count = 0;
		$modified        = false;
		$now_utc         = gmdate( 'Y-m-d H:i:s' );
		$safe_time       = max( 0, $time_spent );
		$safe_attempts   = max( 1, $attempts );

		foreach ( $elements_todo as $elem_id ) {
			$eid  = (int) $elem_id;
			$post = get_post( $eid );
			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'roi_exercice', 'roi_lecon', 'roi_video' ), true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, validated_at, time_spent, reset_at FROM %i WHERE member_id = %d AND element_id = %d LIMIT 1',
					$table,
					$member_id,
					$eid
				),
				ARRAY_A
			);

			if ( is_array( $existing ) ) {
				$v_at         = isset( $existing['validated_at'] ) ? (string) $existing['validated_at'] : '';
				$r_at         = isset( $existing['reset_at'] ) ? (string) $existing['reset_at'] : '';
				$is_validated = ( '' !== $v_at ) && ( '' === $r_at || $v_at >= $r_at );

				if ( ! $is_validated ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						array(
							'validated_at' => $now_utc,
							'time_spent'   => $safe_time,
							'attempts'     => $safe_attempts,
							'source'       => $source,
							'updated_at'   => $now_utc,
						),
						array( 'id' => (int) $existing['id'] ),
						array( '%s', '%d', '%d', '%s', '%s' ),
						array( '%d' )
					);
					++$validated_count;
					$modified = true;
				} elseif ( 'club' !== $source && $safe_time > 0 && empty( $existing['time_spent'] ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						array(
							'time_spent' => $safe_time,
							'attempts'   => $safe_attempts,
							'updated_at' => $now_utc,
						),
						array( 'id' => (int) $existing['id'] ),
						array( '%d', '%d', '%s' ),
						array( '%d' )
					);
					$modified = true;
				}
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$table,
				array(
					'member_id'         => $member_id,
					'element_id'        => $eid,
					'validated_at'      => $now_utc,
					'time_spent'        => $safe_time,
					'attempts'          => $safe_attempts,
					'source'            => $source,
					'client_event_uuid' => null,
					'reset_at'          => null,
					'updated_at'        => $now_utc,
				),
				array( '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
			);
			++$validated_count;
			$modified = true;
		}

		if ( $modified ) {
			Group_Service::flush_group_progression_cache();
		}

		return $validated_count;
	}
}
