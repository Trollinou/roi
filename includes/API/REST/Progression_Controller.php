<?php
/**
 * REST API Progression Endpoint.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\API\REST;

use ROI\DTO\Device_Context_DTO;
use ROI\Services\Offline\Dame_Bridge_Service;
use ROI\Services\Offline\Device_Auth_Service;
use ROI\Services\Progression\Progression_Service;
use ROI\Services\Progression\Group_Service;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

/**
 * Class Progression_Controller
 * Handles REST API operations for saving and retrieving student and group progression.
 */
class Progression_Controller {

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
	protected string $rest_base = 'progression';

	/**
	 * Progression service.
	 *
	 * @var Progression_Service
	 */
	protected Progression_Service $progression_service;

	/**
	 * Group service.
	 *
	 * @var Group_Service
	 */
	protected Group_Service $group_service;

	/**
	 * Constructor.
	 *
	 * @param Progression_Service|null $progression_service Progression service.
	 * @param Group_Service|null       $group_service       Group service.
	 */
	public function __construct(
		?Progression_Service $progression_service = null,
		?Group_Service $group_service = null
	) {
		$this->progression_service = $progression_service ?? new Progression_Service();
		$this->group_service       = $group_service ?? new Group_Service();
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
		$positive_int_cb = static fn( $param ): bool => is_numeric( $param ) && (int) $param > 0;
		$non_empty_str   = static fn( $param ): bool => is_string( $param ) && '' !== trim( $param );

		$student_id_cb  = static fn( $param ): bool => is_string( $param ) && 1 === preg_match( '/^[a-zA-Z0-9_]+$/', $param );
		$non_neg_int_cb = static fn( $param ): bool => is_numeric( $param ) && (int) $param >= 0;

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'enregistrer_progression' ),
					'permission_callback' => array( $this, 'check_adherent_permissions' ),
					'args'                => array(
						'student_id'  => array(
							'type'              => 'string',
							'required'          => false,
							'validate_callback' => $student_id_cb,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'course_id'   => array(
							'type'              => 'integer',
							'required'          => false,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'element_id'  => array(
							'type'              => 'integer',
							'required'          => false,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'element_ids' => array(
							'type'              => 'array',
							'required'          => false,
							'items'             => array( 'type' => 'integer' ),
							'validate_callback' => static function ( $param ): bool {
								if ( ! is_array( $param ) || empty( $param ) ) {
									return false;
								}
								foreach ( $param as $v ) {
									if ( ! is_numeric( $v ) || (int) $v <= 0 ) {
										return false;
									}
								}
								return true;
							},
							'sanitize_callback' => static fn( $param ): array => array_map( 'absint', (array) $param ),
						),
						'time_spent'  => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 0,
							'validate_callback' => $non_neg_int_cb,
							'sanitize_callback' => 'absint',
						),
						'attempts'    => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 1,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'member_id'   => array(
							'type'              => 'integer',
							'required'          => false,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'events'      => array(
							'type'              => 'array',
							'required'          => false,
							'validate_callback' => static function ( mixed $param ): bool {
								if ( ! is_array( $param ) || empty( $param ) || count( $param ) > 200 ) {
									return false;
								}
								foreach ( $param as $item ) {
									if ( ! is_array( $item ) ) {
										return false;
									}
									if (
										empty( $item['client_event_uuid'] )
										|| ! is_string( $item['client_event_uuid'] )
										|| empty( $item['member_id'] )
										|| ! is_numeric( $item['member_id'] )
										|| (int) $item['member_id'] <= 0
										|| empty( $item['element_id'] )
										|| ! is_numeric( $item['element_id'] )
										|| (int) $item['element_id'] <= 0
										|| empty( $item['validated_at_client'] )
										|| ! is_string( $item['validated_at_client'] )
										|| false === strtotime( $item['validated_at_client'] )
									) {
										return false;
									}
								}
								return true;
							},
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'obtenir_progression' ),
					'permission_callback' => array( $this, 'check_adherent_permissions' ),
					'args'                => array(
						'scope'     => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'default',
							'validate_callback' => static fn( mixed $p ): bool => in_array( $p, array( 'default', 'device' ), true ),
							'sanitize_callback' => 'sanitize_key',
						),
						'member_id' => array(
							'type'              => 'integer',
							'required'          => false,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		$trainer_read_routes = array(
			'/groupe'    => 'obtenir_progression_groupe',
			'/candidats' => 'obtenir_candidats_eleves',
			'/groupes'   => 'obtenir_groupes_eleves',
		);

		foreach ( $trainer_read_routes as $subpath => $method ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . $subpath,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, $method ),
						'permission_callback' => array( $this, 'check_entraineur_permissions' ),
					),
				)
			);
		}

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/reset',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reset_progression_cours' ),
					'permission_callback' => array( $this, 'check_entraineur_permissions' ),
					'args'                => array(
						'student_id' => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => $student_id_cb,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'course_id'  => array(
							'type'              => 'integer',
							'required'          => false,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'element_id' => array(
							'type'              => 'integer',
							'required'          => false,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/ajouter-eleve',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'ajouter_eleve_suivi' ),
					'permission_callback' => array( $this, 'check_entraineur_permissions' ),
					'args'                => array(
						'adherent_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/retirer-eleve',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'retirer_eleve_suivi' ),
					'permission_callback' => array( $this, 'check_entraineur_permissions' ),
					'args'                => array(
						'student_id' => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => $non_empty_str,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/assigner-cours',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'assigner_cours_eleve' ),
					'permission_callback' => array( $this, 'check_entraineur_permissions' ),
					'args'                => array(
						'adherent_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'cours_id'    => array(
							'type'              => 'integer',
							'required'          => true,
							'validate_callback' => $positive_int_cb,
							'sanitize_callback' => 'absint',
						),
						'action'      => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'assign',
							'validate_callback' => static fn( $param ): bool => in_array( $param, array( 'assign', 'unassign' ), true ),
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback for students (or offline devices) to manage progression.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function check_adherent_permissions( WP_REST_Request $request ): bool|WP_Error {
		return Permissions_Helper::check_apprentissage_access( $request );
	}

	/**
	 * Permission callback for trainers/admins to view group progress.
	 *
	 * @return bool|WP_Error
	 */
	public function check_entraineur_permissions(): bool|WP_Error {
		return Permissions_Helper::check_entraineur_access();
	}

	/**
	 * Resolves the WP session learner progression context from request headers/params.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return array{mode: 'member'|'free_access'|'error', member_id: int, error: ?WP_Error}
	 */
	private function resolve_session_progression_context( WP_REST_Request $request ): array {
		$user_id            = get_current_user_id();
		$bridge             = new Dame_Bridge_Service();
		$member_id_arg      = (int) $request->get_param( 'member_id' );
		$header_member_id   = $this->extract_member_id_from_header( $request );
		$explicit_member_id = $member_id_arg > 0 ? $member_id_arg : $header_member_id;

		if ( $explicit_member_id > 0 ) {
			if ( ! Permissions_Helper::can_access_member( $explicit_member_id ) ) {
				return array(
					'mode'      => 'error',
					'member_id' => 0,
					'error'     => new WP_Error(
						'rest_forbidden',
						__( 'Accès refusé pour cet adhérent.', 'roi' ),
						array( 'status' => 403 )
					),
				);
			}

			if ( ! $bridge->is_member_active( $explicit_member_id, true ) ) {
				return array(
					'mode'      => 'error',
					'member_id' => 0,
					'error'     => new WP_Error(
						'adherent_inactive',
						__( 'Cet adhérent n\'est pas actif sur la saison en cours.', 'roi' ),
						array( 'status' => 403 )
					),
				);
			}

			return array(
				'mode'      => 'member',
				'member_id' => $explicit_member_id,
				'error'     => null,
			);
		}

		$raw_identity = trim( (string) $request->get_header( 'X-Selected-Identity' ) );
		if ( '' === $raw_identity || 'wp_virtual' === $raw_identity || str_starts_with( $raw_identity, 'rep_' ) ) {
			$direct_member_id = $bridge->get_direct_member_id_for_user( $user_id, true );
			if ( $direct_member_id > 0 ) {
				return array(
					'mode'      => 'member',
					'member_id' => $direct_member_id,
					'error'     => null,
				);
			}

			if ( Permissions_Helper::is_privileged_role() ) {
				return array(
					'mode'      => 'free_access',
					'member_id' => 0,
					'error'     => null,
				);
			}

			return array(
				'mode'      => 'error',
				'member_id' => 0,
				'error'     => new WP_Error(
					'adherent_required',
					__( 'L\'apprentissage est réservé aux adhérents actifs.', 'roi' ),
					array( 'status' => 403 )
				),
			);
		}

		return array(
			'mode'      => 'error',
			'member_id' => 0,
			'error'     => new WP_Error(
				'invalid_identity',
				__( 'Identité sélectionnée invalide.', 'roi' ),
				array( 'status' => 403 )
			),
		);
	}

	/**
	 * Parses a composite student identifier (`user_id__meta_key` or numeric `user_id`).
	 *
	 * @param mixed $student_id_raw Raw student ID parameter.
	 * @return array{user_id: int, meta_key: string}
	 */
	private function parse_student_target( mixed $student_id_raw ): array {
		$meta_key = '_roi_element_valide';
		$user_id  = 0;

		if ( is_string( $student_id_raw ) && str_contains( $student_id_raw, '__' ) ) {
			$parts   = explode( '__', $student_id_raw, 2 );
			$user_id = (int) $parts[0];
			if ( isset( $parts[1] ) && '' !== $parts[1] ) {
				$meta_key = sanitize_key( $parts[1] );
			}
		} elseif ( is_string( $student_id_raw ) && preg_match( '/^member_(\d+)$/', $student_id_raw, $m ) ) {
			$user_id  = 0;
			$meta_key = '_roi_element_valide_member_' . (int) $m[1];
		} elseif ( is_numeric( $student_id_raw ) ) {
			$user_id = (int) $student_id_raw;
		}

		return array(
			'user_id'  => $user_id,
			'meta_key' => $meta_key,
		);
	}

	/**
	 * Enregistre la réussite d'un exercice, d'un cours ou d'une leçon (par l'élève ou par un entraîneur).
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function enregistrer_progression( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device     = Device_Auth_Service::get_device_from_request( $request );
		$raw_events = $request->get_param( 'events' );

		if ( is_array( $raw_events ) && ! empty( $raw_events ) ) {
			$results = $this->progression_service->enregistrer_batch( $raw_events, $device );
			return new WP_REST_Response(
				array( 'results' => $results ),
				200
			);
		}

		$student_id_raw = $request->get_param( 'student_id' );
		$member_id_arg  = (int) $request->get_param( 'member_id' );
		$is_trainer     = false;

		if ( $device instanceof Device_Context_DTO ) {
			$target_member_id = $member_id_arg > 0
				? $member_id_arg
				: $this->extract_member_id_from_header( $request );

			if ( $target_member_id <= 0 ) {
				return new WP_Error(
					'invalid_member_id',
					__( 'Identifiant d\'adhérent manquant.', 'roi' ),
					array( 'status' => 400 )
				);
			}

			if ( ! Permissions_Helper::can_access_member_in_context( $target_member_id, $device ) ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'Accès refusé pour cet adhérent.', 'roi' ),
					array( 'status' => 403 )
				);
			}

			$user_id  = 0;
			$meta_key = '_roi_element_valide_member_' . $target_member_id;
		} elseif ( ! empty( $student_id_raw ) ) {
			$can_edit = $this->check_entraineur_permissions();
			if ( is_wp_error( $can_edit ) ) {
				return $can_edit;
			}
			$is_trainer = true;
			$target     = $this->parse_student_target( $student_id_raw );
			$user_id    = $target['user_id'];
			$meta_key   = $target['meta_key'];
		} else {
			$ctx = $this->resolve_session_progression_context( $request );
			if ( 'error' === $ctx['mode'] && $ctx['error'] instanceof WP_Error ) {
				return $ctx['error'];
			}
			if ( 'free_access' === $ctx['mode'] ) {
				return new WP_REST_Response(
					array(
						'success'         => true,
						'validated_count' => 0,
						'persisted'       => false,
						'free_access'     => true,
						'message'         => __( 'Mode accès libre : progression non enregistrée.', 'roi' ),
					),
					200
				);
			}
			$user_id  = get_current_user_id();
			$meta_key = '_roi_element_valide_member_' . $ctx['member_id'];
		}

		$target_member_id = Progression_Service::extract_member_id_from_meta_key( $meta_key );
		if ( $user_id <= 0 && $target_member_id <= 0 ) {
			return new WP_Error(
				'invalid_user_id',
				__( 'ID utilisateur invalide.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$course_id     = (int) $request->get_param( 'course_id' );
		$element_id    = (int) $request->get_param( 'element_id' );
		$element_ids   = $request->get_param( 'element_ids' );
		$elements_todo = array();

		if ( $course_id > 0 ) {
			$playlist_meta = get_post_meta( $course_id, '_roi_cours_playlist', true );
			if ( is_string( $playlist_meta ) && '' !== $playlist_meta ) {
				$decoded = json_decode( $playlist_meta, true );
				if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
					foreach ( $decoded as $item ) {
						if ( is_array( $item ) && isset( $item['id'] ) ) {
							$elements_todo[] = (int) $item['id'];
						}
					}
				}
			}
		} elseif ( is_array( $element_ids ) && ! empty( $element_ids ) ) {
			foreach ( $element_ids as $eid ) {
				$eid = (int) $eid;
				if ( $eid > 0 ) {
					$elements_todo[] = $eid;
				}
			}
		} elseif ( $element_id > 0 ) {
			$elements_todo[] = $element_id;
		}

		if ( empty( $elements_todo ) ) {
			return new WP_Error(
				'invalid_element_id',
				__( 'Aucun élément spécifié.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$time_spent      = (int) $request->get_param( 'time_spent' );
		$attempts        = (int) $request->get_param( 'attempts' );
		$validated_count = $this->progression_service->enregistrer(
			$user_id,
			$meta_key,
			$elements_todo,
			$time_spent,
			$attempts,
			$is_trainer
		);

		return new WP_REST_Response(
			array(
				'success'         => true,
				'validated_count' => $validated_count,
				'message'         => __( 'Progression enregistrée avec succès.', 'roi' ),
			),
			200
		);
	}

	/**
	 * Récupère les statistiques de progression pour tous les adhérents.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response
	 */
	public function obtenir_progression_groupe( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$allowed_roles = Permissions_Helper::get_allowed_roles();
		$groupe        = $this->group_service->obtenir_progression_groupe( $allowed_roles );

		return new WP_REST_Response( $groupe, 200 );
	}

	/**
	 * Récupère la liste des IDs d'éléments validés, ou la projection RGPD des profils pour un appareil.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function obtenir_progression( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$scope  = sanitize_key( (string) $request->get_param( 'scope' ) );
		$device = Device_Auth_Service::get_device_from_request( $request );

		if ( 'device' === $scope ) {
			if ( ! $device instanceof Device_Context_DTO ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'Le scope device nécessite une authentification par X-ROI-Device-Token.', 'roi' ),
					array( 'status' => 403 )
				);
			}

			return new WP_REST_Response(
				array(
					'profiles' => $this->group_service->obtenir_profils_appareil( $device ),
				),
				200
			);
		}

		if ( $device instanceof Device_Context_DTO ) {
			$member_id = (int) $request->get_param( 'member_id' );
			if ( $member_id <= 0 ) {
				$member_id = $this->extract_member_id_from_header( $request );
			}
			if ( $member_id <= 0 && $device->is_individual() ) {
				$linked_ids = ( new Dame_Bridge_Service() )->get_active_member_ids_for_individual(
					$device->activated_by_user_id,
					$device->activation_email
				);
				if ( ! empty( $linked_ids ) ) {
					$member_id = $linked_ids[0];
				}
			}

			if ( $member_id <= 0 ) {
				return new WP_Error(
					'invalid_member_id',
					__( 'Identifiant d\'adhérent manquant.', 'roi' ),
					array( 'status' => 400 )
				);
			}

			if ( ! Permissions_Helper::can_access_member_in_context( $member_id, $device ) ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'Accès refusé pour cet adhérent.', 'roi' ),
					array( 'status' => 403 )
				);
			}

			return new WP_REST_Response(
				$this->progression_service->obtenir_pour_membre( $member_id ),
				200
			);
		}

		$ctx = $this->resolve_session_progression_context( $request );
		if ( 'error' === $ctx['mode'] && $ctx['error'] instanceof WP_Error ) {
			return $ctx['error'];
		}
		if ( 'free_access' === $ctx['mode'] ) {
			return new WP_REST_Response( array(), 200 );
		}

		$user_id  = get_current_user_id();
		$meta_key = '_roi_element_valide_member_' . $ctx['member_id'];
		$elements = $this->progression_service->obtenir( $user_id, $meta_key );

		return new WP_REST_Response( $elements, 200 );
	}

	/**
	 * Extracts a DAME member ID from X-Selected-Identity when prefixed with member_.
	 *
	 * @param WP_REST_Request $request Request instance.
	 * @return int Member ID or 0.
	 */
	private function extract_member_id_from_header( WP_REST_Request $request ): int {
		$identity = (string) $request->get_header( 'X-Selected-Identity' );
		if ( str_starts_with( $identity, 'member_' ) ) {
			return (int) str_replace( 'member_', '', $identity );
		}
		if ( is_numeric( $identity ) && (int) $identity > 0 ) {
			return (int) $identity;
		}
		return 0;
	}

	/**
	 * Supprime la progression d'un élève pour un cours spécifique.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset_progression_cours( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target     = $this->parse_student_target( $request->get_param( 'student_id' ) );
		$student_id = $target['user_id'];
		$meta_key   = $target['meta_key'];
		$course_id  = (int) $request->get_param( 'course_id' );
		$element_id = (int) $request->get_param( 'element_id' );

		$member_id = Progression_Service::extract_member_id_from_meta_key( $meta_key );

		if ( ( $student_id <= 0 && $member_id <= 0 ) || ( $course_id <= 0 && $element_id <= 0 ) ) {
			return new WP_Error(
				'invalid_params',
				__( 'Paramètres invalides.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$success = $this->group_service->reset_progression_cours(
			$student_id,
			$meta_key,
			$course_id > 0 ? $course_id : null,
			$element_id > 0 ? $element_id : null
		);

		return new WP_REST_Response(
			array(
				'success' => $success,
				'message' => $success ? __( 'Progression réinitialisée avec succès.', 'roi' ) : __( 'Aucun élément à réinitialiser.', 'roi' ),
			),
			200
		);
	}

	/**
	 * Récupère les adhérents (DAME) qui ne sont pas encore suivis.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response
	 */
	public function obtenir_candidats_eleves( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new WP_REST_Response( $this->group_service->obtenir_candidats_eleves(), 200 );
	}

	/**
	 * Ajoute un élève (adhérent DAME) dans la liste de suivi.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function ajouter_eleve_suivi( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$adherent_id = (int) $request->get_param( 'adherent_id' );
		if ( $adherent_id <= 0 ) {
			return new WP_Error(
				'invalid_adherent_id',
				__( 'ID d\'adhérent invalide.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->group_service->ajouter_eleve_suivi( $adherent_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'student' => $result,
			),
			200
		);
	}

	/**
	 * Retire un élève de la liste de suivi.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function retirer_eleve_suivi( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$student_id = (string) $request->get_param( 'student_id' );
		if ( empty( $student_id ) ) {
			return new WP_Error(
				'missing_student_id',
				__( 'Identifiant d\'élève manquant.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$target   = $this->parse_student_target( $student_id );
		$user_id  = $target['user_id'];
		$meta_key = $target['meta_key'];

		if ( $user_id <= 0 || empty( $meta_key ) || ! str_starts_with( $meta_key, '_roi_element_valide' ) ) {
			return new WP_Error(
				'invalid_student_id',
				__( 'Identifiant d\'élève invalide.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$this->group_service->retirer_eleve_suivi( $user_id, $meta_key );

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Élève retiré du suivi avec succès.', 'roi' ),
			),
			200
		);
	}

	/**
	 * Assigne ou retire un cours ciblé pour un élève (Entraîneur).
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function assigner_cours_eleve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$adherent_id = (int) $request->get_param( 'adherent_id' );
		$cours_id    = (int) $request->get_param( 'cours_id' );
		$raw_action  = (string) $request->get_param( 'action' );
		$action      = '' !== $raw_action ? sanitize_key( $raw_action ) : 'assign';

		if ( $adherent_id <= 0 || $cours_id <= 0 ) {
			return new WP_Error(
				'invalid_params',
				__( 'Identifiant d\'élève ou de cours invalide.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->group_service->assigner_cours_eleve( $adherent_id, $cours_id, $action );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'success'        => true,
				'message'        => ( 'assign' === $action ) ? __( 'Cours assigné avec succès.', 'roi' ) : __( 'Cours retiré des assignations.', 'roi' ),
				'cours_id'       => $result['cours_id'],
				'adherent_id'    => $result['adherent_id'],
				'target_members' => $result['target_members'],
			),
			200
		);
	}

	/**
	 * Retourne la liste des groupes dame_group actifs.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response
	 */
	public function obtenir_groupes_eleves( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new WP_REST_Response( $this->group_service->obtenir_groupes_eleves(), 200 );
	}
}
