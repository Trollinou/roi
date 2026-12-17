<?php
/**
 * Profile Avatar sync and validation service for offline EEA profiles.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Progression;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use ROI\API\REST\Permissions_Helper;
use ROI\DTO\Device_Context_DTO;
use ROI\Services\Offline\Dame_Bridge_Service;
use WP_User;

/**
 * Class Avatar_Service
 * Validates, stores, and resolves LWW (last-write-wins) profile avatars on DAME adherent posts.
 *
 * @phpstan-type ProfileAvatar array{piece: string, piece_color: string, piece_set: string, bg_color: string, updated_at: string}
 */
class Avatar_Service {

	/**
	 * Post meta key used to store a member's serialized JSON avatar.
	 */
	public const META_KEY = '_roi_member_avatar';

	/**
	 * Maximum number of avatar updates accepted in a single batch push.
	 */
	public const MAX_BATCH_SIZE = 200;

	/**
	 * Allowed chess piece identifiers.
	 */
	public const ALLOWED_PIECES = array( 'pawn', 'knight', 'bishop', 'rook', 'queen', 'king' );

	/**
	 * Allowed chess piece colors.
	 */
	public const ALLOWED_PIECE_COLORS = array( 'white', 'black' );

	/**
	 * Allowed chess piece sets.
	 */
	public const ALLOWED_PIECE_SETS = array( 'cburnett', 'merida', 'alpha', 'cardinal', 'dubrovny', 'fantasy', 'firi', 'maestro', 'tatiana', 'staunty' );

	/**
	 * Allowed avatar background colors.
	 */
	public const ALLOWED_BG_COLORS = array( 'blue', 'emerald', 'amber', 'rose', 'violet', 'cyan', 'orange', 'indigo', 'teal', 'pink' );

	/**
	 * Parses a strict ISO-8601 timestamp into canonical UTC string and epoch microseconds.
	 *
	 * @param string $value Raw ISO-8601 timestamp string.
	 * @return array{canonical: string, micros: int}|null
	 */
	public static function parse_iso8601_utc( string $value ): ?array {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return null;
		}

		try {
			$dt = new DateTimeImmutable( $value );
		} catch ( Exception ) {
			return null;
		}

