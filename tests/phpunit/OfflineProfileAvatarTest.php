<?php
/**
 * Tests for profile avatar sync API (GET /progression?scope=device & POST /profiles/avatar).
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Tests;

use PHPUnit\Framework\TestCase;
use ROI\API\REST\Devices_Controller;
use ROI\API\REST\Profiles_Controller;
use ROI\API\REST\Progression_Controller;
use ROI\Services\Offline\Device_Auth_Service;
use ROI\Services\Progression\Avatar_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

class OfflineProfileAvatarTest extends TestCase {

	private Devices_Controller $devices;
	private Progression_Controller $progression;
	private Profiles_Controller $profiles;

	protected function setUp(): void {
		parent::setUp();
		WpTestState::reset();
		Device_Auth_Service::clear_request_cache();

		$this->devices     = new Devices_Controller();
		$this->progression = new Progression_Controller();
		$this->profiles    = new Profiles_Controller();

		WpTestState::add_term( 'dame_saison_adhesion', 10, 'Saison 2026/2027', 'saison-2026-2027' );
		WpTestState::$options['dame_current_season_tag_id'] = 10;
		WpTestState::add_term( 'dame_group', 20, 'Jeunes', 'jeunes' );

		// Member 51: active adherent linked to parent@example.com.
		WpTestState::add_post( 51, 'adherent', 'Alice Dupont' );
		WpTestState::update_post_meta( 51, '_dame_first_name', 'Alice' );
		WpTestState::update_post_meta( 51, '_dame_last_name', 'Dupont' );
		WpTestState::update_post_meta( 51, '_dame_legal_rep_1_email', 'parent@example.com' );
		WpTestState::set_object_terms( 51, 'dame_saison_adhesion', array( 10 ) );
		WpTestState::set_object_terms( 51, 'dame_group', array( 20 ) );

		// Member 52: active adherent belonging to another household.
		WpTestState::add_post( 52, 'adherent', 'Bob SansCompte' );
		WpTestState::update_post_meta( 52, '_dame_first_name', 'Bob' );
		WpTestState::update_post_meta( 52, '_dame_last_name', 'SansCompte' );
		WpTestState::update_post_meta( 52, '_dame_email', 'other@example.com' );
		WpTestState::set_object_terms( 52, 'dame_saison_adhesion', array( 10 ) );

		// Member 53: inactive adherent (no current season tag).
		WpTestState::add_post( 53, 'adherent', 'Charlie Inactif' );
		WpTestState::update_post_meta( 53, '_dame_first_name', 'Charlie' );
		WpTestState::update_post_meta( 53, '_dame_last_name', 'Inactif' );
		WpTestState::update_post_meta( 53, '_dame_email', 'charlie@example.com' );
	}

	/**
	 * Helper to activate an offline device and return uuid + token.
	 *
	 * @param int    $user_id User ID activating the device.
	 * @param string $mode    Device mode ('individual'|'club').
	 * @return array{device_uuid: string, device_token: string}
	 */
	private function activate_device_for_user( int $user_id, string $mode ): array {
		WpTestState::$current_user_id = $user_id;
		$req                          = new WP_REST_Request( 'POST', '/roi/v1/devices/activate' );
		$req->set_param( 'device_name', 'Tablette Test' );
		$req->set_param( 'requested_mode', $mode );

		$res  = $this->devices->activate_device( $req );
		$data = $res->get_data();

		WpTestState::$current_user_id = 0;

		return array(
			'device_uuid'  => (string) $data['device_uuid'],
			'device_token' => (string) $data['device_token'],
		);
	}

	public function test_get_progression_scope_device_returns_null_then_persisted_avatar(): void {
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		$device = $this->activate_device_for_user( 11, 'individual' );

		// 1. Initially avatar must be null.
		$get_req = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$get_req->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$get_req->set_header( 'X-ROI-Device-Id', $device['device_uuid'] );
		$get_req->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $get_req ) );

		$initial = $this->progression->obtenir_progression( $get_req )->get_data();
		$this->assertCount( 1, $initial['profiles'] );
		$this->assertSame( 51, $initial['profiles'][0]['member_id'] );
		$this->assertArrayHasKey( 'avatar', $initial['profiles'][0] );
		$this->assertNull( $initial['profiles'][0]['avatar'] );

		// 2. Push avatar via POST /roi/v1/profiles/avatar.
		$avatar_payload = array(
			'piece'       => 'knight',
			'piece_color' => 'white',
			'piece_set'   => 'merida',
			'bg_color'    => 'emerald',
			'updated_at'  => '2026-12-06T10:30:00.000Z',
		);

		$post_req = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$post_req->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$post_req->set_header( 'X-ROI-Device-Id', $device['device_uuid'] );
		$post_req->set_param(
			'avatars',
			array(
				array(
					'member_id' => 51,
					'avatar'    => $avatar_payload,
				),
			)
		);

		$this->assertTrue( $this->profiles->check_avatar_write_permissions( $post_req ) );
		$post_res = $this->profiles->enregistrer_avatars( $post_req );
		$this->assertInstanceOf( WP_REST_Response::class, $post_res );
		$this->assertSame( 200, $post_res->get_status() );
		$this->assertSame(
			array(
				'results' => array(
					array(
						'member_id' => 51,
						'status'    => 'accepted',
					),
				),
			),
			$post_res->get_data()
		);

		// 3. Subsequent GET /progression?scope=device must return the persisted avatar object.
		$after_req = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$after_req->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$after_req->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $after_req ) );

		$after = $this->progression->obtenir_progression( $after_req )->get_data();
		$this->assertSame( $avatar_payload, $after['profiles'][0]['avatar'] );
	}

	public function test_post_avatar_device_authentication_and_final_flush_rules(): void {
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		WpTestState::add_user( 1, array( 'administrator' ), 'admin@example.com', 'Admin' );
		$device = $this->activate_device_for_user( 11, 'individual' );

		// Missing token -> 401.
		$no_tok = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$res    = $this->profiles->check_avatar_write_permissions( $no_tok );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $res->get_error_data()['status'] );

		// Invalid token -> 403.
		$bad_tok = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$bad_tok->set_header( 'X-ROI-Device-Token', 'invalid-token-value' );
		$res_bad = $this->profiles->check_avatar_write_permissions( $bad_tok );
		$this->assertInstanceOf( WP_Error::class, $res_bad );
		$this->assertSame( 403, $res_bad->get_error_data()['status'] );

		// Mismatched X-ROI-Device-Id -> 403 roi_device_id_mismatch.
		$mismatch = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$mismatch->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$mismatch->set_header( 'X-ROI-Device-Id', '00000000-0000-4000-8000-000000000000' );
		$res_mismatch = $this->profiles->check_avatar_write_permissions( $mismatch );
		$this->assertInstanceOf( WP_Error::class, $res_mismatch );
		$this->assertSame( 'roi_device_id_mismatch', $res_mismatch->get_error_code() );
		$this->assertSame( 403, $res_mismatch->get_error_data()['status'] );

		// Revoke device WITHOUT final flush -> 403 roi_device_revoked.
		WpTestState::$current_user_id = 1;
		$rev_req                      = new WP_REST_Request( 'DELETE', '/roi/v1/devices/' . $device['device_uuid'] );
		$rev_req->set_param( 'uuid', $device['device_uuid'] );
		$rev_req->set_param( 'allow_final_flush', false );
		$this->devices->revoke_device( $rev_req );
		WpTestState::$current_user_id = 0;

		$revoked_post = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$revoked_post->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$res_revoked = $this->profiles->check_avatar_write_permissions( $revoked_post );
		$this->assertInstanceOf( WP_Error::class, $res_revoked );
		$this->assertSame( 'roi_device_revoked', $res_revoked->get_error_code() );
		$this->assertSame( 403, $res_revoked->get_error_data()['status'] );

		// Revoke device WITH allow_final_flush=true -> allowed on POST /roi/v1/profiles/avatar.
		WpTestState::$current_user_id = 1;
		$rev_flush                    = new WP_REST_Request( 'DELETE', '/roi/v1/devices/' . $device['device_uuid'] );
		$rev_flush->set_param( 'uuid', $device['device_uuid'] );
		$rev_flush->set_param( 'allow_final_flush', true );
		$this->devices->revoke_device( $rev_flush );
		WpTestState::$current_user_id = 0;

		$flush_post = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$flush_post->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$flush_post->set_param(
			'avatars',
			array(
				array(
					'member_id' => 51,
					'avatar'    => array(
						'piece'       => 'queen',
						'piece_color' => 'black',
						'piece_set'   => 'cburnett',
						'bg_color'    => 'blue',
						'updated_at'  => '2026-12-06T10:30:00.000Z',
					),
				),
			)
		);
		$this->assertTrue( $this->profiles->check_avatar_write_permissions( $flush_post ) );
		$flush_res = $this->profiles->enregistrer_avatars( $flush_post );
		$this->assertInstanceOf( WP_REST_Response::class, $flush_res );
		$this->assertSame( 200, $flush_res->get_status() );
		$this->assertSame( 'accepted', $flush_res->get_data()['results'][0]['status'] );

		// Expired individual device (user without active linked member) without final flush -> 403 roi_subscription_expired.
		WpTestState::add_user( 12, array( 'membre' ), 'expired@example.com', 'Expired Parent' );
		$device2 = $this->activate_device_for_user( 12, 'individual' );

		$exp_post = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$exp_post->set_header( 'X-ROI-Device-Token', $device2['device_token'] );
		$res_exp = $this->profiles->check_avatar_write_permissions( $exp_post );
		$this->assertInstanceOf( WP_Error::class, $res_exp );
		$this->assertSame( 'roi_subscription_expired', $res_exp->get_error_code() );
		$this->assertSame( 403, $res_exp->get_error_data()['status'] );
	}

	public function test_avatar_field_and_batch_validation_whitelists(): void {
		$valid_item = array(
			'member_id' => 51,
			'avatar'    => array(
				'piece'       => 'rook',
				'piece_color' => 'black',
				'piece_set'   => 'staunty',
				'bg_color'    => 'pink',
				'updated_at'  => '2026-12-06T10:30:00+02:00',
			),
		);

		$this->assertTrue( Avatar_Service::validate_avatars_batch_param( array( $valid_item ) ) );
		$normalized = Avatar_Service::validate_and_normalize_avatar( $valid_item['avatar'] );
		$this->assertNotNull( $normalized );
		$this->assertSame( '2026-12-06T08:30:00.000Z', $normalized['updated_at'] );

		// Reject empty batch & >200 items.
		$this->assertFalse( Avatar_Service::validate_avatars_batch_param( array() ) );
		$this->assertFalse( Avatar_Service::validate_avatars_batch_param( array_fill( 0, 201, $valid_item ) ) );

		// Reject non-positive member_id.
		$bad_mid              = $valid_item;
		$bad_mid['member_id'] = 0;
		$this->assertFalse( Avatar_Service::validate_avatars_batch_param( array( $bad_mid ) ) );

		// Reject unknown piece, piece_color, piece_set, bg_color.
		foreach ( array(
			array( 'piece', 'dragon' ),
			array( 'piece_color', 'red' ),
			array( 'piece_set', 'unknown_set' ),
			array( 'bg_color', 'lime' ),
		) as $case ) {
			$bad                       = $valid_item;
			$bad['avatar'][ $case[0] ] = $case[1];
			$this->assertFalse(
				Avatar_Service::validate_avatars_batch_param( array( $bad ) ),
				'Expected invalid ' . $case[0]
			);
		}

		// Reject invalid or non-existent ISO-8601 dates.
		foreach ( array( 'not-a-date', '2026-12-06', '2026-02-30T10:00:00.000Z' ) as $bad_date ) {
			$bad                         = $valid_item;
			$bad['avatar']['updated_at'] = $bad_date;
			$this->assertFalse(
				Avatar_Service::validate_avatars_batch_param( array( $bad ) ),
				'Expected invalid date ' . $bad_date
			);
		}

		// Verify all allowed piece, piece_color, piece_set, and bg_color values pass.
		foreach ( Avatar_Service::ALLOWED_PIECES as $piece ) {
			foreach ( Avatar_Service::ALLOWED_PIECE_COLORS as $color ) {
				$candidate                = $valid_item['avatar'];
				$candidate['piece']       = $piece;
				$candidate['piece_color'] = $color;
				$this->assertNotNull( Avatar_Service::validate_and_normalize_avatar( $candidate ) );
			}
		}

		foreach ( Avatar_Service::ALLOWED_PIECE_SETS as $piece_set ) {
			$candidate              = $valid_item['avatar'];
			$candidate['piece_set'] = $piece_set;
			$this->assertNotNull( Avatar_Service::validate_and_normalize_avatar( $candidate ) );
		}

		foreach ( Avatar_Service::ALLOWED_BG_COLORS as $bg_color ) {
			$candidate             = $valid_item['avatar'];
			$candidate['bg_color'] = $bg_color;
			$this->assertNotNull( Avatar_Service::validate_and_normalize_avatar( $candidate ) );
		}
	}

	public function test_device_scope_isolation_returns_per_item_forbidden_in_200_response(): void {
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		$indiv_device = $this->activate_device_for_user( 11, 'individual' );

		$avatar = array(
			'piece'       => 'bishop',
			'piece_color' => 'white',
			'piece_set'   => 'alpha',
			'bg_color'    => 'indigo',
			'updated_at'  => '2026-12-06T10:30:00.000Z',
		);

		$req = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$req->set_header( 'X-ROI-Device-Token', $indiv_device['device_token'] );
		$req->set_param(
			'avatars',
			array(
				array(
					'member_id' => 51,
					'avatar'    => $avatar,
				),
				array(
					'member_id' => 52,
					'avatar'    => $avatar,
				),
			)
		);

		$this->assertTrue( $this->profiles->check_avatar_write_permissions( $req ) );
		$res = $this->profiles->enregistrer_avatars( $req );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame(
			array(
				'results' => array(
					array(
						'member_id' => 51,
						'status'    => 'accepted',
					),
					array(
						'member_id' => 52,
						'status'    => 'forbidden',
					),
				),
			),
			$res->get_data()
		);

		$service = new Avatar_Service();
		$this->assertSame( $avatar, $service->get_member_avatar( 51 ) );
		$this->assertNull( $service->get_member_avatar( 52 ) );

		// Club device can update active member 52, but inactive member 53 is forbidden.
		WpTestState::add_user( 1, array( 'administrator' ), 'admin@example.com', 'Admin' );
		$club_device = $this->activate_device_for_user( 1, 'club' );

		$club_req = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$club_req->set_header( 'X-ROI-Device-Token', $club_device['device_token'] );
		$club_req->set_param(
			'avatars',
			array(
				array(
					'member_id' => 52,
					'avatar'    => $avatar,
				),
				array(
					'member_id' => 53,
					'avatar'    => $avatar,
				),
			)
		);

		$this->assertTrue( $this->profiles->check_avatar_write_permissions( $club_req ) );
		$club_res = $this->profiles->enregistrer_avatars( $club_req );
		$this->assertSame( 200, $club_res->get_status() );
		$this->assertSame(
			array(
				'results' => array(
					array(
						'member_id' => 52,
						'status'    => 'accepted',
					),
					array(
						'member_id' => 53,
						'status'    => 'forbidden',
					),
				),
			),
			$club_res->get_data()
		);
		$this->assertSame( $avatar, $service->get_member_avatar( 52 ) );
		$this->assertNull( $service->get_member_avatar( 53 ) );
	}

	public function test_lww_conflict_resolution_and_idempotence(): void {
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		$device = $this->activate_device_for_user( 11, 'individual' );

		$push = function ( array $avatars ) use ( $device ): array {
			$req = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
			$req->set_header( 'X-ROI-Device-Token', $device['device_token'] );
			$req->set_param( 'avatars', $avatars );
			$this->assertTrue( $this->profiles->check_avatar_write_permissions( $req ) );
			return $this->profiles->enregistrer_avatars( $req )->get_data()['results'];
		};

		// 1. Initial write (.100Z) -> accepted.
		$v1  = array(
			'piece'       => 'pawn',
			'piece_color' => 'white',
			'piece_set'   => 'cburnett',
			'bg_color'    => 'blue',
			'updated_at'  => '2026-12-06T10:30:00.100Z',
		);
		$res = $push(
			array(
				array(
					'member_id' => 51,
					'avatar'    => $v1,
				),
			)
		);
		$this->assertSame( 'accepted', $res[0]['status'] );

		// 2. Newer millisecond timestamp (.500Z) -> accepted & overwrites.
		$v2  = array(
			'piece'       => 'knight',
			'piece_color' => 'black',
			'piece_set'   => 'merida',
			'bg_color'    => 'emerald',
			'updated_at'  => '2026-12-06T10:30:00.500Z',
		);
		$res = $push(
			array(
				array(
					'member_id' => 51,
					'avatar'    => $v2,
				),
			)
		);
		$this->assertSame( 'accepted', $res[0]['status'] );

		// 3. Older millisecond timestamp (.499Z) -> ignored_older & preserves v2.
		$older = array(
			'piece'       => 'king',
			'piece_color' => 'white',
			'piece_set'   => 'tatiana',
			'bg_color'    => 'rose',
			'updated_at'  => '2026-12-06T10:30:00.499Z',
		);
		$res   = $push(
			array(
				array(
					'member_id' => 51,
					'avatar'    => $older,
				),
			)
		);
		$this->assertSame( 'ignored_older', $res[0]['status'] );

		$service = new Avatar_Service();
		$this->assertSame( $v2, $service->get_member_avatar( 51 ) );

		// 4. Exact identical retry -> accepted without corrupting state.
		$res = $push(
			array(
				array(
					'member_id' => 51,
					'avatar'    => $v2,
				),
			)
		);
		$this->assertSame( 'accepted', $res[0]['status'] );
		$this->assertSame( $v2, $service->get_member_avatar( 51 ) );

		// 5. Same timestamp with different payload -> ignored_older.
		$same_ts_diff = array(
			'piece'       => 'rook',
			'piece_color' => 'white',
			'piece_set'   => 'firi',
			'bg_color'    => 'amber',
			'updated_at'  => '2026-12-06T10:30:00.500Z',
		);
		$res          = $push(
			array(
				array(
					'member_id' => 51,
					'avatar'    => $same_ts_diff,
				),
			)
		);
		$this->assertSame( 'ignored_older', $res[0]['status'] );
		$this->assertSame( $v2, $service->get_member_avatar( 51 ) );

		// 6. Multiple entries for the same member_id in one batch resolve deterministically.
		$v3  = array(
			'piece'       => 'queen',
			'piece_color' => 'white',
			'piece_set'   => 'maestro',
			'bg_color'    => 'violet',
			'updated_at'  => '2026-12-06T10:31:00.000Z',
		);
		$v4  = array(
			'piece'       => 'bishop',
			'piece_color' => 'black',
			'piece_set'   => 'cardinal',
			'bg_color'    => 'teal',
			'updated_at'  => '2026-12-06T10:30:59.000Z',
		);
		$res = $push(
			array(
				array(
					'member_id' => 51,
					'avatar'    => $v3,
				),
				array(
					'member_id' => 51,
					'avatar'    => $v4,
				),
			)
		);
		$this->assertSame( 'accepted', $res[0]['status'] );
		$this->assertSame( 'ignored_older', $res[1]['status'] );
		$this->assertSame( $v3, $service->get_member_avatar( 51 ) );
	}

	public function test_jwt_get_and_post_profiles_avatar_for_family_and_legal_rep(): void {
		// Unauthenticated GET & POST -> 401.
		WpTestState::$current_user_id = 0;
		$unauth_get                   = $this->profiles->check_avatar_read_permissions();
		$this->assertInstanceOf( WP_Error::class, $unauth_get );
		$this->assertSame( 401, $unauth_get->get_error_data()['status'] );

		$unauth_post = $this->profiles->check_avatar_write_permissions( new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' ) );
		$this->assertInstanceOf( WP_Error::class, $unauth_post );
		$this->assertSame( 401, $unauth_post->get_error_data()['status'] );

		// Family user with subscriber role (legal rep rep_* without X-Selected-Identity):
		// - Member 54: own active adherent post (_dame_email = parent@example.com)
		// - Member 51: active linked child (_dame_legal_rep_1_email = parent@example.com)
		// - Member 55: inactive linked child (no season tag)
		// - Member 52: unrelated active member (other@example.com)
		WpTestState::add_post( 54, 'adherent', 'Parent Dupont' );
		WpTestState::update_post_meta( 54, '_dame_email', 'parent@example.com' );
		WpTestState::set_object_terms( 54, 'dame_saison_adhesion', array( 10 ) );

		WpTestState::add_post( 55, 'adherent', 'Enfant Inactif' );
		WpTestState::update_post_meta( 55, '_dame_legal_rep_1_email', 'parent@example.com' );

		// Device-Token-only request on GET /profiles/avatar is refused with 401.
		WpTestState::add_user( 11, array( 'membre' ), 'parent@example.com', 'Parent Dupont' );
		$device = $this->activate_device_for_user( 11, 'individual' );
		$this->assertInstanceOf( WP_Error::class, $this->profiles->check_avatar_read_permissions() );

		// Logged-in WP user without any linked active members -> {"avatars":{}} (JSON object, not []).
		WpTestState::add_user( 19, array( 'subscriber' ), 'nobody@example.com', 'No Member' );
		WpTestState::$current_user_id = 19;
		$this->assertTrue( $this->profiles->check_avatar_read_permissions() );
		$empty_res = $this->profiles->obtenir_avatars( new WP_REST_Request( 'GET', '/roi/v1/profiles/avatar' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $empty_res );
		$this->assertSame( 200, $empty_res->get_status() );
		$this->assertSame( '{"avatars":{}}', wp_json_encode( $empty_res->get_data() ) );

		WpTestState::add_user( 21, array( 'subscriber' ), 'parent@example.com', 'Parent Rep' );
		WpTestState::$current_user_id = 21;

		// Pre-selection GET (no X-Selected-Identity) works and returns { "avatars": { "51": null, "54": null } }.
		$this->assertTrue( $this->profiles->check_avatar_read_permissions() );
		$get_res = $this->profiles->obtenir_avatars( new WP_REST_Request( 'GET', '/roi/v1/profiles/avatar' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $get_res );
		$this->assertSame(
			'{"avatars":{"51":null,"54":null}}',
			wp_json_encode( $get_res->get_data() )
		);

		// POST in JWT mode: own (54) + linked child (51) accepted; unrelated (52) + inactive (55) forbidden.
		$avatar_parent = array(
			'piece'       => 'queen',
			'piece_color' => 'white',
			'piece_set'   => 'merida',
			'bg_color'    => 'indigo',
			'updated_at'  => '2026-12-06T11:00:00.000Z',
		);
		$avatar_child  = array(
			'piece'       => 'knight',
			'piece_color' => 'black',
			'piece_set'   => 'cburnett',
			'bg_color'    => 'emerald',
			'updated_at'  => '2026-12-06T11:05:00.000Z',
		);

		$post_req = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$post_req->set_param(
			'avatars',
			array(
				array(
					'member_id' => 54,
					'avatar'    => $avatar_parent,
				),
				array(
					'member_id' => 51,
					'avatar'    => $avatar_child,
				),
				array(
					'member_id' => 52,
					'avatar'    => $avatar_child,
				),
				array(
					'member_id' => 55,
					'avatar'    => $avatar_child,
				),
			)
		);

		$this->assertTrue( $this->profiles->check_avatar_write_permissions( $post_req ) );
		$post_res = $this->profiles->enregistrer_avatars( $post_req );
		$this->assertInstanceOf( WP_REST_Response::class, $post_res );
		$this->assertSame( 200, $post_res->get_status() );
		$this->assertSame(
			array(
				'results' => array(
					array(
						'member_id' => 54,
						'status'    => 'accepted',
					),
					array(
						'member_id' => 51,
						'status'    => 'accepted',
					),
					array(
						'member_id' => 52,
						'status'    => 'forbidden',
					),
					array(
						'member_id' => 55,
						'status'    => 'forbidden',
					),
				),
			),
			$post_res->get_data()
		);

		// LWW in JWT mode: older write for 51 -> ignored_older.
		$older_req = new WP_REST_Request( 'POST', '/roi/v1/profiles/avatar' );
		$older_req->set_param(
			'avatars',
			array(
				array(
					'member_id' => 51,
					'avatar'    => array(
						'piece'       => 'pawn',
						'piece_color' => 'white',
						'piece_set'   => 'alpha',
						'bg_color'    => 'rose',
						'updated_at'  => '2026-12-06T11:04:59.999Z',
					),
				),
			)
		);
		$this->assertTrue( $this->profiles->check_avatar_write_permissions( $older_req ) );
		$older_res = $this->profiles->enregistrer_avatars( $older_req )->get_data();
		$this->assertSame( 'ignored_older', $older_res['results'][0]['status'] );

		// Subsequent GET /profiles/avatar reflects both saved avatars.
		$get_after = $this->profiles->obtenir_avatars( new WP_REST_Request( 'GET', '/roi/v1/profiles/avatar' ) )->get_data();
		$avatars   = (array) $get_after['avatars'];
		$this->assertSame( $avatar_child, $avatars[51] );
		$this->assertSame( $avatar_parent, $avatars[54] );

		// Cross-sync: EEA GET /progression?scope=device sees the avatars written via JWT.
		WpTestState::$current_user_id = 0;
		$scope_req                    = new WP_REST_Request( 'GET', '/roi/v1/progression' );
		$scope_req->set_header( 'X-ROI-Device-Token', $device['device_token'] );
		$scope_req->set_param( 'scope', 'device' );
		$this->assertTrue( $this->progression->check_adherent_permissions( $scope_req ) );
		$profiles = $this->progression->obtenir_progression( $scope_req )->get_data()['profiles'];
		$this->assertCount( 2, $profiles );
		$this->assertSame( 51, $profiles[0]['member_id'] );
		$this->assertSame( $avatar_child, $profiles[0]['avatar'] );
		$this->assertSame( 54, $profiles[1]['member_id'] );
		$this->assertSame( $avatar_parent, $profiles[1]['avatar'] );
	}
}
