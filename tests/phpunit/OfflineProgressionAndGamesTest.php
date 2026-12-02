<?php
/**
 * Tests for GDPR scopes, members without WP account, migration, batch idempotence, reset watermark, and game dedup (§9.2.3 - §9.2.5).
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Tests;

use PHPUnit\Framework\TestCase;
use ROI\API\REST\Devices_Controller;
use ROI\API\REST\Games_Controller;
use ROI\API\REST\Permissions_Helper;
use ROI\API\REST\Progression_Controller;
use ROI\Core\Activator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

class OfflineProgressionAndGamesTest extends TestCase {

	private Devices_Controller $devices;
	private Progression_Controller $progression;
	private Games_Controller $games;

	protected function setUp(): void {
		parent::setUp();
		WpTestState::reset();

		$this->devices     = new Devices_Controller();
		$this->progression = new Progression_Controller();
		$this->games       = new Games_Controller();

		WpTestState::add_term( 'dame_saison_adhesion', 10, 'Saison 2026/2027', 'saison-2026-2027' );
		WpTestState::$options['dame_current_season_tag_id'] = 10;
		WpTestState::add_term( 'dame_group', 20, 'Jeunes', 'jeunes' );

		// Member 51: linked to parent@example.com; Member 52: another child (no WP account).
		WpTestState::add_post( 51, 'adherent', 'Alice Dupont' );
		WpTestState::update_post_meta( 51, '_dame_first_name', 'Alice' );
		WpTestState::update_post_meta( 51, '_dame_last_name', 'Dupont' );
		WpTestState::update_post_meta( 51, '_dame_legal_rep_1_email', 'parent@example.com' );
		WpTestState::update_post_meta( 51, '_dame_phone', '0601020304' );
		WpTestState::update_post_meta( 51, '_dame_birth_date', '2015-05-12' );
		WpTestState::set_object_terms( 51, 'dame_saison_adhesion', array( 10 ) );
		WpTestState::set_object_terms( 51, 'dame_group', array( 20 ) );

		WpTestState::add_post( 52, 'adherent', 'Bob SansCompte' );
		WpTestState::update_post_meta( 52, '_dame_first_name', 'Bob' );
		WpTestState::update_post_meta( 52, '_dame_last_name', 'SansCompte' );
		WpTestState::update_post_meta( 52, '_dame_email', 'other@example.com' );
		WpTestState::set_object_terms( 52, 'dame_saison_adhesion', array( 10 ) );

		// Course + Exercise posts.
		WpTestState::add_post( 101, 'roi_cours', 'Cours Jeunes' );
		WpTestState::update_post_meta( 101, '_roi_cours_audience_type', 'restricted' );
		WpTestState::update_post_meta( 101, '_roi_cours_target_groups', wp_json_encode( array( 20 ) ) );
		WpTestState::update_post_meta( 101, '_roi_cours_playlist', wp_json_encode( array( array( 'id' => 301 ) ) ) );

		WpTestState::add_post( 301, 'roi_exercice', 'Mat en 1' );
		WpTestState::add_post( 302, 'roi_lecon', 'Lecon Fou' );
	}

	public function test_individual_scope_isolation_gdpr_and_forbidden_endpoints(): void {
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		WpTestState::$current_user_id = 11;

		$act_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$act_req->set_param( 'device_name', 'iPad Maison' );
		$act_req->set_param( 'requested_mode', 'individual' );
		$token = $this->devices->activate_device( $act_req )->get_data()['device_token'];

		// Switch to device-token-only.
		WpTestState::$current_user_id = 0;

		// 1. GET /progression?scope=device must return only Member 51 and zero PII.
		$scope_req = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$scope_req->set_header( 'X-ROI-Device-Token', $token );
		$scope_req->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $scope_req ) );
		$scope_data = $this->progression->obtenir_progression( $scope_req )->get_data();

		$this->assertArrayHasKey( 'profiles', $scope_data );
		$this->assertCount( 1, $scope_data['profiles'] );
		$profile = $scope_data['profiles'][0];
		$this->assertSame( 51, $profile['member_id'] );
		$this->assertSame( 'Dupont', $profile['nom'] );
		$this->assertSame( 'Alice', $profile['prenom'] );
		$this->assertArrayNotHasKey( 'email', $profile );
		$this->assertArrayNotHasKey( 'phone', $profile );
		$this->assertArrayNotHasKey( 'birth_date', $profile );
		$this->assertArrayNotHasKey( 'legal_rep', $profile );
		$json_dump = (string) wp_json_encode( $scope_data );
		$this->assertStringNotContainsString( 'parent@example.com', $json_dump );
		$this->assertStringNotContainsString( '0601020304', $json_dump );
		$this->assertStringNotContainsString( '2015-05-12', $json_dump );

		// 2. Individual token cannot read or write third-party member 52.
		$read_other = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$read_other->set_header( 'X-ROI-Device-Token', $token );
		$read_other->set_param( 'member_id', 52 );
		$this->assertTrue( $this->progression->check_adherent_permissions( $read_other ) );
		$err_read = $this->progression->obtenir_progression( $read_other );
		$this->assertInstanceOf( WP_Error::class, $err_read );
		$this->assertSame( 403, $err_read->get_error_data()['status'] );

		$batch_other = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$batch_other->set_header( 'X-ROI-Device-Token', $token );
		$batch_other->set_param(
			'events',
			array(
				array(
					'client_event_uuid'   => '11111111-1111-4111-8111-111111111111',
					'member_id'           => 52,
					'element_id'          => 301,
					'validated_at_client' => '2026-12-02T14:00:00Z',
				),
			)
		);
		$batch_res = $this->progression->enregistrer_progression( $batch_other )->get_data();
		$this->assertSame( 'forbidden', $batch_res['results'][0]['status'] );

		// 3. POST /progression/reset and GET /games strictly refuse Device Tokens.
		$reset_perm = $this->progression->check_entraineur_permissions();
		$this->assertInstanceOf( WP_Error::class, $reset_perm );
		$this->assertSame( 401, $reset_perm->get_error_data()['status'] );

		$games_perm = $this->games->get_games_permissions_check();
		$this->assertInstanceOf( WP_Error::class, $games_perm );
		$this->assertSame( 401, $games_perm->get_error_data()['status'] );
	}

	public function test_member_without_wp_user_and_idempotent_usermeta_migration(): void {
		global $wpdb;

		// Seed legacy usermeta for member 51 under user 11.
		add_user_meta(
			11,
			'_roi_element_valide_member_51',
			array(
				'element_id' => 302,
				'date'       => '2026-11-15 12:00:00',
				'time_spent' => 95,
				'attempts'   => 2,
			)
		);

		Activator::migrate_usermeta_progression();
		$this->assertCount( 1, $wpdb->progression );
		// Second execution must remain idempotent (still 1 row).
		Activator::migrate_usermeta_progression();
		$this->assertCount( 1, $wpdb->progression );

		// Club device can read/write member 52 who has ZERO WordPress user account.
		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::$current_user_id = 2;
		$club_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$club_req->set_param( 'device_name', 'PC Club' );
		$club_req->set_param( 'requested_mode', 'club' );
		$club_token = $this->devices->activate_device( $club_req )->get_data()['device_token'];

		WpTestState::$current_user_id = 0;

		$post_prog = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_prog->set_header( 'X-ROI-Device-Token', $club_token );
		$post_prog->set_param( 'member_id', 52 );
		$post_prog->set_param( 'element_id', 301 );
		$this->assertTrue( $this->progression->check_adherent_permissions( $post_prog ) );
		$post_res = $this->progression->enregistrer_progression( $post_prog );
		$this->assertInstanceOf( WP_REST_Response::class, $post_res );
		$this->assertSame( 1, $post_res->get_data()['validated_count'] );

		$get_prog = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$get_prog->set_header( 'X-ROI-Device-Token', $club_token );
		$get_prog->set_param( 'member_id', 52 );
		$this->assertTrue( $this->progression->check_adherent_permissions( $get_prog ) );
		$elements = $this->progression->obtenir_progression( $get_prog )->get_data();
		$this->assertSame( array( 301 ), $elements );
	}

	public function test_batch_idempotence_reset_watermark_and_game_client_uuid_dedup(): void {
		WpTestState::add_user( 2, array( 'entraineur' ), 'coach@example.com', 'Coach' );
		WpTestState::$current_user_id = 2;
		$club_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$club_req->set_param( 'device_name', 'PC Club' );
		$club_req->set_param( 'requested_mode', 'club' );
		$club_token = $this->devices->activate_device( $club_req )->get_data()['device_token'];

		// Trainer resets course 101 (element 301) for member_51 at current UTC time.
		$reset_req = new WP_REST_Request( 'POST', '/roi/v1/progression/reset' );
		$reset_req->set_param( 'student_id', 'member_51' );
		$reset_req->set_param( 'course_id', 101 );
		$reset_res = $this->progression->reset_progression_cours( $reset_req );
		$this->assertInstanceOf( WP_REST_Response::class, $reset_res );
		$this->assertTrue( $reset_res->get_data()['success'] );

		WpTestState::$current_user_id = 0;

		$past_iso   = gmdate( 'c', time() - 3600 );
		$future_iso = gmdate( 'c', time() + 60 );

		// 1. Stale offline validation before reset_at -> stale_after_reset.
		// 2. Fresh validation after reset_at on element 302 -> accepted.
		$batch_req = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$batch_req->set_header( 'X-ROI-Device-Token', $club_token );
		$batch_req->set_param(
			'events',
			array(
				array(
					'client_event_uuid'   => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1',
					'member_id'           => 51,
					'element_id'          => 301,
					'validated_at_client' => $past_iso,
				),
				array(
					'client_event_uuid'   => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2',
					'member_id'           => 51,
					'element_id'          => 302,
					'time_spent'          => 35,
					'attempts'            => 1,
					'source'              => 'club',
					'validated_at_client' => $future_iso,
				),
			)
		);
		$this->assertTrue( $this->progression->check_adherent_permissions( $batch_req ) );
		$res1 = $this->progression->enregistrer_progression( $batch_req )->get_data();
		$this->assertSame( 'stale_after_reset', $res1['results'][0]['status'] );
		$this->assertSame( 'accepted', $res1['results'][1]['status'] );

		// Re-sending same UUID for element 302 -> duplicate_ignored.
		$dup_req = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$dup_req->set_header( 'X-ROI-Device-Token', $club_token );
		$dup_req->set_param(
			'events',
			array(
				array(
					'client_event_uuid'   => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2',
					'member_id'           => 51,
					'element_id'          => 302,
					'validated_at_client' => $future_iso,
				),
			)
		);
		$this->assertTrue( $this->progression->check_adherent_permissions( $dup_req ) );
		$res2 = $this->progression->enregistrer_progression( $dup_req )->get_data();
		$this->assertSame( 'duplicate_ignored', $res2['results'][0]['status'] );

		// Element 301 stays unvalidated after stale event, while 302 is validated.
		$prog_check = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$prog_check->set_header( 'X-ROI-Device-Token', $club_token );
		$prog_check->set_param( 'member_id', 51 );
		$this->assertTrue( $this->progression->check_adherent_permissions( $prog_check ) );
		$this->assertSame( array( 302 ), $this->progression->obtenir_progression( $prog_check )->get_data() );

		// Game batch upload with client_uuid deduplication (only one roi_partie post created).
		$game_uuid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1';
		$game_item = array(
			'client_uuid'      => $game_uuid,
			'member_id'        => 51,
			'difficulty_level' => 3,
			'hints_count'      => 1,
			'takebacks_count'  => 0,
			'duration'         => 180,
			'pgn'              => '1. e4 e5 2. Nf3 Nc6 *',
			'played_at_client' => '2026-12-02T14:30:00Z',
		);

		$g_req1 = new WP_REST_Request( 'POST', '/roi/v1/games' );
		$g_req1->set_header( 'X-ROI-Device-Token', $club_token );
		$g_req1->set_param( 'games', array( $game_item ) );
		$this->assertTrue( $this->games->save_game_permissions_check( $g_req1 ) );
		$g_res1 = $this->games->save_game( $g_req1 )->get_data();
		$this->assertSame( 'accepted', $g_res1['results'][0]['status'] );
		$created_id = $g_res1['results'][0]['id'];

		$g_req2 = new WP_REST_Request( 'POST', '/roi/v1/games' );
		$g_req2->set_header( 'X-ROI-Device-Token', $club_token );
		$g_req2->set_param( 'games', array( $game_item ) );
		$this->assertTrue( $this->games->save_game_permissions_check( $g_req2 ) );
		$g_res2 = $this->games->save_game( $g_req2 )->get_data();
		$this->assertSame( 'duplicate_ignored', $g_res2['results'][0]['status'] );
		$this->assertSame( $created_id, $g_res2['results'][0]['id'] );

		$all_games = get_posts(
			array(
				'post_type'      => 'roi_partie',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
			)
		);
		$this->assertCount( 1, $all_games );
	}
}