		$errors = DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}

		$utc    = $dt->setTimezone( new DateTimeZone( 'UTC' ) );
		$micros = ( (int) $utc->format( 'U' ) ) * 1000000 + (int) $utc->format( 'u' );

		return array(
			'canonical' => $utc->format( 'Y-m-d\TH:i:s.v\Z' ),
			'micros'    => $micros,
		);
	}

	/**
	 * Validates and normalizes an avatar payload against the allowed value lists and ISO-8601 timestamp format.
	 *
	 * @param mixed $raw Raw avatar payload.
	 * @return ProfileAvatar|null
	 */
	public static function validate_and_normalize_avatar( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$piece       = $raw['piece'] ?? null;
		$piece_color = $raw['piece_color'] ?? null;
		$piece_set   = $raw['piece_set'] ?? null;
		$bg_color    = $raw['bg_color'] ?? null;
		$updated_at  = $raw['updated_at'] ?? null;

		if (
			! is_string( $piece )
			|| ! is_string( $piece_color )
			|| ! is_string( $piece_set )
			|| ! is_string( $bg_color )
			|| ! is_string( $updated_at )
		) {
			return null;
		}

		if (
			! in_array( $piece, self::ALLOWED_PIECES, true )
			|| ! in_array( $piece_color, self::ALLOWED_PIECE_COLORS, true )
			|| ! in_array( $piece_set, self::ALLOWED_PIECE_SETS, true )
			|| ! in_array( $bg_color, self::ALLOWED_BG_COLORS, true )
		) {
			return null;
		}

		$parsed_ts = self::parse_iso8601_utc( $updated_at );
		if ( null === $parsed_ts ) {
			return null;
		}

		return array(
			'piece'       => $piece,
			'piece_color' => $piece_color,
			'piece_set'   => $piece_set,
			'bg_color'    => $bg_color,
			'updated_at'  => $parsed_ts['canonical'],
		);
	}

	/**
	 * Declarative REST validation callback for the `avatars` batch array parameter.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public static function validate_avatars_batch_param( mixed $param ): bool {
		if ( ! is_array( $param ) || empty( $param ) || ! array_is_list( $param ) || count( $param ) > self::MAX_BATCH_SIZE ) {
			return false;
		}

		foreach ( $param as $item ) {
			if ( ! is_array( $item ) ) {
				return false;
			}

			$mid = $item['member_id'] ?? null;
			if ( ( ! is_int( $mid ) && ! ( is_string( $mid ) && ctype_digit( $mid ) ) ) || (int) $mid <= 0 ) {
				return false;
			}

			if ( ! isset( $item['avatar'] ) || null === self::validate_and_normalize_avatar( $item['avatar'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Retrieves and validates the stored avatar for a DAME member.
	 *
	 * @param int $member_id DAME adherent post ID.
	 * @return ProfileAvatar|null
	 */
	public function get_member_avatar( int $member_id ): ?array {
		if ( $member_id <= 0 ) {
			return null;
		}

		$raw = get_post_meta( $member_id, self::META_KEY, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}

		return self::validate_and_normalize_avatar( $decoded );
	}

	/**
	 * Batch-loads avatars for a list of DAME member IDs.
	 *
	 * @param list<int> $member_ids DAME adherent post IDs.
	 * @return array<int, ProfileAvatar|null>
	 */
	public function get_avatars_batch( array $member_ids ): array {
		if ( empty( $member_ids ) ) {
			return array();
		}

		$map = array();
		foreach ( $member_ids as $member_id ) {
			if ( $member_id > 0 ) {
				$map[ $member_id ] = $this->get_member_avatar( $member_id );
			}
		}

		return $map;
	}

	/**
	 * Resolves and batch-loads avatars for all active DAME members linked to a WordPress user
	 * (own adherent cards and associated children / legal representative links).
	 *
	 * @param WP_User $user Authenticated WordPress user.
	 * @return array<int, ProfileAvatar|null>
	 */
	public function get_avatars_for_user( WP_User $user ): array {
		$user_id = (int) $user->ID;
		if ( $user_id <= 0 ) {
			return array();
		}

		$member_ids = ( new Dame_Bridge_Service() )->get_active_member_ids_for_individual(
			$user_id,
			(string) $user->user_email
		);

		if ( empty( $member_ids ) ) {
			return array();
		}

		_prime_post_caches( $member_ids, true, false );

		return $this->get_avatars_batch( $member_ids );
	}

	/**
	 * Checks whether the current request context (EEA device or WP JWT user) may write a member's avatar.
	 *
	 * @param int                     $member_id DAME adherent post ID.
	 * @param Device_Context_DTO|null $device    Authenticated offline device context, or null for WP JWT.
	 * @return bool
	 */
	private function can_write_member_avatar( int $member_id, ?Device_Context_DTO $device ): bool {
		if ( null !== $device ) {
			return Permissions_Helper::can_access_member_in_context( $member_id, $device );
		}

		return Permissions_Helper::can_access_member( $member_id )
			&& ( new Dame_Bridge_Service() )->is_member_active( $member_id, true );
	}

	/**
	 * Persists a batch of member avatar updates with scope verification and LWW resolution.
	 *
	 * @param array<int, mixed>       $items  Batch items containing member_id and avatar.
	 * @param Device_Context_DTO|null $device Authenticated device context, or null for WP JWT user session.
	 * @return list<array{member_id: int, status: 'accepted'|'ignored_older'|'forbidden'}>
	 */
	public function enregistrer_batch( array $items, ?Device_Context_DTO $device = null ): array {
		$results = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$member_id = isset( $item['member_id'] ) && is_numeric( $item['member_id'] ) ? (int) $item['member_id'] : 0;
			if ( $member_id <= 0 ) {
				continue;
			}

			if ( ! $this->can_write_member_avatar( $member_id, $device ) ) {
				$results[] = array(
					'member_id' => $member_id,
					'status'    => 'forbidden',
				);
				continue;
			}

			$normalized = self::validate_and_normalize_avatar( $item['avatar'] ?? null );
			if ( null === $normalized ) {
				continue;
			}

			$incoming_parsed = self::parse_iso8601_utc( $normalized['updated_at'] );
			if ( null === $incoming_parsed ) {
				continue;
			}

			$existing = $this->get_member_avatar( $member_id );
			if ( null !== $existing ) {
				$existing_parsed = self::parse_iso8601_utc( $existing['updated_at'] );
				if ( null !== $existing_parsed ) {
					if ( $incoming_parsed['micros'] < $existing_parsed['micros'] ) {
						$results[] = array(
							'member_id' => $member_id,
							'status'    => 'ignored_older',
						);
						continue;
					}

					if ( $incoming_parsed['micros'] === $existing_parsed['micros'] ) {
						if ( $existing === $normalized ) {
							$results[] = array(
								'member_id' => $member_id,
								'status'    => 'accepted',
							);
							continue;
						}

						$results[] = array(
							'member_id' => $member_id,
							'status'    => 'ignored_older',
						);
						continue;
					}
				}
			}

			$encoded = wp_json_encode( $normalized );
			if ( false !== $encoded ) {
				update_post_meta( $member_id, self::META_KEY, $encoded );
			}

			$results[] = array(
				'member_id' => $member_id,
				'status'    => 'accepted',
			);
		}

		return $results;
	}
}
