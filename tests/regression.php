<?php
/** Run with php tests/regression.php. WordPress APIs are isolated test doubles. */
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$options = array();
$transients = array();
$caps = array( 'manage_options' => true, 'edit_plugins' => true, 'unfiltered_html' => true );
$hooks = array();
$dashboard_widgets = array();
$wp_meta_boxes = array();
$screen = (object) array( 'base' => 'dashboard' );
$context = array();
$nonce_valid = true;
$checks = 0;
$mail_calls = 0;
$http_calls = 0;
$deleted_revisions = array();
$revisions_to_delete = array();
$last_http = array();
$release_data = array();
$scheduled = array();
$enqueued_styles = array();

class TestStop extends RuntimeException {}
class WP_Post { public $post_status = 'publish'; public $post_password = ''; }
class WP_Error {
	public $code;
	public $message;
	public function __construct( $code, $message ) { $this->code = $code; $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
class FakePHPMailer {
	public $is_smtp = false;
	public $Host = '';
	public $Port = 0;
	public $SMTPAuth = false;
	public $Username = '';
	public $Password = '';
	public $SMTPSecure = '';
	public $SMTPAutoTLS = true;
	public $Timeout = 300;
	public $from_email = '';
	public $from_name = '';
	public function isSMTP() { $this->is_smtp = true; }
	public function setFrom( $email, $name = '', $auto = true ) { $this->from_email = $email; $this->from_name = $name; }
}
class TestDB {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $comments = 'wp_comments';
	public $options = 'wp_options';
	public $last_error = '';
	public $count = 0;
	public $db_bytes = 12582912; // 12 MB
	public $queries = 0;
	public $optimized_sql = array();
	public $optimize_error = '';
	public $tables = array();
	public function get_col( $sql ) { ++$this->queries; return $this->count ? range( 1, min( 11, $this->count ) ) : array(); }
	public function get_var( $sql ) {
		++$this->queries;
		if ( '' !== $this->last_error ) {
			return null;
		}
		if ( false !== strpos( $sql, 'COUNT(ID)' ) ) {
			return (string) $this->count;
		}
		if ( false !== strpos( $sql, 'SUM(data_length + index_length)' ) ) {
			return (string) $this->db_bytes;
		}
		if ( false !== strpos( $sql, 'SELECT table_name FROM information_schema.TABLES' ) ) {
			if ( preg_match( "/table_name = '([^']+)'/", $sql, $matches ) ) {
				return $matches[1];
			}
			return null;
		}
		return '0';
	}
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query = preg_replace( '/%[ds]/', $replacement, $query, 1 );
		}
		return $query;
	}
	public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
	public function get_results( $sql, $output = ARRAY_A ) {
		++$this->queries;
		if ( 0 === strpos( $sql, 'OPTIMIZE TABLE' ) ) {
			$this->optimized_sql[] = $sql;
			if ( '' !== $this->optimize_error ) {
				return array( array( 'Msg_type' => 'error', 'Msg_text' => $this->optimize_error ) );
			}
			return array( array( 'Msg_type' => 'status', 'Msg_text' => 'OK' ) );
		}
		return $this->tables;
	}
	public function query( $sql ) {
		++$this->queries;
		if ( 0 === strpos( $sql, 'OPTIMIZE TABLE' ) ) {
			$this->optimized_sql[] = $sql;
		}
		return '' === $this->last_error ? 1 : false;
	}
}
$wpdb = new TestDB();
$queried_post = new WP_Post();

