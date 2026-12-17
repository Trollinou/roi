<?php
/**
 * Device Token authentication service for offline EEA endpoints.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Services\Offline;

use ROI\API\REST\Permissions_Helper;
use ROI\DTO\Device_Context_DTO;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * Class Device_Auth_Service
 * Authenticates requests bearing X-ROI-Device-Token (and optional X-ROI-Device-Id)
 * with object caching and final-flush lifecycle handling.
 */
class Device_Auth_Service {

	/**
	 * Object cache group for device lookups.
	 */
	private const CACHE_GROUP = 'roi_chess';

	/**
	 * Per-request resolved Device_Context_DTO instances keyed by spl_object_id(WP_REST_Request).
	 *
	 * @var array<int, Device_Context_DTO>
	 */
	private static array $request_devices = array();

	/**
	 * Authenticates an incoming REST request using X-ROI-Device-Token.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return Device_Context_DTO|WP_Error Authenticated device context or WP_Error.
	 */
	public function authenticate_request( WP_REST_Request $request ): Device_Context_DTO|WP_Error {
		$dto = $this->resolve_device_from_headers( $request );
		if ( is_wp_error( $dto ) ) {
			return $dto;
		}

		$is_final_flush_route = $this->is_final_flush_route( $request );

		if ( 'revoked' === $dto->status ) {
			if ( $dto->allow_final_flush && $is_final_flush_route ) {
				$this->remember_request_device( $request, $dto );
				return $dto;
			}

			return new WP_Error(
				'roi_device_revoked',
				__( 'Cet appareil a été révoqué.', 'roi' ),
				array(
					'status'            => 403,
					'allow_final_flush' => $dto->allow_final_flush,
				)
			);
		}

		if ( 'expired' === $dto->status ) {
			if ( $dto->allow_final_flush && $is_final_flush_route ) {
				$this->remember_request_device( $request, $dto );
				return $dto;
			}

			return new WP_Error(
				'roi_subscription_expired',
				__( 'L\'adhésion associée à cet appareil est expirée.', 'roi' ),
				array(
					'status'            => 403,
					'allow_final_flush' => $dto->allow_final_flush,
				)
			);
		}

		if ( 'individual' === $dto->mode && ! $this->is_individual_subscription_active( $dto ) ) {
			if ( $dto->allow_final_flush && $is_final_flush_route ) {
				$expired_dto = $this->with_status( $dto, 'expired' );
				$this->remember_request_device( $request, $expired_dto );
				return $expired_dto;
			}

			return new WP_Error(
				'roi_subscription_expired',
				__( 'Aucune adhésion active n\'est rattachée à cet appareil.', 'roi' ),
				array(
					'status'            => 403,
					'allow_final_flush' => $dto->allow_final_flush,
				)
			);
		}

		$this->remember_request_device( $request, $dto );
		return $dto;
	}

	/**
	 * Resolves device state for GET /devices/manifest.
	 * Revoked devices without allow_final_flush fail with 403 roi_device_revoked;
	 * expired (or revoked with allow_final_flush) return the DTO so the manifest
	 * communicates device_status and allow_final_flush to the client.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return Device_Context_DTO|WP_Error
	 */
	public function resolve_for_manifest( WP_REST_Request $request ): Device_Context_DTO|WP_Error {
		$dto = $this->resolve_device_from_headers( $request );
		if ( is_wp_error( $dto ) ) {
			return $dto;
		}

		if ( 'revoked' === $dto->status && ! $dto->allow_final_flush ) {
			return new WP_Error(
				'roi_device_revoked',
				__( 'Cet appareil a été révoqué.', 'roi' ),
				array(
					'status'            => 403,
					'allow_final_flush' => false,
				)
			);
		}

		if ( 'active' === $dto->status && 'individual' === $dto->mode && ! $this->is_individual_subscription_active( $dto ) ) {
			$dto = $this->with_status( $dto, 'expired' );
		}

		$this->remember_request_device( $request, $dto );
		return $dto;
	}

	/**
	 * Retrieves the authenticated Device_Context_DTO attached to a request, if any.
	 *
	 * @param WP_REST_Request $request REST request instance.
	 * @return Device_Context_DTO|null
	 */
	public static function get_device_from_request( WP_REST_Request $request ): ?Device_Context_DTO {
		$oid = spl_object_id( $request );
		return self::$request_devices[ $oid ] ?? null;
	}

	/**
	 * Clears cached request-scoped device context (useful in tests).
	 *
	 * @return void
	 */
	public static function clear_request_cache(): void {
		self::$request_devices = array();
	}

	/**
	 * Invalidates cached device lookup by SHA-256 token hash.
	 *
	 * @param string $token_hash SHA-256 hash of raw token.
	 * @return void
	 */
	public static function invalidate_device_cache( string $token_hash ): void {
		if ( '' !== $token_hash ) {
			wp_cache_delete( self::get_cache_key( $token_hash ), self::CACHE_GROUP );
		}
	}

