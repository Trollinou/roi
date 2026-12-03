<?php
/**
 * Plugin activation helper.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Core;

/**
 * Class Activator
 * Handles logic during plugin activation.
 */
class Activator {

	/**
	 * Database schema version for ROI offline and progression tables.
	 */
	public const DB_VERSION = '1.0.2';

	/**
	 * WordPress option storing the installed DB schema version.
	 */
	public const DB_VERSION_OPTION = 'roi_db_version';

	/**
	 * Run on plugin activation.
	 *
	 * @return void
	 */
	public static function activate(): void {
		// Register capabilities.
		Roles::add_capabilities_to_roles();

		// Create / upgrade offline & progression tables and migrate legacy data.
		self::maybe_upgrade_database();

		// Register CPTs and Taxonomies to enable rewrite rules generation.
		( new \ROI\CPT\Chapitre_Taxonomy() )->register();
		\ROI\CPT\Chapitre_Taxonomy::seed_terms();
		( new \ROI\CPT\Lecon() )->register();
		( new \ROI\CPT\Exercice() )->register();
		( new \ROI\CPT\Cours() )->register();
		( new \ROI\CPT\Partie() )->register();
		( new \ROI\CPT\Video() )->register();

		// Flush rewrite rules.
		flush_rewrite_rules();
	}

