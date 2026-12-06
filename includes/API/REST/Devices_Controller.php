<?php
/**
 * REST API Offline Devices & Pairing Controller.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\API\REST;

use ROI\DTO\Device_Context_DTO;
use ROI\Services\Offline\Catalog_Manifest_Service;
use ROI\Services\Offline\Dame_Bridge_Service;
use ROI\Services\Offline\Device_Auth_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Devices_Controller
 * Manages offline EEA device activation, club pairing codes, lightweight manifest delta, and revocation.
 */
class Devices_Controller {

	/**
	 * Alphabet without visually ambiguous characters (0/O/1/I) for 8-char pairing codes.
	 */
	public const PAIRING_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	/**
	 * Maximum failed pairing attempts per IP within the rate-limit window.
	 */
	public const PAIR_RATE_LIMIT_MAX_ATTEMPTS = 5;

	/**
	 * Rate-limit window in seconds (15 minutes).
	 */
	public const PAIR_RATE_LIMIT_WINDOW_SECONDS = 900;

	/**
	 * Pairing code TTL in seconds (15 minutes).
	 */
	public const PAIRING_CODE_TTL_SECONDS = 900;

	/**
	 * API namespace.
	 *
	 * @var non-falsy-string
	 */
	protected string $namespace = 'roi/v1';

	/**
	 * REST base path.
	 *
	 * @var string
	 */
	protected string $rest_base = 'devices';

