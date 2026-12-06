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
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'enregistrer_avatars' ),
					'permission_callback' => array( $this, 'check_device_permissions' ),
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
	 * Permission callback requiring a valid X-ROI-Device-Token (and optional matching X-ROI-Device-Id).
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool|WP_Error
	 */
	public function check_device_permissions( WP_REST_Request $request ): bool|WP_Error {
		$auth_result = ( new Device_Auth_Service() )->authenticate_request( $request );
		if ( is_wp_error( $auth_result ) ) {
			return $auth_result;
		}

		return true;
	}

	/**
	 * POST /roi/v1/profiles/avatar — Batch LWW sync of profile avatars from offline EEA devices.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function enregistrer_avatars( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device = Device_Auth_Service::get_device_from_request( $request );
		if ( ! $device instanceof Device_Context_DTO ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Authentification d\'appareil requise.', 'roi' ),
				array( 'status' => 403 )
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
