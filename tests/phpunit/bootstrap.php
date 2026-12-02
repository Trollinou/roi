<?php
/**
 * PHPUnit bootstrap for standalone ROI unit & integration tests.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'ROI_VERSION' ) ) {
		define( 'ROI_VERSION', '1.12.1' );
	}
	if ( ! defined( 'ROI_PLUGIN_DIR' ) ) {
		define( 'ROI_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'ROI_PLUGIN_URL' ) ) {
		define( 'ROI_PLUGIN_URL', 'https://example.com/wp-content/plugins/roi/' );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}

	require_once __DIR__ . '/FallbackTestCase.php';
	require_once __DIR__ . '/WpTestHarness.php';

	spl_autoload_register(
		static function ( string $class_name ): void {
			$prefix   = 'ROI\\';
			$base_dir = ROI_PLUGIN_DIR . 'includes/';
			$len      = strlen( $prefix );
			if ( 0 !== strncmp( $prefix, $class_name, $len ) ) {
				return;
			}
			$file = $base_dir . str_replace( '\\', '/', substr( $class_name, $len ) ) . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}
	);

	global $wpdb;
	$wpdb = new \ROI\Tests\InMemoryWpdb();

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			public string $code;
			public string $message;
			/** @var array<string, mixed> */
			public array $data;

			/** @param array<string, mixed> $data */
			public function __construct( string $code = '', string $message = '', array $data = array() ) {
				$this->code    = $code;
				$this->message = $message;
				$this->data    = $data;
			}

			public function get_error_code(): string {
				return $this->code;
			}

			public function get_error_message(): string {
				return $this->message;
			}

			/** @return array<string, mixed> */
			public function get_error_data(): array {
				return $this->data;
			}
		}
	}

	if ( ! class_exists( 'WP_REST_Server' ) ) {
		class WP_REST_Server {
			public const READABLE  = 'GET';
			public const CREATABLE = 'POST';
			public const DELETABLE = 'DELETE';
		}
	}

	if ( ! class_exists( 'WP_REST_Request' ) ) {
		class WP_REST_Request {
			private string $method;
			private string $route;
			/** @var array<string, mixed> */
			private array $params = array();
			/** @var array<string, string> */
			private array $headers = array();

			public function __construct( string $method = 'GET', string $route = '' ) {
				$this->method = strtoupper( $method );
				$this->route  = $route;
			}

			public function get_method(): string {
				return $this->method;
			}

			public function get_route(): string {
				return $this->route;
			}

			public function set_param( string $key, mixed $value ): void {
				$this->params[ $key ] = $value;
			}

			public function get_param( string $key ): mixed {
				return $this->params[ $key ] ?? null;
			}

			public function set_header( string $key, string $value ): void {
				$this->headers[ strtolower( $key ) ] = $value;
			}

			public function get_header( string $key ): ?string {
				return $this->headers[ strtolower( $key ) ] ?? null;
			}
		}
	}

	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			public mixed $data;
			public int $status;
			/** @var array<string, string> */
			public array $headers = array();

			public function __construct( mixed $data = null, int $status = 200 ) {
				$this->data   = $data;
				$this->status = $status;
			}

			public function get_data(): mixed {
				return $this->data;
			}

			public function get_status(): int {
				return $this->status;
			}

			public function header( string $key, string $value ): void {
				$this->headers[ $key ] = $value;
			}

			/** @return array<string, string> */
			public function get_headers(): array {
				return $this->headers;
			}
		}
	}

	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public int $ID = 0;
			public string $post_type = 'post';
			public string $post_title = '';
			public string $post_status = 'publish';
			public string $post_content = '';
			public string $post_date = '2026-12-01 10:00:00';
			public string $post_modified = '2026-12-01 10:00:00';
			public string $post_modified_gmt = '2026-12-01 10:00:00';
			public int $menu_order = 0;
		}
	}

	if ( ! class_exists( 'WP_User' ) ) {
		class WP_User {
			public int $ID = 0;
			/** @var list<string> */
			public array $roles = array();
			public string $user_email = '';
			public string $display_name = '';
			public string $first_name = '';
			public string $last_name = '';

			public function __construct( int $id = 0 ) {
				$this->ID = $id;
			}
		}
	}

	if ( ! class_exists( 'WP_Term' ) ) {
		class WP_Term {
			public int $term_id = 0;
			public string $name = '';
			public string $slug = '';
			public string $taxonomy = '';
		}
	}

	if ( ! class_exists( 'WP_Query' ) ) {
		class WP_Query {
			/** @var list<\WP_Post> */
			public array $posts = array();
			public int $found_posts = 0;
			private int $idx = -1;

			/** @param array<string, mixed> $args */
			public function __construct( array $args = array() ) {
				$pt     = $args['post_type'] ?? 'post';
				$status = $args['post_status'] ?? 'publish';
				foreach ( \ROI\Tests\WpTestState::$posts as $p ) {
					if ( $p->post_type === $pt && $p->post_status === $status ) {
						$this->posts[] = $p;
					}
				}
				$this->found_posts = count( $this->posts );
			}

			public function have_posts(): bool {
				return ( $this->idx + 1 ) < count( $this->posts );
			}

			public function the_post(): void {
				++$this->idx;
				$p = $this->posts[ $this->idx ] ?? null;
				\ROI\Tests\WpTestState::$current_query_post_id = ( $p instanceof \WP_Post ) ? $p->ID : 0;
			}
		}
	}

	if ( ! class_exists( 'WP_User_Query' ) ) {
		class WP_User_Query {
			/** @var list<\WP_User> */
			private array $results = array();

			/** @param array<string, mixed> $args */
			public function __construct( array $args = array() ) {
				$role_in = $args['role__in'] ?? array();
				foreach ( \ROI\Tests\WpTestState::$users as $user ) {
					if ( empty( $role_in ) || ! empty( array_intersect( (array) $role_in, $user->roles ) ) ) {
						$this->results[] = $user;
					}
				}
			}

			/** @return list<\WP_User> */
			public function get_results(): array {
				return $this->results;
			}
		}
	}

	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		class WP_HTML_Tag_Processor {
			private string $html;
			/** @var list<array{tag: string, attrs: array<string, string>}> */
			private array $tags = array();
			private int $cursor = -1;

			public function __construct( string $html ) {
				$this->html = $html;
				$dom        = new \DOMDocument();
				@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
				foreach ( $dom->getElementsByTagName( '*' ) as $node ) {
					$attrs = array();
					if ( $node->hasAttributes() ) {
						foreach ( $node->attributes as $attr ) {
							$attrs[ strtolower( $attr->nodeName ) ] = $attr->nodeValue;
						}
					}
					$this->tags[] = array(
						'tag'   => strtoupper( $node->nodeName ),
						'attrs' => $attrs,
					);
				}
			}

			/** @param array<string, string>|null $query */
			public function next_tag( ?array $query = null ): bool {
				while ( ( $this->cursor + 1 ) < count( $this->tags ) ) {
					++$this->cursor;
					if ( null === $query ) {
						return true;
					}
					if ( isset( $query['tag_name'] ) && strtoupper( $query['tag_name'] ) === $this->tags[ $this->cursor ]['tag'] ) {
						return true;
					}
				}
				return false;
			}

			public function get_tag(): ?string {
				return $this->tags[ $this->cursor ]['tag'] ?? null;
			}

			public function get_attribute( string $name ): ?string {
				return $this->tags[ $this->cursor ]['attrs'][ strtolower( $name ) ] ?? null;
			}

			public function set_attribute( string $name, string $value ): void {
				$this->tags[ $this->cursor ]['attrs'][ strtolower( $name ) ] = $value;
			}

			public function get_updated_html(): string {
				return $this->html;
			}
		}
	}

	// Core WordPress function stubs backed by WpTestState & InMemoryWpdb.
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof \WP_Error;
	}

	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}

	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		unset( $accepted_args );
		\ROI\Tests\WpTestState::$filters[ $hook ][] = array(
			'priority' => $priority,
			'callback' => $callback,
		);
		return true;
	}

	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		$callbacks = \ROI\Tests\WpTestState::$filters[ $hook ] ?? array();
		foreach ( $callbacks as $entry ) {
			$value = ( $entry['callback'] )( $value, ...$args );
		}
		return $value;
	}

	function remove_all_filters( string $hook ): void {
		unset( \ROI\Tests\WpTestState::$filters[ $hook ] );
	}

	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook, $callback, $priority, $accepted_args );
	}

	function register_rest_route( string $namespace, string $route, array $args ): bool {
		\ROI\Tests\WpTestState::$registered_routes[ $namespace . $route ] = $route;
		unset( $args );
		return true;
	}

	function get_option( string $option, mixed $default = false ): mixed {
		return array_key_exists( $option, \ROI\Tests\WpTestState::$options )
			? \ROI\Tests\WpTestState::$options[ $option ]
			: $default;
	}

	function update_option( string $option, mixed $value, bool|null $autoload = null ): bool {
		\ROI\Tests\WpTestState::$options[ $option ] = $value;
		if ( null !== $autoload ) {
			\ROI\Tests\WpTestState::$options_autoload[ $option ] = $autoload;
		}
		return true;
	}

	function get_transient( string $transient ): mixed {
		return \ROI\Tests\WpTestState::$transients[ $transient ] ?? false;
	}

	function set_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		\ROI\Tests\WpTestState::$transients[ $transient ] = $value;
		return true;
	}

	function delete_transient( string $transient ): bool {
		unset( \ROI\Tests\WpTestState::$transients[ $transient ] );
		return true;
	}

	function wp_cache_get( int|string $key, string $group = '' ): mixed {
		return \ROI\Tests\WpTestState::$cache[ $group ][ (string) $key ] ?? false;
	}

	function wp_cache_set( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
		unset( $expire );
		\ROI\Tests\WpTestState::$cache[ $group ][ (string) $key ] = $data;
		return true;
	}

	function wp_cache_delete( int|string $key, string $group = '' ): bool {
		unset( \ROI\Tests\WpTestState::$cache[ $group ][ (string) $key ] );
		return true;
	}

	function is_user_logged_in(): bool {
		return \ROI\Tests\WpTestState::$current_user_id > 0 && isset( \ROI\Tests\WpTestState::$users[ \ROI\Tests\WpTestState::$current_user_id ] );
	}

	function get_current_user_id(): int {
		return \ROI\Tests\WpTestState::$current_user_id;
	}

	function wp_get_current_user(): \WP_User {
		return \ROI\Tests\WpTestState::$users[ \ROI\Tests\WpTestState::$current_user_id ] ?? new \WP_User( 0 );
	}

	function get_userdata( int $user_id ): \WP_User|false {
		return \ROI\Tests\WpTestState::$users[ $user_id ] ?? false;
	}

	function get_post( int|\WP_Post|null $post = null ): ?\WP_Post {
		if ( $post instanceof \WP_Post ) {
			return $post;
		}
		return \ROI\Tests\WpTestState::$posts[ (int) $post ] ?? null;
	}

	function get_post_status( int $post_id ): string|false {
		return isset( \ROI\Tests\WpTestState::$posts[ $post_id ] ) ? \ROI\Tests\WpTestState::$posts[ $post_id ]->post_status : false;
	}

	function get_the_title( int $post_id ): string {
		return isset( \ROI\Tests\WpTestState::$posts[ $post_id ] ) ? \ROI\Tests\WpTestState::$posts[ $post_id ]->post_title : '';
	}

	function get_post_field( string $field, int $post_id ): mixed {
		$post = \ROI\Tests\WpTestState::$posts[ $post_id ] ?? null;
		return ( $post instanceof \WP_Post && property_exists( $post, $field ) ) ? $post->$field : '';
	}

	/** @return array<int, \WP_Post|int> */
	function get_posts( array $args = array() ): array {
		$post_types = (array) ( $args['post_type'] ?? 'post' );
		$status     = $args['post_status'] ?? 'publish';
		$fields     = $args['fields'] ?? 'all';
		$meta_query = $args['meta_query'] ?? array();
		$out        = array();

		foreach ( \ROI\Tests\WpTestState::$posts as $p ) {
			if ( ! in_array( $p->post_type, $post_types, true ) || $p->post_status !== $status ) {
				continue;
			}
			if ( ! empty( $meta_query ) && ! \ROI\Tests\wp_test_match_meta_query( $p->ID, $meta_query ) ) {
				continue;
			}
			$out[] = ( 'ids' === $fields ) ? $p->ID : $p;
		}

		if ( isset( $args['order'] ) && 'DESC' === strtoupper( (string) $args['order'] ) ) {
			$out = array_reverse( $out );
		}
		if ( isset( $args['posts_per_page'] ) && (int) $args['posts_per_page'] > 0 ) {
			$out = array_slice( $out, 0, (int) $args['posts_per_page'] );
		}

		return $out;
	}

	function wp_insert_post( array $postarr, bool $wp_error = false ): int|\WP_Error {
		unset( $wp_error );
		$id   = \ROI\Tests\WpTestState::$next_post_id++;
		$post = \ROI\Tests\WpTestState::add_post(
			$id,
			(string) ( $postarr['post_type'] ?? 'post' ),
			(string) ( $postarr['post_title'] ?? '' ),
			(string) ( $postarr['post_status'] ?? 'publish' ),
			(string) ( $postarr['post_content'] ?? '' ),
			(string) ( $postarr['post_date_gmt'] ?? gmdate( 'Y-m-d H:i:s' ) )
		);
		$post->post_date = (string) ( $postarr['post_date'] ?? $post->post_modified );
		return $id;
	}

	function get_post_meta( int $post_id, string $key = '', bool $single = false ): mixed {
		if ( '' === $key ) {
			return \ROI\Tests\WpTestState::$post_meta[ $post_id ] ?? array();
		}
		$val = \ROI\Tests\WpTestState::$post_meta[ $post_id ][ $key ] ?? null;
		if ( null === $val ) {
			return $single ? '' : array();
		}
		return $single ? $val : array( $val );
	}

	function update_post_meta( int $post_id, string $meta_key, mixed $meta_value ): int|bool {
		\ROI\Tests\WpTestState::$post_meta[ $post_id ][ $meta_key ] = $meta_value;
		return true;
	}

	function get_user_meta( int $user_id, string $key = '', bool $single = false ): mixed {
		if ( '' === $key ) {
			return \ROI\Tests\WpTestState::$user_meta[ $user_id ] ?? array();
		}
		$vals = \ROI\Tests\WpTestState::$user_meta[ $user_id ][ $key ] ?? array();
		if ( $single ) {
			return $vals[0] ?? '';
		}
		return $vals;
	}

	function add_user_meta( int $user_id, string $meta_key, mixed $meta_value, bool $unique = false ): int|false {
		unset( $unique );
		\ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ][] = $meta_value;
		return 1;
	}

	function update_user_meta( int $user_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): int|bool {
		if ( '' !== $prev_value ) {
			$vals = \ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ] ?? array();
			foreach ( $vals as $i => $v ) {
				if ( $v === $prev_value ) {
					\ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ][ $i ] = $meta_value;
					return true;
				}
			}
		}
		\ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ] = array( $meta_value );
		return true;
	}

	function delete_user_meta( int $user_id, string $meta_key, mixed $meta_value = '' ): bool {
		if ( '' === $meta_value ) {
			unset( \ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ] );
			return true;
		}
		$vals = \ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ] ?? array();
		\ROI\Tests\WpTestState::$user_meta[ $user_id ][ $meta_key ] = array_values(
			array_filter( $vals, static fn( mixed $v ): bool => $v !== $meta_value )
		);
		return true;
	}

	function taxonomy_exists( string $taxonomy ): bool {
		return isset( \ROI\Tests\WpTestState::$terms[ $taxonomy ] );
	}

	function get_term( int $term_id, string $taxonomy = '' ): ?\WP_Term {
		if ( '' !== $taxonomy ) {
			return \ROI\Tests\WpTestState::$terms[ $taxonomy ][ $term_id ] ?? null;
		}
		foreach ( \ROI\Tests\WpTestState::$terms as $tax_terms ) {
			if ( isset( $tax_terms[ $term_id ] ) ) {
				return $tax_terms[ $term_id ];
			}
		}
		return null;
	}

	function get_term_by( string $field, string|int $value, string $taxonomy ): \WP_Term|false {
		foreach ( \ROI\Tests\WpTestState::$terms[ $taxonomy ] ?? array() as $term ) {
			if ( 'name' === $field && $term->name === $value ) {
				return $term;
			}
			if ( 'slug' === $field && $term->slug === $value ) {
				return $term;
			}
		}
		return false;
	}

	/** @return array<int, \WP_Term>|false */
	function get_the_terms( int $post_id, string $taxonomy ): array|false {
		$ids = \ROI\Tests\WpTestState::$object_terms[ $post_id ][ $taxonomy ] ?? array();
		if ( empty( $ids ) ) {
			return false;
		}
		$out = array();
		foreach ( $ids as $tid ) {
			if ( isset( \ROI\Tests\WpTestState::$terms[ $taxonomy ][ $tid ] ) ) {
				$out[] = \ROI\Tests\WpTestState::$terms[ $taxonomy ][ $tid ];
			}
		}
		return $out;
	}

	function get_term_meta( int $term_id, string $key = '', bool $single = false ): mixed {
		unset( $term_id, $key );
		return $single ? '' : array();
	}

	/** @return list<int> */
	function wp_get_object_terms( int $object_id, string $taxonomy, array $args = array() ): array {
		unset( $args );
		return \ROI\Tests\WpTestState::$object_terms[ $object_id ][ $taxonomy ] ?? array();
	}

	function _prime_post_caches( array $ids, bool $update_term_cache = true, bool $update_meta_cache = true ): void {
		unset( $ids, $update_term_cache, $update_meta_cache );
	}

	function update_meta_cache( string $meta_type, array $object_ids ): bool {
		unset( $meta_type, $object_ids );
		return true;
	}

	function sanitize_text_field( string $str ): string {
		return trim( strip_tags( $str ) );
	}

	function sanitize_textarea_field( string $str ): string {
		return trim( strip_tags( $str ) );
	}

	function sanitize_key( string $key ): string {
		$key = strtolower( $key );
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}

	function rest_sanitize_boolean( mixed $value ): bool {
		return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	function rest_ensure_response( mixed $response ): \WP_REST_Response|\WP_Error {
		if ( $response instanceof \WP_REST_Response || $response instanceof \WP_Error ) {
			return $response;
		}
		return new \WP_REST_Response( $response, 200 );
	}

	function wp_generate_uuid4(): string {
		$data    = random_bytes( 16 );
		$data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
		$data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}

	function wp_json_encode( mixed $value ): string|false {
		return json_encode( $value );
	}

	function wp_unslash( string $value ): string {
		return stripslashes( $value );
	}

	function wp_date( string $format, ?int $timestamp = null ): string {
		if ( 'm-d' === $format && '' !== \ROI\Tests\WpTestState::$mock_date_md ) {
			return \ROI\Tests\WpTestState::$mock_date_md;
		}
		if ( 'Y' === $format && '' !== \ROI\Tests\WpTestState::$mock_date_y ) {
			return \ROI\Tests\WpTestState::$mock_date_y;
		}
		return gmdate( $format, $timestamp ?? time() );
	}

	function current_time( string $type ): string {
		unset( $type );
		return gmdate( 'Y-m-d H:i:s' );
	}

	function wp_list_pluck( array $input_list, string $field ): array {
		$out = array();
		foreach ( $input_list as $item ) {
			if ( is_object( $item ) && isset( $item->$field ) ) {
				$out[] = $item->$field;
			} elseif ( is_array( $item ) && isset( $item[ $field ] ) ) {
				$out[] = $item[ $field ];
			}
		}
		return $out;
	}

	function maybe_unserialize( mixed $data ): mixed {
		if ( is_string( $data ) && preg_match( '/^(a|O|s|i|b|d):/', $data ) ) {
			return @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		}
		return $data;
	}

	function dbDelta( string $queries ): array {
		global $wpdb;
		if ( $wpdb instanceof \ROI\Tests\InMemoryWpdb ) {
			$wpdb->ddl_queries[] = $queries;
		}
		return array();
	}

	function get_the_ID(): int {
		return \ROI\Tests\WpTestState::$current_query_post_id;
	}

	function wp_reset_postdata(): void {
		\ROI\Tests\WpTestState::$current_query_post_id = 0;
	}

	function current_user_can( string $cap, mixed ...$args ): bool {
		unset( $cap, $args );
		return false;
	}

	if ( ! function_exists( 'remove_accents' ) ) {
		function remove_accents( string $text ): string {
			return strtr(
				$text,
				array(
					'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE',
					'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
					'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
					'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Œ' => 'OE',
					'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'Ÿ' => 'Y',
					'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
					'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
					'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
					'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
					'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
				)
			);
		}
	}
}

namespace ROI\Tests {
	function wp_test_match_meta_query( int $post_id, array $meta_query ): bool {
		$relation = strtoupper( (string) ( $meta_query['relation'] ?? 'AND' ) );
		$clauses  = array_filter( $meta_query, static fn( mixed $v, int|string $k ): bool => 'relation' !== $k && is_array( $v ), ARRAY_FILTER_USE_BOTH );

		foreach ( $clauses as $clause ) {
			$key   = (string) ( $clause['key'] ?? '' );
			$value = (string) ( $clause['value'] ?? '' );
			$actual = (string) ( WpTestState::$post_meta[ $post_id ][ $key ] ?? '' );
			$hit    = ( $actual === $value );

			if ( 'OR' === $relation && $hit ) {
				return true;
			}
			if ( 'AND' === $relation && ! $hit ) {
				return false;
			}
		}

		return 'AND' === $relation;
	}
}