	/**
	 * Registers all /roi/v1/devices/* REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$non_empty_str = static fn( mixed $param ): bool => is_string( $param ) && '' !== trim( $param );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/activate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'activate_device' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_session_apprentissage_access' ),
					'args'                => array(
						'device_name'    => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => static fn( mixed $p ): bool => is_string( $p ) && '' !== trim( $p ) && strlen( trim( $p ) ) <= 120,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'requested_mode' => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'individual',
							'validate_callback' => static fn( mixed $p ): bool => in_array( $p, array( 'club', 'individual' ), true ),
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/pair',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'pair_device' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'pairing_code' => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => static fn( mixed $p ): bool => is_string( $p ) && 1 === preg_match( '/^[A-Za-z0-9]{8}$/', strtoupper( trim( $p ) ) ),
							'sanitize_callback' => static fn( mixed $p ): string => strtoupper( sanitize_text_field( (string) $p ) ),
						),
						'device_name'  => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => static fn( mixed $p ): bool => is_string( $p ) && '' !== trim( $p ) && strlen( trim( $p ) ) <= 120,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/manifest',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_manifest' ),
					'permission_callback' => array( $this, 'check_manifest_permissions' ),
					'args'                => array(
						'since_catalog' => array(
							'type'              => 'string',
							'required'          => false,
							'validate_callback' => static fn( mixed $p ): bool => is_string( $p ) && strlen( $p ) <= 64,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'ack_catalog'   => array(
							'type'              => 'string',
							'required'          => false,
							'validate_callback' => static fn( mixed $p ): bool => is_string( $p ) && strlen( $p ) <= 64,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_devices' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_entraineur_access' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 1,
							'validate_callback' => static fn( mixed $p ): bool => is_numeric( $p ) && (int) $p >= 1,
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 20,
							'validate_callback' => static fn( mixed $p ): bool => is_numeric( $p ) && (int) $p >= 1 && (int) $p <= 100,
							'sanitize_callback' => 'absint',
						),
						'status'   => array(
							'type'              => 'string',
							'required'          => false,
							'validate_callback' => static fn( mixed $p ): bool => in_array( $p, array( 'active', 'revoked', 'expired' ), true ),
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<uuid>[a-f0-9-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'revoke_device' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_entraineur_access' ),
					'args'                => array(
						'uuid'              => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => $non_empty_str,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'allow_final_flush' => array(
							'type'              => 'boolean',
							'required'          => false,
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/pairing-codes',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_pairing_code' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_entraineur_access' ),
					'args'                => array(
						'suggested_name' => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => '',
							'validate_callback' => static fn( mixed $p ): bool => is_string( $p ) && strlen( trim( $p ) ) <= 120,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'mode'           => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'club',
							'validate_callback' => static fn( mixed $p ): bool => 'club' === $p,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/catalog/force-reset',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'force_catalog_reset' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_entraineur_access' ),
				),
			)
		);
	}

	/**
	 * Permission callback for GET /devices/manifest.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function check_manifest_permissions( WP_REST_Request $request ): bool|WP_Error {
		$result = ( new Device_Auth_Service() )->resolve_for_manifest( $request );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true;
	}

	/**
	 * POST /devices/activate — Activates an offline device from an authenticated WP/JWT session.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function activate_device( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device_name    = substr( trim( (string) $request->get_param( 'device_name' ) ), 0, 120 );
		$requested_mode = (string) $request->get_param( 'requested_mode' );
		if ( '' === $requested_mode ) {
			$requested_mode = 'individual';
		}

		if ( 'club' === $requested_mode && ! Permissions_Helper::is_trainer_or_admin() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Seuls les entraîneurs et administrateurs peuvent activer un poste club.', 'roi' ),
				array( 'status' => 403 )
			);
		}

		$user             = wp_get_current_user();
		$user_id          = (int) $user->ID;
		$activation_email = strtolower( trim( (string) $user->user_email ) );

		$bridge = new Dame_Bridge_Service();
		if ( 'club' === $requested_mode ) {
			$allowed_member_ids = $bridge->get_active_member_ids( true );
		} else {
			$allowed_member_ids = $bridge->get_active_member_ids_for_individual( $user_id, $activation_email );
		}

		$credentials = $this->create_device_record(
			$requested_mode,
			$device_name,
			$user_id,
			$activation_email
		);

		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		return new WP_REST_Response(
			array(
				'device_uuid'        => $credentials['device_uuid'],
				'device_token'       => $credentials['device_token'],
				'mode'               => $requested_mode,
				'allowed_member_ids' => $allowed_member_ids,
			),
			200
		);
	}

	/**
	 * POST /devices/pair — Pairs a club device using a single-use 8-char pairing code with strict IP rate limiting.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pair_device( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$client_ip     = $this->resolve_client_ip();
		$rate_key      = 'roi_pair_rl_' . md5( $client_ip );
		$attempts_made = (int) get_transient( $rate_key );

		if ( $attempts_made >= self::PAIR_RATE_LIMIT_MAX_ATTEMPTS ) {
			return new WP_Error(
				'roi_rate_limited',
				__( 'Trop de tentatives d\'appairage. Veuillez réessayer dans 15 minutes.', 'roi' ),
				array( 'status' => 429 )
			);
		}

		$raw_code    = strtoupper( trim( (string) $request->get_param( 'pairing_code' ) ) );
		$device_name = substr( trim( (string) $request->get_param( 'device_name' ) ), 0, 120 );
		$code_hash   = hash( 'sha256', $raw_code );
		$now_utc     = gmdate( 'Y-m-d H:i:s' );

		global $wpdb;
		$codes_table = $wpdb->prefix . 'roi_offline_pairing_codes';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$code_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, created_by_user_id, mode, suggested_name, expires_at, used_at FROM %i WHERE code_hash = %s LIMIT 1',
				$codes_table,
				$code_hash
			),
			ARRAY_A
		);

		if (
			! is_array( $code_row )
			|| ! empty( $code_row['used_at'] )
			|| (string) ( $code_row['expires_at'] ?? '' ) <= $now_utc
		) {
			set_transient( $rate_key, $attempts_made + 1, self::PAIR_RATE_LIMIT_WINDOW_SECONDS );
			return new WP_Error(
				'roi_invalid_pairing_code',
				__( 'Code d\'appairage invalide, déjà utilisé ou expiré.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$device_uuid = wp_generate_uuid4();
		$raw_token   = $this->generate_raw_token();
		$token_hash  = hash( 'sha256', $raw_token );

		// Atomic consumption check.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET used_at = %s, used_by_device_uuid = %s WHERE id = %d AND used_at IS NULL AND expires_at > %s',
				$codes_table,
				$now_utc,
				$device_uuid,
				(int) $code_row['id'],
				$now_utc
			)
		);

		if ( false === $updated || 1 !== (int) $wpdb->rows_affected ) {
			set_transient( $rate_key, $attempts_made + 1, self::PAIR_RATE_LIMIT_WINDOW_SECONDS );
			return new WP_Error(
				'roi_pairing_code_already_used',
				__( 'Ce code d\'appairage vient déjà d\'être consommé ou a expiré.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$mode           = (string) ( $code_row['mode'] ?? 'club' );
		$effective_name = '' !== $device_name
			? $device_name
			: (string) ( $code_row['suggested_name'] ?? __( 'Poste Club', 'roi' ) );

		$inserted = $this->insert_device_row(
			$device_uuid,
			$token_hash,
			$mode,
			substr( $effective_name, 0, 120 ),
			(int) ( $code_row['created_by_user_id'] ?? 0 ),
			''
		);

		if ( is_wp_error( $inserted ) ) {
			return $inserted;
		}

		delete_transient( $rate_key );

		return new WP_REST_Response(
			array(
				'device_uuid'  => $device_uuid,
				'device_token' => $raw_token,
				'mode'         => $mode,
			),
			200
		);
	}

	/**
	 * GET /devices/manifest — Lightweight delta & status manifest for EEA offline sync.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_manifest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device = Device_Auth_Service::get_device_from_request( $request );
		if ( ! $device instanceof Device_Context_DTO ) {
			return new WP_Error(
				'roi_device_invalid',
				__( 'Contexte appareil indisponible.', 'roi' ),
				array( 'status' => 403 )
			);
		}

		$ack_catalog = trim( (string) $request->get_param( 'ack_catalog' ) );
		if ( '' !== $ack_catalog ) {
			$this->record_device_sync( $device, $ack_catalog );
		}

		$since_catalog    = $request->get_param( 'since_catalog' );
		$since_str        = is_string( $since_catalog ) ? trim( $since_catalog ) : null;
		$manifest_service = new Catalog_Manifest_Service();
		$meta             = $manifest_service->get_catalog_meta();
		$delta            = $manifest_service->compute_delta( $since_str );

		$season_info = ( new Dame_Bridge_Service() )->get_current_season_info();
		$min_version = self::get_min_required_eea_version();

		return new WP_REST_Response(
			array(
				'device_status'            => $device->status,
				'allow_final_flush'        => $device->allow_final_flush,
				'mode'                     => $device->mode,
				'current_season'           => $season_info['name'],
				'min_required_app_version' => $min_version,
				'server_catalog_version'   => $meta['catalog_version'],
				'server_time_utc'          => gmdate( 'c' ),
				'delta'                    => $delta,
			),
			200
		);
	}

	/**
	 * GET /devices — Paginated list of registered offline devices (without token_hash).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function list_devices( WP_REST_Request $request ): WP_REST_Response {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$offset   = ( $page - 1 ) * $per_page;
		$status   = sanitize_key( (string) $request->get_param( 'status' ) );

		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_devices';

		if ( '' !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, $status )
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, device_uuid, mode, device_name, activated_by_user_id, activation_email, status, allow_final_flush, last_catalog_version, last_sync_at, revoked_at, created_at
					FROM %i WHERE status = %s ORDER BY created_at DESC LIMIT %d OFFSET %d',
					$table,
					$status,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, device_uuid, mode, device_name, activated_by_user_id, activation_email, status, allow_final_flush, last_catalog_version, last_sync_at, revoked_at, created_at
					FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d',
					$table,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		}

		$devices = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$devices[] = array(
					'id'                   => (int) ( $row['id'] ?? 0 ),
					'device_uuid'          => (string) ( $row['device_uuid'] ?? '' ),
					'mode'                 => (string) ( $row['mode'] ?? 'individual' ),
					'device_name'          => (string) ( $row['device_name'] ?? '' ),
					'activated_by_user_id' => (int) ( $row['activated_by_user_id'] ?? 0 ),
					'activation_email'     => isset( $row['activation_email'] ) ? (string) $row['activation_email'] : '',
					'status'               => (string) ( $row['status'] ?? 'active' ),
					'allow_final_flush'    => ! empty( $row['allow_final_flush'] ),
					'last_catalog_version' => isset( $row['last_catalog_version'] ) ? (string) $row['last_catalog_version'] : null,
					'last_sync_at'         => isset( $row['last_sync_at'] ) ? (string) $row['last_sync_at'] : null,
					'revoked_at'           => isset( $row['revoked_at'] ) ? (string) $row['revoked_at'] : null,
					'created_at'           => (string) ( $row['created_at'] ?? '' ),
				);
			}
		}

		return new WP_REST_Response(
			array(
				'devices'     => $devices,
				'total'       => $total,
				'total_pages' => (int) ceil( $total / $per_page ),
				'page'        => $page,
				'per_page'    => $per_page,
			),
			200
		);
	}

	/**
	 * DELETE /devices/{uuid} — Revokes an offline device and purges its object cache entry.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke_device( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$uuid              = trim( (string) $request->get_param( 'uuid' ) );
		$allow_final_flush = (bool) $request->get_param( 'allow_final_flush' );

		$result = self::revoke_device_by_uuid( $uuid, $allow_final_flush );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'success'           => true,
				'device_uuid'       => $uuid,
				'status'            => 'revoked',
				'allow_final_flush' => $allow_final_flush,
			),
			200
		);
	}

	/**
	 * POST /devices/pairing-codes — Generates a single-use 8-char Club pairing code (15 min TTL).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_pairing_code( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$suggested_name = substr( trim( (string) $request->get_param( 'suggested_name' ) ), 0, 120 );
		$mode           = (string) $request->get_param( 'mode' );
		if ( '' === $mode ) {
			$mode = 'club';
		}

		$created = self::generate_pairing_code_record(
			get_current_user_id(),
			$mode,
			'' !== $suggested_name ? $suggested_name : null
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		return new WP_REST_Response( $created, 200 );
	}

	/**
	 * POST /devices/catalog/force-reset — Forces full catalog re-sync across all offline devices.
	 *
	 * @return WP_REST_Response
	 */
	public function force_catalog_reset(): WP_REST_Response {
		$result = ( new Catalog_Manifest_Service() )->force_full_reset();

		return new WP_REST_Response(
			array(
				'success'         => true,
				'catalog_version' => $result['catalog_version'],
				'catalog_epoch'   => $result['catalog_epoch'],
				'updated_at'      => $result['updated_at'],
			),
			200
		);
	}

