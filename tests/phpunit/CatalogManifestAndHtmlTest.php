<?php
/**
 * Tests for Html_Processor media extraction, Contenu batch, Parcours catalog header,
 * Catalog_Manifest_Service ring buffer & force_full_reset(), and FFE 07-01 -> 09-30 overlap.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Tests;

use PHPUnit\Framework\TestCase;
use ROI\API\REST\Contenu_Controller;
use ROI\API\REST\Devices_Controller;
use ROI\API\REST\Parcours_Controller;
use ROI\API\REST\Permissions_Helper;
use ROI\Services\Html_Processor;
use ROI\Services\Offline\Catalog_Manifest_Service;
use ROI\Services\Offline\Dame_Bridge_Service;
use WP_Error;
use WP_REST_Request;

class CatalogManifestAndHtmlTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		WpTestState::reset();
	}

	public function test_html_processor_extracts_unique_media_urls_without_regex(): void {
		$html = '<div class="lesson"><p>Intro</p><img src="https://example.com/wp-content/uploads/a.png" alt="A" />'
			. '<picture><source src="https://example.com/wp-content/uploads/b.webp" /><img src="https://example.com/wp-content/uploads/a.png" /></picture>'
			. '<video><source src="https://example.com/wp-content/uploads/c.mp4"></video></div>';

		$urls = ( new Html_Processor() )->extract_media_urls( $html );
		$this->assertSame(
			array(
				'https://example.com/wp-content/uploads/a.png',
				'https://example.com/wp-content/uploads/b.webp',
				'https://example.com/wp-content/uploads/c.mp4',
			),
			$urls
		);
	}

	public function test_contenu_batch_returns_items_media_urls_and_missing_ids(): void {
		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::$current_user_id = 2;

		WpTestState::add_post( 401, 'roi_lecon', 'Lecon 1', 'publish', '<p>Texte</p><img src="https://example.com/img1.png" />' );
		WpTestState::add_post( 402, 'roi_exercice', 'Ex 1', 'publish', '' );
		WpTestState::add_post( 403, 'roi_lecon', 'Brouillon', 'draft', '<p>Hidden</p>' );

		$controller = new Contenu_Controller();
		$req        = new WP_REST_Request( 'GET', '/roi/v1/contenu' );
		$req->set_param( 'ids', array( 401, 402, 403, 999 ) );

		$res  = $controller->get_contenu_batch( $req );
		$data = $res->get_data();

		$this->assertCount( 2, $data['items'] );
		$this->assertSame( array( 'https://example.com/img1.png' ), $data['items'][0]['media_urls'] );
		$this->assertSame( array( 403, 999 ), $data['missing_ids'] );
	}

	public function test_catalog_manifest_delta_autoload_false_and_force_full_reset(): void {
		WpTestState::add_post( 101, 'roi_cours', 'Cours 1', 'publish', '', '2026-12-01 10:00:00' );
		WpTestState::update_post_meta( 101, '_roi_cours_playlist', wp_json_encode( array( array( 'id' => 401 ) ) ) );
		WpTestState::add_post( 401, 'roi_lecon', 'Lecon 1', 'publish', '<img src="https://example.com/a.png" />', '2026-12-01 10:00:00' );

		$service = new Catalog_Manifest_Service();
		$meta1   = $service->get_catalog_meta();
		$v1      = $meta1['catalog_version'];

		$this->assertFalse( WpTestState::$options_autoload[ Catalog_Manifest_Service::OPTION_NAME ] );

		// Same version -> zero delta.
		$delta_same = $service->compute_delta( $v1 );
		$this->assertFalse( $delta_same['full_reset_required'] );
		$this->assertEmpty( $delta_same['changed_content_ids'] );

		// Modify lesson 401 and invalidate catalog meta.
		WpTestState::add_post( 401, 'roi_lecon', 'Lecon 1', 'publish', '<img src="https://example.com/a.png" />', '2026-12-02 11:00:00' );
		$service->invalidate_catalog_meta();
		$v2         = $service->get_catalog_version();
		$delta_diff = $service->compute_delta( $v1 );

		$this->assertFalse( $delta_diff['full_reset_required'] );
		$this->assertSame( array( 401 ), $delta_diff['changed_content_ids'] );
		$this->assertSame( 1, $delta_diff['media_urls_count'] );

		// Force full reset clears snapshot history and bumps epoch -> old v1/v2 require full_reset.
		$reset = $service->force_full_reset();
		$this->assertSame( 2, $reset['catalog_epoch'] );

		$delta_after_reset = $service->compute_delta( $v2 );
		$this->assertTrue( $delta_after_reset['full_reset_required'] );
		$this->assertSame( array( 101 ), $delta_after_reset['changed_course_ids'] );
		$this->assertSame( array( 401 ), $delta_after_reset['changed_content_ids'] );
	}

	public function test_parcours_include_all_audiences_and_catalog_version_header(): void {
		$devices = new Devices_Controller();
		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::add_user( 3, array( 'membre' ), 'kid@example.com', 'Kid' );

		WpTestState::add_term( 'dame_saison_adhesion', 10, 'Saison 2026/2027', 'saison-2026-2027' );
		WpTestState::$options['dame_current_season_tag_id'] = 10;
		WpTestState::add_post( 60, 'adherent', 'Kid' );
		WpTestState::update_post_meta( 60, '_dame_email', 'kid@example.com' );
		WpTestState::set_object_terms( 60, 'dame_saison_adhesion', array( 10 ) );

		WpTestState::add_post( 701, 'roi_cours', 'Cours Restreint', 'publish' );
		WpTestState::update_post_meta( 701, '_roi_cours_audience_type', 'restricted' );
		WpTestState::update_post_meta( 701, '_roi_cours_target_members', wp_json_encode( array( 999 ) ) );

		// Activate Club device & Individual device.
		WpTestState::$current_user_id = 2;
		$club_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$club_req->set_param( 'device_name', 'Club' );
		$club_req->set_param( 'requested_mode', 'club' );
		$club_token = $devices->activate_device( $club_req )->get_data()['device_token'];

		WpTestState::$current_user_id = 3;
		$ind_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$ind_req->set_param( 'device_name', 'Ind' );
		$ind_req->set_param( 'requested_mode', 'individual' );
		$ind_token = $devices->activate_device( $ind_req )->get_data()['device_token'];

		WpTestState::$current_user_id = 0;
		$parcours = new Parcours_Controller();

		// Individual requesting include_all_audiences=1 is rejected with 403.
		$req_ind = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$req_ind->set_header( 'X-ROI-Device-Token', $ind_token );
		$req_ind->set_param( 'include_all_audiences', true );
		$this->assertTrue( Permissions_Helper::check_apprentissage_access( $req_ind ) );
		$res_ind = $parcours->get_parcours( $req_ind );
		$this->assertInstanceOf( WP_Error::class, $res_ind );
		$this->assertSame( 403, $res_ind->get_error_data()['status'] );

		// Club requesting include_all_audiences=1 receives all courses + X-ROI-Catalog-Version header.
		$req_club = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$req_club->set_header( 'X-ROI-Device-Token', $club_token );
		$req_club->set_param( 'include_all_audiences', true );
		$this->assertTrue( Permissions_Helper::check_apprentissage_access( $req_club ) );
		$res_club = $parcours->get_parcours( $req_club );
		$this->assertCount( 1, $res_club->get_data() );
		$this->assertArrayHasKey( 'X-ROI-Catalog-Version', $res_club->get_headers() );
	}

	public function test_dame_bridge_ffe_overlap_ends_sept_30(): void {
		WpTestState::add_term( 'dame_saison_adhesion', 10, 'Saison 2025/2026', 'saison-2025-2026' );
		WpTestState::add_term( 'dame_saison_adhesion', 11, 'Saison 2026/2027', 'saison-2026-2027' );
		WpTestState::$options['dame_current_season_tag_id'] = 11;

		$bridge = new Dame_Bridge_Service();

		// Sept 30 -> both seasons valid.
		WpTestState::$mock_date_y  = '2026';
		WpTestState::$mock_date_md = '09-30';
		$info_sep                  = $bridge->get_current_season_info();
		$this->assertSame( array( 10, 11 ), $info_sep['valid_season_ids'] );

		// Oct 01 -> only current season 11 valid.
		WpTestState::$mock_date_md = '10-01';
		$info_oct                  = $bridge->get_current_season_info();
		$this->assertSame( array( 11 ), $info_oct['valid_season_ids'] );
	}
}
