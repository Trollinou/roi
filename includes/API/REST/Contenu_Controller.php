<?php
/**
 * REST API Contenu Endpoint.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\API\REST;

use ROI\Services\Html_Processor;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

/**
 * Class Contenu_Controller
 * Handles REST API operations for unified Lesson and Exercise content.
 */
class Contenu_Controller {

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
	protected string $rest_base = 'contenu';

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
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_contenu_batch' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_apprentissage_access' ),
					'args'                => array(
						'ids' => array(
							'description'       => __( 'Liste de 1 à 50 IDs de contenus (virgule-séparés ou tableau).', 'roi' ),
							'required'          => true,
							'validate_callback' => static function ( mixed $param ): bool {
								$ids = self::parse_batch_ids( $param );
								return count( $ids ) >= 1 && count( $ids ) <= 50;
							},
							'sanitize_callback' => static fn( mixed $param ): array => self::parse_batch_ids( $param ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_contenu' ),
					'permission_callback' => array( Permissions_Helper::class, 'check_apprentissage_access' ),
					'args'                => array(
						'id' => array(
							'description'       => __( 'ID du contenu (leçon, exercice ou vidéo).', 'roi' ),
							'type'              => 'integer',
							'required'          => true,
							'validate_callback' => static function ( $param ): bool {
								return is_numeric( $param ) && (int) $param > 0;
							},
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
	}

	/**
	 * Get details of a single Lesson or Exercise.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_contenu( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, array( 'roi_exercice', 'roi_lecon', 'roi_video' ), true ) ) {
			return new WP_Error(
				'rest_contenu_not_found',
				__( 'Contenu non trouvé ou non publié.', 'roi' ),
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response( $this->build_contenu_payload( $post ) );
	}

	/**
	 * Get a batch of up to 50 published content items with cache priming.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_contenu_batch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$raw_ids = $request->get_param( 'ids' );
		$ids     = is_array( $raw_ids ) ? self::parse_batch_ids( $raw_ids ) : array();

		if ( empty( $ids ) || count( $ids ) > 50 ) {
			return new WP_Error(
				'invalid_contenu_ids',
				__( 'Veuillez fournir entre 1 et 50 identifiants de contenu valides.', 'roi' ),
				array( 'status' => 400 )
			);
		}

		_prime_post_caches( $ids, true, true );

		$items       = array();
		$missing_ids = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, array( 'roi_exercice', 'roi_lecon', 'roi_video' ), true ) ) {
				$missing_ids[] = $id;
				continue;
			}

			$items[] = $this->build_contenu_payload( $post );
		}

		return new WP_REST_Response(
			array(
				'items'       => $items,
				'missing_ids' => $missing_ids,
			),
			200
		);
	}

	/**
	 * Builds the normalized payload for a single lesson, exercise, or video post.
	 *
	 * @param WP_Post $post Content post.
	 * @return array<string, mixed>
	 */
	private function build_contenu_payload( WP_Post $post ): array {
		$chapitre_nom     = '';
		$chapitre_couleur = '';

		$terms = get_the_terms( $post->ID, 'roi_chapitre' );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			$term             = $terms[0];
			$chapitre_nom     = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$chapitre_couleur = (string) get_term_meta( $term->term_id, '_roi_chapitre_couleur', true );
		}

		$is_exercice = 'roi_exercice' === $post->post_type;
		$is_video    = 'roi_video' === $post->post_type;

		if ( $is_exercice ) {
			$niveau_meta = get_post_meta( $post->ID, '_roi_exercice_niveau', true );
		} elseif ( $is_video ) {
			$niveau_meta = get_post_meta( $post->ID, '_roi_video_niveau', true );
		} else {
			$niveau_meta = get_post_meta( $post->ID, '_roi_lecon_niveau', true );
		}
		$niveau = is_numeric( $niveau_meta ) ? (int) $niveau_meta : 1;

		$data = array(
			'id'               => $post->ID,
			'titre'            => html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'post_type'        => $post->post_type,
			'chapitre_nom'     => $chapitre_nom,
			'chapitre_couleur' => $chapitre_couleur,
			'niveau'           => $niveau,
			'modified'         => (string) $post->post_modified,
		);

		if ( $is_exercice ) {
			$type_meta      = get_post_meta( $post->ID, '_roi_exercice_type', true );
			$config_meta    = get_post_meta( $post->ID, '_roi_exercice_config', true );
			$parsed_config  = \ROI\DTO\Exercice_Config_DTO::parse_raw_config( $config_meta );
			$data['type']   = is_numeric( $type_meta ) ? (int) $type_meta : 0;
			$data['config'] = $parsed_config;

			if ( null === $parsed_config && is_string( $config_meta ) && '' !== trim( $config_meta ) ) {
				$data['config'] = array( 'raw_json' => $config_meta );
			}
		} elseif ( $is_video ) {
			$data['video_url']    = (string) get_post_meta( $post->ID, '_roi_video_url', true );
			$data['video_id']     = (string) get_post_meta( $post->ID, '_roi_video_id', true );
			$data['duree']        = (string) get_post_meta( $post->ID, '_roi_video_duree', true );
			$data['contenu_html'] = (string) apply_filters( 'the_content', $post->post_content );
		} else {
			$contenu_html         = (string) apply_filters( 'the_content', $post->post_content );
			$data['contenu_html'] = $contenu_html;
			$data['media_urls']   = ( new Html_Processor() )->extract_media_urls( $contenu_html );
		}

		return $data;
	}

	/**
	 * Parses a comma-separated string or array of IDs into unique positive integers.
	 *
	 * @param mixed $raw Raw ids parameter.
	 * @return list<int>
	 */
	private static function parse_batch_ids( mixed $raw ): array {
		$tokens = array();

		if ( is_string( $raw ) ) {
			$tokens = explode( ',', $raw );
		} elseif ( is_array( $raw ) ) {
			$tokens = $raw;
		} else {
			return array();
		}

		$ids = array();
		foreach ( $tokens as $token ) {
			$trimmed = is_string( $token ) ? trim( $token ) : $token;
			if ( ! is_numeric( $trimmed ) ) {
				return array();
			}
			$int_val = (int) $trimmed;
			if ( $int_val <= 0 ) {
				return array();
			}
			$ids[] = $int_val;
		}

		return array_values( array_unique( $ids ) );
	}
}