function add_action( $name, $callback, ...$args ) { $GLOBALS['hooks'][$name][] = $callback; }
function add_filter( $name, $callback, ...$args ) { add_action( $name, $callback ); }
function remove_action( ...$args ) {}
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function plugin_basename( $file ) { return basename( $file ); }
function plugins_url( $path = '', $file = '' ) { return 'https://example.org/wp-content/plugins/wp-site-settings/' . ltrim( $path, '/' ); }
function wp_enqueue_style( $handle, $src = '', ...$args ) { $GLOBALS['enqueued_styles'][$handle] = $src; }
function wp_add_dashboard_widget( $id, $name, $callback ) {
	$GLOBALS['dashboard_widgets'][$id] = array( 'name' => $name, 'callback' => $callback );
	$GLOBALS['wp_meta_boxes']['dashboard']['normal']['core'][$id] = array( 'id' => $id, 'title' => $name, 'callback' => $callback );
}
function get_option( $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
function update_option( $name, $value, ...$args ) { $GLOBALS['options'][$name] = $value; return true; }
function add_option( $name, $value, ...$args ) { $GLOBALS['options'][$name] = $value; }
function delete_option( $name ) { unset( $GLOBALS['options'][$name] ); }
function get_transient( $name ) { return $GLOBALS['transients'][$name] ?? false; }
function set_transient( $name, $value, ...$args ) { $GLOBALS['transients'][$name] = $value; }
function delete_transient( $name ) { unset( $GLOBALS['transients'][$name] ); }
function get_site_transient( $name ) { return $GLOBALS['release_data'] ?? array(); }
function set_site_transient( $name, $value, ...$args ) { $GLOBALS['site_transients'][$name] = $value; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][$cap] ); }
function is_network_admin() { return ! empty( $GLOBALS['context']['network'] ); }
function is_user_admin() { return ! empty( $GLOBALS['context']['user_admin'] ); }
function is_multisite() { return ! empty( $GLOBALS['context']['multisite'] ); }
function is_admin() { return ! empty( $GLOBALS['context']['admin'] ); }
function wp_doing_ajax() { return ! empty( $GLOBALS['context']['ajax'] ); }
function wp_is_json_request() { return ! empty( $GLOBALS['context']['json'] ); }
function is_user_logged_in() { return ! empty( $GLOBALS['context']['logged_in'] ); }
function is_preview() { return ! empty( $GLOBALS['context']['preview'] ); }
function is_404() { return false; }
function is_search() { return false; }
function is_feed() { return false; }
function is_trackback() { return false; }
function is_front_page() { return false; }
function is_home() { return false; }
function is_singular() { return true; }
function is_cart() { return ! empty( $GLOBALS['context']['cart'] ); }
function is_checkout() { return ! empty( $GLOBALS['context']['checkout'] ); }
function is_account_page() { return ! empty( $GLOBALS['context']['account'] ); }
function get_queried_object() { return $GLOBALS['queried_post']; }
function get_post( $id ) { return $GLOBALS['queried_post']; }
function get_permalink( $id ) { return 'https://example.org/page/'; }
function get_posts( $args ) {
	if ( isset( $args['post_type'] ) && 'revision' === $args['post_type'] ) {
		$batch = $GLOBALS['revisions_to_delete'];
		$GLOBALS['revisions_to_delete'] = array();
		return $batch;
	}
	$GLOBALS['last_get_posts_args'] = $args;
	return array( 42 );
}
function wp_delete_post_revision( $id ) {
	$GLOBALS['deleted_revisions'][] = $id;
	return true;
}
function wp_is_post_revision( $id ) { return false; }
function wp_is_post_autosave( $id ) { return false; }
function wp_next_scheduled( ...$args ) { return false; }
function wp_schedule_single_event( ...$args ) { $GLOBALS['scheduled'][] = $args; }
function apply_filters( $name, $value, ...$args ) { return $value; }
function get_current_screen() { return $GLOBALS['screen']; }
function home_url( $path = '' ) { return 'https://example.org' . $path; }
function admin_url( $path = '' ) { return 'https://example.org/wp-admin/' . $path; }
function wp_upload_dir() { return array( 'basedir' => __DIR__ . '/tmp', 'baseurl' => 'https://example.org/uploads' ); }
function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
function wp_generate_password( ...$args ) { return 'build-token'; }
function wp_parse_args( $value, $defaults ) { return array_merge( $defaults, $value ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_bloginfo( $key ) { return 'Example Site'; }
function wp_specialchars_decode( $text, $flags ) { return htmlspecialchars_decode( $text, $flags ); }
function __( $text, ...$args ) { return $text; }
function _n( $single, $plural, $number, ...$args ) { return 1 === (int) $number ? $single : $plural; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $text ) { return esc_html( $text ); }
function esc_html__( $text, ...$args ) { return esc_html( $text ); }
function esc_html_e( $text, ...$args ) { echo esc_html( $text ); }
function esc_attr_e( $text, ...$args ) { echo esc_attr( $text ); }
function esc_textarea( $text ) { return esc_html( $text ); }
function number_format_i18n( $num ) { return number_format( $num ); }
function size_format( $bytes, $decimals = 0 ) {
	if ( $bytes >= 1048576 ) {
		return number_format( $bytes / 1048576, $decimals ) . ' MB';
	}
	if ( $bytes >= 1024 ) {
		return number_format( $bytes / 1024, $decimals ) . ' KB';
	}
	return $bytes . ' B';
}
function checked( $checked, $current = true, $display = true ) {
	$res = (string) $checked === (string) $current ? ' checked="checked"' : '';
	if ( $display ) { echo $res; }
	return $res;
}
function wp_nonce_field( $action, $name = '_wpnonce' ) { echo '<input name="' . esc_attr( $name ) . '" value="test-nonce">'; }
function check_admin_referer( ...$args ) { if ( ! $GLOBALS['nonce_valid'] ) { throw new TestStop( 'nonce', 403 ); } }
function wp_die( $text, $title = '', $args = array() ) { throw new TestStop( $text, $args['response'] ?? 500 ); }
function wp_get_referer() { return admin_url( 'plugins.php' ); }
function wp_safe_redirect( $url ) { throw new TestStop( $url, 302 ); }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function wp_unslash( $value ) { return $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : ''; }
function sanitize_email( $value ) { return filter_var( $value, FILTER_SANITIZE_EMAIL ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_mail( ...$args ) { ++$GLOBALS['mail_calls']; return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function remove_query_arg( $keys, $url ) { return $url; }
function add_query_arg( $key, $value = '', $url = '' ) {
	if ( is_array( $key ) ) {
		return $value . '?' . http_build_query( $key );
	}
	return $url . '?' . $key . '=' . $value;
}
function wp_safe_remote_get( $url, $args ) { ++$GLOBALS['http_calls']; $GLOBALS['last_http'] = array( $url, $args ); return array(); }
function wp_remote_retrieve_response_code( $response ) { return 200; }
function wp_remote_retrieve_body( $response ) { return '<html>' . str_repeat( 'content ', 30 ) . '</html>'; }
function sanitize_file_name( $filename ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $filename ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0755, true ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function get_post_types( $args = array(), $output = 'names' ) { return array( 'post' => 'post', 'page' => 'page', 'e-landing-page' => 'e-landing-page', 'attachment' => 'attachment', 'elementor_library' => 'elementor_library' ); }
function nocache_headers() { ++$GLOBALS['nocache_calls']; }
function wp_json_encode( $data ) { return json_encode( $data ); }

require dirname( __DIR__ ) . '/site-settings-by-avinash.php';

function check( $condition, $message ) {
	++$GLOBALS['checks'];
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $message ); }
}
function invoke( $object, $method, ...$args ) {
	$reflection = new ReflectionMethod( $object, $method );
	$reflection->setAccessible( true );
	return $reflection->invokeArgs( $object, $args );
}
function stopped( callable $callback, $code ) {
	try { $callback(); } catch ( TestStop $stop ) { check( $stop->getCode() === $code, 'Expected HTTP ' . $code ); return; }
	check( false, 'Expected request to stop' );
}
function rendered( $object, $method = 'render', ...$args ) {
	ob_start();
	$object->$method( ...$args );
	return ob_get_clean();
}

$plugin = Avinash_Site_Settings::instance();
$key = 'avinash_site_settings_options';

// --- SMTP validation, hardening & inline test email notice ---
check( ! $plugin->is_smtp_ready(), 'Fresh installation is inactive' );
$options[$key] = array( 'smtp_password' => 'secret' );
check( $plugin->is_smtp_ready(), 'Complete configuration is active' );
$good = invoke( $plugin, 'get_options' );
foreach ( array( 'smtp_host', 'smtp_username', 'smtp_password', 'smtp_from_email', 'smtp_from_name' ) as $field ) {
	$options[$key] = $good;
	$options[$key][$field] = '   ';
	check( ! $plugin->is_smtp_ready(), 'Missing ' . $field );
}
foreach ( array( 0, -1, 65536, 'abc', 25.5 ) as $port ) {
	$options[$key] = array_merge( $good, array( 'smtp_port' => $port ) );
	check( ! $plugin->is_smtp_ready(), 'Invalid port' );
}
foreach ( array( 1, 25, 465, 587, 65535 ) as $port ) {
	$options[$key] = array_merge( $good, array( 'smtp_port' => $port ) );
	check( $plugin->is_smtp_ready(), 'Valid port' );
}
$options[$key] = array_merge( $good, array( 'smtp_enabled' => false ) );
check( ! $plugin->is_smtp_ready(), 'Disabled SMTP inactive' );
$_POST = array( 'avinash_test_email' => 'test@example.org' );
invoke( $plugin, 'send_test_email' );
check( 0 === $mail_calls, 'Disabled SMTP must not test through fallback mail' );
check( isset( $transients['avinash_site_settings_test_email_notice'] ) && 'error' === $transients['avinash_site_settings_test_email_notice']['type'], 'Test email error stored in dedicated test notice' );
check( ! isset( $transients['avinash_site_settings_notice'] ), 'Test email notice not put in top global banner' );

$options[$key] = array_merge( $good, array( 'smtp_username' => 'apikey', 'smtp_host' => '  mail.example.org  ', 'smtp_encryption' => 'none' ) );
check( $plugin->is_smtp_ready(), 'Provider usernames need not be email addresses' );
$mailer = new FakePHPMailer();
$plugin->configure_phpmailer( $mailer );
check( $mailer->is_smtp && 'mail.example.org' === $mailer->Host, 'PHPMailer host trimmed and SMTP enabled' );
check( '' === $mailer->SMTPSecure && false === $mailer->SMTPAutoTLS, 'Encryption none disables SMTPAutoTLS' );
check( 15 === $mailer->Timeout, 'PHPMailer timeout hardened to 15s' );

$options[$key] = array_merge( $good, array( 'smtp_encryption' => 'tls' ) );
$mailer2 = new FakePHPMailer();
$plugin->configure_phpmailer( $mailer2 );
check( 'tls' === $mailer2->SMTPSecure && true === $mailer2->SMTPAutoTLS, 'TLS enables SMTPAutoTLS' );

invoke( $plugin, 'send_test_email' );
check( 1 === $mail_calls, 'Ready SMTP sends test' );
$test_notice = $transients['avinash_site_settings_test_email_notice'];
check( 'success' === $test_notice['type'] && 'Test email sent successfully.' === $test_notice['message'], 'Test email success stored in dedicated notice' );
check( ! isset( $transients['avinash_site_settings_notice'] ), 'Success test email notice not duplicated at top' );

ob_start();
invoke( $plugin, 'render_test_email_panel', $test_notice );
$test_panel_html = ob_get_clean();
$row_pos = strpos( $test_panel_html, 'avinash-test-row' );
$msg_pos = strpos( $test_panel_html, 'Test email sent successfully.' );
check( false !== $row_pos && false !== $msg_pos && $msg_pos > $row_pos, 'Test email success message renders directly BELOW send test mail controls' );
check( false !== strpos( $test_panel_html, 'test@example.org' ), 'Test email recipient displayed in result card' );

$_POST = array( 'avinash_site_settings' => array( 'smtp_enabled' => 1, 'smtp_password' => '' ) );
invoke( $plugin, 'save_settings', 'smtp' );
check( 'secret' === $options[$key]['smtp_password'], 'Blank password preserves secret' );
$_POST['avinash_site_settings']['smtp_clear_password'] = 1;
invoke( $plugin, 'save_settings', 'smtp' );
check( '' === $options[$key]['smtp_password'] && ! $plugin->is_smtp_ready(), 'Explicit removal clears password' );
$options[$key] = $good;

// --- Move to Live Dashboard Widget (no admin_notices banner!) ---
check( empty( $hooks['admin_notices'] ), 'Old admin_notices banner removed' );
check( ! empty( $hooks['wp_dashboard_setup'] ), 'Dashboard widget setup hook registered automatically' );
$checklist = new Avinash_Live_Checklist(
	array( $plugin, 'is_smtp_ready' ),
	array(
		'smtp_meta' => array( $plugin, 'get_smtp_summary' ),
		'asset_url' => plugins_url( 'assets/dashboard-widget.css', __FILE__ ),
	)
);
$checklist->register_dashboard_widget();
check( isset( $dashboard_widgets[ Avinash_Live_Checklist::WIDGET_ID ] ), 'Widget registered via wp_add_dashboard_widget' );
check( isset( $wp_meta_boxes['dashboard']['normal']['high'][ Avinash_Live_Checklist::WIDGET_ID ] ), 'Widget prioritized to top of dashboard' );

$checklist->enqueue_dashboard_assets( 'edit.php' );
check( ! isset( $enqueued_styles['avinash-live-checklist-dashboard'] ), 'Dashboard widget CSS skipped outside index.php' );
$checklist->enqueue_dashboard_assets( 'index.php' );
check( isset( $enqueued_styles['avinash-live-checklist-dashboard'] ), 'Dashboard widget CSS loaded on index.php' );

foreach ( array( 0, 10, 11, 1000 ) as $count ) {
	$wpdb->count = $count;
	$html = rendered( $checklist );
	check( false !== strpos( $html, $count <= 10 ? '>Optimized<' : '>Not Optimized<' ), 'Revision boundary ' . $count );
	check( false !== strpos( $html, '>' . number_format( $count ) . '<' ), 'Current revisions count rendered: ' . $count );
	check( false !== strpos( $html, '12.0 MB' ), 'Database size rendered' );
	check( false !== strpos( $html, '>Active<' ), 'SMTP status rendered' );
	check( false === strpos( $html, 'secret' ), 'Password never rendered' );
}
$options[$key] = array_merge( $good, array( 'smtp_enabled' => false ) );
check( false !== strpos( rendered( $checklist ), '>Inactive<' ), 'Inactive SMTP status rendered in widget' );
$options[$key] = $good;

$wpdb->last_error = 'query failed';
$err_html = rendered( $checklist );
check( false !== strpos( $err_html, '>Not Optimized<' ) && false !== strpos( $err_html, '>Unavailable<' ), 'Database error cannot show Optimized' );
$wpdb->last_error = '';

$caps['manage_options'] = false;
$queries = $wpdb->queries;
check( '' === rendered( $checklist ) && $queries === $wpdb->queries, 'Unauthorized users get no widget or DB query' );
$caps['manage_options'] = true;
$context['network'] = true;
check( ! $checklist->can_display(), 'Widget hidden on network admin' );
$context = array();

// --- DB Optimization: auto-optimize posts & postmeta after revision removal ---
$db = new Avinash_DB_Optimizer();
$revisions_to_delete = array( 101, 102, 103 );
$wpdb->optimized_sql = array();
$rev_result = $db->delete_post_revisions();
check( 3 === $rev_result['deleted'] && 3 === count( $deleted_revisions ), 'Revisions deleted in batch' );
check( in_array( 'OPTIMIZE TABLE `wp_posts`', $wpdb->optimized_sql, true ), 'wp_posts auto-optimized after revision removal' );
check( in_array( 'OPTIMIZE TABLE `wp_postmeta`', $wpdb->optimized_sql, true ), 'wp_postmeta auto-optimized after revision removal' );
check( 'success' === $rev_result['type'] && false !== strpos( $rev_result['message'], 'wp_posts' ) && false !== strpos( $rev_result['message'], 'wp_postmeta' ), 'Notice reports auto-optimized tables' );

$wpdb->optimized_sql = array();
$wpdb->optimize_error = 'Access denied';
$fail_result = $db->delete_post_revisions();
check( 'error' === $fail_result['type'] && 2 === count( $fail_result['failed_tables'] ), 'MySQL Msg_type error reported properly' );
$wpdb->optimize_error = '';

$context['multisite'] = true;
$wpdb->optimized_sql = array();
$ms_result = $db->delete_post_revisions();
check( $ms_result['skipped_optimize'] && empty( $wpdb->optimized_sql ), 'Multisite site admin skips shared table auto-optimize' );
$context = array();

// --- Code editing & multisite boundaries ---
foreach ( array( 'functions' => 'edit_plugins', 'scripts' => 'unfiltered_html' ) as $tab => $cap ) {
	$caps[$cap] = false;
	$before = $options;
	stopped( function () use ( $plugin, $tab ) { invoke( $plugin, 'save_settings', $tab ); }, 403 );
	check( $before === $options, 'Rejected code save makes no changes' );
	$caps[$cap] = true;
}
$context['multisite'] = true;
stopped( function () use ( $plugin ) { invoke( $plugin, 'optimize_database_table' ); }, 403 );
stopped( function () use ( $plugin ) { invoke( $plugin, 'optimize_all_database_tables' ); }, 403 );
check( array() === invoke( $plugin, 'get_database_tables' ), 'Site admins cannot enumerate shared database tables' );
$context = array();

// --- Plugin updater metadata ---
check( empty( $hooks['auto_update_plugin'] ), 'Automatic updates respect WordPress setting' );
$update_state = (object) array( 'checked' => array( 'site-settings-by-avinash.php' => '2.2.0' ) );
$update_state = $plugin->check_for_plugin_update( $update_state );
check( isset( $update_state->no_update['site-settings-by-avinash.php'] ), 'Auto-update toggle available without a newer release' );
$release_data = array( 'version' => '2.3.0', 'package' => 'https://example.org/release.zip', 'details_url' => 'https://example.org', 'tested' => '', 'published_at' => '', 'name' => 'Test release' );
$update_state = $plugin->check_for_plugin_update( $update_state );
check( '2.3.0' === $update_state->response['site-settings-by-avinash.php']->new_version, 'Newer release offered' );
check( ! isset( $update_state->no_update['site-settings-by-avinash.php'] ), 'New release clears no-update entry' );

// --- Static site cache privacy & guards ---
class MemoryCache extends Avinash_Static_Site_Cache {
	public $clears = 0;
	public $deletes = 0;
	public $prunes = 0;
	public $writes = 0;
	public $deleted_urls = array();
	public function clear(): void { ++$this->clears; }
	public function delete_url( string $url ): void { ++$this->deletes; $this->deleted_urls[] = $url; }
	public function prune_except( array $keep_files ): int { ++$this->prunes; return 0; }
	public function write( string $url, string $html ) { ++$this->writes; return 'cached'; }
	public function path_for_url( string $url ): string { return __DIR__ . '/nonexistent-cache.html'; }
}
$module = Avinash_Static_Site_Module::instance();
$cache = new MemoryCache();
$module->cache = $cache;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = $_COOKIE = array();
check( invoke( $module, 'is_cacheable_request', false ), 'Anonymous public post cacheable' );
foreach ( array( 'wp-postpass_hash', 'comment_author_hash', 'wp_woocommerce_session_test', 'custom_session' ) as $cookie ) {
	$_COOKIE = array( $cookie => 'value' );
	check( ! invoke( $module, 'is_cacheable_request', false ), 'Cookie request excluded: ' . $cookie );
}
$_COOKIE = array();
$queried_post->post_password = 'protected';
check( ! invoke( $module, 'is_cacheable_request', true ), 'Build request cannot cache password-protected post' );
$queried_post->post_password = '';
$queried_post->post_status = 'private';
check( ! invoke( $module, 'is_cacheable_request', true ), 'Build request cannot cache private post' );
$module->handle_post_save( 1, $queried_post, true );
check( 1 === $cache->clears, 'Private transition clears stale public cache' );

// Smart invalidation checks:
$draft_post = (object) array( 'ID' => 77, 'post_status' => 'draft', 'post_type' => 'page', 'post_password' => '' );
$module->track_status_transition( 'draft', 'draft', $draft_post );
$module->handle_post_save( 77, $draft_post, true );
check( 1 === $cache->clears, 'Draft-to-draft edit does not wipe public cache' );

$auto_draft = (object) array( 'ID' => 78, 'post_status' => 'auto-draft', 'post_type' => 'post', 'post_password' => '' );
$module->handle_post_save( 78, $auto_draft, false );
check( 1 === $cache->clears, 'Auto-draft save ignored' );

$menu_item = (object) array( 'ID' => 79, 'post_status' => 'publish', 'post_type' => 'nav_menu_item', 'post_password' => '' );
$module->handle_post_save( 79, $menu_item, true );
check( 1 === $cache->clears, 'Internal nav_menu_item save ignored' );

$edited_page = (object) array( 'ID' => 80, 'post_status' => 'publish', 'post_type' => 'page', 'post_password' => '', 'post_name' => 'about', 'post_parent' => 0 );
$module->track_status_transition( 'publish', 'publish', $edited_page );
$module->handle_post_save( 80, $edited_page, true );
check( 1 === $cache->clears && in_array( 'https://example.org/page/', $cache->deleted_urls, true ), 'In-place published page edit only deletes that URL instead of wiping cache' );

$renamed_page = (object) array( 'ID' => 81, 'post_status' => 'publish', 'post_type' => 'page', 'post_password' => '', 'post_name' => 'about-us', 'post_parent' => 0 );
$module->track_status_transition( 'publish', 'publish', $renamed_page );
$module->track_post_update( 81, $renamed_page, $edited_page );
$module->handle_post_save( 81, $renamed_page, true );
check( 2 === $cache->clears, 'Slug change on published page clears stale old URLs' );

$elementor_tpl = (object) array( 'ID' => 82, 'post_status' => 'publish', 'post_type' => 'elementor_library', 'post_password' => '' );
$module->handle_post_save( 82, $elementor_tpl, true );
check( 3 === $cache->clears, 'Global Elementor template save clears full cache' );

$queried_post->post_status = 'publish';
$module->handle_post_deleted( 1 );
check( 4 === $cache->clears && isset( $hooks['before_delete_post'] ), 'Deletion invalidates before permalink disappears' );
foreach ( array( 'admin', 'ajax', 'json', 'logged_in', 'preview', 'cart', 'checkout', 'account' ) as $flag ) {
	$context[$flag] = true;
	check( ! invoke( $module, 'is_cacheable_request', false ), 'Private context excluded: ' . $flag );
	$context[$flag] = false;
}
$_GET = array( 'avinash_static_build' => 'invalid' );
check( ! invoke( $module, 'is_cacheable_request', false ), 'Invalid build token cannot bypass query exclusion' );
$_GET = array( 'utm_source' => 'google', 'fbclid' => 'abc123' );
check( invoke( $module, 'is_cacheable_request', false ), 'Tracking query params allowed in PHP cache check' );
$_GET = array( 'utm_source' => 'google', 'elementor-preview' => '12' );
check( ! invoke( $module, 'is_cacheable_request', false ), 'Mixed tracking + dynamic query param blocked' );
$_GET = array();

$html = '<html>' . str_repeat( 'public ', 30 ) . '</html>';
http_response_code( 302 );
$module->capture_html( $html );
check( 0 === $cache->writes, 'Redirect response not cached' );
http_response_code( 200 );
$module->capture_html( $html );
check( 1 === $cache->writes, 'Public HTML cached' );

// Safe Elementor bridge injection (case-insensitive, no regex backreference issues).
$form_html = '<html><body><form class="elementor-form">Price $100</form></BODY></html>';
$bridged = $module->prepare_html_for_static_cache( $form_html );
check( false !== strpos( $bridged, 'id="avinash-static-elementor-form-bridge"' ) && false !== strpos( $bridged, 'Price $100' ) && strpos( $bridged, 'avinash-static-elementor-form-bridge' ) < strripos( $bridged, '</body>' ), 'Elementor form bridge injected safely before closing body tag' );

// Stampede lock prevents concurrent double-capture and releases cleanly.
check( invoke( $module, 'acquire_generation_lock', 'https://example.org/lock-test/' ), 'First worker acquires lock' );
invoke( $module, 'release_generation_lock' );
check( invoke( $module, 'acquire_generation_lock', 'https://example.org/lock-test/' ), 'Lock reusable after release' );
invoke( $module, 'release_generation_lock' );

// Zero-downtime rebuild & stale file deletion checks:
$generator = new Avinash_Static_Site_Generator( $cache );
$gen_urls = $generator->get_urls();
check( in_array( 'https://example.org/page/', $gen_urls, true ) && in_array( 'https://example.org/', $gen_urls, true ), 'Keep canonical permalink trailing slashes' );
$discovered_types = $GLOBALS['last_get_posts_args']['post_type'] ?? array();
check( in_array( 'e-landing-page', $discovered_types, true ) && ! in_array( 'attachment', $discovered_types, true ) && ! in_array( 'elementor_library', $discovered_types, true ), 'Prebuild includes Elementor landing pages and excludes attachments/templates' );
check( is_wp_error( $generator->generate_url( 'https://evil.example/page/' ) ) && 0 === $http_calls, 'External build URL blocked before HTTP' );
check( is_wp_error( $generator->generate_url( 'https://example.org/page/' ) ), 'Generator must not cache a response rejected by capture' );
check( 0 === $last_http[1]['redirection'], 'Build token never follows redirect' );
check( 1 === $cache->writes, 'Generator never bypasses capture validation' );
$clears_before_regen = $cache->clears;
$generator->regenerate_all();
check( $clears_before_regen === $cache->clears && 1 === $cache->prunes, 'regenerate_all rebuilds in place and prunes at end without clearing upfront' );

// Disk cache verification: zero wp_options writes + prune_except + list_files + stale rejection.
$options_before_disk = $options;
$disk_cache = new Avinash_Static_Site_Cache();
$disk_cache->clear();
$file_home = $disk_cache->write( 'https://example.org/', '<html>home</html>' );
$file_keep = $disk_cache->write( 'https://example.org/about/', '<html>about</html>' );
$file_drop = $disk_cache->write( 'https://example.org/old/', '<html>old</html>' );
check( ! is_wp_error( $file_home ) && ! is_wp_error( $file_keep ) && ! is_wp_error( $file_drop ), 'Disk cache writes HTML files' );
check( ! isset( $options[ Avinash_Static_Site_Module::CACHE_INDEX_OPTION ] ) && $options_before_disk === $options, 'Disk cache performs zero wp_options writes' );
check( 3 === count( $disk_cache->list_files() ), 'list_files discovers all cached HTML files from disk' );
$pruned = $disk_cache->prune_except( array( $file_home, $file_keep ) );
check( 1 === $pruned && is_file( $file_home ) && is_file( $file_keep ) && ! is_file( $file_drop ), 'prune_except removes only stale files' );
$disk_gen = new Avinash_Static_Site_Generator( $disk_cache );
check( is_wp_error( $disk_gen->generate_url( 'https://example.org/about/' ) ) && ! is_file( $file_keep ), 'Stale cached file deleted when loopback capture does not rewrite it' );
$disk_cache->clear();
check( 0 === count( $disk_cache->list_files() ), 'clear removes all cached HTML files' );

// Single-pass [S=2] rewrite rules & exact regex parity for cookies + queries + headers:
$rewriter = new Avinash_Static_Site_Rewrites();
$strict_rules = $rewriter->rules( array( 'cookie_mode' => 'strict' ) );
check( in_array( 'RewriteCond %{HTTP_COOKIE} !^$', $strict_rules, true ) && 1 === count( array_keys( $strict_rules, 'RewriteRule ^ - [S=2]', true ) ), 'Strict mode uses single-pass [S=2] cookie guard' );

$safe_settings = array( 'cookie_mode' => 'allow_safe', 'ignored_cookies' => Avinash_Static_Site_Module::sanitize_ignored_cookies( "mychat_*\nsupport_banner\nwordpress_logged_in_*\nwp_*\nPHPSESSID\n*\na*" ) );
check( array( 'mychat_*', 'support_banner' ) === $safe_settings['ignored_cookies'], 'Sanitizer keeps valid custom cookies and rejects sensitive/broad entries' );

$allow_rules = $rewriter->rules( $safe_settings );
check( 1 === count( array_keys( $allow_rules, 'RewriteRule ^ - [S=2]', true ) ), 'Allow-safe mode uses single-pass [S=2] guard' );
check( in_array( 'RewriteCond %{REQUEST_FILENAME} -f [OR]', $allow_rules, true ), 'Real static files bypass rewrite checks' );
check( in_array( 'RewriteCond %{HTTP_HOST} !^example\.org$ [NC,OR]', $allow_rules, true ), 'Host check isolates multi-domain docroots' );
check( in_array( 'Header set Cache-Control "public, max-age=0, must-revalidate" env=PSSC_HIT', $allow_rules, true ), 'Cache-Control revalidation header emitted' );
check( in_array( 'Header merge Vary "Accept-Encoding" env=PSSC_HIT', $allow_rules, true ), 'Vary Accept-Encoding header emitted' );
check( in_array( 'Header set X-Robots-Tag "noindex, nofollow" env=PSSC_DIRECT', $allow_rules, true ), 'Direct cache-dir requests marked noindex' );

$deny_lines = array_values( array_filter( $allow_rules, static function ( $line ) { return 0 === strpos( $line, 'RewriteCond %{HTTP_COOKIE} ' ) && 0 !== strpos( $line, 'RewriteCond %{HTTP_COOKIE} !' ); } ) );
$allow_lines = array_values( array_filter( $allow_rules, static function ( $line ) { return 0 === strpos( $line, 'RewriteCond %{HTTP_COOKIE} !' ); } ) );
$query_lines = array_values( array_filter( $allow_rules, static function ( $line ) { return 0 === strpos( $line, 'RewriteCond %{QUERY_STRING} !' ); } ) );
check( 1 === count( $deny_lines ) && 1 === count( $allow_lines ) && 1 === count( $query_lines ), 'Single sensitive-deny, cookie-allow, and query-allow RewriteCond emitted' );

$deny_raw     = substr( $deny_lines[0], strlen( 'RewriteCond %{HTTP_COOKIE} ' ), -strlen( ' [NC,OR]' ) );
$allow_raw    = substr( $allow_lines[0], strlen( 'RewriteCond %{HTTP_COOKIE} !' ) );
$query_raw    = substr( $query_lines[0], strlen( 'RewriteCond %{QUERY_STRING} !' ), -strlen( ' [NC,OR]' ) );
$deny_pattern = '/' . $deny_raw . '/i';
$allow_pattern = '/' . $allow_raw . '/';
$query_pattern = '/' . $query_raw . '/i';
check( false === strpos( $allow_raw, ' ' ) && false === strpos( $query_raw, ' ' ), 'No literal spaces in RewriteCond regexes' );

$cookie_allow_cases = array(
	'' => array(),
	'_ga=GA1.1.123.456' => array( '_ga' => 'GA1.1.123.456' ),
	'_ga=1; _ga_ABC123=GS1.1; _gid=2; _gcl_au=3' => array( '_ga' => '1', '_ga_ABC123' => 'GS1.1', '_gid' => '2', '_gcl_au' => '3' ),
	'_fbp=fb.1; _fbc=fb.2; _clck=abc; TawkConnectionTime=0; twk_uuid_123=xyz' => array( '_fbp' => 'fb.1', '_fbc' => 'fb.2', '_clck' => 'abc', 'TawkConnectionTime' => '0', 'twk_uuid_123' => 'xyz' ),
	'crisp-client%2Fsession%2Fabc=1; intercom-id-xyz=2; hubspotutk=3; cookieyes-consent=yes; cmplz_banner-status=dismissed; __cf_bm=tok' => array( 'crisp-client%2Fsession%2Fabc' => '1', 'intercom-id-xyz' => '2', 'hubspotutk' => '3', 'cookieyes-consent' => 'yes', 'cmplz_banner-status' => 'dismissed', '__cf_bm' => 'tok' ),
	'mychat_state=open; support_banner=1' => array( 'mychat_state' => 'open', 'support_banner' => '1' ),
);
foreach ( $cookie_allow_cases as $header => $cookie_arr ) {
	$php_ok = $module->are_cookies_cacheable( $cookie_arr, $safe_settings );
	$ht_ok  = 1 !== preg_match( $deny_pattern, $header ) && 1 === preg_match( $allow_pattern, $header );
	check( $php_ok && $ht_ok, 'Safe cookie allowed in PHP and .htaccess: ' . ( '' === $header ? '(empty)' : $header ) );
}

$cookie_block_cases = array(
	'wordpress_logged_in_hash=1' => array( 'wordpress_logged_in_hash' => '1' ),
	'_ga=1; wordpress_logged_in_hash=1' => array( '_ga' => '1', 'wordpress_logged_in_hash' => '1' ),
	'wordpress_sec_hash=1' => array( 'wordpress_sec_hash' => '1' ),
	'wp-postpass_hash=1' => array( 'wp-postpass_hash' => '1' ),
	'comment_author_hash=1' => array( 'comment_author_hash' => '1' ),
	'wp_woocommerce_session_test=1' => array( 'wp_woocommerce_session_test' => '1' ),
	'woocommerce_items_in_cart=1' => array( 'woocommerce_items_in_cart' => '1' ),
	'PHPSESSID=abc123' => array( 'PHPSESSID' => 'abc123' ),
	'_ga=1; custom_session=xyz' => array( '_ga' => '1', 'custom_session' => 'xyz' ),
	'_gafoo=1' => array( '_gafoo' => '1' ),
);
foreach ( $cookie_block_cases as $header => $cookie_arr ) {
	$php_blocked = ! $module->are_cookies_cacheable( $cookie_arr, $safe_settings );
	$ht_blocked  = 1 === preg_match( $deny_pattern, $header ) || 1 !== preg_match( $allow_pattern, $header );
	check( $php_blocked && $ht_blocked, 'Sensitive/unknown cookie blocked in PHP and .htaccess: ' . $header );
}

$query_allow_cases = array(
	'' => array(),
	'utm_source=google' => array( 'utm_source' => 'google' ),
	'utm_source=meta&utm_campaign=launch&fbclid=IwAR123' => array( 'utm_source' => 'meta', 'utm_campaign' => 'launch', 'fbclid' => 'IwAR123' ),
	'gclid=xyz&msclkid=1&REF=partner' => array( 'gclid' => 'xyz', 'msclkid' => '1', 'REF' => 'partner' ),
);
foreach ( $query_allow_cases as $qs => $q_arr ) {
	$php_ok = $module->are_query_params_cacheable( $q_arr );
	$ht_ok  = 1 === preg_match( $query_pattern, $qs );
	check( $php_ok && $ht_ok, 'Tracking query allowed in PHP and .htaccess: ' . ( '' === $qs ? '(empty)' : $qs ) );
}

$query_block_cases = array(
	's=hello' => array( 's' => 'hello' ),
	'p=42' => array( 'p' => '42' ),
	'utm_source=google&elementor-preview=12' => array( 'utm_source' => 'google', 'elementor-preview' => '12' ),
	'utm_source=google&page=2' => array( 'utm_source' => 'google', 'page' => '2' ),
	'foo=utm_source' => array( 'foo' => 'utm_source' ),
);
foreach ( $query_block_cases as $qs => $q_arr ) {
	$php_blocked = ! $module->are_query_params_cacheable( $q_arr );
	$ht_blocked  = 1 !== preg_match( $query_pattern, $qs );
	check( $php_blocked && $ht_blocked, 'Dynamic query blocked in PHP and .htaccess: ' . $qs );
}

// Verify Elementor nonce endpoint sets nocache_headers().
$GLOBALS['nocache_calls'] = 0;
function wp_create_nonce( $action ) { return 'nonce123'; }
function wp_send_json_success( $data ) { throw new TestStop( 'json', 200 ); }
stopped( function () use ( $module ) { $module->send_elementor_nonce(); }, 200 );
check( 1 === $GLOBALS['nocache_calls'], 'Elementor nonce endpoint calls nocache_headers()' );

check( ! $module->are_cookies_cacheable( array( '_ga' => '1' ), array( 'cookie_mode' => 'strict' ) ), 'Strict mode blocks _ga in PHP' );
check( ! empty( $hooks['elementor/core/files/clear_cache'] ), 'Elementor CSS regeneration clears static cache' );

$stats = $cache->get_stats( array( array( 'size' => 1024 ), array( 'size' => 2048 ) ) );
check( 2 === $stats['count'] && 3072 === $stats['size'], 'Cache get_stats computes file count and byte total' );
define( 'DONOTCACHEPAGE', true );
check( ! invoke( $module, 'is_cacheable_request', true ), 'Explicit cache opt-out respected' );
$module->capture_html( $html );
check( 1 === $cache->writes, 'Late cache opt-out respected' );
define( 'AVINASH_SITE_SETTINGS_DISABLE_CUSTOM_FUNCTIONS', true );
$options[$key] = array( 'custom_functions' => array( array( 'enabled' => true, 'code' => 'throw new RuntimeException("must not execute");', 'title' => 'Bad code' ) ) );
$plugin->load_custom_functions();
check( empty( $GLOBALS['transients']['avinash_site_settings_php_error'] ), 'Recovery switch prevents code execution' );

echo "PASS: {$checks} regression checks\n";
