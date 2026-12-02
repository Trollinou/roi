<?php
/**
 * Admin page for Offline EEA Devices, pairing codes, QR share card, and catalog reset.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\Admin;

use ROI\API\REST\Devices_Controller;
use ROI\API\REST\Permissions_Helper;
use ROI\Services\Offline\Catalog_Manifest_Service;
use WP_User;

/**
 * Class Offline_Devices_Page
 * Registers and renders "ROI > Appareils Hors-Ligne" strictly under is_admin().
 */
class Offline_Devices_Page {

	/**
	 * Admin page slug.
	 */
	public const PAGE_SLUG = 'roi-offline-devices';

	/**
	 * Option storing the minimum required EEA app version.
	 */
	public const MIN_EEA_VERSION_OPTION = 'roi_min_required_eea_version';

	/**
	 * Hook suffix returned by add_submenu_page().
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Registers admin menu, POST handlers, and conditional asset enqueuing.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'add_submenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_post_actions' ) );
	}

	/**
	 * Registers the submenu under ROI ("roi-apprentissage").
	 *
	 * @return void
	 */
	public function add_submenu(): void {
		$hook = add_submenu_page(
			'roi-apprentissage',
			__( 'Appareils Hors-Ligne (EEA)', 'roi' ),
			__( 'Appareils Hors-Ligne', 'roi' ),
			// phpcs:ignore WordPress.WP.Capabilities.Unknown
			'edit_others_exercices',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);

		if ( is_string( $hook ) ) {
			$this->hook_suffix = $hook;
		}
	}