	/**
	 * Generates and persists an 8-character pairing code (shared by REST and WP Admin).
	 *
	 * @param int         $user_id        Trainer/admin user ID.
	 * @param string      $mode           Target mode ('club').
	 * @param string|null $suggested_name Optional suggested device label.
	 * @return array{code: string, expires_at: string}|WP_Error
	 */
	public static function generate_pairing_code_record( int $user_id, string $mode = 'club', ?string $suggested_name = null ): array|WP_Error {
		$alphabet = self::PAIRING_CODE_ALPHABET;
		$max_idx  = strlen( $alphabet ) - 1;
		$code     = '';

		for ( $i = 0; $i < 8; $i++ ) {
			$code .= $alphabet[ random_int( 0, $max_idx ) ];
		}

		$now_ts     = time();
		$created_at = gmdate( 'Y-m-d H:i:s', $now_ts );
		$expires_at = gmdate( 'Y-m-d H:i:s', $now_ts + self::PAIRING_CODE_TTL_SECONDS );
		$code_hash  = hash( 'sha256', $code );

		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_pairing_codes';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table,
			array(
				'code_hash'           => $code_hash,
				'created_by_user_id'  => $user_id,
				'mode'                => $mode,
				'suggested_name'      => $suggested_name,
				'expires_at'          => $expires_at,
				'used_at'             => null,
				'used_by_device_uuid' => null,
				'created_at'          => $created_at,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'roi_db_error',
				__( 'Impossible de créer le code d\'appairage.', 'roi' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'code'       => $code,
			'expires_at' => gmdate( 'c', $now_ts + self::PAIRING_CODE_TTL_SECONDS ),
		);
	}

	/**
	 * Revokes a device by UUID and immediately invalidates its object cache entry.
	 *
	 * @param string $device_uuid       Device UUID.
	 * @param bool   $allow_final_flush Whether to allow one last write flush.
	 * @return bool|WP_Error
	 */
	public static function revoke_device_by_uuid( string $device_uuid, bool $allow_final_flush = false ): bool|WP_Error {
		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_devices';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$token_hash = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT token_hash FROM %i WHERE device_uuid = %s LIMIT 1',
				$table,
				$device_uuid
			)
		);

