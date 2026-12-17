<?php
/**
 * In-memory WordPress & $wpdb harness for standalone ROI PHPUnit tests.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Tests;

class WpTestState {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var array<string, bool> */
	public static array $options_autoload = array();
	/** @var array<string, mixed> */
	public static array $transients = array();
	/** @var array<string, array<string, mixed>> */
	public static array $cache = array();
	/** @var array<string, array<int, array{priority: int, callback: callable}>> */
	public static array $filters = array();
	/** @var array<int, \WP_Post> */
	public static array $posts = array();
	/** @var array<int, array<string, mixed>> */
	public static array $post_meta = array();
	/** @var array<int, \WP_User> */
	public static array $users = array();
	/** @var array<int, array<string, list<mixed>>> */
	public static array $user_meta = array();
	/** @var array<string, array<int, \WP_Term>> */
	public static array $terms = array();
	/** @var array<int, array<string, list<int>>> */
	public static array $object_terms = array();
	/** @var array<string, string> */
	public static array $registered_routes = array();
	/** @var array<string, array<string, mixed>> */
	public static array $registered_post_meta = array();
	public static int $current_user_id = 0;
	public static int $current_query_post_id = 0;
	public static int $next_post_id = 1000;
	public static int $next_term_id = 500;
	public static string $mock_date_md = '';
	public static string $mock_date_y = '';

	public static function reset(): void {
		self::$options              = array();
		self::$options_autoload     = array();
		self::$transients           = array();
		self::$cache                = array();
		self::$filters              = array();
		self::$posts                = array();
		self::$post_meta            = array();
		self::$users                = array();
		self::$user_meta            = array();
		self::$terms                = array(
			'dame_saison_adhesion' => array(),
			'dame_group'           => array(),
			'roi_chapitre'         => array(),
		);
		self::$object_terms         = array();
		self::$registered_routes    = array();
		self::$registered_post_meta = array();
		self::$current_user_id      = 0;
		self::$current_query_post_id = 0;
		self::$next_post_id         = 1000;
		self::$next_term_id         = 500;
		self::$mock_date_md         = '';
		self::$mock_date_y          = '';

		global $wpdb;
		if ( $wpdb instanceof InMemoryWpdb ) {
			$wpdb->reset();
		}
		\ROI\Services\Offline\Device_Auth_Service::clear_request_cache();
	}

	public static function add_user( int $id, array $roles, string $email = '', string $display_name = '' ): \WP_User {
		$user               = new \WP_User( $id );
		$user->roles        = $roles;
		$user->user_email   = $email;
		$user->display_name = '' !== $display_name ? $display_name : 'User ' . $id;
		self::$users[ $id ] = $user;
		return $user;
	}

	public static function add_post( int $id, string $post_type, string $title = '', string $status = 'publish', string $content = '', string $modified_gmt = '2026-12-01 10:00:00' ): \WP_Post {
		$post                    = new \WP_Post();
		$post->ID                = $id;
		$post->post_type         = $post_type;
		$post->post_title        = '' !== $title ? $title : $post_type . ' #' . $id;
		$post->post_status       = $status;
		$post->post_content      = $content;
		$post->post_modified     = $modified_gmt;
		$post->post_modified_gmt = $modified_gmt;
		self::$posts[ $id ]      = $post;
		if ( $id >= self::$next_post_id ) {
			self::$next_post_id = $id + 1;
		}
		return $post;
	}

	public static function add_term( string $taxonomy, int $term_id, string $name, string $slug ): \WP_Term {
		$term                                  = new \WP_Term();
		$term->term_id                         = $term_id;
		$term->name                            = $name;
		$term->slug                            = $slug;
		$term->taxonomy                        = $taxonomy;
		self::$terms[ $taxonomy ][ $term_id ]  = $term;
		return $term;
	}

	public static function set_object_terms( int $object_id, string $taxonomy, array $term_ids ): void {
		self::$object_terms[ $object_id ][ $taxonomy ] = array_map( 'intval', $term_ids );
	}

	public static function update_post_meta( int $post_id, string $key, mixed $value ): void {
		self::$post_meta[ $post_id ][ $key ] = $value;
	}
}

class InMemoryWpdb {
	public string $prefix = 'wp_';
	public string $usermeta = 'wp_usermeta';
	public string $posts = 'wp_posts';
	public string $term_relationships = 'wp_term_relationships';
	public string $term_taxonomy = 'wp_term_taxonomy';
	public int $rows_affected = 0;
	public int $insert_id = 0;

	/** @var array<int, array<string, mixed>> */
	public array $devices = array();
	/** @var array<int, array<string, mixed>> */
	public array $pairing_codes = array();
	/** @var array<int, array<string, mixed>> */
	public array $progression = array();
	/** @var list<string> */
	public array $ddl_queries = array();

