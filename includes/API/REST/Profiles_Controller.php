<?php
/**
 * REST API Profiles Endpoint.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\API\REST;

use ROI\DTO\Device_Context_DTO;
use ROI\Services\Offline\Device_Auth_Service;
use ROI\Services\Progression\Avatar_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Profiles_Controller
 * Handles REST API operations for syncing offline EEA profile avatars.
 */
class Profiles_Controller {

	/**
	 * Namespace for the API.
	 *
	 * @var non-falsy-string
	 */
	protected string $namespace = 'roi/v1';

	/**
	 * Base path for the resource.
	 *
	 * @var string
	 */
	protected string $rest_base = 'profiles';

	/**
	 * Avatar service instance.
	 *
	 * @var Avatar_Service
	 */
	protected Avatar_Service $avatar_service;

	/**
	 * Constructor.
	 *
	 * @param Avatar_Service|null $avatar_service Avatar service.
	 */
	public function __construct( ?Avatar_Service $avatar_service = null ) {
		$this->avatar_service = $avatar_service ?? new Avatar_Service();
	}

	/**
	 * Initialize the class and register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/avatar',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'obtenir_avatars' ),
					'permission_callback' => array( $this, 'check_avatar_read_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'enregistrer_avatars' ),
					'permission_callback' => array( $this, 'check_avatar_write_permissions' ),
					'args'                => array(
						'avatars' => array(
							'type'              => 'array',
							'required'          => true,
							'validate_callback' => array( Avatar_Service::class, 'validate_avatars_batch_param' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback for GET /roi/v1/profiles/avatar.
	 * Requires an authenticated WordPress user (cookie/JWT), including legal representatives
	 * without X-Selected-Identity; explicitly rejects Device-Token-only requests.
	 *
	 * @return bool|WP_Error
	 */
	public function check_avatar_read_permissions(): bool|WP_Error {
		if ( is_user_logged_in() ) {
			return true;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'Vous devez être connecté.', 'roi' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Permission callback for POST /roi/v1/profiles/avatar.
	 * Accepts either X-ROI-Device-Token (EEA offline devices) or an authenticated WordPress user (JWT/session).
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool|WP_Error
	 */
	public function check_avatar_write_permissions( WP_REST_Request $request ): bool|WP_Error {
		$raw_device_token = trim( (string) $request->get_header( 'X-ROI-Device-Token' ) );
		if ( '' !== $raw_device_token ) {
			$auth_result = ( new Device_Auth_Service() )->authenticate_request( $request );
			if ( is_wp_error( $auth_result ) ) {
				return $auth_result;
			}

			return true;
		}

		if ( is_user_logged_in() ) {
			return true;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'Authentification requise.', 'roi' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * GET /roi/v1/profiles/avatar — Returns avatars map indexed by member_id for the authenticated WP user.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function obtenir_avatars( WP_REST_Request $request ): WP_REST_Response|WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Vous devez être connecté.', 'roi' ),
				array( 'status' => 401 )
			);
		}

		$user    = wp_get_current_user();
		$avatars = $this->avatar_service->get_avatars_for_user( $user );

		return new WP_REST_Response(
			array( 'avatars' => (object) $avatars ),
			200
		);
	}

	/**
	 * POST /roi/v1/profiles/avatar — Batch LWW sync of profile avatars from offline EEA devices or WP JWT sessions.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function enregistrer_avatars( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device = Device_Auth_Service::get_device_from_request( $request );
		if ( ! $device instanceof Device_Context_DTO && ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Authentification requise.', 'roi' ),
				array( 'status' => 401 )
			);
		}

		$raw_avatars = $request->get_param( 'avatars' );
		if ( ! is_array( $raw_avatars ) ) {
			return new WP_Error(
				'invalid_avatars',
				__( 'Paramètre avatars invalide.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$results = $this->avatar_service->enregistrer_batch( $raw_avatars, $device );

		return new WP_REST_Response(
			array( 'results' => $results ),
			200
		);
	}
}