		if ( ! is_string( $token_hash ) || '' === $token_hash ) {
			return new WP_Error(
				'roi_device_not_found',
				__( 'Appareil introuvable.', 'roi' ),
				array( 'status' => 404 )
			);
		}

		$now_utc = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'status'            => 'revoked',
				'allow_final_flush' => $allow_final_flush ? 1 : 0,
				'revoked_at'        => $now_utc,
			),
			array( 'device_uuid' => $device_uuid ),
			array( '%s', '%d', '%s' ),
			array( '%s' )
		);

		if ( false === $updated ) {
			return new WP_Error(
				'roi_db_error',
				__( 'Erreur lors de la révocation de l\'appareil.', 'roi' ),
				array( 'status' => 500 )
			);
		}

		Device_Auth_Service::invalidate_device_cache( $token_hash );

		return true;
	}

	/**
	 * Creates a new device row and returns its plaintext credentials once.
	 *
	 * @param string $mode             'club' or 'individual'.
	 * @param string $device_name      Human-readable label.
	 * @param int    $user_id          Activating user ID.
	 * @param string $activation_email Normalized email address.
	 * @return array{device_uuid: string, device_token: string}|WP_Error
	 */
	private function create_device_record(
		string $mode,
		string $device_name,
		int $user_id,
		string $activation_email
	): array|WP_Error {
		$device_uuid = wp_generate_uuid4();
		$raw_token   = $this->generate_raw_token();
		$token_hash  = hash( 'sha256', $raw_token );

		$inserted = $this->insert_device_row(
			$device_uuid,
			$token_hash,
			$mode,
			$device_name,
			$user_id,
			$activation_email
		);

		if ( is_wp_error( $inserted ) ) {
			return $inserted;
		}

		return array(
			'device_uuid'  => $device_uuid,
			'device_token' => $raw_token,
		);
	}

	/**
	 * Inserts a device record into {$wpdb->prefix}roi_offline_devices.
	 *
	 * @param string $device_uuid      Device UUID v4.
	 * @param string $token_hash       SHA-256 hash of raw token.
	 * @param string $mode             'club' or 'individual'.
	 * @param string $device_name      Device label.
	 * @param int    $user_id          Activating user ID.
	 * @param string $activation_email Reference email.
	 * @return true|WP_Error
	 */
	private function insert_device_row(
		string $device_uuid,
		string $token_hash,
		string $mode,
		string $device_name,
		int $user_id,
		string $activation_email
	): bool|WP_Error {
		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_devices';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $wpdb->insert(
			$table,
			array(
				'device_uuid'          => $device_uuid,
				'token_hash'           => $token_hash,
				'mode'                 => $mode,
				'device_name'          => $device_name,
				'activated_by_user_id' => $user_id,
				'activation_email'     => '' !== $activation_email ? $activation_email : null,
				'status'               => 'active',
				'allow_final_flush'    => 0,
				'last_catalog_version' => null,
				'last_sync_at'         => null,
				'revoked_at'           => null,
				'created_at'           => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $result ) {
			return new WP_Error(
				'roi_db_error',
				__( 'Erreur lors de l\'enregistrement de l\'appareil.', 'roi' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Updates last_sync_at and last_catalog_version upon client ack_catalog confirmation.
	 *
	 * @param Device_Context_DTO $device      Authenticated device.
	 * @param string             $ack_catalog Catalog version acknowledged by client.
	 * @return void
	 */
	private function record_device_sync( Device_Context_DTO $device, string $ack_catalog ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_devices';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'last_catalog_version' => substr( $ack_catalog, 0, 64 ),
				'last_sync_at'         => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'device_uuid' => $device->device_uuid ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		if ( '' !== $device->token_hash ) {
			Device_Auth_Service::invalidate_device_cache( $device->token_hash );
		}
	}

	/**
	 * Generates a cryptographically secure 256-bit Device Token prefixed with roi_dt_.
	 *
	 * @return string
	 */
	private function generate_raw_token(): string {
		return 'roi_dt_' . bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Resolves client IP address for pairing rate-limiting.
	 *
	 * @return string
	 */
	private function resolve_client_ip(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( false !== filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			return $remote_addr;
		}
		return 'unknown';
	}

	/**
	 * Resolves the minimum required EEA app version from DAME_PWA_VERSION (with filter override).
	 *
	 * @return string
	 */
	public static function get_min_required_eea_version(): string {
		$raw_version     = defined( 'DAME_PWA_VERSION' ) ? \constant( 'DAME_PWA_VERSION' ) : null;
		$default_version = ( is_string( $raw_version ) && '' !== trim( $raw_version ) )
			? trim( $raw_version )
			: '1.0.0';

		$filtered = apply_filters( 'roi_min_required_eea_version', $default_version );

		return ( is_string( $filtered ) && '' !== trim( $filtered ) )
			? trim( $filtered )
			: $default_version;
	}
}
