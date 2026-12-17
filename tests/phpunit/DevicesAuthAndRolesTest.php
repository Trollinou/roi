<?php
/**
 * Tests for Device activation, roles, pairing codes, rate limiting, revocation & final flush (§9.2.1, §9.2.2, §9.2.6).
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Tests;

use PHPUnit\Framework\TestCase;
use ROI\API\REST\Devices_Controller;
use ROI\API\REST\Parcours_Controller;
use ROI\API\REST\Permissions_Helper;
use ROI\API\REST\Progression_Controller;
use ROI\API\REST\Games_Controller;
use ROI\API\REST\Contenu_Controller;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

class DevicesAuthAndRolesTest extends TestCase {

	private Devices_Controller $devices;

	protected function setUp(): void {
		parent::setUp();
		WpTestState::reset();
		$this->devices = new Devices_Controller();

		WpTestState::add_term( 'dame_saison_adhesion', 10, 'Saison 2026/2027', 'saison-2026-2027' );
		WpTestState::$options['dame_current_season_tag_id'] = 10;

		WpTestState::add_post( 45, 'adherent', 'Leo Martin' );
		WpTestState::update_post_meta( 45, '_dame_email', 'leo@example.com' );
		WpTestState::set_object_terms( 45, 'dame_saison_adhesion', array( 10 ) );
		update_post_meta( 45, '_dame_email', 'leo@example.com' );

		WpTestState::add_post( 200, 'roi_exercice', 'Ex 1' );
	}

	public function test_membre_can_activate_individual_but_not_club(): void {
		WpTestState::add_user( 1, array( 'membre' ), 'leo@example.com', 'Leo' );
		WpTestState::$current_user_id = 1;

		$req_club = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$req_club->set_param( 'device_name', 'PC Club' );
		$req_club->set_param( 'requested_mode', 'club' );
		$res_club = $this->devices->activate_device( $req_club );
		$this->assertInstanceOf( WP_Error::class, $res_club );
		$this->assertSame( 403, $res_club->get_error_data()['status'] );

		$req_ind = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$req_ind->set_param( 'device_name', 'Tablette Leo' );
		$req_ind->set_param( 'requested_mode', 'individual' );
		$res_ind = $this->devices->activate_device( $req_ind );
		$this->assertInstanceOf( WP_REST_Response::class, $res_ind );
		$data = $res_ind->get_data();
		$this->assertSame( 'individual', $data['mode'] );
		$this->assertStringContainsString( 'roi_dt_', $data['device_token'] );
		$this->assertContains( 45, $data['allowed_member_ids'] );
	}

	public function test_trainer_and_admin_can_activate_club_while_staff_editor_cannot_pair_or_revoke(): void {
		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::$current_user_id = 2;

		$this->assertTrue( Permissions_Helper::check_entraineur_access() );

		$req_club = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$req_club->set_param( 'device_name', 'PC Salle 1' );
		$req_club->set_param( 'requested_mode', 'club' );
		$res_club = $this->devices->activate_device( $req_club );
		$this->assertInstanceOf( WP_REST_Response::class, $res_club );
		$this->assertSame( 'club', $res_club->get_data()['mode'] );

		$req_code = new WP_REST_Request( 'POST', '/roi/v1/devices/pairing-codes' );
		$req_code->set_param( 'suggested_name', 'PC Salle 2' );
		$res_code = $this->devices->create_pairing_code( $req_code );
		$this->assertInstanceOf( WP_REST_Response::class, $res_code );
		$this->assertSame( 8, strlen( $res_code->get_data()['code'] ) );

		// Staff and Editor roles are strictly refused by check_entraineur_access().
		WpTestState::add_user( 3, array( 'staff' ), 'staff@example.com', 'Staff' );
		WpTestState::$current_user_id = 3;
		$staff_access = Permissions_Helper::check_entraineur_access();
		$this->assertInstanceOf( WP_Error::class, $staff_access );
		$this->assertSame( 403, $staff_access->get_error_data()['status'] );

		WpTestState::add_user( 4, array( 'editor' ), 'editor@example.com', 'Editor' );
		WpTestState::$current_user_id = 4;
		$editor_access = Permissions_Helper::check_entraineur_access();
		$this->assertInstanceOf( WP_Error::class, $editor_access );
		$this->assertSame( 403, $editor_access->get_error_data()['status'] );
	}

	public function test_pairing_code_single_use_expiry_and_ip_rate_limit_429(): void {
		global $wpdb;

		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::$current_user_id = 2;

		$req_code = new WP_REST_Request( 'POST', '/roi/v1/devices/pairing-codes' );
		$res_code = $this->devices->create_pairing_code( $req_code );
		$code     = $res_code->get_data()['code'];

		WpTestState::$current_user_id = 0;
		$_SERVER['REMOTE_ADDR']       = '203.0.113.10';

		$pair_req1 = new WP_REST_Request( 'POST', '/roi/v1/devices/pair' );
		$pair_req1->set_param( 'pairing_code', $code );
		$pair_req1->set_param( 'device_name', 'PC Club A' );
		$pair_res1 = $this->devices->pair_device( $pair_req1 );
		$this->assertInstanceOf( WP_REST_Response::class, $pair_res1 );
		$this->assertSame( 'club', $pair_res1->get_data()['mode'] );

		// Second call with same code must fail.
		$pair_req2 = new WP_REST_Request( 'POST', '/roi/v1/devices/pair' );
		$pair_req2->set_param( 'pairing_code', $code );
		$pair_req2->set_param( 'device_name', 'PC Club B' );
		$pair_res2 = $this->devices->pair_device( $pair_req2 );
		$this->assertInstanceOf( WP_Error::class, $pair_res2 );
		$this->assertSame( 400, $pair_res2->get_error_data()['status'] );

		// Expired pairing code fails.
		$exp_code = $this->devices->create_pairing_code( new WP_REST_Request( 'POST', '/roi/v1/devices/pairing-codes' ) )->get_data()['code'];
		foreach ( $wpdb->pairing_codes as &$row ) {
			if ( $row['code_hash'] === hash( 'sha256', $exp_code ) ) {
				$row['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
			}
		}
		$pair_exp = new WP_REST_Request( 'POST', '/roi/v1/devices/pair' );
		$pair_exp->set_param( 'pairing_code', $exp_code );
		$pair_exp->set_param( 'device_name', 'PC Exp' );
		$this->assertInstanceOf( WP_Error::class, $this->devices->pair_device( $pair_exp ) );

		// 6th erroneous attempt from same IP triggers 429 Too Many Requests.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
		for ( $i = 1; $i <= 5; $i++ ) {
			$bad = new WP_REST_Request( 'POST', '/roi/v1/devices/pair' );
			$bad->set_param( 'pairing_code', 'BADCODE' . $i );
			$bad->set_param( 'device_name', 'Attacker' );
			$err = $this->devices->pair_device( $bad );
			$this->assertInstanceOf( WP_Error::class, $err );
			$this->assertSame( 400, $err->get_error_data()['status'] );
		}
		$sixth = new WP_REST_Request( 'POST', '/roi/v1/devices/pair' );
		$sixth->set_param( 'pairing_code', 'BADCODE9' );
		$sixth->set_param( 'device_name', 'Attacker' );
		$err6 = $this->devices->pair_device( $sixth );
		$this->assertInstanceOf( WP_Error::class, $err6 );
		$this->assertSame( 429, $err6->get_error_data()['status'] );
	}

	public function test_option_b_device_id_header_and_revocation_and_final_flush(): void {
		global $wpdb;

		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::$current_user_id = 2;

		$act_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$act_req->set_param( 'device_name', 'PC Club 1' );
		$act_req->set_param( 'requested_mode', 'club' );
		$act_data = $this->devices->activate_device( $act_req )->get_data();
		$uuid     = $act_data['device_uuid'];
		$token    = $act_data['device_token'];

		// Switch to device-only auth (no WP user logged in).
		WpTestState::$current_user_id = 0;

		// Option B: omitted X-ROI-Device-Id works, matching works, mismatched fails 403.
		$req_ok = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$req_ok->set_header( 'X-ROI-Device-Token', $token );
		$this->assertTrue( Permissions_Helper::check_apprentissage_access( $req_ok ) );

		$req_mismatch = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$req_mismatch->set_header( 'X-ROI-Device-Token', $token );
		$req_mismatch->set_header( 'X-ROI-Device-Id', '00000000-0000-4000-8000-000000000000' );
		$err_mismatch = Permissions_Helper::check_apprentissage_access( $req_mismatch );
		$this->assertInstanceOf( WP_Error::class, $err_mismatch );
		$this->assertSame( 403, $err_mismatch->get_error_data()['status'] );

		// Revoke device with allow_final_flush = false -> 403 roi_device_revoked everywhere.
		WpTestState::$current_user_id = 2;
		$rev_req = new WP_REST_Request( 'DELETE', '/roi/v1/devices/' . $uuid );
		$rev_req->set_param( 'uuid', $uuid );
		$rev_req->set_param( 'allow_final_flush', false );
		$rev_res = $this->devices->revoke_device( $rev_req );
		$this->assertInstanceOf( WP_REST_Response::class, $rev_res );

		WpTestState::$current_user_id = 0;
		$routes = array(
			array( 'GET', '/roi/v1/devices/manifest', 'manifest' ),
			array( 'GET', '/roi/v1/progression', 'app' ),
			array( 'POST', '/roi/v1/progression', 'app' ),
			array( 'POST', '/roi/v1/games', 'app' ),
			array( 'GET', '/roi/v1/parcours', 'app' ),
			array( 'GET', '/roi/v1/contenu', 'app' ),
		);
		foreach ( $routes as $r ) {
			$req = new WP_REST_Request( $r[0], $r[1] );
			$req->set_header( 'X-ROI-Device-Token', $token );
			$err = ( 'manifest' === $r[2] )
				? $this->devices->check_manifest_permissions( $req )
				: Permissions_Helper::check_apprentissage_access( $req );
			$this->assertInstanceOf( WP_Error::class, $err, 'Expected 403 on ' . $r[0] . ' ' . $r[1] );
			$this->assertSame( 'roi_device_revoked', $err->get_error_code() );
			$this->assertSame( 403, $err->get_error_data()['status'] );
		}

		// Expired individual device with allow_final_flush = 1 can flush POST /progression & POST /games, but not GET /parcours.
		WpTestState::add_user( 5, array( 'membre' ), 'expired@example.com', 'Expired Parent' );
		WpTestState::$current_user_id = 5;
		$exp_act = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$exp_act->set_param( 'device_name', 'Tel Expired' );
		$exp_act->set_param( 'requested_mode', 'individual' );
		$exp_data = $this->devices->activate_device( $exp_act )->get_data();

		// Mark allow_final_flush = 1 on device row (with no active linked member -> triggers expired).
		$exp_hash = hash( 'sha256', $exp_data['device_token'] );
		foreach ( $wpdb->devices as &$d ) {
			if ( $d['token_hash'] === $exp_hash ) {
				$d['allow_final_flush'] = 1;
			}
		}
		\ROI\Services\Offline\Device_Auth_Service::invalidate_device_cache( $exp_hash );
		WpTestState::$current_user_id = 0;

		$manifest_req = new WP_REST_Request( 'GET', '/roi/v1/devices/manifest' );
		$manifest_req->set_header( 'X-ROI-Device-Token', $exp_data['device_token'] );
		$this->assertTrue( $this->devices->check_manifest_permissions( $manifest_req ) );
		$manifest_data = $this->devices->get_manifest( $manifest_req )->get_data();
		$this->assertSame( 'expired', $manifest_data['device_status'] );
		$this->assertTrue( $manifest_data['allow_final_flush'] );

		$expected_min_version = defined( 'DAME_PWA_VERSION' ) ? DAME_PWA_VERSION : '1.0.0';
		$this->assertSame( $expected_min_version, $manifest_data['min_required_app_version'] );

		add_filter(
			'roi_min_required_eea_version',
			static fn(): string => '1.14.8'
		);
		$filtered_manifest = $this->devices->get_manifest( $manifest_req )->get_data();
		$this->assertSame( '1.14.8', $filtered_manifest['min_required_app_version'] );
		remove_all_filters( 'roi_min_required_eea_version' );

		$flush_prog = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$flush_prog->set_header( 'X-ROI-Device-Token', $exp_data['device_token'] );
		$this->assertTrue( Permissions_Helper::check_apprentissage_access( $flush_prog ) );

		$flush_games = new WP_REST_Request( 'POST', '/roi/v1/games' );
		$flush_games->set_header( 'X-ROI-Device-Token', $exp_data['device_token'] );
		$this->assertTrue( Permissions_Helper::check_apprentissage_access( $flush_games ) );

		$blocked_parcours = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$blocked_parcours->set_header( 'X-ROI-Device-Token', $exp_data['device_token'] );
		$parcours_err = Permissions_Helper::check_apprentissage_access( $blocked_parcours );
		$this->assertInstanceOf( WP_Error::class, $parcours_err );
		$this->assertSame( 'roi_subscription_expired', $parcours_err->get_error_code() );
	}
}