	/**
	 * Enqueues dedicated CSS and JS strictly on the Offline Devices admin page.
	 *
	 * @param string $hook Current admin hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = isset( $_GET['page'] ) ? sanitize_key( (string) $_GET['page'] ) : '';
		$is_page      = ( '' !== $this->hook_suffix && $this->hook_suffix === $hook )
			|| self::PAGE_SLUG === $current_page;

		if ( ! $is_page ) {
			return;
		}

		$css_path = ROI_PLUGIN_DIR . 'assets/css/admin-offline-devices.css';
		$css_ver  = file_exists( $css_path ) ? ROI_VERSION . '.' . filemtime( $css_path ) : ROI_VERSION;

		wp_enqueue_style(
			'roi-admin-offline-devices',
			ROI_PLUGIN_URL . 'assets/css/admin-offline-devices.css',
			array(),
			$css_ver
		);
		wp_style_add_data( 'roi-admin-offline-devices', 'rtl', 'replace' );

		$js_path = ROI_PLUGIN_DIR . 'assets/js/admin-offline-devices.js';
		$js_ver  = file_exists( $js_path ) ? ROI_VERSION . '.' . filemtime( $js_path ) : ROI_VERSION;

		wp_enqueue_script(
			'roi-admin-offline-devices',
			ROI_PLUGIN_URL . 'assets/js/admin-offline-devices.js',
			array(),
			$js_ver,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * Handles POST form submissions on the Offline Devices page with strict nonce & capability checks.
	 *
	 * @return void
	 */
	public function handle_post_actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['roi_offline_action'] ) ) {
			return;
		}

		if ( ! Permissions_Helper::is_trainer_or_admin() ) {
			wp_die( esc_html__( 'Accès non autorisé.', 'roi' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$action  = sanitize_key( wp_unslash( (string) $_POST['roi_offline_action'] ) );
		$user_id = get_current_user_id();

		if ( 'generate_pairing_code' === $action ) {
			check_admin_referer( 'roi_offline_generate_code' );
			$suggested_name = isset( $_POST['suggested_name'] )
				? substr( sanitize_text_field( wp_unslash( (string) $_POST['suggested_name'] ) ), 0, 120 )
				: '';

			$created = Devices_Controller::generate_pairing_code_record(
				$user_id,
				'club',
				'' !== $suggested_name ? $suggested_name : null
			);

			if ( is_wp_error( $created ) ) {
				$this->add_notice( $created->get_error_message(), 'error' );
			} else {
				set_transient(
					'roi_offline_last_code_' . $user_id,
					array(
						'code'           => $created['code'],
						'expires_at'     => $created['expires_at'],
						'suggested_name' => $suggested_name,
					),
					120
				);
				$this->add_notice( __( 'Code d\'appairage Club généré (valable 15 minutes).', 'roi' ), 'success' );
			}
		} elseif ( 'revoke_device' === $action ) {
			check_admin_referer( 'roi_offline_revoke_device' );
			$device_uuid       = isset( $_POST['device_uuid'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['device_uuid'] ) ) : '';
			$allow_final_flush = ! empty( $_POST['allow_final_flush'] );

			$result = Devices_Controller::revoke_device_by_uuid( $device_uuid, $allow_final_flush );
			if ( is_wp_error( $result ) ) {
				$this->add_notice( $result->get_error_message(), 'error' );
			} else {
				$this->add_notice( __( 'Appareil révoqué avec succès.', 'roi' ), 'success' );
			}
		} elseif ( 'save_min_version' === $action ) {
			check_admin_referer( 'roi_offline_save_min_version' );
			$min_ver = isset( $_POST['min_required_eea_version'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['min_required_eea_version'] ) )
				: '1.0.0';
			if ( '' === trim( $min_ver ) ) {
				$min_ver = '1.0.0';
			}
			update_option( self::MIN_EEA_VERSION_OPTION, $min_ver, false );
			$this->add_notice( __( 'Version minimale EEA enregistrée.', 'roi' ), 'success' );
		} elseif ( 'force_catalog_reset' === $action ) {
			check_admin_referer( 'roi_offline_force_catalog_reset' );
			$reset = ( new Catalog_Manifest_Service() )->force_full_reset();
			$this->add_notice(
				sprintf(
					/* translators: 1: catalog version, 2: catalog epoch */
					__( 'Resynchronisation complète déclenchée (version %1$s, époque %2$d).', 'roi' ),
					$reset['catalog_version'],
					$reset['catalog_epoch']
				),
				'success'
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Renders the Offline Devices admin interface (zero inline CSS/JS).
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! Permissions_Helper::is_trainer_or_admin() ) {
			wp_die( esc_html__( 'Vous n\'avez pas les droits suffisants pour accéder à cette page.', 'roi' ), 403 );
		}

		$eea_slug     = trim( (string) apply_filters( 'dame_pwa_eea_slug', 'eea' ), '/' );
		$eea_url      = home_url( '/' . ( '' !== $eea_slug ? $eea_slug : 'eea' ) . '/' );
		$user_id      = get_current_user_id();
		$last_code    = get_transient( 'roi_offline_last_code_' . $user_id );
		$min_version  = (string) get_option( self::MIN_EEA_VERSION_OPTION, '1.0.0' );
		$catalog_meta = ( new Catalog_Manifest_Service() )->get_catalog_meta();
		$devices      = $this->fetch_devices_for_table();
		$page_notices = $this->consume_notices();
		$page_action  = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		if ( is_array( $last_code ) ) {
			delete_transient( 'roi_offline_last_code_' . $user_id );
		} else {
			$last_code = null;
		}
		?>
		<div class="wrap roi-offline-page">
			<h1 class="roi-offline-page__title"><?php esc_html_e( 'Appareils Hors-Ligne (EEA)', 'roi' ); ?></h1>

			<?php foreach ( $page_notices as $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endforeach; ?>

			<div class="roi-offline-grid">
				<section class="roi-offline-card roi-offline-card--share" aria-labelledby="roi-offline-share-heading">
					<h2 id="roi-offline-share-heading" class="roi-offline-card__title">
						<?php esc_html_e( 'Partager & Installer EEA', 'roi' ); ?>
					</h2>
					<p class="roi-offline-card__desc">
						<?php esc_html_e( 'Communiquez cette adresse aux parents ou scannez le QR Code depuis les tablettes et PC du club.', 'roi' ); ?>
					</p>

					<div class="roi-offline-share-row">
						<input
							id="roi-eea-share-url"
							type="text"
							readonly
							class="regular-text roi-offline-share-row__input"
							value="<?php echo esc_url( $eea_url ); ?>"
						/>
						<button
							type="button"
							class="button button-secondary"
							data-copy-target="roi-eea-share-url"
							data-copied-label="<?php echo esc_attr__( 'Copié !', 'roi' ); ?>"
						>
							<?php esc_html_e( 'Copier', 'roi' ); ?>
						</button>
						<button
							type="button"
							class="button button-secondary"
							data-print-qr="1"
						>
							<?php esc_html_e( 'Imprimer', 'roi' ); ?>
						</button>
					</div>

					<div class="roi-offline-qr-wrapper">
						<div
							class="roi-offline-qr"
							data-qr-url="<?php echo esc_url( $eea_url ); ?>"
							data-qr-label="<?php echo esc_attr__( 'QR Code vers EEA', 'roi' ); ?>"
						></div>
						<p class="roi-offline-qr-wrapper__caption">
							<?php echo esc_html( $eea_url ); ?>
						</p>
					</div>
				</section>

				<section class="roi-offline-card roi-offline-card--pairing" aria-labelledby="roi-offline-pairing-heading">
					<h2 id="roi-offline-pairing-heading" class="roi-offline-card__title">
						<?php esc_html_e( 'Générateur de code d\'appairage Club', 'roi' ); ?>
					</h2>
					<p class="roi-offline-card__desc">
						<?php esc_html_e( 'Générez un code à usage unique valable 15 minutes pour appairer un poste du club sans saisir de mot de passe administrateur.', 'roi' ); ?>
					</p>

					<?php if ( null !== $last_code && ! empty( $last_code['code'] ) ) : ?>
						<div class="roi-offline-code-box" role="status">
							<span class="roi-offline-code-box__label"><?php esc_html_e( 'Code à saisir sur le poste :', 'roi' ); ?></span>
							<strong class="roi-offline-code-box__value"><?php echo esc_html( (string) $last_code['code'] ); ?></strong>
							<?php if ( ! empty( $last_code['suggested_name'] ) ) : ?>
								<span class="roi-offline-code-box__meta">
									<?php
									printf(
										/* translators: %s: suggested device name */
										esc_html__( 'Poste suggéré : %s', 'roi' ),
										esc_html( (string) $last_code['suggested_name'] )
									);
									?>
								</span>
							<?php endif; ?>
							<span class="roi-offline-code-box__meta">
								<?php
								printf(
									/* translators: %s: expiration timestamp */
									esc_html__( 'Expire à (UTC) : %s', 'roi' ),
									esc_html( (string) ( $last_code['expires_at'] ?? '' ) )
								);
								?>
							</span>
						</div>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( $page_action ); ?>" class="roi-offline-form">
						<?php wp_nonce_field( 'roi_offline_generate_code' ); ?>
						<input type="hidden" name="roi_offline_action" value="generate_pairing_code" />
						<p class="roi-offline-form__field">
							<label for="roi-suggested-device-name" class="roi-offline-form__label">
								<?php esc_html_e( 'Nom suggéré du poste (optionnel)', 'roi' ); ?>
							</label>
							<input
								id="roi-suggested-device-name"
								name="suggested_name"
								type="text"
								maxlength="120"
								class="regular-text"
								placeholder="<?php echo esc_attr__( 'Ex : PC Salle 2', 'roi' ); ?>"
							/>
						</p>
						<p>
							<button type="submit" class="button button-primary">
								<?php esc_html_e( 'Générer un code (15 min)', 'roi' ); ?>
							</button>
						</p>
					</form>
				</section>

				<section class="roi-offline-card roi-offline-card--maintenance" aria-labelledby="roi-offline-maintenance-heading">
					<h2 id="roi-offline-maintenance-heading" class="roi-offline-card__title">
						<?php esc_html_e( 'Maintenance & Version minimale EEA', 'roi' ); ?>
					</h2>

					<form method="post" action="<?php echo esc_url( $page_action ); ?>" class="roi-offline-form">
						<?php wp_nonce_field( 'roi_offline_save_min_version' ); ?>
						<input type="hidden" name="roi_offline_action" value="save_min_version" />
						<p class="roi-offline-form__field">
							<label for="roi-min-eea-version" class="roi-offline-form__label">
								<?php esc_html_e( 'Version minimale requise de EEA', 'roi' ); ?>
							</label>
							<input
								id="roi-min-eea-version"
								name="min_required_eea_version"
								type="text"
								maxlength="32"
								class="regular-text"
								value="<?php echo esc_attr( $min_version ); ?>"
							/>
						</p>
						<p>
							<button type="submit" class="button button-secondary">
								<?php esc_html_e( 'Enregistrer la version minimale', 'roi' ); ?>
							</button>
						</p>
					</form>

					<hr class="roi-offline-card__sep" />

					<p class="roi-offline-card__desc">
						<?php
						printf(
							/* translators: 1: catalog version, 2: catalog epoch */
							esc_html__( 'Catalogue actuel : %1$s (époque %2$d). En cas d\'incohérence de base détectée, forcez une resynchronisation complète au prochain manifeste.', 'roi' ),
							esc_html( $catalog_meta['catalog_version'] ),
							(int) $catalog_meta['catalog_epoch']
						);
						?>
					</p>

					<form
						method="post"
						action="<?php echo esc_url( $page_action ); ?>"
						data-confirm-message="<?php echo esc_attr__( 'Confirmer le forçage d\'une resynchronisation complète du catalogue sur tous les appareils hors-ligne ?', 'roi' ); ?>"
					>
						<?php wp_nonce_field( 'roi_offline_force_catalog_reset' ); ?>
						<input type="hidden" name="roi_offline_action" value="force_catalog_reset" />
						<button type="submit" class="button button-secondary roi-offline-btn-danger">
							<?php esc_html_e( 'Forcer la resynchronisation complète du catalogue', 'roi' ); ?>
						</button>
					</form>
				</section>
			</div>

			<section class="roi-offline-card roi-offline-card--devices" aria-labelledby="roi-offline-devices-heading">
				<h2 id="roi-offline-devices-heading" class="roi-offline-card__title">
					<?php esc_html_e( 'Appareils enregistrés', 'roi' ); ?>
				</h2>

				<?php if ( empty( $devices ) ) : ?>
					<p><?php esc_html_e( 'Aucun appareil hors-ligne enregistré pour le moment.', 'roi' ); ?></p>
				<?php else : ?>
					<div class="roi-offline-table-wrap">
						<table class="wp-list-table widefat fixed striped roi-offline-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Nom', 'roi' ); ?></th>
									<th><?php esc_html_e( 'Mode', 'roi' ); ?></th>
									<th><?php esc_html_e( 'Activé par', 'roi' ); ?></th>
									<th><?php esc_html_e( 'Dernière synchro', 'roi' ); ?></th>
									<th><?php esc_html_e( 'Version catalogue', 'roi' ); ?></th>
									<th><?php esc_html_e( 'Statut', 'roi' ); ?></th>
									<th><?php esc_html_e( 'Action', 'roi' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $devices as $device ) : ?>
									<?php
									$status       = (string) $device['status'];
									$badge_class  = 'roi-offline-badge--' . sanitize_html_class( $status );
									$activator    = get_userdata( (int) $device['activated_by_user_id'] );
									$activator_lb = $activator instanceof WP_User
										? $activator->display_name
										: '#' . (int) $device['activated_by_user_id'];
									?>
									<tr>
										<td>
											<strong><?php echo esc_html( (string) $device['device_name'] ); ?></strong>
											<div class="roi-offline-table__uuid"><?php echo esc_html( (string) $device['device_uuid'] ); ?></div>
										</td>
										<td>
											<?php echo 'club' === $device['mode'] ? esc_html__( 'Club', 'roi' ) : esc_html__( 'Individuel', 'roi' ); ?>
										</td>
										<td><?php echo esc_html( $activator_lb ); ?></td>
										<td>
											<?php echo ! empty( $device['last_sync_at'] ) ? esc_html( (string) $device['last_sync_at'] ) : '—'; ?>
										</td>
										<td>
											<code><?php echo ! empty( $device['last_catalog_version'] ) ? esc_html( (string) $device['last_catalog_version'] ) : '—'; ?></code>
										</td>
										<td>
											<span class="roi-offline-badge <?php echo esc_attr( $badge_class ); ?>">
												<?php echo esc_html( $this->format_status_label( $status ) ); ?>
											</span>
										</td>
										<td>
											<?php if ( 'revoked' !== $status ) : ?>
												<form method="post" action="<?php echo esc_url( $page_action ); ?>" class="roi-offline-revoke-form">
													<?php wp_nonce_field( 'roi_offline_revoke_device' ); ?>
													<input type="hidden" name="roi_offline_action" value="revoke_device" />
													<input type="hidden" name="device_uuid" value="<?php echo esc_attr( (string) $device['device_uuid'] ); ?>" />
													<label class="roi-offline-revoke-form__flush">
														<input type="checkbox" name="allow_final_flush" value="1" />
														<span><?php esc_html_e( 'Autoriser un dernier envoi avant verrouillage', 'roi' ); ?></span>
													</label>
													<button type="submit" class="button button-small roi-offline-btn-danger">
														<?php esc_html_e( 'Révoquer', 'roi' ); ?>
													</button>
												</form>
											<?php else : ?>
												<span class="roi-offline-table__muted">
													<?php
													if ( ! empty( $device['revoked_at'] ) ) {
														/* translators: %s: revocation timestamp */
														echo esc_html( sprintf( __( 'Révoqué (%s)', 'roi' ), (string) $device['revoked_at'] ) );
													} else {
														esc_html_e( 'Révoqué', 'roi' );
													}
													?>
												</span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	/**
	 * Loads registered devices for the admin table (never selects token_hash).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function fetch_devices_for_table(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'roi_offline_devices';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, device_uuid, mode, device_name, activated_by_user_id, status, allow_final_flush, last_catalog_version, last_sync_at, revoked_at, created_at
				FROM %i ORDER BY created_at DESC LIMIT 200',
				$table
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Formats a device status slug for display.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	private function format_status_label( string $status ): string {
		return match ( $status ) {
			'active'  => __( 'Actif', 'roi' ),
			'revoked' => __( 'Révoqué', 'roi' ),
			'expired' => __( 'Expiré', 'roi' ),
			default   => $status,
		};
	}

	/**
	 * Stores a transient admin notice scoped to the current user.
	 *
	 * @param string $message Notice text.
	 * @param string $type    Notice type ('success' or 'error').
	 * @return void
	 */
	private function add_notice( string $message, string $type = 'success' ): void {
		$key     = 'roi_offline_notices_' . get_current_user_id();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) ) {
			$notices = array();
		}
		$notices[] = array(
			'message' => $message,
			'type'    => $type,
		);
		set_transient( $key, $notices, 60 );
	}

	/**
	 * Retrieves and deletes transient admin notices for the current user.
	 *
	 * @return list<array{message: string, type: string}>
	 */
	private function consume_notices(): array {
		$key     = 'roi_offline_notices_' . get_current_user_id();
		$notices = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $notices ) ) {
			return array();
		}

		$out = array();
		foreach ( $notices as $item ) {
			if ( is_array( $item ) && isset( $item['message'], $item['type'] ) ) {
				$out[] = array(
					'message' => (string) $item['message'],
					'type'    => (string) $item['type'],
				);
			}
		}

		return $out;
	}
}