	/**
	 * Runs schema creation and idempotent migrations when DB_VERSION changes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade_database(): void {
		if ( (string) get_option( self::DB_VERSION_OPTION, '' ) === self::DB_VERSION ) {
			return;
		}

		self::create_tables();
		self::migrate_usermeta_progression();

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Creates or updates custom ROI database tables using dbDelta().
	 *
	 * @return void
	 */
	public static function create_tables(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) ) {
			$upgrade_file = ABSPATH . 'wp-admin/includes/upgrade.php';
			if ( file_exists( $upgrade_file ) ) {
				require_once $upgrade_file;
			}
		}

		if ( ! function_exists( 'dbDelta' ) ) {
			return;
		}

		$charset_collate = $wpdb->get_charset_collate();
		$devices_table   = $wpdb->prefix . 'roi_offline_devices';
		$codes_table     = $wpdb->prefix . 'roi_offline_pairing_codes';
		$prog_table      = $wpdb->prefix . 'roi_progression';

		$sql_devices = "CREATE TABLE {$devices_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			device_uuid CHAR(36) NOT NULL,
			token_hash CHAR(64) NOT NULL,
			mode VARCHAR(20) NOT NULL DEFAULT 'individual',
			device_name VARCHAR(120) NOT NULL,
			activated_by_user_id BIGINT(20) UNSIGNED NOT NULL,
			activation_email VARCHAR(190) NULL DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			allow_final_flush TINYINT(1) NOT NULL DEFAULT 0,
			last_catalog_version VARCHAR(64) NULL DEFAULT NULL,
			last_sync_at DATETIME NULL DEFAULT NULL,
			revoked_at DATETIME NULL DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uq_device_uuid (device_uuid),
			UNIQUE KEY uq_token_hash (token_hash),
			KEY idx_status_mode (status, mode),
			KEY idx_activated_by (activated_by_user_id)
		) {$charset_collate};";

		$sql_codes = "CREATE TABLE {$codes_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			code_hash CHAR(64) NOT NULL,
			created_by_user_id BIGINT(20) UNSIGNED NOT NULL,
			mode VARCHAR(20) NOT NULL DEFAULT 'club',
			suggested_name VARCHAR(120) NULL DEFAULT NULL,
			expires_at DATETIME NOT NULL,
			used_at DATETIME NULL DEFAULT NULL,
			used_by_device_uuid CHAR(36) NULL DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uq_code_hash (code_hash),
			KEY idx_expires_used (expires_at, used_at)
		) {$charset_collate};";

		$sql_progression = "CREATE TABLE {$prog_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			member_id BIGINT(20) UNSIGNED NOT NULL,
			element_id BIGINT(20) UNSIGNED NOT NULL,
			validated_at DATETIME NULL DEFAULT NULL,
			time_spent INT(10) UNSIGNED NOT NULL DEFAULT 0,
			attempts SMALLINT(5) UNSIGNED NOT NULL DEFAULT 1,
			source VARCHAR(30) NOT NULL DEFAULT 'online',
			client_event_uuid CHAR(36) NULL DEFAULT NULL,
			reset_at DATETIME NULL DEFAULT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uq_member_element (member_id, element_id),
			KEY idx_member_validated (member_id, validated_at),
			KEY idx_client_event_uuid (client_event_uuid)
		) {$charset_collate};";

		dbDelta( $sql_devices );
		dbDelta( $sql_codes );
		dbDelta( $sql_progression );
	}

	/**
	 * Migrates member progression entries from wp_usermeta to {$wpdb->prefix}roi_progression idempotently.
	 *
	 * @return void
	 */
	public static function migrate_usermeta_progression(): void {
		global $wpdb;

		$prog_table = $wpdb->prefix . 'roi_progression';
		$like_key   = $wpdb->esc_like( '_roi_element_valide_member_' ) . '%';
		$now_utc    = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
				$like_key
			)
		);

		if ( is_array( $rows ) && ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->meta_key, $row->meta_value ) ) {
					continue;
				}

				$meta_key = (string) $row->meta_key;
				if ( 1 !== preg_match( '/^_roi_element_valide_member_(\d+)$/', $meta_key, $matches ) ) {
					continue;
				}

				$member_id = (int) $matches[1];
				if ( $member_id > 0 ) {
					self::insert_legacy_usermeta_entry( $prog_table, $member_id, $row->meta_value, $now_utc );
				}
			}
		}

		// Migrate default _roi_element_valide entries only when the WP user has a direct 1-to-1 adherent link.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$default_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s",
				'_roi_element_valide'
			)
		);

		if ( is_array( $default_rows ) && ! empty( $default_rows ) ) {
			$bridge          = new \ROI\Services\Offline\Dame_Bridge_Service();
			$user_member_map = array();

			foreach ( $default_rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->user_id, $row->meta_value ) ) {
					continue;
				}

				$user_id = (int) $row->user_id;
				if ( $user_id <= 0 ) {
					continue;
				}

				if ( ! array_key_exists( $user_id, $user_member_map ) ) {
					$user_member_map[ $user_id ] = $bridge->get_direct_member_id_for_user( $user_id, false );
				}

				$direct_member_id = $user_member_map[ $user_id ];
				if ( $direct_member_id > 0 ) {
					self::insert_legacy_usermeta_entry( $prog_table, $direct_member_id, $row->meta_value, $now_utc );
				}
			}
		}
	}

	/**
	 * Inserts a single legacy wp_usermeta progression entry into roi_progression idempotently.
	 *
	 * @param string $prog_table     Target progression table name.
	 * @param int    $member_id      DAME adherent post ID.
	 * @param mixed  $raw_meta_value Serialized or array usermeta value.
	 * @param string $now_utc        Current UTC datetime (Y-m-d H:i:s).
	 * @return void
	 */
	private static function insert_legacy_usermeta_entry( string $prog_table, int $member_id, mixed $raw_meta_value, string $now_utc ): void {
		global $wpdb;

		$entry = maybe_unserialize( $raw_meta_value );
		if ( ! is_array( $entry ) || ! isset( $entry['element_id'] ) ) {
			return;
		}

		$element_id = (int) $entry['element_id'];
		if ( $element_id <= 0 ) {
			return;
		}

		$raw_date     = isset( $entry['date'] ) ? (string) $entry['date'] : '';
		$parsed_ts    = '' !== $raw_date ? strtotime( $raw_date ) : false;
		$validated_at = false !== $parsed_ts ? gmdate( 'Y-m-d H:i:s', $parsed_ts ) : $now_utc;
		$time_spent   = isset( $entry['time_spent'] ) ? max( 0, (int) $entry['time_spent'] ) : 0;
		$attempts     = isset( $entry['attempts'] ) ? max( 1, (int) $entry['attempts'] ) : 1;
		$raw_source   = isset( $entry['source'] ) ? sanitize_key( (string) $entry['source'] ) : 'online';
		$source       = '' !== $raw_source ? substr( $raw_source, 0, 30 ) : 'online';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (member_id, element_id, validated_at, time_spent, attempts, source, client_event_uuid, reset_at, updated_at)
				VALUES (%d, %d, %s, %d, %d, %s, NULL, NULL, %s)',
				$prog_table,
				$member_id,
				$element_id,
				$validated_at,
				$time_spent,
				$attempts,
				$source,
				$now_utc
			)
		);
	}
}