	/**
	 * Resolves raw headers into a Device_Context_DTO and validates optional X-ROI-Device-Id (Option B).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return Device_Context_DTO|WP_Error
	 */
	private function resolve_device_from_headers( WP_REST_Request $request ): Device_Context_DTO|WP_Error {
		$raw_token = trim( (string) $request->get_header( 'X-ROI-Device-Token' ) );
		if ( '' === $raw_token ) {
			return new WP_Error(
				'roi_device_token_missing',
				__( 'Jeton d\'appareil manquant.', 'roi' ),
				array( 'status' => 401 )
			);
		}

		$token_hash = hash( 'sha256', $raw_token );
		$row        = $this->fetch_device_row_by_hash( $token_hash );
		if ( null === $row ) {
			return new WP_Error(
				'roi_device_invalid',
				__( 'Jeton d\'appareil invalide.', 'roi' ),
				array( 'status' => 403 )
			);
		}

		// Option B: X-ROI-Device-Id is optional if omitted, strictly validated when present.
		$device_id_header = trim( (string) $request->get_header( 'X-ROI-Device-Id' ) );
		if ( '' !== $device_id_header && $device_id_header !== $row->device_uuid ) {
			return new WP_Error(
				'roi_device_id_mismatch',
				__( 'Identifiant d\'appareil incohérent.', 'roi' ),
				array( 'status' => 403 )
			);
		}

		return $row;
	}

	/**
	 * Loads a Device_Context_DTO from object cache or {$wpdb->prefix}roi_offline_devices.
	 *
	 * @param string $token_hash SHA-256 token hash.
	 * @return Device_Context_DTO|null
	 */
	private function fetch_device_row_by_hash( string $token_hash ): ?Device_Context_DTO {
		$cache_key = self::get_cache_key( $token_hash );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) && isset( $cached['device_uuid'] ) ) {
			return $this->hydrate_dto( $cached, $token_hash );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_devices';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT device_uuid, mode, status, allow_final_flush, activated_by_user_id, activation_email, token_hash FROM %i WHERE token_hash = %s LIMIT 1',
				$table,
				$token_hash
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row['device_uuid'] ) ) {
			return null;
		}

		wp_cache_set( $cache_key, $row, self::CACHE_GROUP, 300 );

		return $this->hydrate_dto( $row, $token_hash );
	}

	/**
	 * Checks whether an individual device still has an active subscription/role.
	 *
	 * @param Device_Context_DTO $dto Device context.
	 * @return bool
	 */
	private function is_individual_subscription_active( Device_Context_DTO $dto ): bool {
		$user = get_userdata( $dto->activated_by_user_id );
		if ( ! $user instanceof WP_User ) {
			return false;
		}

		$roles         = (array) $user->roles;
		$allowed_roles = Permissions_Helper::get_allowed_roles();
		if ( empty( array_intersect( $allowed_roles, $roles ) ) ) {
			return false;
		}

		// Trainers and administrators retain access regardless of adherent season term links.
		if ( in_array( 'administrator', $roles, true ) || in_array( 'entraineur', $roles, true ) ) {
			return true;
		}

		$bridge         = new Dame_Bridge_Service();
		$active_members = $bridge->get_active_member_ids_for_individual(
			$dto->activated_by_user_id,
			$dto->activation_email
		);

		return ! empty( $active_members );
	}

	/**
	 * Checks if the request targets POST /progression, /games, or /profiles/avatar (eligible for final flush).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return bool
	 */
	private function is_final_flush_route( WP_REST_Request $request ): bool {
		if ( 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return false;
		}

		$route = rtrim( (string) $request->get_route(), '/' );

		return str_ends_with( $route, '/progression' )
			|| str_ends_with( $route, '/games' )
			|| str_ends_with( $route, '/profiles/avatar' );
	}

	/**
	 * Hydrates a Device_Context_DTO from a DB row array.
	 *
	 * @param array<string, mixed> $row        Database row.
	 * @param string               $token_hash Token hash.
	 * @return Device_Context_DTO
	 */
	private function hydrate_dto( array $row, string $token_hash ): Device_Context_DTO {
		return new Device_Context_DTO(
			device_uuid: (string) ( $row['device_uuid'] ?? '' ),
			mode: (string) ( $row['mode'] ?? 'individual' ),
			status: (string) ( $row['status'] ?? 'active' ),
			allow_final_flush: ! empty( $row['allow_final_flush'] ),
			activated_by_user_id: (int) ( $row['activated_by_user_id'] ?? 0 ),
			activation_email: (string) ( $row['activation_email'] ?? '' ),
			token_hash: $token_hash
		);
	}

	/**
	 * Clones a Device_Context_DTO with a different status.
	 *
	 * @param Device_Context_DTO $dto    Original DTO.
	 * @param string             $status New status.
	 * @return Device_Context_DTO
	 */
	private function with_status( Device_Context_DTO $dto, string $status ): Device_Context_DTO {
		return new Device_Context_DTO(
			device_uuid: $dto->device_uuid,
			mode: $dto->mode,
			status: $status,
			allow_final_flush: $dto->allow_final_flush,
			activated_by_user_id: $dto->activated_by_user_id,
			activation_email: $dto->activation_email,
			token_hash: $dto->token_hash
		);
	}

	/**
	 * Stores the resolved DTO in the per-request map.
	 *
	 * @param WP_REST_Request    $request Request instance.
	 * @param Device_Context_DTO $dto     Device context.
	 * @return void
	 */
	private function remember_request_device( WP_REST_Request $request, Device_Context_DTO $dto ): void {
		self::$request_devices[ spl_object_id( $request ) ] = $dto;
	}

	/**
	 * Builds the cache key for a token hash.
	 *
	 * @param string $token_hash SHA-256 token hash.
	 * @return string
	 */
	private static function get_cache_key( string $token_hash ): string {
		return 'roi_device_token_' . $token_hash;
	}
}
