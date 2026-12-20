<?php
/**
 * Plugin Name: Site Settings
 * Description: All-in-one lightweight WordPress utility for SMTP, header/footer scripts, custom PHP snippets, static HTML caching, database optimization, and launch readiness.
 * Version: 2.2.0
 * Author: Avinash
 * Update URI: https://github.com/avinashpudota/wp-site-settings
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: site-settings-by-avinash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-avinash-static-site-cache.php';
require_once __DIR__ . '/includes/class-avinash-static-site-rewrites.php';
require_once __DIR__ . '/includes/class-avinash-static-site-generator.php';
require_once __DIR__ . '/includes/class-avinash-static-site-module.php';
require_once __DIR__ . '/includes/class-avinash-db-optimizer.php';
require_once __DIR__ . '/includes/class-avinash-live-checklist.php';

final class Avinash_Site_Settings {
	private const VERSION                     = '2.2.0';
	private const OPTION_NAME                 = 'avinash_site_settings_options';
	private const NOTICE_TRANSIENT            = 'avinash_site_settings_notice';
	private const TEST_EMAIL_NOTICE_TRANSIENT = 'avinash_site_settings_test_email_notice';
	private const PHP_ERROR_TRANSIENT         = 'avinash_site_settings_php_error';
	private const UPDATE_TRANSIENT            = 'avinash_site_settings_github_update';
	private const PAGE_SLUG                   = 'avinash-site-settings';
	private const NONCE_ACTION                = 'avinash_site_settings_action';
	private const NONCE_NAME                  = 'avinash_site_settings_nonce';
	private const GITHUB_OWNER                = 'avinashpudota';
	private const GITHUB_REPO                 = 'wp-site-settings';
	private const GITHUB_BRANCH               = 'master';
	private const REQUIRES_WP                 = '6.0';
	private const REQUIRES_PHP                = '7.4';
	private const SMTP_TIMEOUT_SECONDS        = 15;

	private static $instance = null;

	/** @var Avinash_Static_Site_Module */
	private $static_site;

	/** @var Avinash_DB_Optimizer */
	private $db;

	/** @var Avinash_Live_Checklist */
	private $checklist;

	/** @var array|null */
	private $defaults_cache = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->static_site = Avinash_Static_Site_Module::instance();
		$this->db          = new Avinash_DB_Optimizer();
		$this->checklist   = new Avinash_Live_Checklist(
			array( $this, 'is_smtp_ready' ),
			array(
				'db_metrics'     => array( $this->db, 'get_metrics' ),
				'smtp_meta'      => array( $this, 'get_smtp_summary' ),
				'static_enabled' => array( $this->static_site, 'is_enabled' ),
				'version'        => self::VERSION,
				'asset_url'      => function_exists( 'plugins_url' ) ? plugins_url( 'assets/dashboard-widget.css', __FILE__ ) : '',
			)
		);

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'phpmailer_init', array( $this, 'configure_phpmailer' ) );
		add_action( 'wp_head', array( $this, 'print_header_scripts' ), 99 );
		add_action( 'wp_footer', array( $this, 'print_footer_scripts' ), 99 );
		add_action( 'plugins_loaded', array( $this, 'load_custom_functions' ), 20 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_plugin_action_links' ) );
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_plugin_update' ) );
		add_filter( 'plugins_api', array( $this, 'get_plugin_update_info' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_github_update_source' ), 10, 4 );
	}

	public function add_plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG ), admin_url( 'admin.php' ) ) ),
			esc_html__( 'Settings', 'site-settings-by-avinash' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}

	public function check_for_plugin_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$plugin_file = plugin_basename( __FILE__ );

		if ( empty( $transient->checked ) || empty( $transient->checked[ $plugin_file ] ) ) {
			return $transient;
		}

		$release = $this->get_github_update_data( $this->should_force_update_check() );

		if ( empty( $release['version'] ) || empty( $release['package'] ) || ! version_compare( $release['version'], self::VERSION, '>' ) ) {
			// WordPress needs a no_update entry to expose its auto-update toggle
			// for plugins hosted outside the WordPress.org directory.
			if ( empty( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
				$transient->no_update = array();
			}
			$transient->no_update[ $plugin_file ] = (object) array(
				'id'          => $this->get_github_repository_url(),
				'slug'        => self::GITHUB_REPO,
				'plugin'      => $plugin_file,
				'new_version' => self::VERSION,
				'url'         => $this->get_github_repository_url(),
				'package'     => '',
			);
			return $transient;
		}

		if ( empty( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}

		unset( $transient->no_update[ $plugin_file ] );
		$transient->response[ $plugin_file ] = (object) array(
			'id'             => $this->get_github_repository_url(),
			'slug'           => self::GITHUB_REPO,
			'plugin'         => $plugin_file,
			'new_version'    => $release['version'],
			'url'            => $release['details_url'],
			'package'        => $release['package'],
			'requires'       => self::REQUIRES_WP,
			'requires_php'   => self::REQUIRES_PHP,
			'tested'         => $release['tested'],
			'last_updated'   => $release['published_at'],
			'upgrade_notice' => $release['name'],
		);

		return $transient;
	}

	public function get_plugin_update_info( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::GITHUB_REPO !== $args->slug ) {
			return $result;
		}

		$release = $this->get_github_update_data( $this->should_force_update_check() );

		if ( empty( $release['version'] ) ) {
			return $result;
		}

		return (object) array(
			'name'          => __( 'Site Settings', 'site-settings-by-avinash' ),
			'slug'          => self::GITHUB_REPO,
			'version'       => $release['version'],
			'author'        => '<a href="https://github.com/' . esc_attr( self::GITHUB_OWNER ) . '">Avinash</a>',
			'homepage'      => $this->get_github_repository_url(),
			'download_link' => $release['package'],
			'requires'      => self::REQUIRES_WP,
			'requires_php'  => self::REQUIRES_PHP,
			'tested'        => $release['tested'],
			'last_updated'  => $release['published_at'],
			'sections'      => array(
				'description' => __( 'All-in-one lightweight WordPress utility for SMTP, header/footer scripts, custom PHP snippets, static HTML caching, database optimization, and launch readiness.', 'site-settings-by-avinash' ),
				'changelog'   => wp_kses_post( wpautop( $release['body'] ) ),
			),
		);
	}

	public function normalize_github_update_source( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( empty( $hook_extra['plugin'] ) || plugin_basename( __FILE__ ) !== $hook_extra['plugin'] ) {
			return $source;
		}

		global $wp_filesystem;

		if ( empty( $wp_filesystem ) || ! $wp_filesystem->is_dir( $source ) ) {
			return $source;
		}

		$directory_name = $this->get_installed_plugin_directory_name();
		$new_source     = trailingslashit( $remote_source ) . $directory_name;

		if ( untrailingslashit( $source ) === untrailingslashit( $new_source ) ) {
			return $source;
		}

		if ( $wp_filesystem->exists( $new_source ) ) {
			$wp_filesystem->delete( $new_source, true );
		}

		if ( $wp_filesystem->move( $source, $new_source, true ) ) {
			return trailingslashit( $new_source );
		}

		return $source;
	}

	public function register_menu(): void {
		add_menu_page(
			__( 'Site Settings', 'site-settings-by-avinash' ),
			__( 'Site Settings', 'site-settings-by-avinash' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_admin_page' ),
			'dashicons-admin-generic',
			59
		);
	}

	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'avinash-live-checklist-dashboard',
			plugins_url( 'assets/dashboard-widget.css', __FILE__ ),
			array(),
			self::VERSION
		);

		wp_enqueue_style(
			'avinash-site-settings-admin',
			plugins_url( 'assets/admin.css', __FILE__ ),
			array( 'avinash-live-checklist-dashboard' ),
			self::VERSION
		);

		wp_enqueue_script(
			'avinash-site-settings-admin',
			plugins_url( 'assets/admin.js', __FILE__ ),
			array(),
			self::VERSION,
			true
		);
	}

	public function handle_admin_actions(): void {
		if ( ! is_admin() || empty( $_POST['avinash_site_settings_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage site settings.', 'site-settings-by-avinash' ) );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_NAME );

		$action   = sanitize_key( wp_unslash( $_POST['avinash_site_settings_action'] ) );
		$tab      = isset( $_POST['avinash_site_settings_tab'] ) ? sanitize_key( wp_unslash( $_POST['avinash_site_settings_tab'] ) ) : 'overview';
		$fragment = '';

		switch ( $action ) {
			case 'save':
				$this->save_settings( $tab );
				$this->set_notice( __( 'Settings saved successfully.', 'site-settings-by-avinash' ), 'success' );
				break;
			case 'reset':
				delete_option( self::OPTION_NAME );
				$this->defaults_cache = null;
				$this->set_notice( __( 'Defaults restored. Enter your SMTP password to activate sending.', 'site-settings-by-avinash' ), 'success' );
				$tab = 'smtp';
				break;
			case 'test_email':
				$this->send_test_email();
				$tab      = 'smtp';
				$fragment = '#avinash-test-email-section';
				break;
			case 'optimize_revisions':
				$this->delete_post_revisions();
				$tab = 'database';
				break;
			case 'delete_unapproved_comments':
				$this->delete_unapproved_comments();
				$tab = 'database';
				break;
			case 'delete_expired_transients':
				$this->delete_expired_transients();
				$tab = 'database';
				break;
			case 'optimize_table':
				$this->optimize_database_table();
				$tab = 'database';
				break;
			case 'optimize_all_tables':
				$this->optimize_all_database_tables();
				$tab = 'database';
				break;
			case 'static_regenerate':
				$this->regenerate_static_site();
				$tab = 'static';
				break;
			case 'static_clear_cache':
				$this->clear_static_site_cache();
				$tab = 'static';
				break;
			case 'static_rebuild_rewrites':
				$this->rebuild_static_site_rewrites();
				$tab = 'static';
				break;
		}

		$redirect_url = add_query_arg(
			array(
				'page' => self::PAGE_SLUG,
				'tab'  => $this->normalize_tab( $tab ),
			),
			admin_url( 'admin.php' )
		) . $fragment;

		wp_safe_redirect( $redirect_url );
		exit;
	}

	private function save_settings( string $tab ): void {
		if ( ( 'functions' === $tab && ! current_user_can( 'edit_plugins' ) ) || ( 'scripts' === $tab && ! current_user_can( 'unfiltered_html' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this code.', 'site-settings-by-avinash' ), '', array( 'response' => 403 ) );
		}

		$current = $this->get_options();
		$posted  = isset( $_POST['avinash_site_settings'] ) && is_array( $_POST['avinash_site_settings'] )
			? wp_unslash( $_POST['avinash_site_settings'] )
			: array();

		$options = $current;

		if ( 'smtp' === $tab ) {
			$options['smtp_enabled']    = ! empty( $posted['smtp_enabled'] );
			$options['smtp_host']       = trim( sanitize_text_field( $posted['smtp_host'] ?? $current['smtp_host'] ) );
			$options['smtp_port']       = min( 65535, max( 1, absint( $posted['smtp_port'] ?? $current['smtp_port'] ) ) );
			$options['smtp_encryption'] = $this->normalize_encryption( $posted['smtp_encryption'] ?? $current['smtp_encryption'] );
			$options['smtp_auth']       = true;
			$options['smtp_username']   = trim( sanitize_text_field( $posted['smtp_username'] ?? $current['smtp_username'] ) );
			$options['smtp_password']   = '' !== (string) ( $posted['smtp_password'] ?? '' )
				? (string) $posted['smtp_password']
				: (string) $current['smtp_password'];
			if ( ! empty( $posted['smtp_clear_password'] ) ) {
				$options['smtp_password'] = '';
			}
			$options['smtp_from_email'] = sanitize_email( $posted['smtp_from_email'] ?? $current['smtp_from_email'] );
			$options['smtp_from_name']  = trim( sanitize_text_field( $posted['smtp_from_name'] ?? $current['smtp_from_name'] ) );
			$options['smtp_force_from'] = true;
		}

		if ( 'scripts' === $tab ) {
			$options['header_scripts'] = (string) ( $posted['header_scripts'] ?? '' );
			$options['footer_scripts'] = (string) ( $posted['footer_scripts'] ?? '' );
		}

		if ( 'functions' === $tab ) {
			$options['custom_functions'] = $this->sanitize_custom_functions( $posted['custom_functions'] ?? array() );
		}

		if ( 'static' === $tab ) {
			$this->static_site->update_settings(
				array(
					'enabled'         => ! empty( $posted['static_enabled'] ),
					'generation_mode' => isset( $posted['static_generation_mode'] ) ? sanitize_key( $posted['static_generation_mode'] ) : 'on_demand',
					'cookie_mode'     => isset( $posted['static_cookie_mode'] ) ? sanitize_key( $posted['static_cookie_mode'] ) : 'allow_safe',
					'ignored_cookies' => isset( $posted['static_ignored_cookies'] ) ? (string) $posted['static_ignored_cookies'] : '',
				)
			);
			return;
		}

		update_option( self::OPTION_NAME, $options, false );
	}

	private function send_test_email(): void {
		$to = isset( $_POST['avinash_test_email'] ) ? sanitize_email( wp_unslash( $_POST['avinash_test_email'] ) ) : '';

		if ( ! is_email( $to ) ) {
			$this->set_test_email_notice( __( 'Enter a valid test email address.', 'site-settings-by-avinash' ), 'error', $to );
			return;
		}

		if ( ! $this->is_smtp_ready() ) {
			$this->set_test_email_notice( __( 'Enable SMTP and save all configuration fields, including the password, before sending a test email.', 'site-settings-by-avinash' ), 'error', $to );
			return;
		}

		$mail_error = null;
		$error_hook = static function ( $wp_error ) use ( &$mail_error ): void {
			$mail_error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : '';
		};

		add_action( 'wp_mail_failed', $error_hook );

		try {
			$sent = wp_mail(
				$to,
				__( 'Site Settings SMTP Test', 'site-settings-by-avinash' ),
				sprintf(
					/* translators: %s: Site name. */
					__( "This test email was sent from %s using Site Settings by Avinash.\n\nIf it reached you, SMTP is configured correctly.", 'site-settings-by-avinash' ),
					wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
				)
			);
		} finally {
			remove_action( 'wp_mail_failed', $error_hook );
		}

		if ( $sent ) {
			$this->set_test_email_notice( __( 'Test email sent successfully.', 'site-settings-by-avinash' ), 'success', $to );
			return;
		}

		$message = $mail_error ? $mail_error : __( 'WordPress could not send the test email. Check the SMTP details and password.', 'site-settings-by-avinash' );
		$this->set_test_email_notice( $message, 'error', $to );
	}

	private function delete_post_revisions(): void {
		$result = $this->db->delete_post_revisions();
		$this->set_notice( $result['message'], $result['type'] );
	}

	private function delete_unapproved_comments(): void {
		$result = $this->db->delete_unapproved_comments();
		$this->set_notice( $result['message'], $result['type'] );
	}

	private function delete_expired_transients(): void {
		$result = $this->db->delete_expired_transients();
		$this->set_notice( $result['message'], $result['type'] );
	}

	private function optimize_database_table(): void {
		if ( ! $this->db->can_manage_shared_tables() ) {
			wp_die( esc_html__( 'Only network administrators can optimize shared database tables.', 'site-settings-by-avinash' ), '', array( 'response' => 403 ) );
		}

		$table_name = isset( $_POST['avinash_table_name'] ) ? sanitize_text_field( wp_unslash( $_POST['avinash_table_name'] ) ) : '';
		$result     = $this->db->optimize_table( $table_name );

		$this->set_notice( $result['message'], ! empty( $result['success'] ) ? 'success' : 'error' );
	}

	private function optimize_all_database_tables(): void {
		if ( ! $this->db->can_manage_shared_tables() ) {
			wp_die( esc_html__( 'Only network administrators can optimize shared database tables.', 'site-settings-by-avinash' ), '', array( 'response' => 403 ) );
		}

		$result = $this->db->optimize_all_tables();
		$this->set_notice( $result['message'], $result['type'] );
	}

	private function get_database_tables(): array {
		return $this->db->get_database_tables();
	}

	private function regenerate_static_site(): void {
		if ( $this->static_site->is_enabled() ) {
			$rewrite_result = $this->static_site->rewrites->install();
			if ( is_wp_error( $rewrite_result ) ) {
				$this->set_notice( $rewrite_result->get_error_message(), 'error' );
				return;
			}
		}

		$results = $this->static_site->generator->regenerate_all();

		$message = sprintf(
			/* translators: 1: Successful pages, 2: Total pages, 3: Failed pages. */
			__( 'Regenerated %1$d of %2$d static page(s). Failed: %3$d.', 'site-settings-by-avinash' ),
			(int) $results['success'],
			(int) $results['total'],
			(int) $results['failed']
		);

		if ( ! empty( $results['errors'] ) ) {
			$message .= ' ' . implode( ' | ', array_slice( $results['errors'], 0, 3 ) );
		}

		$this->set_notice( $message, empty( $results['failed'] ) ? 'success' : 'error' );
	}

	private function clear_static_site_cache(): void {
		$this->static_site->cache->clear();
		$this->set_notice( __( 'Static cache cleared.', 'site-settings-by-avinash' ), 'success' );
	}

	private function rebuild_static_site_rewrites(): void {
		$result = $this->static_site->is_enabled()
			? $this->static_site->rewrites->install()
			: $this->static_site->rewrites->remove();

		if ( is_wp_error( $result ) ) {
			$this->set_notice( $result->get_error_message(), 'error' );
			return;
		}

		$this->set_notice( __( 'Static cache rewrite rules rebuilt.', 'site-settings-by-avinash' ), 'success' );
	}

	public function is_smtp_ready( ?array $options = null ): bool {
		$options = null !== $options ? $options : $this->get_options();
		foreach ( array( 'smtp_host', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name' ) as $field ) {
			if ( ! isset( $options[ $field ] ) || ! is_string( $options[ $field ] ) || '' === trim( $options[ $field ] ) ) {
				return false;
			}
		}

		return ! empty( $options['smtp_enabled'] )
			&& false !== filter_var( $options['smtp_port'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 65535 ) ) )
			&& in_array( $options['smtp_encryption'], array( 'tls', 'ssl', 'none' ), true )
			&& (bool) is_email( $options['smtp_from_email'] );
	}

	/**
	 * Non-sensitive SMTP metadata for status badges and the dashboard widget.
	 *
	 * @return array{encryption:string,port:int}
	 */
	public function get_smtp_summary(): array {
		$options = $this->get_options();

		return array(
			'encryption' => (string) $options['smtp_encryption'],
			'port'       => (int) $options['smtp_port'],
		);
	}

	public function configure_phpmailer( $phpmailer ): void {
		$options = $this->get_options();
		if ( ! $this->is_smtp_ready( $options ) ) {
			return;
		}

		$encryption = $this->normalize_encryption( (string) $options['smtp_encryption'] );

		$phpmailer->isSMTP();
		$phpmailer->Host        = trim( (string) $options['smtp_host'] );
		$phpmailer->Port        = (int) $options['smtp_port'];
		$phpmailer->SMTPAuth    = true;
		$phpmailer->Username    = trim( (string) $options['smtp_username'] );
		$phpmailer->Password    = (string) $options['smtp_password'];
		$phpmailer->SMTPSecure  = 'none' === $encryption ? '' : $encryption;
		$phpmailer->SMTPAutoTLS = 'none' !== $encryption;
		$phpmailer->Timeout     = self::SMTP_TIMEOUT_SECONDS;

		$from_email = trim( (string) $options['smtp_from_email'] );
		$from_name  = trim( (string) $options['smtp_from_name'] );
		if ( ! empty( $options['smtp_force_from'] ) && is_email( $from_email ) ) {
			$phpmailer->setFrom( $from_email, $from_name, false );
		}
	}

	public function print_header_scripts(): void {
		$options = $this->get_options();

		if ( '' !== trim( $options['header_scripts'] ) ) {
			echo "\n<!-- Site Settings header scripts -->\n";
			echo $options['header_scripts']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo "\n<!-- /Site Settings header scripts -->\n";
		}
	}

	public function print_footer_scripts(): void {
		$options = $this->get_options();

		if ( '' !== trim( $options['footer_scripts'] ) ) {
			echo "\n<!-- Site Settings footer scripts -->\n";
			echo $options['footer_scripts']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo "\n<!-- /Site Settings footer scripts -->\n";
		}
	}

	public function load_custom_functions(): void {
		// Recovery switch works even if a saved snippet prevents wp-admin loading.
		if ( defined( 'AVINASH_SITE_SETTINGS_DISABLE_CUSTOM_FUNCTIONS' ) && AVINASH_SITE_SETTINGS_DISABLE_CUSTOM_FUNCTIONS ) {
			return;
		}
		$options  = $this->get_options();
		$snippets = $options['custom_functions'];
		$errors   = array();

		foreach ( $snippets as $snippet ) {
			if ( empty( $snippet['enabled'] ) || '' === trim( $snippet['code'] ) ) {
				continue;
			}

			try {
				eval( $this->normalize_php_code( $snippet['code'] ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
			} catch ( Throwable $throwable ) {
				$errors[] = sprintf(
					/* translators: 1: Snippet title, 2: PHP error message. */
					__( '%1$s: %2$s', 'site-settings-by-avinash' ),
					$snippet['title'],
					$throwable->getMessage()
				);
			}
		}

		if ( empty( $errors ) ) {
			delete_transient( self::PHP_ERROR_TRANSIENT );
			return;
		}

		set_transient( self::PHP_ERROR_TRANSIENT, implode( ' | ', $errors ), HOUR_IN_SECONDS );
	}

	public function render_admin_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$options    = $this->get_options();
		$active_tab = $this->normalize_tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview' );
		$notice     = get_transient( self::NOTICE_TRANSIENT );
		$php_error  = get_transient( self::PHP_ERROR_TRANSIENT );

		if ( false !== $notice ) {
			delete_transient( self::NOTICE_TRANSIENT );
		}

		$test_email_notice = null;
		if ( 'smtp' === $active_tab ) {
			$raw_test_notice = get_transient( self::TEST_EMAIL_NOTICE_TRANSIENT );
			if ( is_array( $raw_test_notice ) ) {
				$test_email_notice = $raw_test_notice;
				delete_transient( self::TEST_EMAIL_NOTICE_TRANSIENT );
			}
		}

		$smtp_ready      = $this->is_smtp_ready( $options );
		$static_settings = $this->static_site->get_settings();
		$static_enabled  = ! empty( $static_settings['enabled'] );
		$enabled_fns     = 0;
		foreach ( $options['custom_functions'] as $snippet ) {
			if ( ! empty( $snippet['enabled'] ) && '' !== trim( (string) ( $snippet['code'] ?? '' ) ) ) {
				++$enabled_fns;
			}
		}

		$has_scripts = '' !== trim( $options['header_scripts'] ) || '' !== trim( $options['footer_scripts'] );

		// Fetch database data only on tabs that actually need it.
		$db_tables     = array();
		$db_metrics    = null;
		$comment_count = 0;
		$transients    = array( 'expired' => 0, 'total' => 0 );
		$static_files  = array();
		$static_stats  = array( 'count' => 0, 'size' => 0 );
		$live_status   = null;

		if ( 'database' === $active_tab ) {
			$db_tables     = $this->db->get_database_tables();
			$db_metrics    = $this->db->get_metrics( $db_tables );
			$comment_count = $this->db->get_unapproved_comment_count();
			$transients    = $this->db->get_transient_counts();
		} elseif ( 'overview' === $active_tab ) {
			$live_status  = $this->checklist->get_status_data();
			$static_stats = $this->static_site->cache->get_stats();
		} elseif ( 'static' === $active_tab ) {
			$static_files = $this->static_site->cache->list_files();
			$static_stats = $this->static_site->cache->get_stats( $static_files );
		}

		$can_save = in_array( $active_tab, array( 'smtp', 'scripts', 'functions', 'static' ), true );
		if ( 'scripts' === $active_tab && ! current_user_can( 'unfiltered_html' ) ) {
			$can_save = false;
		}
		if ( 'functions' === $active_tab && ! current_user_can( 'edit_plugins' ) ) {
			$can_save = false;
		}

		$tabs = array(
			'overview'  => array(
				'label'    => __( 'Overview', 'site-settings-by-avinash' ),
				'subtitle' => __( 'Launch readiness checklist and live status across all utilities.', 'site-settings-by-avinash' ),
				'icon'     => 'dashicons-dashboard',
				'badge'    => '',
				'status'   => '',
			),
			'smtp'      => array(
				'label'    => __( 'SMTP Config', 'site-settings-by-avinash' ),
				'subtitle' => __( 'Outgoing mail routing, authentication, and delivery testing.', 'site-settings-by-avinash' ),
				'icon'     => 'dashicons-email-alt2',
				'badge'    => '',
				'status'   => $smtp_ready ? 'ok' : 'warn',
			),
			'scripts'   => array(
				'label'    => __( 'Header & Footer', 'site-settings-by-avinash' ),
				'subtitle' => __( 'Global analytics tags, pixels, verification meta, and scripts.', 'site-settings-by-avinash' ),
				'icon'     => 'dashicons-editor-code',
				'badge'    => '',
				'status'   => $has_scripts ? 'ok' : '',
			),
			'functions' => array(
				'label'    => __( 'Custom Functions', 'site-settings-by-avinash' ),
				'subtitle' => __( 'Modular PHP snippets with isolated enable/disable toggles.', 'site-settings-by-avinash' ),
				'icon'     => 'dashicons-editor-kitchensink',
				'badge'    => $enabled_fns > 0 ? (string) $enabled_fns : '',
				'status'   => '',
			),
			'static'    => array(
				'label'    => __( 'Static Site', 'site-settings-by-avinash' ),
				'subtitle' => __( 'Generate and serve flat HTML directly from cache.', 'site-settings-by-avinash' ),
				'icon'     => 'dashicons-performance',
				'badge'    => '',
				'status'   => $static_enabled ? 'ok' : 'muted',
			),
			'database'  => array(
				'label'    => __( 'DB Optimization', 'site-settings-by-avinash' ),
				'subtitle' => __( 'Clean bloat, auto-optimize posts & postmeta, and inspect tables.', 'site-settings-by-avinash' ),
				'icon'     => 'dashicons-database',
				'badge'    => '',
				'status'   => ( null !== $db_metrics && empty( $db_metrics['error'] ) && (int) $db_metrics['revision_count'] > Avinash_Live_Checklist::REVISION_THRESHOLD ) ? 'warn' : '',
			),
		);

		$current_tab_meta = $tabs[ $active_tab ];
		?>
		<div class="avinash-settings-shell">
			<header class="avinash-topbar">
				<div class="avinash-brand">
					<span class="avinash-brand__mark" aria-hidden="true">
						<span class="dashicons dashicons-admin-generic"></span>
					</span>
					<div>
						<div class="avinash-brand__title">
							<h1><?php esc_html_e( 'Site Settings', 'site-settings-by-avinash' ); ?></h1>
							<span class="avinash-version-pill">v<?php echo esc_html( self::VERSION ); ?></span>
						</div>
						<p><?php echo esc_html( $current_tab_meta['subtitle'] ); ?></p>
					</div>
				</div>
				<div class="avinash-topbar__actions">
					<span class="avinash-unsaved-pill" data-avinash-unsaved hidden>
						<?php esc_html_e( 'Unsaved changes', 'site-settings-by-avinash' ); ?>
					</span>
					<form method="post" data-avinash-confirm="<?php esc_attr_e( 'Restore all settings to defaults? Your saved SMTP password, scripts, and custom functions will be removed.', 'site-settings-by-avinash' ); ?>">
						<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
						<input type="hidden" name="avinash_site_settings_action" value="reset">
						<button class="avinash-button avinash-button--secondary" type="submit">
							<span class="dashicons dashicons-image-rotate"></span>
							<?php esc_html_e( 'Reset Defaults', 'site-settings-by-avinash' ); ?>
						</button>
					</form>
					<?php if ( $can_save ) : ?>
						<button class="avinash-button avinash-button--primary" type="submit" form="avinash-settings-form">
							<span class="dashicons dashicons-saved"></span>
							<?php esc_html_e( 'Save Changes', 'site-settings-by-avinash' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</header>

			<div class="avinash-layout">
				<aside class="avinash-sidebar">
					<nav aria-label="<?php esc_attr_e( 'Site settings sections', 'site-settings-by-avinash' ); ?>">
						<?php foreach ( $tabs as $tab => $tab_data ) : ?>
							<a class="<?php echo esc_attr( $active_tab === $tab ? 'is-active' : '' ); ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => $tab ), admin_url( 'admin.php' ) ) ); ?>">
								<span class="dashicons <?php echo esc_attr( $tab_data['icon'] ); ?>" aria-hidden="true"></span>
								<span class="avinash-sidebar__label"><?php echo esc_html( $tab_data['label'] ); ?></span>
								<?php if ( '' !== $tab_data['badge'] ) : ?>
									<span class="avinash-nav-pill"><?php echo esc_html( $tab_data['badge'] ); ?></span>
								<?php elseif ( '' !== $tab_data['status'] ) : ?>
									<span class="avinash-nav-dot is-<?php echo esc_attr( $tab_data['status'] ); ?>" aria-hidden="true"></span>
								<?php endif; ?>
							</a>
						<?php endforeach; ?>
					</nav>
					<div class="avinash-sidebar__footer">
						<span><?php esc_html_e( 'Site Settings by Avinash', 'site-settings-by-avinash' ); ?></span>
						<a href="<?php echo esc_url( $this->get_github_repository_url() ); ?>" target="_blank" rel="noopener noreferrer">GitHub &nearr;</a>
					</div>
				</aside>

				<main class="avinash-content">
					<?php if ( is_array( $notice ) ) : ?>
						<div class="avinash-notice avinash-notice--<?php echo esc_attr( $notice['type'] ); ?>" role="status">
							<span class="dashicons <?php echo esc_attr( 'error' === $notice['type'] ? 'dashicons-warning' : 'dashicons-yes-alt' ); ?>" aria-hidden="true"></span>
							<span><?php echo esc_html( $notice['message'] ); ?></span>
						</div>
					<?php endif; ?>

					<?php if ( $php_error ) : ?>
						<div class="avinash-notice avinash-notice--error" role="alert">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<span><?php echo esc_html( sprintf( __( 'Custom functions error: %s', 'site-settings-by-avinash' ), $php_error ) ); ?></span>
						</div>
					<?php endif; ?>

					<?php if ( 'overview' === $active_tab ) : ?>
						<?php $this->render_overview_tab( $live_status, $options, $static_settings, $static_stats, $enabled_fns ); ?>
					<?php elseif ( 'database' === $active_tab ) : ?>
						<?php $this->render_database_tab( $db_metrics, $comment_count, $transients, $db_tables ); ?>
					<?php else : ?>
						<form id="avinash-settings-form" method="post" data-avinash-track-dirty>
							<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
							<input type="hidden" name="avinash_site_settings_action" value="save">
							<input type="hidden" name="avinash_site_settings_tab" value="<?php echo esc_attr( $active_tab ); ?>">

							<?php if ( 'smtp' === $active_tab ) : ?>
								<?php $this->render_smtp_tab( $options, $smtp_ready ); ?>
							<?php elseif ( 'scripts' === $active_tab ) : ?>
								<?php $this->render_scripts_tab( $options ); ?>
							<?php elseif ( 'functions' === $active_tab ) : ?>
								<?php $this->render_functions_tab( $options ); ?>
							<?php elseif ( 'static' === $active_tab ) : ?>
								<?php $this->render_static_site_tab( $static_settings, $static_stats ); ?>
							<?php endif; ?>
						</form>

						<?php if ( 'smtp' === $active_tab ) : ?>
							<?php $this->render_test_email_panel( $test_email_notice ); ?>
						<?php endif; ?>

						<?php if ( 'static' === $active_tab ) : ?>
							<?php $this->render_static_site_actions( $static_files ); ?>
						<?php endif; ?>
					<?php endif; ?>
				</main>
			</div>
		</div>
		<?php
	}

	private function render_overview_tab( array $live_status, array $options, array $static_settings, array $static_stats, int $enabled_fns ): void {
		$header_set = '' !== trim( $options['header_scripts'] );
		$footer_set = '' !== trim( $options['footer_scripts'] );
		$total_fns  = count( $options['custom_functions'] );
		$static_on  = ! empty( $static_settings['enabled'] );
		?>
		<div class="avinash-stack">
			<section class="avinash-panel avinash-panel--flush">
				<div class="avinash-panel__header">
					<div>
						<h2><?php esc_html_e( 'Move to Live Checklist', 'site-settings-by-avinash' ); ?></h2>
						<p><?php esc_html_e( 'Automatically shown on your WordPress Dashboard for administrators.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<a class="avinash-button avinash-button--secondary avinash-button--sm" href="<?php echo esc_url( admin_url( 'index.php' ) ); ?>">
						<span class="dashicons dashicons-external"></span>
						<?php esc_html_e( 'View Dashboard', 'site-settings-by-avinash' ); ?>
					</a>
				</div>
				<div class="avinash-panel__pad">
					<?php $this->checklist->render_widget( true, $live_status ); ?>
				</div>
			</section>

			<section class="avinash-overview-grid" aria-label="<?php esc_attr_e( 'Plugin modules', 'site-settings-by-avinash' ); ?>">
				<a class="avinash-module-card" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'smtp' ), admin_url( 'admin.php' ) ) ); ?>">
					<div class="avinash-module-card__top">
						<span class="avinash-module-icon is-blue"><span class="dashicons dashicons-email-alt2"></span></span>
						<span class="avinash-status-badge <?php echo esc_attr( $live_status['smtp_ready'] ? 'is-ok' : 'is-warn' ); ?>">
							<?php echo esc_html( $live_status['smtp_ready'] ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Inactive', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<h3><?php esc_html_e( 'SMTP Config', 'site-settings-by-avinash' ); ?></h3>
					<p><?php esc_html_e( 'Route WordPress & form emails through authenticated SMTP with forced sender details.', 'site-settings-by-avinash' ); ?></p>
					<span class="avinash-module-card__cta"><?php esc_html_e( 'Configure SMTP', 'site-settings-by-avinash' ); ?> &rarr;</span>
				</a>

				<a class="avinash-module-card" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'scripts' ), admin_url( 'admin.php' ) ) ); ?>">
					<div class="avinash-module-card__top">
						<span class="avinash-module-icon is-indigo"><span class="dashicons dashicons-editor-code"></span></span>
						<span class="avinash-status-badge <?php echo esc_attr( ( $header_set || $footer_set ) ? 'is-ok' : 'is-muted' ); ?>">
							<?php echo esc_html( ( $header_set || $footer_set ) ? __( 'Configured', 'site-settings-by-avinash' ) : __( 'Empty', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<h3><?php esc_html_e( 'Header & Footer Scripts', 'site-settings-by-avinash' ); ?></h3>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Header state, 2: Footer state. */
								__( 'Header: %1$s · Footer: %2$s', 'site-settings-by-avinash' ),
								$header_set ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Empty', 'site-settings-by-avinash' ),
								$footer_set ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Empty', 'site-settings-by-avinash' )
							)
						);
						?>
					</p>
					<span class="avinash-module-card__cta"><?php esc_html_e( 'Edit Scripts', 'site-settings-by-avinash' ); ?> &rarr;</span>
				</a>

				<a class="avinash-module-card" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'functions' ), admin_url( 'admin.php' ) ) ); ?>">
					<div class="avinash-module-card__top">
						<span class="avinash-module-icon is-slate"><span class="dashicons dashicons-editor-kitchensink"></span></span>
						<span class="avinash-status-badge <?php echo esc_attr( $enabled_fns > 0 ? 'is-ok' : 'is-muted' ); ?>">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: Active snippet count. */
									__( '%d Active', 'site-settings-by-avinash' ),
									$enabled_fns
								)
							);
							?>
						</span>
					</div>
					<h3><?php esc_html_e( 'Custom Functions', 'site-settings-by-avinash' ); ?></h3>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: Total snippet count. */
								_n( '%d PHP snippet saved with individual toggle controls.', '%d PHP snippets saved with individual toggle controls.', $total_fns, 'site-settings-by-avinash' ),
								$total_fns
							)
						);
						?>
					</p>
					<span class="avinash-module-card__cta"><?php esc_html_e( 'Manage Snippets', 'site-settings-by-avinash' ); ?> &rarr;</span>
				</a>

				<a class="avinash-module-card" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'static' ), admin_url( 'admin.php' ) ) ); ?>">
					<div class="avinash-module-card__top">
						<span class="avinash-module-icon is-emerald"><span class="dashicons dashicons-performance"></span></span>
						<span class="avinash-status-badge <?php echo esc_attr( $static_on ? 'is-ok' : 'is-muted' ); ?>">
							<?php echo esc_html( $static_on ? __( 'Enabled', 'site-settings-by-avinash' ) : __( 'Disabled', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<h3><?php esc_html_e( 'Static Site Cache', 'site-settings-by-avinash' ); ?></h3>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Cached file count, 2: Cache size. */
								__( '%1$d cached page(s) · %2$s on disk.', 'site-settings-by-avinash' ),
								(int) $static_stats['count'],
								size_format( (int) $static_stats['size'], 1 )
							)
						);
						?>
					</p>
					<span class="avinash-module-card__cta"><?php esc_html_e( 'Manage Cache', 'site-settings-by-avinash' ); ?> &rarr;</span>
				</a>

				<a class="avinash-module-card" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => 'database' ), admin_url( 'admin.php' ) ) ); ?>">
					<div class="avinash-module-card__top">
						<span class="avinash-module-icon is-amber"><span class="dashicons dashicons-database"></span></span>
						<span class="avinash-status-badge <?php echo esc_attr( $live_status['db_optimized'] ? 'is-ok' : 'is-warn' ); ?>">
							<?php echo esc_html( $live_status['db_optimized'] ? __( 'Optimized', 'site-settings-by-avinash' ) : __( 'Needs Cleanup', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<h3><?php esc_html_e( 'DB Optimization', 'site-settings-by-avinash' ); ?></h3>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Database size, 2: Revisions count. */
								__( '%1$s total · %2$s revision(s). Auto-optimizes posts & postmeta.', 'site-settings-by-avinash' ),
								(string) $live_status['db_size'],
								null === $live_status['revision_count'] ? __( 'N/A', 'site-settings-by-avinash' ) : number_format_i18n( (int) $live_status['revision_count'] )
							)
						);
						?>
					</p>
					<span class="avinash-module-card__cta"><?php esc_html_e( 'Optimize Database', 'site-settings-by-avinash' ); ?> &rarr;</span>
				</a>
			</section>
		</div>
		<?php
	}

	private function render_smtp_tab( array $options, bool $smtp_ready ): void {
		?>
		<section class="avinash-panel">
			<div class="avinash-panel__header">
				<div>
					<div class="avinash-title-with-badge">
						<h2><?php esc_html_e( 'SMTP Configuration', 'site-settings-by-avinash' ); ?></h2>
						<span class="avinash-status-badge <?php echo esc_attr( $smtp_ready ? 'is-ok' : 'is-warn' ); ?>">
							<span class="avinash-status-dot" aria-hidden="true"></span>
							<?php echo esc_html( $smtp_ready ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Inactive', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<p><?php esc_html_e( 'Configure outgoing WordPress and form emails with forced sender details.', 'site-settings-by-avinash' ); ?></p>
				</div>
				<label class="avinash-switch">
					<input type="checkbox" name="avinash_site_settings[smtp_enabled]" value="1" <?php checked( $options['smtp_enabled'] ); ?>>
					<span></span>
					<strong><?php esc_html_e( 'Enabled', 'site-settings-by-avinash' ); ?></strong>
				</label>
			</div>

			<div class="avinash-panel__body">
				<div class="avinash-field-row">
					<div>
						<label for="avinash-smtp-host"><?php esc_html_e( 'SMTP Host', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Pre-filled from your site domain as mail.domainname.tld.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<input id="avinash-smtp-host" name="avinash_site_settings[smtp_host]" type="text" value="<?php echo esc_attr( $options['smtp_host'] ); ?>" placeholder="smtp.example.com" required>
				</div>

				<div class="avinash-field-row">
					<div>
						<label><?php esc_html_e( 'Encryption', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'TLS (587) is recommended. Selecting None disables automatic STARTTLS.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<div class="avinash-radio-group">
						<label><input type="radio" name="avinash_site_settings[smtp_encryption]" value="tls" <?php checked( $options['smtp_encryption'], 'tls' ); ?>> <?php esc_html_e( 'TLS', 'site-settings-by-avinash' ); ?></label>
						<label><input type="radio" name="avinash_site_settings[smtp_encryption]" value="ssl" <?php checked( $options['smtp_encryption'], 'ssl' ); ?>> <?php esc_html_e( 'SSL', 'site-settings-by-avinash' ); ?></label>
						<label><input type="radio" name="avinash_site_settings[smtp_encryption]" value="none" <?php checked( $options['smtp_encryption'], 'none' ); ?>> <?php esc_html_e( 'None', 'site-settings-by-avinash' ); ?></label>
					</div>
				</div>

				<div class="avinash-field-row">
					<div>
						<label for="avinash-smtp-port"><?php esc_html_e( 'Port', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Use 587 for TLS, 465 for SSL, or your provider value (1–65535).', 'site-settings-by-avinash' ); ?></p>
					</div>
					<input id="avinash-smtp-port" class="avinash-input--short" name="avinash_site_settings[smtp_port]" type="number" min="1" max="65535" value="<?php echo esc_attr( $options['smtp_port'] ); ?>" required>
				</div>

				<div class="avinash-field-row">
					<div>
						<label for="avinash-smtp-username"><?php esc_html_e( 'Email / Username', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Pre-filled as noreply@domainname.tld. Provider usernames like apikey are supported.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<input id="avinash-smtp-username" name="avinash_site_settings[smtp_username]" type="text" value="<?php echo esc_attr( $options['smtp_username'] ); ?>" autocomplete="username" required>
				</div>

				<div class="avinash-field-row">
					<div>
						<label for="avinash-smtp-password"><?php esc_html_e( 'Password', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Leave blank to keep the saved password.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<div class="avinash-password-field">
						<div class="avinash-input-with-button">
							<input id="avinash-smtp-password" name="avinash_site_settings[smtp_password]" type="password" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $options['smtp_password'] ? __( 'Saved password will be kept', 'site-settings-by-avinash' ) : __( 'Enter mailbox password or API key', 'site-settings-by-avinash' ) ); ?>">
							<button class="avinash-input-toggle" type="button" data-avinash-toggle-password="avinash-smtp-password" aria-label="<?php esc_attr_e( 'Toggle password visibility', 'site-settings-by-avinash' ); ?>">
								<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
							</button>
						</div>
						<label class="avinash-inline-check">
							<input type="checkbox" name="avinash_site_settings[smtp_clear_password]" value="1">
							<span><?php esc_html_e( 'Remove saved password', 'site-settings-by-avinash' ); ?></span>
						</label>
					</div>
				</div>

				<div class="avinash-field-row">
					<div>
						<label for="avinash-from-email"><?php esc_html_e( 'From Email', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Forced for all outgoing mail sent through WordPress.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<input id="avinash-from-email" name="avinash_site_settings[smtp_from_email]" type="email" value="<?php echo esc_attr( $options['smtp_from_email'] ); ?>" required>
				</div>

				<div class="avinash-field-row">
					<div>
						<label for="avinash-from-name"><?php esc_html_e( 'From Name', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Shown as the sender name in email clients.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<input id="avinash-from-name" name="avinash_site_settings[smtp_from_name]" type="text" value="<?php echo esc_attr( $options['smtp_from_name'] ); ?>" required>
				</div>

				<div class="avinash-locked-row">
					<span class="dashicons dashicons-lock" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Authentication & timeout hardened', 'site-settings-by-avinash' ); ?></strong>
					<span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: SMTP timeout in seconds. */
								__( 'SMTPAuth and forced sender are always active with a %ds connection timeout.', 'site-settings-by-avinash' ),
								self::SMTP_TIMEOUT_SECONDS
							)
						);
						?>
					</span>
				</div>
			</div>
		</section>
		<?php
	}

	private function render_test_email_panel( ?array $test_email_notice = null ): void {
		$default_email = '';
		if ( is_array( $test_email_notice ) && ! empty( $test_email_notice['recipient'] ) ) {
			$default_email = (string) $test_email_notice['recipient'];
		} else {
			$admin_email   = get_option( 'admin_email', '' );
			$default_email = is_string( $admin_email ) ? $admin_email : '';
		}
		?>
		<section class="avinash-panel avinash-panel--compact" id="avinash-test-email-section">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Send Test Email', 'site-settings-by-avinash' ); ?></h2>
					<p><?php esc_html_e( 'Verify your live SMTP connection after saving your configuration.', 'site-settings-by-avinash' ); ?></p>
				</div>
			</div>
			<div class="avinash-test-body">
				<div class="avinash-test-row">
					<input form="avinash-test-email-form" name="avinash_test_email" type="email" value="<?php echo esc_attr( $default_email ); ?>" placeholder="<?php esc_attr_e( 'recipient@example.com', 'site-settings-by-avinash' ); ?>" required>
					<button form="avinash-test-email-form" class="avinash-button avinash-button--primary" type="submit">
						<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
						<?php esc_html_e( 'Send Test Email', 'site-settings-by-avinash' ); ?>
					</button>
				</div>

				<?php if ( is_array( $test_email_notice ) ) : ?>
					<?php
					$is_success = 'success' === ( $test_email_notice['type'] ?? '' );
					$recipient  = isset( $test_email_notice['recipient'] ) ? (string) $test_email_notice['recipient'] : '';
					$timestamp  = isset( $test_email_notice['timestamp'] ) ? (int) $test_email_notice['timestamp'] : 0;
					?>
					<div id="avinash-test-email-result" class="avinash-test-result avinash-test-result--<?php echo esc_attr( $is_success ? 'success' : 'error' ); ?>" role="status" aria-live="polite">
						<span class="dashicons <?php echo esc_attr( $is_success ? 'dashicons-yes-alt' : 'dashicons-dismiss' ); ?>" aria-hidden="true"></span>
						<div class="avinash-test-result__content">
							<strong><?php echo esc_html( (string) ( $test_email_notice['message'] ?? '' ) ); ?></strong>
							<?php if ( '' !== $recipient || $timestamp > 0 ) : ?>
								<p>
									<?php if ( '' !== $recipient ) : ?>
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: Recipient email address. */
												__( 'Recipient: %s', 'site-settings-by-avinash' ),
												$recipient
											)
										);
										?>
									<?php endif; ?>
									<?php if ( '' !== $recipient && $timestamp > 0 ) : ?>
										&nbsp;&middot;&nbsp;
									<?php endif; ?>
									<?php if ( $timestamp > 0 ) : ?>
										<?php echo esc_html( gmdate( 'H:i:s \U\T\C', $timestamp ) ); ?>
									<?php endif; ?>
								</p>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>
			</div>
		</section>

		<form id="avinash-test-email-form" method="post">
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
			<input type="hidden" name="avinash_site_settings_action" value="test_email">
			<input type="hidden" name="avinash_site_settings_tab" value="smtp">
		</form>
		<?php
	}

	private function render_scripts_tab( array $options ): void {
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			echo '<section class="avinash-panel"><div class="avinash-empty-state">' . esc_html__( 'You do not have permission to edit scripts.', 'site-settings-by-avinash' ) . '</div></section>';
			return;
		}
		$header_active = '' !== trim( $options['header_scripts'] );
		$footer_active = '' !== trim( $options['footer_scripts'] );
		?>
		<section class="avinash-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Header & Footer Scripts', 'site-settings-by-avinash' ); ?></h2>
					<p><?php esc_html_e( 'Inject analytics tags, pixels, verification tags, and custom JavaScript globally.', 'site-settings-by-avinash' ); ?></p>
				</div>
			</div>
			<div class="avinash-panel__body avinash-code-fields">
				<div class="avinash-code-group">
					<div class="avinash-code-group__head">
						<label for="avinash-header-scripts"><?php esc_html_e( 'Header Scripts', 'site-settings-by-avinash' ); ?></label>
						<span class="avinash-status-badge <?php echo esc_attr( $header_active ? 'is-ok' : 'is-muted' ); ?>">
							<?php echo esc_html( $header_active ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Empty', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<textarea id="avinash-header-scripts" name="avinash_site_settings[header_scripts]" rows="9" spellcheck="false" data-avinash-code-editor placeholder="&lt;!-- Google Analytics, Meta Pixel, verification tags --&gt;"><?php echo esc_textarea( $options['header_scripts'] ); ?></textarea>
					<p><?php esc_html_e( 'Printed just before the closing </head> tag (wp_head priority 99). Press Tab to indent.', 'site-settings-by-avinash' ); ?></p>
				</div>

				<div class="avinash-code-group">
					<div class="avinash-code-group__head">
						<label for="avinash-footer-scripts"><?php esc_html_e( 'Footer Scripts', 'site-settings-by-avinash' ); ?></label>
						<span class="avinash-status-badge <?php echo esc_attr( $footer_active ? 'is-ok' : 'is-muted' ); ?>">
							<?php echo esc_html( $footer_active ? __( 'Active', 'site-settings-by-avinash' ) : __( 'Empty', 'site-settings-by-avinash' ) ); ?>
						</span>
					</div>
					<textarea id="avinash-footer-scripts" name="avinash_site_settings[footer_scripts]" rows="9" spellcheck="false" data-avinash-code-editor placeholder="&lt;!-- Chat widgets, custom JS, tracking events --&gt;"><?php echo esc_textarea( $options['footer_scripts'] ); ?></textarea>
					<p><?php esc_html_e( 'Printed just before the closing </body> tag (wp_footer priority 99). Press Tab to indent.', 'site-settings-by-avinash' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	private function render_functions_tab( array $options ): void {
		if ( ! current_user_can( 'edit_plugins' ) ) {
			echo '<section class="avinash-panel"><div class="avinash-empty-state">' . esc_html__( 'Code editing is disabled for your account or by WordPress configuration.', 'site-settings-by-avinash' ) . '</div></section>';
			return;
		}
		$snippets = $options['custom_functions'];

		if ( empty( $snippets ) ) {
			$snippets[] = array(
				'title'   => '',
				'code'    => '',
				'enabled' => true,
			);
		}
		?>
		<section class="avinash-panel avinash-functions-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Custom Functions', 'site-settings-by-avinash' ); ?></h2>
					<p><?php esc_html_e( 'Manage PHP snippets individually and load only the enabled ones.', 'site-settings-by-avinash' ); ?></p>
				</div>
				<button class="avinash-button avinash-button--secondary" type="button" data-avinash-add-function>
					<span class="dashicons dashicons-plus-alt2"></span>
					<?php esc_html_e( 'Add Function', 'site-settings-by-avinash' ); ?>
				</button>
			</div>

			<div class="avinash-locked-row avinash-locked-row--inset">
				<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
				<strong><?php esc_html_e( 'Emergency recovery:', 'site-settings-by-avinash' ); ?></strong>
				<span><?php esc_html_e( "Add define( 'AVINASH_SITE_SETTINGS_DISABLE_CUSTOM_FUNCTIONS', true ); to wp-config.php if a snippet prevents wp-admin from loading.", 'site-settings-by-avinash' ); ?></span>
			</div>

			<div class="avinash-functions-list" data-avinash-functions-list>
				<?php foreach ( $snippets as $index => $snippet ) : ?>
					<?php $this->render_function_snippet( (int) $index, $snippet ); ?>
				<?php endforeach; ?>
			</div>

			<template data-avinash-function-template>
				<?php
				$this->render_function_snippet(
					'__INDEX__',
					array(
						'title'   => '',
						'code'    => '',
						'enabled' => true,
					)
				);
				?>
			</template>
		</section>
		<?php
	}

	private function render_function_snippet( $index, array $snippet ): void {
		$field_prefix = 'avinash_site_settings[custom_functions][' . $index . ']';
		$title_id     = 'avinash-function-title-' . $index;
		$code_id      = 'avinash-function-code-' . $index;
		?>
		<article class="avinash-function-item" data-avinash-function-item>
			<div class="avinash-function-item__header">
				<div class="avinash-function-title">
					<label for="<?php echo esc_attr( $title_id ); ?>"><?php esc_html_e( 'Snippet Title', 'site-settings-by-avinash' ); ?></label>
					<input id="<?php echo esc_attr( $title_id ); ?>" name="<?php echo esc_attr( $field_prefix ); ?>[title]" type="text" value="<?php echo esc_attr( $snippet['title'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Disable XML-RPC or Add custom image size', 'site-settings-by-avinash' ); ?>">
				</div>
				<div class="avinash-function-actions">
					<label class="avinash-switch">
						<input type="checkbox" name="<?php echo esc_attr( $field_prefix ); ?>[enabled]" value="1" <?php checked( ! empty( $snippet['enabled'] ) ); ?>>
						<span></span>
						<strong><?php esc_html_e( 'Enabled', 'site-settings-by-avinash' ); ?></strong>
					</label>
					<button class="avinash-icon-button" type="button" data-avinash-remove-function title="<?php esc_attr_e( 'Remove function', 'site-settings-by-avinash' ); ?>">
						<span class="dashicons dashicons-trash"></span>
					</button>
				</div>
			</div>
			<div class="avinash-editor__bar">
				<div class="avinash-editor__lights" aria-hidden="true"><span></span><span></span><span></span></div>
				<span><?php esc_html_e( 'PHP · Opening <?php tag optional', 'site-settings-by-avinash' ); ?></span>
			</div>
			<textarea id="<?php echo esc_attr( $code_id ); ?>" name="<?php echo esc_attr( $field_prefix ); ?>[code]" rows="10" spellcheck="false" data-avinash-code-editor placeholder="<?php esc_attr_e( "add_action('wp_head', function () {\n    echo '<!-- Site configured by Site Settings -->';\n});", 'site-settings-by-avinash' ); ?>"><?php echo esc_textarea( $snippet['code'] ); ?></textarea>
		</article>
		<?php
	}

	private function render_static_site_tab( array $settings, array $stats ): void {
		$settings = wp_parse_args(
			$settings,
			array(
				'enabled'         => 0,
				'generation_mode' => 'on_demand',
			)
		);
		$enabled = ! empty( $settings['enabled'] );
		?>
		<div class="avinash-kpi-grid">
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Cache Status', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value <?php echo esc_attr( $enabled ? 'is-ok' : 'is-muted' ); ?>">
					<?php echo esc_html( $enabled ? __( 'Enabled', 'site-settings-by-avinash' ) : __( 'Disabled', 'site-settings-by-avinash' ) ); ?>
				</strong>
			</div>
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Generation Mode', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value">
					<?php echo esc_html( 'prebuild' === $settings['generation_mode'] ? __( 'Prebuild', 'site-settings-by-avinash' ) : __( 'On-Demand', 'site-settings-by-avinash' ) ); ?>
				</strong>
			</div>
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Cached Pages', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value"><?php echo esc_html( number_format_i18n( (int) $stats['count'] ) ); ?></strong>
			</div>
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Cache Size', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value"><?php echo esc_html( size_format( (int) $stats['size'], 1 ) ); ?></strong>
			</div>
		</div>

		<section class="avinash-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Static Site Cache', 'site-settings-by-avinash' ); ?></h2>
					<p><?php esc_html_e( 'Serve generated HTML directly from LiteSpeed/Apache while WordPress handles admin, REST, logged-in visits, and Elementor forms.', 'site-settings-by-avinash' ); ?></p>
				</div>
				<label class="avinash-switch">
					<input type="checkbox" name="avinash_site_settings[static_enabled]" value="1" <?php checked( $enabled ); ?>>
					<span></span>
					<strong><?php esc_html_e( 'Enabled', 'site-settings-by-avinash' ); ?></strong>
				</label>
			</div>

			<div class="avinash-panel__body">
				<div class="avinash-field-row">
					<div>
						<label><?php esc_html_e( 'Generation Mode', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Use on-demand for simple sites, or prebuild when you prefer regenerating all pages explicitly after edits.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<div class="avinash-radio-group avinash-radio-group--stacked">
						<label><input type="radio" name="avinash_site_settings[static_generation_mode]" value="on_demand" <?php checked( $settings['generation_mode'], 'on_demand' ); ?>> <?php esc_html_e( 'Generate on first uncached visit', 'site-settings-by-avinash' ); ?></label>
						<label><input type="radio" name="avinash_site_settings[static_generation_mode]" value="prebuild" <?php checked( $settings['generation_mode'], 'prebuild' ); ?>> <?php esc_html_e( 'Generate all pages manually or after updates', 'site-settings-by-avinash' ); ?></label>
					</div>
				</div>

				<div class="avinash-field-row">
					<div>
						<label><?php esc_html_e( 'Cookie Handling', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Allow analytics, chat widget, and consent cookies so returning visitors still hit LiteSpeed static cache without loading WordPress.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<div class="avinash-radio-group avinash-radio-group--stacked">
						<label><input type="radio" name="avinash_site_settings[static_cookie_mode]" value="allow_safe" <?php checked( $settings['cookie_mode'] ?? 'allow_safe', 'allow_safe' ); ?>> <?php esc_html_e( 'Allow analytics, chat & consent cookies (Recommended)', 'site-settings-by-avinash' ); ?></label>
						<label><input type="radio" name="avinash_site_settings[static_cookie_mode]" value="strict" <?php checked( $settings['cookie_mode'] ?? 'allow_safe', 'strict' ); ?>> <?php esc_html_e( 'Strict: bypass cache if any cookie is present', 'site-settings-by-avinash' ); ?></label>
					</div>
				</div>

				<div class="avinash-field-row">
					<div>
						<label for="avinash-static-ignored-cookies"><?php esc_html_e( 'Extra Allowed Cookies', 'site-settings-by-avinash' ); ?></label>
						<p><?php esc_html_e( 'Optional custom chat/analytics cookie names or prefixes (use * at the end for prefixes), one per line. WordPress login, password, comment, WooCommerce, and PHP session cookies are always blocked.', 'site-settings-by-avinash' ); ?></p>
					</div>
					<div>
						<textarea id="avinash-static-ignored-cookies" class="avinash-textarea" name="avinash_site_settings[static_ignored_cookies]" rows="4" spellcheck="false" placeholder="my_chat_*&#10;custom_consent_cookie"><?php echo esc_textarea( implode( "\n", isset( $settings['ignored_cookies'] ) && is_array( $settings['ignored_cookies'] ) ? $settings['ignored_cookies'] : array() ) ); ?></textarea>
						<details class="avinash-details">
							<summary><?php esc_html_e( 'View built-in allowed analytics, chat & consent cookies', 'site-settings-by-avinash' ); ?></summary>
							<div class="avinash-cookie-chips">
								<?php foreach ( Avinash_Static_Site_Rewrites::default_ignored_cookies() as $cookie_pattern ) : ?>
									<code><?php echo esc_html( $cookie_pattern ); ?></code>
								<?php endforeach; ?>
							</div>
						</details>
					</div>
				</div>

				<div class="avinash-locked-row">
					<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Smart LiteSpeed rules & privacy bypasses active', 'site-settings-by-avinash' ); ?></strong>
					<span><?php esc_html_e( 'Logged-in users, sensitive/unknown cookies, POST requests, wp-admin, wp-json, non-tracking query strings, and protected/private posts bypass cache. Marketing params (utm_*, fbclid, gclid, etc.) still hit cache, real static assets skip rewrite checks, and Elementor CSS regenerations auto-clear cached HTML.', 'site-settings-by-avinash' ); ?></span>
				</div>
			</div>
		</section>
		<?php
	}

	private function render_static_site_actions( array $files ): void {
		?>
		<section class="avinash-panel avinash-static-actions-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Static Cache Actions', 'site-settings-by-avinash' ); ?></h2>
					<p>
						<?php
						printf(
							/* translators: %s: Static cache directory path. */
							esc_html__( 'Directory: %s', 'site-settings-by-avinash' ),
							esc_html( $this->static_site->cache->root() )
						);
						?>
					</p>
				</div>
			</div>
			<div class="avinash-static-actions">
				<?php $this->render_static_site_action_button( 'static_regenerate', __( 'Regenerate All Pages', 'site-settings-by-avinash' ), 'primary', 'dashicons-update' ); ?>
				<?php $this->render_static_site_action_button( 'static_clear_cache', __( 'Clear Cache', 'site-settings-by-avinash' ), 'secondary', 'dashicons-trash', __( 'Delete all cached static HTML files?', 'site-settings-by-avinash' ) ); ?>
				<?php $this->render_static_site_action_button( 'static_rebuild_rewrites', __( 'Rebuild Rewrite Rules', 'site-settings-by-avinash' ), 'secondary', 'dashicons-admin-tools' ); ?>
			</div>
		</section>

		<section class="avinash-panel avinash-static-files-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Cached Files', 'site-settings-by-avinash' ); ?></h2>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: Number of cached HTML files. */
								_n( '%d static HTML file cached.', '%d static HTML files cached.', count( $files ), 'site-settings-by-avinash' ),
								count( $files )
							)
						);
						?>
					</p>
				</div>
				<?php if ( ! empty( $files ) ) : ?>
					<input class="avinash-search-input" type="search" data-avinash-table-filter="static-files-table" placeholder="<?php esc_attr_e( 'Filter URLs or files…', 'site-settings-by-avinash' ); ?>">
				<?php endif; ?>
			</div>

			<?php if ( empty( $files ) ) : ?>
				<div class="avinash-empty-state">
					<?php esc_html_e( 'No static HTML files have been generated yet.', 'site-settings-by-avinash' ); ?>
				</div>
			<?php else : ?>
				<div class="avinash-table-wrap">
					<table class="avinash-data-table avinash-static-files-table" id="static-files-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'URL', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'File', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Age', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Size', 'site-settings-by-avinash' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $files as $file ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $file['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $file['url'] ); ?></a></td>
									<td><code><?php echo esc_html( $file['relative'] ); ?></code></td>
									<td><?php echo esc_html( $this->format_static_cache_age( (int) $file['generated_at'] ) ); ?></td>
									<td><?php echo esc_html( size_format( (int) $file['size'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function render_static_site_action_button( string $action, string $label, string $style, string $icon = '', string $confirm = '' ): void {
		?>
		<form method="post"<?php echo '' !== $confirm ? ' data-avinash-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>>
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
			<input type="hidden" name="avinash_site_settings_action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="avinash_site_settings_tab" value="static">
			<button class="avinash-button avinash-button--<?php echo esc_attr( 'primary' === $style ? 'primary' : 'secondary' ); ?>" type="submit">
				<?php if ( '' !== $icon ) : ?>
					<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<?php endif; ?>
				<?php echo esc_html( $label ); ?>
			</button>
		</form>
		<?php
	}

	private function format_static_cache_age( int $timestamp ): string {
		$age = max( 0, time() - $timestamp );

		if ( $age < HOUR_IN_SECONDS ) {
			$value = max( 1, (int) floor( $age / MINUTE_IN_SECONDS ) );
			return sprintf(
				/* translators: %d: Age in minutes. */
				_n( '%d minute old', '%d minutes old', $value, 'site-settings-by-avinash' ),
				$value
			);
		}

		if ( $age < DAY_IN_SECONDS ) {
			$value = max( 1, (int) floor( $age / HOUR_IN_SECONDS ) );
			return sprintf(
				/* translators: %d: Age in hours. */
				_n( '%d hour old', '%d hours old', $value, 'site-settings-by-avinash' ),
				$value
			);
		}

		$value = max( 1, (int) floor( $age / DAY_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: Age in days. */
			_n( '%d day old', '%d days old', $value, 'site-settings-by-avinash' ),
			$value
		);
	}

	private function render_database_tab( array $metrics, int $comment_count, array $transients, array $tables ): void {
		$revision_count = $metrics['revision_count'];
		$db_size        = (string) $metrics['db_size'];
		$db_optimized   = empty( $metrics['error'] ) && (int) $revision_count <= Avinash_Live_Checklist::REVISION_THRESHOLD;
		$can_tables     = $this->db->can_manage_shared_tables();

		$total_overhead = 0;
		$myisam_count   = 0;
		$innodb_count   = 0;

		foreach ( $tables as $table ) {
			$engine          = strtolower( $table['engine'] );
			$total_overhead += (int) $table['overhead'];

			if ( 'myisam' === $engine ) {
				++$myisam_count;
			} elseif ( 'innodb' === $engine ) {
				++$innodb_count;
			}
		}
		?>
		<div class="avinash-kpi-grid">
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Database Status', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value <?php echo esc_attr( $db_optimized ? 'is-ok' : 'is-warn' ); ?>">
					<?php echo esc_html( $db_optimized ? __( 'Optimized', 'site-settings-by-avinash' ) : __( 'Not Optimized', 'site-settings-by-avinash' ) ); ?>
				</strong>
			</div>
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Database Size', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value"><?php echo esc_html( $db_size ); ?></strong>
			</div>
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Post Revisions', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value <?php echo esc_attr( $db_optimized ? '' : 'is-warn' ); ?>">
					<?php echo esc_html( null === $revision_count ? __( 'Unavailable', 'site-settings-by-avinash' ) : number_format_i18n( (int) $revision_count ) ); ?>
				</strong>
			</div>
			<div class="avinash-kpi-card">
				<span class="avinash-kpi-card__label"><?php esc_html_e( 'Total Overhead', 'site-settings-by-avinash' ); ?></span>
				<strong class="avinash-kpi-card__value"><?php echo esc_html( size_format( $total_overhead, 1 ) ); ?></strong>
			</div>
		</div>

		<section class="avinash-panel avinash-db-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Cleanup Tasks', 'site-settings-by-avinash' ); ?></h2>
					<p><?php esc_html_e( 'Removing post revisions automatically optimizes the posts and postmeta tables.', 'site-settings-by-avinash' ); ?></p>
				</div>
			</div>

			<div class="avinash-db-task">
				<div class="avinash-db-task__info">
					<span class="avinash-task-icon is-blue"><span class="dashicons dashicons-backup"></span></span>
					<div>
						<div class="avinash-title-with-badge">
							<strong><?php esc_html_e( 'Clean Post Revisions', 'site-settings-by-avinash' ); ?></strong>
							<span class="avinash-status-badge is-ok"><?php esc_html_e( 'Auto-optimizes posts & postmeta', 'site-settings-by-avinash' ); ?></span>
						</div>
						<p>
							<?php
							echo esc_html(
								null === $revision_count
									? __( 'Could not read revision count. You can still run cleanup safely.', 'site-settings-by-avinash' )
									: sprintf(
										/* translators: %d: Number of revisions. */
										_n( '%d old revision found. Deleting revisions runs OPTIMIZE TABLE on posts and postmeta automatically.', '%d old revisions found. Deleting revisions runs OPTIMIZE TABLE on posts and postmeta automatically.', (int) $revision_count, 'site-settings-by-avinash' ),
										(int) $revision_count
									)
							);
							?>
						</p>
					</div>
				</div>
				<form method="post" data-avinash-confirm="<?php esc_attr_e( 'Delete all post revisions and automatically optimize the posts and postmeta tables?', 'site-settings-by-avinash' ); ?>">
					<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
					<input type="hidden" name="avinash_site_settings_action" value="optimize_revisions">
					<input type="hidden" name="avinash_site_settings_tab" value="database">
					<button class="avinash-button avinash-button--primary" type="submit">
						<span class="dashicons dashicons-trash"></span>
						<?php esc_html_e( 'Remove & Optimize', 'site-settings-by-avinash' ); ?>
					</button>
				</form>
			</div>

			<div class="avinash-db-task">
				<div class="avinash-db-task__info">
					<span class="avinash-task-icon is-amber"><span class="dashicons dashicons-admin-comments"></span></span>
					<div>
						<strong><?php esc_html_e( 'Remove Unapproved Comments', 'site-settings-by-avinash' ); ?></strong>
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: Number of unapproved comments. */
									_n( '%d unapproved comment waiting moderation.', '%d unapproved comments waiting moderation.', $comment_count, 'site-settings-by-avinash' ),
									$comment_count
								)
							);
							?>
						</p>
					</div>
				</div>
				<form method="post" data-avinash-confirm="<?php esc_attr_e( 'Permanently delete all unapproved comments?', 'site-settings-by-avinash' ); ?>">
					<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
					<input type="hidden" name="avinash_site_settings_action" value="delete_unapproved_comments">
					<input type="hidden" name="avinash_site_settings_tab" value="database">
					<button class="avinash-button avinash-button--secondary avinash-button--sm" type="submit"><?php esc_html_e( 'Remove', 'site-settings-by-avinash' ); ?></button>
				</form>
			</div>

			<div class="avinash-db-task">
				<div class="avinash-db-task__info">
					<span class="avinash-task-icon is-indigo"><span class="dashicons dashicons-clock"></span></span>
					<div>
						<strong><?php esc_html_e( 'Remove Expired Transients', 'site-settings-by-avinash' ); ?></strong>
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: Number of expired transients, 2: Total transient timeout options. */
									__( '%1$d expired / %2$d total transient option(s).', 'site-settings-by-avinash' ),
									(int) $transients['expired'],
									(int) $transients['total']
								)
							);
							?>
						</p>
					</div>
				</div>
				<form method="post">
					<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
					<input type="hidden" name="avinash_site_settings_action" value="delete_expired_transients">
					<input type="hidden" name="avinash_site_settings_tab" value="database">
					<button class="avinash-button avinash-button--secondary avinash-button--sm" type="submit"><?php esc_html_e( 'Remove', 'site-settings-by-avinash' ); ?></button>
				</form>
			</div>
		</section>

		<section class="avinash-panel avinash-db-table-panel">
			<div class="avinash-panel__header">
				<div>
					<h2><?php esc_html_e( 'Database Tables', 'site-settings-by-avinash' ); ?></h2>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: Total table count, 2: MyISAM count, 3: InnoDB count. */
								__( '%1$d table(s) total · %2$d MyISAM · %3$d InnoDB.', 'site-settings-by-avinash' ),
								count( $tables ),
								$myisam_count,
								$innodb_count
							)
						);
						?>
					</p>
				</div>
				<?php if ( ! empty( $tables ) && $can_tables ) : ?>
					<div class="avinash-panel__header-actions">
						<input class="avinash-search-input" type="search" data-avinash-table-filter="db-tables-list" placeholder="<?php esc_attr_e( 'Filter tables…', 'site-settings-by-avinash' ); ?>">
						<form method="post" data-avinash-confirm="<?php esc_attr_e( 'Optimize all database tables? Large tables may take a moment.', 'site-settings-by-avinash' ); ?>">
							<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
							<input type="hidden" name="avinash_site_settings_action" value="optimize_all_tables">
							<input type="hidden" name="avinash_site_settings_tab" value="database">
							<button class="avinash-button avinash-button--secondary avinash-button--sm" type="submit"><?php esc_html_e( 'Optimize All', 'site-settings-by-avinash' ); ?></button>
						</form>
					</div>
				<?php endif; ?>
			</div>

			<?php if ( empty( $tables ) ) : ?>
				<div class="avinash-empty-state">
					<?php echo esc_html( $can_tables ? __( 'No database table details are available from this database user.', 'site-settings-by-avinash' ) : __( 'Only network administrators can inspect or optimize shared database tables.', 'site-settings-by-avinash' ) ); ?>
				</div>
			<?php else : ?>
				<div class="avinash-table-wrap">
					<table class="avinash-data-table" id="db-tables-list">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Table', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Engine', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Rows', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Data', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Index', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Total Size', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Overhead', 'site-settings-by-avinash' ); ?></th>
								<th><?php esc_html_e( 'Action', 'site-settings-by-avinash' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $tables as $table ) : ?>
								<tr>
									<td><code><?php echo esc_html( $table['name'] ); ?></code></td>
									<td><span class="avinash-engine-badge avinash-engine-badge--<?php echo esc_attr( strtolower( $table['engine'] ) ); ?>"><?php echo esc_html( $table['engine'] ); ?></span></td>
									<td><?php echo esc_html( number_format_i18n( (int) $table['rows'] ) ); ?></td>
									<td><?php echo esc_html( size_format( (int) $table['data_length'], 1 ) ); ?></td>
									<td><?php echo esc_html( size_format( (int) $table['index_length'], 1 ) ); ?></td>
									<td><strong><?php echo esc_html( size_format( (int) $table['size'], 1 ) ); ?></strong></td>
									<td class="<?php echo esc_attr( (int) $table['overhead'] > 0 ? 'avinash-text-warn' : '' ); ?>"><?php echo esc_html( size_format( (int) $table['overhead'], 1 ) ); ?></td>
									<td>
										<form method="post">
											<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME ); ?>
											<input type="hidden" name="avinash_site_settings_action" value="optimize_table">
											<input type="hidden" name="avinash_site_settings_tab" value="database">
											<input type="hidden" name="avinash_table_name" value="<?php echo esc_attr( $table['name'] ); ?>">
											<button class="avinash-link-button" type="submit"><?php esc_html_e( 'Optimize', 'site-settings-by-avinash' ); ?></button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function get_options(): array {
		$options = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$options                     = wp_parse_args( $options, $this->get_defaults() );
		$options['custom_functions'] = is_array( $options['custom_functions'] ) ? $options['custom_functions'] : array();

		return $options;
	}

	private function get_github_update_data( bool $force = false ): array {
		$cached = get_site_transient( self::UPDATE_TRANSIENT );

		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		// Short-circuit: prefer latest GitHub release, then tag, then branch file.
		$update = $this->get_latest_github_release();
		if ( empty( $update['version'] ) ) {
			$update = $this->get_latest_github_tag();
		}
		if ( empty( $update['version'] ) ) {
			$update = $this->get_github_branch_update();
		}

		$update = wp_parse_args(
			$update,
			array(
				'version'      => '',
				'name'         => '',
				'body'         => '',
				'package'      => '',
				'details_url'  => $this->get_github_repository_url(),
				'published_at' => '',
				'tested'       => '',
			)
		);

		set_site_transient( self::UPDATE_TRANSIENT, $update, HOUR_IN_SECONDS );

		return $update;
	}

	private function get_latest_github_release(): array {
		$release = $this->github_get_json(
			sprintf(
				'https://api.github.com/repos/%1$s/%2$s/releases/latest',
				rawurlencode( self::GITHUB_OWNER ),
				rawurlencode( self::GITHUB_REPO )
			)
		);

		if ( empty( $release['tag_name'] ) ) {
			return array();
		}

		$version = $this->normalize_version( (string) $release['tag_name'] );
		$body    = ! empty( $release['body'] ) ? (string) $release['body'] : __( 'No changelog was provided for this release.', 'site-settings-by-avinash' );

		return array(
			'version'      => $version,
			'name'         => ! empty( $release['name'] ) ? (string) $release['name'] : $release['tag_name'],
			'body'         => $body,
			'package'      => $this->get_release_package_url( $release ),
			'details_url'  => ! empty( $release['html_url'] ) ? (string) $release['html_url'] : $this->get_github_repository_url(),
			'published_at' => ! empty( $release['published_at'] ) ? (string) $release['published_at'] : '',
			'tested'       => '',
		);
	}

	private function get_latest_github_tag(): array {
		$tags = $this->github_get_json(
			sprintf(
				'https://api.github.com/repos/%1$s/%2$s/tags?per_page=1',
				rawurlencode( self::GITHUB_OWNER ),
				rawurlencode( self::GITHUB_REPO )
			)
		);

		if ( empty( $tags[0]['name'] ) ) {
			return array();
		}

		$tag_name = (string) $tags[0]['name'];
		$package  = ! empty( $tags[0]['zipball_url'] )
			? (string) $tags[0]['zipball_url']
			: sprintf(
				'https://github.com/%1$s/%2$s/archive/refs/tags/%3$s.zip',
				rawurlencode( self::GITHUB_OWNER ),
				rawurlencode( self::GITHUB_REPO ),
				rawurlencode( $tag_name )
			);

		return array(
			'version'      => $this->normalize_version( $tag_name ),
			'name'         => sprintf(
				/* translators: %s: GitHub tag name. */
				__( 'GitHub tag %s', 'site-settings-by-avinash' ),
				$tag_name
			),
			'body'         => __( 'This update was discovered from the latest GitHub tag.', 'site-settings-by-avinash' ),
			'package'      => $package,
			'details_url'  => $this->get_github_repository_url() . '/releases/tag/' . rawurlencode( $tag_name ),
			'published_at' => '',
			'tested'       => '',
		);
	}

	private function get_github_branch_update(): array {
		$plugin_source = $this->github_get_body(
			sprintf(
				'https://raw.githubusercontent.com/%1$s/%2$s/%3$s/%4$s',
				rawurlencode( self::GITHUB_OWNER ),
				rawurlencode( self::GITHUB_REPO ),
				rawurlencode( self::GITHUB_BRANCH ),
				rawurlencode( basename( __FILE__ ) )
			)
		);

		if ( '' === $plugin_source || ! preg_match( '/^[ \t\/*#@]*Version:\s*([^\s]+)/mi', $plugin_source, $matches ) ) {
			return array();
		}

		$version = $this->normalize_version( (string) $matches[1] );

		return array(
			'version'      => $version,
			'name'         => sprintf(
				/* translators: %s: GitHub branch name. */
				__( 'Latest code from %s', 'site-settings-by-avinash' ),
				self::GITHUB_BRANCH
			),
			'body'         => __( 'This update was discovered from the plugin version in the GitHub branch.', 'site-settings-by-avinash' ),
			'package'      => sprintf(
				'https://github.com/%1$s/%2$s/archive/refs/heads/%3$s.zip',
				rawurlencode( self::GITHUB_OWNER ),
				rawurlencode( self::GITHUB_REPO ),
				rawurlencode( self::GITHUB_BRANCH )
			),
			'details_url'  => $this->get_github_repository_url(),
			'published_at' => '',
			'tested'       => '',
		);
	}

	private function get_release_package_url( array $release ): string {
		if ( ! empty( $release['assets'] ) && is_array( $release['assets'] ) ) {
			foreach ( $release['assets'] as $asset ) {
				if ( empty( $asset['browser_download_url'] ) || empty( $asset['name'] ) ) {
					continue;
				}

				if ( 'zip' === strtolower( pathinfo( (string) $asset['name'], PATHINFO_EXTENSION ) ) ) {
					return (string) $asset['browser_download_url'];
				}
			}
		}

		return ! empty( $release['zipball_url'] ) ? (string) $release['zipball_url'] : '';
	}

	private function github_get_json( string $url ): array {
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => $this->get_github_request_headers(),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $decoded ) ? $decoded : array();
	}

	private function github_get_body( string $url ): string {
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => $this->get_github_request_headers(),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	private function get_github_request_headers(): array {
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
		);

		if ( defined( 'AVINASH_SITE_SETTINGS_GITHUB_TOKEN' ) && AVINASH_SITE_SETTINGS_GITHUB_TOKEN ) {
			$headers['Authorization'] = 'Bearer ' . AVINASH_SITE_SETTINGS_GITHUB_TOKEN;
		}

		return $headers;
	}

	private function get_github_repository_url(): string {
		return sprintf(
			'https://github.com/%1$s/%2$s',
			rawurlencode( self::GITHUB_OWNER ),
			rawurlencode( self::GITHUB_REPO )
		);
	}

	private function normalize_version( string $version ): string {
		return ltrim( trim( $version ), 'vV' );
	}

	private function should_force_update_check(): bool {
		return is_admin() && isset( $_GET['force-check'] ) && '1' === (string) wp_unslash( $_GET['force-check'] );
	}

	private function get_installed_plugin_directory_name(): string {
		$directory = dirname( plugin_basename( __FILE__ ) );

		return '.' !== $directory ? $directory : self::GITHUB_REPO;
	}

	private function get_defaults(): array {
		if ( null !== $this->defaults_cache ) {
			return $this->defaults_cache;
		}

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );
		$domain = $domain ? preg_replace( '/^www\./i', '', $domain ) : 'domainname.tld';
		$email  = 'noreply@' . $domain;

		$this->defaults_cache = array(
			'smtp_enabled'     => true,
			'smtp_host'        => 'mail.' . $domain,
			'smtp_port'        => 587,
			'smtp_encryption'  => 'tls',
			'smtp_auth'        => true,
			'smtp_username'    => $email,
			'smtp_password'    => '',
			'smtp_from_email'  => $email,
			'smtp_from_name'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'smtp_force_from'  => true,
			'header_scripts'   => '',
			'footer_scripts'   => '',
			'custom_functions' => array(),
		);

		return $this->defaults_cache;
	}

	private function sanitize_custom_functions( $snippets ): array {
		if ( ! is_array( $snippets ) ) {
			return array();
		}

		$normalized = array();

		foreach ( $snippets as $snippet ) {
			if ( ! is_array( $snippet ) ) {
				continue;
			}

			$title = sanitize_text_field( $snippet['title'] ?? '' );
			$code  = (string) ( $snippet['code'] ?? '' );

			if ( '' === trim( $title ) && '' === trim( $code ) ) {
				continue;
			}

			$normalized[] = array(
				'title'   => '' !== trim( $title ) ? $title : __( 'Untitled Function', 'site-settings-by-avinash' ),
				'code'    => $code,
				'enabled' => ! empty( $snippet['enabled'] ),
			);
		}

		return $normalized;
	}

	private function set_notice( string $message, string $type ): void {
		set_transient(
			self::NOTICE_TRANSIENT,
			array(
				'message' => $message,
				'type'    => 'error' === $type ? 'error' : 'success',
			),
			MINUTE_IN_SECONDS
		);
	}

	private function set_test_email_notice( string $message, string $type, string $recipient = '' ): void {
		set_transient(
			self::TEST_EMAIL_NOTICE_TRANSIENT,
			array(
				'message'   => $message,
				'type'      => 'error' === $type ? 'error' : 'success',
				'recipient' => $recipient,
				'timestamp' => time(),
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	private function normalize_tab( string $tab ): string {
		return in_array( $tab, array( 'overview', 'smtp', 'scripts', 'functions', 'static', 'database' ), true ) ? $tab : 'overview';
	}

	private function normalize_encryption( string $encryption ): string {
		return in_array( strtolower( $encryption ), array( 'tls', 'ssl', 'none' ), true ) ? strtolower( $encryption ) : 'tls';
	}

	private function normalize_php_code( string $code ): string {
		$code = preg_replace( '/^\s*<\?(php)?/i', '', $code );
		$code = preg_replace( '/\?>\s*$/', '', $code );

		return (string) $code;
	}
}

register_activation_hook( __FILE__, array( 'Avinash_Static_Site_Module', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Avinash_Static_Site_Module', 'deactivate' ) );

Avinash_Site_Settings::instance();