	private int $seq_devices = 1;
	private int $seq_codes = 1;
	private int $seq_prog = 1;

	public function reset(): void {
		$this->devices       = array();
		$this->pairing_codes = array();
		$this->progression   = array();
		$this->ddl_queries   = array();
		$this->rows_affected = 0;
		$this->insert_id     = 0;
		$this->seq_devices   = 1;
		$this->seq_codes     = 1;
		$this->seq_prog      = 1;
	}

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		// Store prepared signature deterministically inside a JSON envelope when simple replacement isn't needed,
		// OR interpolate safely for our in-memory SQL interpreter.
		$idx = 0;
		$res = preg_replace_callback(
			'/%(i|d|f|s)/',
			static function ( array $m ) use ( $args, &$idx ): string {
				$val = $args[ $idx ] ?? null;
				++$idx;
				if ( 'i' === $m[1] ) {
					return (string) $val;
				}
				if ( 'd' === $m[1] ) {
					return (string) (int) $val;
				}
				if ( 'f' === $m[1] ) {
					return (string) (float) $val;
				}
				if ( null === $val ) {
					return 'NULL';
				}
				return "'" . addslashes( (string) $val ) . "'";
			},
			$query
		);
		return is_string( $res ) ? $res : $query;
	}

	/**
	 * @param string               $table
	 * @param array<string, mixed> $data
	 * @param array<string>|null   $format
	 */
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		unset( $format );
		$this->rows_affected = 0;

		if ( $table === $this->prefix . 'roi_offline_devices' ) {
			foreach ( $this->devices as $row ) {
				if ( $row['device_uuid'] === $data['device_uuid'] || $row['token_hash'] === $data['token_hash'] ) {
					return false;
				}
			}
			$id                  = $this->seq_devices++;
			$data['id']          = $id;
			$this->devices[ $id ] = $data;
			$this->insert_id     = $id;
			$this->rows_affected = 1;
			return 1;
		}

		if ( $table === $this->prefix . 'roi_offline_pairing_codes' ) {
			$id                        = $this->seq_codes++;
			$data['id']                = $id;
			$this->pairing_codes[ $id ] = $data;
			$this->insert_id           = $id;
			$this->rows_affected       = 1;
			return 1;
		}

		if ( $table === $this->prefix . 'roi_progression' ) {
			foreach ( $this->progression as $row ) {
				if ( (int) $row['member_id'] === (int) $data['member_id'] && (int) $row['element_id'] === (int) $data['element_id'] ) {
					return false;
				}
			}
			$id                      = $this->seq_prog++;
			$data['id']              = $id;
			$this->progression[ $id ] = $data;
			$this->insert_id         = $id;
			$this->rows_affected     = 1;
			return 1;
		}

		return false;
	}

	/**
	 * @param string               $table
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 */
	public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
		unset( $format, $where_format );
		$this->rows_affected = 0;
		$rows                = &$this->table_ref( $table );
		$count               = 0;

		foreach ( $rows as &$row ) {
			$match = true;
			foreach ( $where as $wk => $wv ) {
				if ( (string) ( $row[ $wk ] ?? '' ) !== (string) $wv ) {
					$match = false;
					break;
				}
			}
			if ( $match ) {
				foreach ( $data as $dk => $dv ) {
					$row[ $dk ] = $dv;
				}
				++$count;
			}
		}

		$this->rows_affected = $count;
		return $count;
	}

	public function query( string $query ): int|bool {
		$this->rows_affected = 0;

		// 1. Atomic pairing code consumption.
		if ( str_contains( $query, $this->prefix . 'roi_offline_pairing_codes' ) && str_starts_with( trim( $query ), 'UPDATE' ) ) {
			if ( preg_match( "/SET used_at = '([^']+)', used_by_device_uuid = '([^']+)' WHERE id = (\d+) AND used_at IS NULL AND expires_at > '([^']+)'/", $query, $m ) ) {
				$id  = (int) $m[3];
				$now = $m[4];
				if ( isset( $this->pairing_codes[ $id ] ) && null === $this->pairing_codes[ $id ]['used_at'] && (string) $this->pairing_codes[ $id ]['expires_at'] > $now ) {
					$this->pairing_codes[ $id ]['used_at']             = $m[1];
					$this->pairing_codes[ $id ]['used_by_device_uuid'] = $m[2];
					$this->rows_affected                               = 1;
					return 1;
				}
			}
			return 0;
		}

		// 2. Migration INSERT IGNORE INTO wp_roi_progression.
		if ( str_contains( $query, $this->prefix . 'roi_progression' ) && str_contains( $query, 'INSERT IGNORE' ) ) {
			if ( preg_match( "/VALUES \((\d+), (\d+), '([^']+)', (\d+), (\d+), '([^']+)', NULL, NULL, '([^']+)'\)/", $query, $m ) ) {
				$mid = (int) $m[1];
				$eid = (int) $m[2];
				foreach ( $this->progression as $row ) {
					if ( (int) $row['member_id'] === $mid && (int) $row['element_id'] === $eid ) {
						$this->rows_affected = 0;
						return 0;
					}
				}
				$this->insert(
					$this->prefix . 'roi_progression',
					array(
						'member_id'         => $mid,
						'element_id'        => $eid,
						'validated_at'      => $m[3],
						'time_spent'        => (int) $m[4],
						'attempts'          => (int) $m[5],
						'source'            => $m[6],
						'client_event_uuid' => null,
						'reset_at'          => null,
						'updated_at'        => $m[7],
					)
				);
				return 1;
			}
		}

		// 3. Reset upsert ON DUPLICATE KEY UPDATE in wp_roi_progression.
		if ( str_contains( $query, $this->prefix . 'roi_progression' ) && str_contains( $query, 'ON DUPLICATE KEY UPDATE' ) ) {
			if ( preg_match( "/VALUES \((\d+), (\d+), NULL, 0, 1, 'online', NULL, '([^']+)', '([^']+)'\)/", $query, $m ) ) {
				$mid = (int) $m[1];
				$eid = (int) $m[2];
				$rat = $m[3];
				$uat = $m[4];
				foreach ( $this->progression as &$row ) {
					if ( (int) $row['member_id'] === $mid && (int) $row['element_id'] === $eid ) {
						$row['validated_at'] = null;
						$row['reset_at']     = $rat;
						$row['updated_at']   = $uat;
						$this->rows_affected = 1;
						return 1;
					}
				}
				$this->insert(
					$this->prefix . 'roi_progression',
					array(
						'member_id'         => $mid,
						'element_id'        => $eid,
						'validated_at'      => null,
						'time_spent'        => 0,
						'attempts'          => 1,
						'source'            => 'online',
						'client_event_uuid' => null,
						'reset_at'          => $rat,
						'updated_at'        => $uat,
					)
				);
				return 1;
			}
		}

		return 0;
	}

	public function get_var( string $query ): mixed {
		if ( str_contains( $query, 'COUNT(*)' ) && str_contains( $query, $this->prefix . 'roi_offline_devices' ) ) {
			if ( preg_match( "/WHERE status = '([^']+)'/", $query, $m ) ) {
				return count( array_filter( $this->devices, static fn( array $r ): bool => $r['status'] === $m[1] ) );
			}
			return count( $this->devices );
		}

		if ( str_contains( $query, 'SELECT token_hash FROM ' . $this->prefix . 'roi_offline_devices' ) ) {
			if ( preg_match( "/device_uuid = '([^']+)'/", $query, $m ) ) {
				foreach ( $this->devices as $row ) {
					if ( $row['device_uuid'] === $m[1] ) {
						return $row['token_hash'];
					}
				}
			}
			return null;
		}

		if ( str_contains( $query, 'SELECT id FROM ' . $this->prefix . 'roi_progression' ) && preg_match( "/client_event_uuid = '([^']+)'/", $query, $m ) ) {
			foreach ( $this->progression as $row ) {
				if ( $row['client_event_uuid'] === $m[1] ) {
					return $row['id'];
				}
			}
			return null;
		}

		if ( str_contains( $query, 'SELECT id FROM ' . $this->prefix . 'roi_progression' ) && preg_match( '/member_id = (\d+) AND element_id = (\d+)/', $query, $m ) ) {
			$mid = (int) $m[1];
			$eid = (int) $m[2];
			foreach ( $this->progression as $row ) {
				if ( (int) $row['member_id'] === $mid && (int) $row['element_id'] === $eid ) {
					return $row['id'];
				}
			}
			return null;
		}

		return null;
	}

	public function get_row( string $query, string $output = 'OBJECT' ): mixed {
		unset( $output );

		if ( str_contains( $query, $this->prefix . 'roi_offline_devices' ) && preg_match( "/token_hash = '([^']+)'/", $query, $m ) ) {
			foreach ( $this->devices as $row ) {
				if ( $row['token_hash'] === $m[1] ) {
					return $row;
				}
			}
			return null;
		}

		if ( str_contains( $query, $this->prefix . 'roi_offline_pairing_codes' ) && preg_match( "/code_hash = '([^']+)'/", $query, $m ) ) {
			foreach ( $this->pairing_codes as $row ) {
				if ( $row['code_hash'] === $m[1] ) {
					return $row;
				}
			}
			return null;
		}

		if ( str_contains( $query, $this->prefix . 'roi_progression' ) && preg_match( '/member_id = (\d+) AND element_id = (\d+)/', $query, $m ) ) {
			$mid = (int) $m[1];
			$eid = (int) $m[2];
			foreach ( $this->progression as $row ) {
				if ( (int) $row['member_id'] === $mid && (int) $row['element_id'] === $eid ) {
					return $row;
				}
			}
			return null;
		}

		return null;
	}

	/**
	 * @return array<int, mixed>
	 */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		unset( $output );

		if ( str_contains( $query, $this->usermeta ) ) {
			$exact_key   = null;
			$in_keys     = null;
			$like_prefix = null;

			if ( preg_match( "/WHERE meta_key = '([^']+)'/", $query, $m ) ) {
				$exact_key = $m[1];
			} elseif ( preg_match( '/WHERE meta_key IN \(([^)]+)\)/', $query, $m ) ) {
				preg_match_all( "/'([^']+)'/", $m[1], $km );
				$in_keys = $km[1];
				if ( preg_match( "/OR meta_key LIKE '([^']+)'/", $query, $lm ) ) {
					$like_prefix = str_replace( array( '\\_', '%' ), array( '_', '' ), stripslashes( $lm[1] ) );
				}
			}

			$out = array();
			foreach ( WpTestState::$user_meta as $uid => $keys ) {
				foreach ( $keys as $meta_key => $vals ) {
					$matched = false;
					if ( null !== $exact_key ) {
						$matched = ( $meta_key === $exact_key );
					} elseif ( null !== $in_keys ) {
						$matched = in_array( $meta_key, $in_keys, true ) || ( null !== $like_prefix && str_starts_with( $meta_key, $like_prefix ) );
					} else {
						$matched = str_starts_with( $meta_key, '_roi_element_valide_member_' );
					}

					if ( $matched ) {
						foreach ( $vals as $val ) {
							$obj             = new \stdClass();
							$obj->user_id    = $uid;
							$obj->meta_key   = $meta_key;
							$obj->meta_value = is_array( $val ) ? serialize( $val ) : (string) $val; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
							$out[]           = $obj;
						}
					}
				}
			}
			return $out;
		}

		if ( str_contains( $query, $this->prefix . 'roi_progression' ) && preg_match( '/WHERE member_id IN \(([^)]+)\)/', $query, $m ) ) {
			$ids = array_map( 'intval', explode( ',', $m[1] ) );
			return array_values(
				array_filter(
					$this->progression,
					static fn( array $row ): bool => in_array( (int) $row['member_id'], $ids, true )
				)
			);
		}

		if ( str_contains( $query, $this->prefix . 'roi_offline_devices' ) ) {
			$rows = array_values( $this->devices );
			if ( preg_match( "/WHERE status = '([^']+)'/", $query, $m ) ) {
				$rows = array_values( array_filter( $rows, static fn( array $r ): bool => $r['status'] === $m[1] ) );
			}
			return $rows;
		}

		return array();
	}

	/**
	 * @return list<mixed>
	 */
	public function get_col( string $query ): array {
		if ( str_contains( $query, 'SELECT DISTINCT member_id FROM ' . $this->prefix . 'roi_progression' ) ) {
			$ids = array();
			foreach ( $this->progression as $row ) {
				if ( null !== ( $row['validated_at'] ?? null ) && '' !== (string) $row['validated_at'] ) {
					$mid = (int) ( $row['member_id'] ?? 0 );
					if ( $mid > 0 ) {
						$ids[ $mid ] = $mid;
					}
				}
			}
			$out = array_values( $ids );
			sort( $out, SORT_NUMERIC );
			return $out;
		}

		if ( str_contains( $query, 'dame_saison_adhesion' ) && preg_match( '/tt\.term_id IN \(([^)]+)\)/', $query, $m ) ) {
			$season_ids = array_map( 'intval', explode( ',', $m[1] ) );
			$ids        = array();
			foreach ( WpTestState::$posts as $post ) {
				if ( 'adherent' === $post->post_type && 'publish' === $post->post_status ) {
					$assigned = WpTestState::$object_terms[ $post->ID ]['dame_saison_adhesion'] ?? array();
					if ( ! empty( array_intersect( $season_ids, $assigned ) ) ) {
						$ids[] = $post->ID;
					}
				}
			}
			sort( $ids, SORT_NUMERIC );
			return $ids;
		}
		return array();
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function &table_ref( string $table ): array {
		if ( $table === $this->prefix . 'roi_offline_devices' ) {
			return $this->devices;
		}
		if ( $table === $this->prefix . 'roi_offline_pairing_codes' ) {
			return $this->pairing_codes;
		}
		return $this->progression;
	}
}
