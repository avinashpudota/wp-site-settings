<?php
/**
 * Move to Live readiness checklist rendered as a WordPress dashboard widget
 * and inside the Site Settings overview homepage.
 *
 * @package Site_Settings_By_Avinash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Avinash_Live_Checklist {
	const WIDGET_ID         = 'avinash_move_to_live_widget';
	const REVISION_THRESHOLD = 10;

	/** @var callable */
	private $smtp_ready;

	/** @var callable|null */
	private $db_metrics;

	/** @var callable|null */
	private $smtp_meta;

	/** @var callable|null */
	private $static_enabled;

	/** @var string */
	private $version;

	/** @var string */
	private $asset_url;

	/**
	 * @param callable $smtp_ready Callback returning whether SMTP configuration is ready.
	 * @param array    $config     Optional callbacks and metadata: db_metrics, smtp_meta, static_enabled, version, asset_url.
	 */
	public function __construct( callable $smtp_ready, array $config = array() ) {
		$this->smtp_ready     = $smtp_ready;
		$this->db_metrics     = isset( $config['db_metrics'] ) && is_callable( $config['db_metrics'] ) ? $config['db_metrics'] : null;
		$this->smtp_meta      = isset( $config['smtp_meta'] ) && is_callable( $config['smtp_meta'] ) ? $config['smtp_meta'] : null;
		$this->static_enabled = isset( $config['static_enabled'] ) && is_callable( $config['static_enabled'] ) ? $config['static_enabled'] : null;
		$this->version        = isset( $config['version'] ) ? (string) $config['version'] : '2.0.0';
		$this->asset_url      = isset( $config['asset_url'] ) ? (string) $config['asset_url'] : '';

		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_dashboard_assets' ) );
	}

	/**
	 * Whether the current user and admin context should see the site-level widget.
	 */
	public function can_display(): bool {
		return current_user_can( 'manage_options' ) && ! is_network_admin() && ! is_user_admin();
	}

	/**
	 * Automatically registers the Move to Live widget on the WordPress admin dashboard.
	 */
	public function register_dashboard_widget(): void {
		if ( ! $this->can_display() ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Move to Live Checklist', 'site-settings-by-avinash' ),
			array( $this, 'render' )
		);

		$this->prioritize_dashboard_widget();
	}

	/**
	 * Moves the widget to the top of the dashboard's primary column when possible.
	 */
	private function prioritize_dashboard_widget(): void {
		global $wp_meta_boxes;

		if ( empty( $wp_meta_boxes['dashboard']['normal']['core'][ self::WIDGET_ID ] ) ) {
			return;
		}

		$widget = $wp_meta_boxes['dashboard']['normal']['core'][ self::WIDGET_ID ];
		unset( $wp_meta_boxes['dashboard']['normal']['core'][ self::WIDGET_ID ] );

		if ( ! isset( $wp_meta_boxes['dashboard']['normal']['high'] ) || ! is_array( $wp_meta_boxes['dashboard']['normal']['high'] ) ) {
			$wp_meta_boxes['dashboard']['normal']['high'] = array();
		}

		$wp_meta_boxes['dashboard']['normal']['high'] = array_merge(
			array( self::WIDGET_ID => $widget ),
			$wp_meta_boxes['dashboard']['normal']['high']
		);
	}

	/**
	 * Loads lightweight widget CSS strictly on the main WP Dashboard screen.
	 */
	public function enqueue_dashboard_assets( string $hook_suffix ): void {
		if ( 'index.php' !== $hook_suffix || ! $this->can_display() || '' === $this->asset_url ) {
			return;
		}

		wp_enqueue_style(
			'avinash-live-checklist-dashboard',
			$this->asset_url,
			array(),
			$this->version
		);
	}

	/**
	 * Collects current readiness data without exposing credentials.
	 */
	public function get_status_data(): array {
		$smtp_ready = (bool) call_user_func( $this->smtp_ready );
		$smtp_meta  = $this->smtp_meta ? (array) call_user_func( $this->smtp_meta ) : array();
		$db_metrics = $this->db_metrics ? (array) call_user_func( $this->db_metrics ) : $this->query_db_metrics();

		$revision_count = array_key_exists( 'revision_count', $db_metrics ) ? $db_metrics['revision_count'] : null;
		$db_error       = ! empty( $db_metrics['error'] ) || null === $revision_count;
		$db_optimized   = ! $db_error && (int) $revision_count <= self::REVISION_THRESHOLD;
		$db_size        = isset( $db_metrics['db_size'] ) && '' !== (string) $db_metrics['db_size']
			? (string) $db_metrics['db_size']
			: __( 'Unavailable', 'site-settings-by-avinash' );

		$ready_count = ( $smtp_ready ? 1 : 0 ) + ( $db_optimized ? 1 : 0 );
		$total_count = 2;

		$static_enabled = $this->static_enabled ? (bool) call_user_func( $this->static_enabled ) : false;

		$encryption = isset( $smtp_meta['encryption'] ) ? strtoupper( (string) $smtp_meta['encryption'] ) : '';
		$port       = isset( $smtp_meta['port'] ) ? (int) $smtp_meta['port'] : 0;

		return array(
			'smtp_ready'       => $smtp_ready,
			'smtp_encryption'  => $encryption,
			'smtp_port'        => $port,
			'revision_count'   => $db_error ? null : (int) $revision_count,
			'db_optimized'     => $db_optimized,
			'db_size'          => $db_size,
			'db_error'         => $db_error,
			'ready_count'      => $ready_count,
			'total_count'      => $total_count,
			'progress_percent' => (int) round( ( $ready_count / $total_count ) * 100 ),
			'all_ready'        => $ready_count === $total_count,
			'static_enabled'   => $static_enabled,
		);
	}

	/**
	 * Fallback database metrics query when no optimizer callback is injected.
	 */
	private function query_db_metrics(): array {
		global $wpdb;

		$raw_count      = $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
		$has_error      = ! empty( $wpdb->last_error ) || null === $raw_count || false === $raw_count;
		$revision_count = $has_error ? null : max( 0, (int) $raw_count );

		if ( is_multisite() && ! current_user_can( 'manage_network_options' ) ) {
			$db_size = __( 'Network admin only', 'site-settings-by-avinash' );
		} else {
			$bytes = (float) $wpdb->get_var( 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = DATABASE()' );
			if ( ! empty( $wpdb->last_error ) || $bytes <= 0 ) {
				$db_size = __( 'Unavailable', 'site-settings-by-avinash' );
			} else {
				$db_size = size_format( $bytes, 1 );
			}
		}

		return array(
			'revision_count' => $revision_count,
			'db_size'        => $db_size,
			'error'          => $has_error,
		);
	}

	/**
	 * Dashboard widget callback.
	 */
	public function render(): void {
		if ( ! $this->can_display() ) {
			return;
		}

		$this->render_widget( false );
	}

	/**
	 * Renders the Move to Live readiness card.
	 *
	 * @param bool       $embedded True when rendered inside Site Settings Overview page.
	 * @param array|null $status   Optional precomputed data from get_status_data().
	 */
	public function render_widget( bool $embedded = false, ?array $status = null ): void {
		if ( ! $this->can_display() ) {
			return;
		}

		$data = null !== $status ? $status : $this->get_status_data();

		$smtp_url     = admin_url( 'admin.php?page=avinash-site-settings&tab=smtp' );
		$db_url       = admin_url( 'admin.php?page=avinash-site-settings&tab=database' );
		$static_url   = admin_url( 'admin.php?page=avinash-site-settings&tab=static' );
		$settings_url = admin_url( 'admin.php?page=avinash-site-settings' );

		$revisions_label = null === $data['revision_count']
			? __( 'Unavailable', 'site-settings-by-avinash' )
			: number_format_i18n( (int) $data['revision_count'] );

		if ( $data['smtp_ready'] ) {
			if ( '' !== $data['smtp_encryption'] && $data['smtp_port'] > 0 ) {
				$smtp_detail = sprintf(
					/* translators: 1: Encryption type, 2: SMTP port. */
					__( 'Authenticated mail ready via %1$s (port %2$d).', 'site-settings-by-avinash' ),
					$data['smtp_encryption'],
					$data['smtp_port']
				);
			} else {
				$smtp_detail = __( 'Authenticated outgoing mail is configured and ready.', 'site-settings-by-avinash' );
			}
		} else {
			$smtp_detail = __( 'Complete your SMTP host, credentials, and sender details to deliver mail reliably.', 'site-settings-by-avinash' );
		}

		if ( $data['db_optimized'] ) {
			$db_detail = sprintf(
				/* translators: %d: Revision threshold. */
				__( 'Within healthy limit (%d or fewer revisions).', 'site-settings-by-avinash' ),
				self::REVISION_THRESHOLD
			);
		} elseif ( $data['db_error'] ) {
			$db_detail = __( 'Could not verify post revision count. Check database access.', 'site-settings-by-avinash' );
		} else {
			$db_detail = sprintf(
				/* translators: %d: Revision threshold. */
				__( 'More than %d revisions found. Clean revisions to optimize posts & postmeta.', 'site-settings-by-avinash' ),
				self::REVISION_THRESHOLD
			);
		}

		$root_class = 'avinash-live-widget' . ( $embedded ? ' avinash-live-widget--embedded' : '' );
		?>
		<div class="<?php echo esc_attr( $root_class ); ?>" id="avinash-live-checklist">
			<div class="avinash-live-widget__hero">
				<div class="avinash-live-widget__hero-copy">
					<span class="avinash-live-widget__eyebrow"><?php esc_html_e( 'Launch Readiness', 'site-settings-by-avinash' ); ?></span>
					<h3 class="avinash-live-widget__title">
						<?php echo esc_html( $data['all_ready'] ? __( 'Site is Ready to Go Live', 'site-settings-by-avinash' ) : __( 'Action Needed Before Launch', 'site-settings-by-avinash' ) ); ?>
					</h3>
				</div>
				<span class="avinash-live-pill <?php echo esc_attr( $data['all_ready'] ? 'is-ok' : 'is-warn' ); ?>">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: Ready items, 2: Total items. */
							__( '%1$d/%2$d Ready', 'site-settings-by-avinash' ),
							(int) $data['ready_count'],
							(int) $data['total_count']
						)
					);
					?>
				</span>
			</div>

			<div class="avinash-live-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $data['progress_percent'] ); ?>">
				<span class="avinash-live-progress__bar <?php echo esc_attr( $data['all_ready'] ? 'is-ok' : 'is-warn' ); ?>" style="width: <?php echo esc_attr( (string) $data['progress_percent'] ); ?>%;"></span>
			</div>

			<div class="avinash-live-items">
				<div class="avinash-live-item <?php echo esc_attr( $data['smtp_ready'] ? 'is-ok' : 'is-warn' ); ?>">
					<div class="avinash-live-item__icon" aria-hidden="true">
						<span class="dashicons dashicons-email-alt2"></span>
					</div>
					<div class="avinash-live-item__body">
						<div class="avinash-live-item__head">
							<strong><?php esc_html_e( 'SMTP Configuration', 'site-settings-by-avinash' ); ?></strong>
							<span class="avinash-live-badge <?php echo esc_attr( $data['smtp_ready'] ? 'is-ok' : 'is-warn' ); ?>">
								<span class="avinash-live-dot" aria-hidden="true"></span>
								<span><?php echo esc_html( $data['smtp_ready'] ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Inactive', 'site-settings-by-avinash' ) ); ?></span>
							</span>
						</div>
						<p class="avinash-live-item__desc"><?php echo esc_html( $smtp_detail ); ?></p>
						<div class="avinash-live-item__actions">
							<a class="avinash-live-btn" href="<?php echo esc_url( $smtp_url ); ?>">
								<?php echo esc_html( $data['smtp_ready'] ? __( 'Manage SMTP', 'site-settings-by-avinash' ) : __( 'Configure SMTP', 'site-settings-by-avinash' ) ); ?>
								<span aria-hidden="true">&rarr;</span>
							</a>
						</div>
					</div>
				</div>

				<div class="avinash-live-item <?php echo esc_attr( $data['db_optimized'] ? 'is-ok' : 'is-warn' ); ?>">
					<div class="avinash-live-item__icon" aria-hidden="true">
						<span class="dashicons dashicons-database"></span>
					</div>
					<div class="avinash-live-item__body">
						<div class="avinash-live-item__head">
							<strong><?php esc_html_e( 'Database Status', 'site-settings-by-avinash' ); ?></strong>
							<span class="avinash-live-badge <?php echo esc_attr( $data['db_optimized'] ? 'is-ok' : 'is-warn' ); ?>">
								<span class="avinash-live-dot" aria-hidden="true"></span>
								<span><?php echo esc_html( $data['db_optimized'] ? __( 'Optimized', 'site-settings-by-avinash' ) : __( 'Not Optimized', 'site-settings-by-avinash' ) ); ?></span>
							</span>
						</div>
						<p class="avinash-live-item__desc"><?php echo esc_html( $db_detail ); ?></p>
						<div class="avinash-live-stats">
							<div class="avinash-live-stat <?php echo esc_attr( $data['db_optimized'] ? '' : 'is-warn' ); ?>">
								<span class="avinash-live-stat__label"><?php esc_html_e( 'Revisions', 'site-settings-by-avinash' ); ?></span>
								<strong class="avinash-live-stat__value"><?php echo esc_html( $revisions_label ); ?></strong>
							</div>
							<div class="avinash-live-stat">
								<span class="avinash-live-stat__label"><?php esc_html_e( 'Database Size', 'site-settings-by-avinash' ); ?></span>
								<strong class="avinash-live-stat__value"><?php echo esc_html( $data['db_size'] ); ?></strong>
							</div>
						</div>
						<div class="avinash-live-item__actions">
							<a class="avinash-live-btn" href="<?php echo esc_url( $db_url ); ?>">
								<?php echo esc_html( $data['db_optimized'] ? __( 'View Database', 'site-settings-by-avinash' ) : __( 'Clean & Optimize DB', 'site-settings-by-avinash' ) ); ?>
								<span aria-hidden="true">&rarr;</span>
							</a>
						</div>
					</div>
				</div>
			</div>

			<div class="avinash-live-widget__footer">
				<a class="avinash-live-meta" href="<?php echo esc_url( $static_url ); ?>">
					<span class="avinash-live-dot <?php echo esc_attr( $data['static_enabled'] ? 'is-ok' : 'is-muted' ); ?>" aria-hidden="true"></span>
					<span>
						<?php
						echo esc_html(
							$data['static_enabled']
								? __( 'Static Cache: Enabled', 'site-settings-by-avinash' )
								: __( 'Static Cache: Disabled', 'site-settings-by-avinash' )
						);
						?>
					</span>
				</a>
				<?php if ( ! $embedded ) : ?>
					<a class="avinash-live-footer-link" href="<?php echo esc_url( $settings_url ); ?>">
						<?php esc_html_e( 'Open Site Settings', 'site-settings-by-avinash' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
