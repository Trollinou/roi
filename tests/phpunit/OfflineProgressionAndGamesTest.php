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
use ROI\API\REST\Parcours_Controller;
use ROI\API\REST\Permissions_Helper;
use ROI\API\REST\Progression_Controller;
use ROI\Core\Activator;
use ROI\Services\Progression\Group_Service;
use ROI\Services\Progression\Progression_Service;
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

	public function test_scope_device_merges_legacy_usermeta_for_parent_admin_adherent_without_leaking_to_children(): void {
		// Administrator WP user #2 who is both an adherent (#61) and legal rep of child #62, linked solely by _dame_email.
		$admin_user             = WpTestState::add_user( 2, array( 'administrator' ), 'lydie@example.com', 'Lydie Gagnon' );
		$admin_user->first_name = 'Lydie';
		$admin_user->last_name  = 'Gagnon';

		WpTestState::add_post( 61, 'adherent', 'Lydie Gagnon' );
		WpTestState::update_post_meta( 61, '_dame_first_name', 'Lydie' );
		WpTestState::update_post_meta( 61, '_dame_last_name', 'Gagnon' );
		WpTestState::update_post_meta( 61, '_dame_email', 'lydie@example.com' );
		WpTestState::set_object_terms( 61, 'dame_saison_adhesion', array( 10 ) );
		WpTestState::set_object_terms( 61, 'dame_group', array( 20 ) );

		WpTestState::add_post( 62, 'adherent', 'Léo Gagnon' );
		WpTestState::update_post_meta( 62, '_dame_first_name', 'Léo' );
		WpTestState::update_post_meta( 62, '_dame_last_name', 'Gagnon' );
		WpTestState::update_post_meta( 62, '_dame_email', 'lydie@example.com' );
		WpTestState::update_post_meta( 62, '_dame_legal_rep_1_email', 'lydie@example.com' );
		WpTestState::set_object_terms( 62, 'dame_saison_adhesion', array( 10 ) );
		WpTestState::set_object_terms( 62, 'dame_group', array( 20 ) );

		// Non-adherent parent #11 whose child #51 also shares parent@example.com in _dame_email + _dame_legal_rep_1_email.
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		WpTestState::update_post_meta( 51, '_dame_email', 'parent@example.com' );

		// Seed wp_usermeta directly WITHOUT calling Activator::migrate_usermeta_progression().
		add_user_meta(
			2,
			'_roi_element_valide',
			array(
				'element_id' => 301,
				'date'       => '2026-11-10 10:00:00',
				'time_spent' => 45,
				'attempts'   => 1,
			)
		);
		add_user_meta(
			11,
			'_roi_element_valide',
			array(
				'element_id' => 302,
				'date'       => '2026-11-10 10:00:00',
			)
		);
		add_user_meta(
			11,
			'_roi_element_valide_member_51',
			array(
				'element_id' => 301,
				'date'       => '2026-11-11 10:00:00',
			)
		);

		// Activate individual device for Lydie (#2).
		WpTestState::$current_user_id = 2;
		$act_lydie                    = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$act_lydie->set_param( 'device_name', 'Tablette Lydie' );
		$act_lydie->set_param( 'requested_mode', 'individual' );
		$lydie_token = $this->devices->activate_device( $act_lydie )->get_data()['device_token'];

		// Activate individual device for non-adherent Parent (#11).
		WpTestState::$current_user_id = 11;
		$act_parent                   = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$act_parent->set_param( 'device_name', 'Tablette Parent' );
		$act_parent->set_param( 'requested_mode', 'individual' );
		$parent_token = $this->devices->activate_device( $act_parent )->get_data()['device_token'];

		WpTestState::$current_user_id = 0;

		// 1. Lydie's scope=device must merge _roi_element_valide onto #61 ONLY and not leak to child #62.
		$req_lydie = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$req_lydie->set_header( 'X-ROI-Device-Token', $lydie_token );
		$req_lydie->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $req_lydie ) );
		$lydie_profiles = $this->progression->obtenir_progression( $req_lydie )->get_data()['profiles'];

		$by_member = array();
		foreach ( $lydie_profiles as $p ) {
			$by_member[ $p['member_id'] ] = $p['elements_valides'];
		}
		$this->assertSame( array( 301 ), $by_member[61] ?? null );
		$this->assertSame( array(), $by_member[62] ?? null );

		// 2. Parent #11's scope=device returns #51 with [301] from _roi_element_valide_member_51, NOT [302].
		$req_parent = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$req_parent->set_header( 'X-ROI-Device-Token', $parent_token );
		$req_parent->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $req_parent ) );
		$parent_profiles = $this->progression->obtenir_progression( $req_parent )->get_data()['profiles'];
		$this->assertCount( 1, $parent_profiles );
		$this->assertSame( 51, $parent_profiles[0]['member_id'] );
		$this->assertSame( array( 301 ), $parent_profiles[0]['elements_valides'] );

		// 3. Trainer reset on #61 suppresses stale legacy _roi_element_valide in scope=device.
		WpTestState::$current_user_id = 2;
		$reset_req                    = new WP_REST_Request( 'POST', '/roi/v1/progression/reset' );
		$reset_req->set_param( 'student_id', 'member_61' );
		$reset_req->set_param( 'course_id', 101 );
		$this->assertTrue( $this->progression->reset_progression_cours( $reset_req )->get_data()['success'] );

		WpTestState::$current_user_id = 0;
		$lydie_after_reset            = $this->progression->obtenir_progression( $req_lydie )->get_data()['profiles'];
		foreach ( $lydie_after_reset as $p ) {
			if ( 61 === $p['member_id'] ) {
				$this->assertSame( array(), $p['elements_valides'] );
			}
		}
	}

	public function test_migrate_usermeta_direct_email_shared_household_and_wp_session_write(): void {
		global $wpdb;

		Activator::maybe_upgrade_database();
		$this->assertSame( ROI_VERSION, get_option( Activator::DB_VERSION_OPTION ) );
		$this->assertFalse( WpTestState::$options_autoload[ Activator::DB_VERSION_OPTION ] );

		// Shared household email without legal_rep meta: #71 Élodie Martin and #72 Marc Martin.
		WpTestState::add_post( 71, 'adherent', 'Élodie Martin' );
		WpTestState::update_post_meta( 71, '_dame_first_name', 'Élodie' );
		WpTestState::update_post_meta( 71, '_dame_last_name', 'Martin' );
		WpTestState::update_post_meta( 71, '_dame_email', 'foyer@example.com' );
		WpTestState::set_object_terms( 71, 'dame_saison_adhesion', array( 10 ) );

		WpTestState::add_post( 72, 'adherent', 'Marc Martin' );
		WpTestState::update_post_meta( 72, '_dame_first_name', 'Marc' );
		WpTestState::update_post_meta( 72, '_dame_last_name', 'Martin' );
		WpTestState::update_post_meta( 72, '_dame_email', 'foyer@example.com' );
		WpTestState::set_object_terms( 72, 'dame_saison_adhesion', array( 10 ) );

		// WP user #30 with unaccented "Elodie Martin" matching #71 via accent-folded disambiguation.
		$user30             = WpTestState::add_user( 30, array( 'membre' ), 'foyer@example.com', 'Elodie Martin' );
		$user30->first_name = 'Elodie';
		$user30->last_name  = 'Martin';

		// Non-adherent parent #11 whose child #51 has _dame_legal_rep_1_email = parent@example.com.
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );

		add_user_meta(
			30,
			'_roi_element_valide',
			array(
				'element_id' => 301,
				'date'       => '2026-11-12 09:00:00',
			)
		);
		add_user_meta(
			11,
			'_roi_element_valide',
			array(
				'element_id' => 302,
				'date'       => '2026-11-12 09:00:00',
			)
		);

		Activator::migrate_usermeta_progression();
		$this->assertCount( 1, $wpdb->progression );
		Activator::migrate_usermeta_progression();
		$this->assertCount( 1, $wpdb->progression );

		$migrated_row = array_values( $wpdb->progression )[0];
		$this->assertSame( 71, (int) $migrated_row['member_id'] );
		$this->assertSame( 301, (int) $migrated_row['element_id'] );

		// Classic WP session for user #30 without X-Selected-Identity resolves directly to member #71.
		WpTestState::$current_user_id = 30;
		$post_req                     = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_req->set_param( 'element_id', 302 );
		$this->assertTrue( $this->progression->check_adherent_permissions( $post_req ) );
		$post_res = $this->progression->enregistrer_progression( $post_req );
		$this->assertInstanceOf( WP_REST_Response::class, $post_res );
		$this->assertSame( 1, $post_res->get_data()['validated_count'] );

		// Element 302 was written to roi_progression for member 71 (now 2 rows total).
		$this->assertCount( 2, $wpdb->progression );
		$get_req = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $get_req ) );
		$elements = $this->progression->obtenir_progression( $get_req )->get_data();
		$this->assertSame( array( 301, 302 ), $elements );
	}

	public function test_inactive_member_is_rejected_with_403_across_progression_and_parcours(): void {
		$parcours = new Parcours_Controller();

		// Member 53 is an inactive former adherent whose child 51 IS active on season 10.
		WpTestState::add_post( 53, 'adherent', 'Parent Ancien' );
		WpTestState::update_post_meta( 53, '_dame_email', 'parent@example.com' );
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Ancien' );
		WpTestState::$current_user_id = 11;

		// Selecting inactive member_53 must be rejected with 403 on POST/GET progression & GET parcours.
		$post_inactive = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_inactive->set_header( 'X-Selected-Identity', 'member_53' );
		$post_inactive->set_param( 'element_id', 301 );
		$err_post = $this->progression->enregistrer_progression( $post_inactive );
		$this->assertInstanceOf( WP_Error::class, $err_post );
		$this->assertSame( 403, $err_post->get_error_data()['status'] );
		$this->assertSame( 'adherent_inactive', $err_post->get_error_code() );

		$get_inactive = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$get_inactive->set_header( 'X-Selected-Identity', 'member_53' );
		$err_get = $this->progression->obtenir_progression( $get_inactive );
		$this->assertInstanceOf( WP_Error::class, $err_get );
		$this->assertSame( 403, $err_get->get_error_data()['status'] );

		$parcours_inactive = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$parcours_inactive->set_header( 'X-Selected-Identity', 'member_53' );
		$err_parcours = $parcours->get_parcours( $parcours_inactive );
		$this->assertInstanceOf( WP_Error::class, $err_parcours );
		$this->assertSame( 403, $err_parcours->get_error_data()['status'] );

		// Switching to active child member_51 works normally.
		$post_child = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_child->set_header( 'X-Selected-Identity', 'member_51' );
		$post_child->set_param( 'element_id', 301 );
		$res_child = $this->progression->enregistrer_progression( $post_child );
		$this->assertInstanceOf( WP_REST_Response::class, $res_child );
		$this->assertSame( 1, $res_child->get_data()['validated_count'] );
	}

	public function test_admin_with_active_adherent_redirects_wp_virtual_and_unlinked_admin_uses_free_access_noop(): void {
		global $wpdb;
		$parcours = new Parcours_Controller();

		// Case 1: Admin #40 ALSO has an active adherent #81.
		WpTestState::add_post( 81, 'adherent', 'Admin Adherent' );
		WpTestState::update_post_meta( 81, '_dame_email', 'admin_adh@example.com' );
		WpTestState::set_object_terms( 81, 'dame_saison_adhesion', array( 10 ) );
		WpTestState::add_user( 40, array( 'administrator' ), 'admin_adh@example.com', 'Admin Adherent' );
		WpTestState::$current_user_id = 40;

		$post_admin_adh = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_admin_adh->set_header( 'X-Selected-Identity', 'wp_virtual' );
		$post_admin_adh->set_param( 'element_id', 301 );
		$res_admin_adh = $this->progression->enregistrer_progression( $post_admin_adh );
		$this->assertInstanceOf( WP_REST_Response::class, $res_admin_adh );
		$this->assertSame( 1, $res_admin_adh->get_data()['validated_count'] );
		$this->assertCount( 1, $wpdb->progression );
		$row = array_values( $wpdb->progression )[0];
		$this->assertSame( 81, (int) $row['member_id'] );
		$this->assertEmpty( get_user_meta( 40, '_roi_element_valide_wp_virtual', false ) );

		// Visible on EEA scope=device for admin_adh@example.com.
		$act_req = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$act_req->set_param( 'device_name', 'Tablette Admin' );
		$act_req->set_param( 'requested_mode', 'individual' );
		$token = $this->devices->activate_device( $act_req )->get_data()['device_token'];

		WpTestState::$current_user_id = 0;
		$scope_req                    = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$scope_req->set_header( 'X-ROI-Device-Token', $token );
		$scope_req->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $scope_req ) );
		$profiles = $this->progression->obtenir_progression( $scope_req )->get_data()['profiles'];
		$this->assertCount( 1, $profiles );
		$this->assertSame( 81, $profiles[0]['member_id'] );
		$this->assertSame( array( 301 ), $profiles[0]['elements_valides'] );

		// Case 2: Pure Admin #41 without active adherent uses free-access no-op.
		WpTestState::add_user( 41, array( 'administrator' ), 'pure_admin@example.com', 'Pure Admin' );
		WpTestState::$current_user_id = 41;

		$post_pure = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_pure->set_header( 'X-Selected-Identity', 'wp_virtual' );
		$post_pure->set_param( 'element_id', 302 );
		$res_pure = $this->progression->enregistrer_progression( $post_pure );
		$this->assertInstanceOf( WP_REST_Response::class, $res_pure );
		$this->assertFalse( $res_pure->get_data()['persisted'] );
		$this->assertTrue( $res_pure->get_data()['free_access'] );
		$this->assertCount( 1, $wpdb->progression );
		$this->assertEmpty( get_user_meta( 41, '_roi_element_valide_wp_virtual', false ) );

		$get_pure = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$get_pure->set_header( 'X-Selected-Identity', 'wp_virtual' );
		$this->assertSame( array(), $this->progression->obtenir_progression( $get_pure )->get_data() );

		$parcours_pure = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$parcours_pure->set_header( 'X-Selected-Identity', 'wp_virtual' );
		$parcours_res = $parcours->get_parcours( $parcours_pure );
		$this->assertInstanceOf( WP_REST_Response::class, $parcours_res );
		$this->assertCount( 1, $parcours_res->get_data() );
	}

	public function test_non_adherent_representative_is_blocked_with_403(): void {
		$parcours = new Parcours_Controller();

		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		WpTestState::$current_user_id = 11;

		$post_req = new WP_REST_Request( 'POST', '/roi/v1/progression' );
		$post_req->set_header( 'X-Selected-Identity', 'rep_123456' );
		$post_req->set_param( 'element_id', 301 );
		$err = $this->progression->enregistrer_progression( $post_req );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 403, $err->get_error_data()['status'] );
		$this->assertSame( 'adherent_required', $err->get_error_code() );

		$get_req = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$get_req->set_header( 'X-Selected-Identity', 'rep_123456' );
		$err_get = $this->progression->obtenir_progression( $get_req );
		$this->assertInstanceOf( WP_Error::class, $err_get );
		$this->assertSame( 403, $err_get->get_error_data()['status'] );

		$parcours_req = new WP_REST_Request( 'GET', '/roi/v1/parcours' );
		$parcours_req->set_header( 'X-Selected-Identity', 'rep_123456' );
		$err_parcours = $parcours->get_parcours( $parcours_req );
		$this->assertInstanceOf( WP_Error::class, $err_parcours );
		$this->assertSame( 403, $err_parcours->get_error_data()['status'] );
	}

	public function test_migrate_legacy_virtual_usermeta_and_group_service_excludes_phantoms(): void {
		global $wpdb;

		WpTestState::add_post( 91, 'adherent', 'Coach Adherent' );
		WpTestState::update_post_meta( 91, '_dame_first_name', 'Coach' );
		WpTestState::update_post_meta( 91, '_dame_last_name', 'Adherent' );
		WpTestState::update_post_meta( 91, '_dame_email', 'coach@example.com' );
		WpTestState::set_object_terms( 91, 'dame_saison_adhesion', array( 10 ) );

		WpTestState::add_user( 50, array( 'entraineur' ), 'coach@example.com', 'Coach Adherent' );
		WpTestState::add_user( 51, array( 'administrator' ), 'pure_admin@example.com', 'Pure Admin' );

		add_user_meta(
			50,
			'_roi_element_valide_wp_virtual',
			array(
				'element_id' => 301,
				'date'       => '2026-11-10 10:00:00',
			)
		);
		add_user_meta(
			50,
			'_roi_element_valide_rep_abc',
			array(
				'element_id' => 302,
				'date'       => '2026-11-11 10:00:00',
			)
		);
		add_user_meta(
			51,
			'_roi_element_valide_wp_virtual',
			array(
				'element_id' => 301,
				'date'       => '2026-11-12 10:00:00',
			)
		);

		$service  = new Progression_Service();
		$migrated = $service->migrate_legacy_virtual_usermeta();

		$this->assertSame( 2, $migrated );
		$this->assertCount( 2, $wpdb->progression );
		$this->assertEmpty( get_user_meta( 50, '_roi_element_valide_wp_virtual', false ) );
		$this->assertEmpty( get_user_meta( 50, '_roi_element_valide_rep_abc', false ) );
		$this->assertNotEmpty( get_user_meta( 51, '_roi_element_valide_wp_virtual', false ) );

		// Group_Service must expose only member #91 (from roi_progression) and zero Admin/Parent phantom rows.
		Group_Service::flush_group_progression_cache();
		$group_service = new Group_Service();
		$rows          = $group_service->obtenir_progression_groupe( array( 'administrator', 'entraineur', 'membre' ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'member', $rows[0]['identity_type'] );
		$this->assertSame( 91, $rows[0]['display_id'] );
		$this->assertSame( array( 301, 302 ), $rows[0]['elements_valides'] );
	}
}
