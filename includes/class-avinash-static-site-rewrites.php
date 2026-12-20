<?php
/**
 * LiteSpeed/Apache rewrite rules for the static site module.
 *
 * @package Site_Settings_By_Avinash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Avinash_Static_Site_Rewrites {
	const MARKER = 'Personal Static Site Cache';

	/**
	 * Cookie prefixes that must always bypass static cache for security and session integrity.
	 *
	 * @return string[]
	 */
	public static function sensitive_cookie_prefixes(): array {
		return array(
			'wordpress_logged_in_',
			'wordpress_sec_',
			'wp-postpass_',
			'comment_author_',
			'wp_woocommerce_session_',
			'woocommerce_',
			'PHPSESSID',
			'wp-settings-',
			'edd_',
			'mepr_',
			'pmpro_',
		);
	}

	/**
	 * Default non-sensitive analytics, ad-tracking, chat-widget, and consent cookies
	 * that are safe to ignore when serving anonymous static HTML.
	 * Entries ending with "*" match by prefix; all others match exact cookie names.
	 *
	 * @return string[]
	 */
	public static function default_ignored_cookies(): array {
		return array(
			// Google Analytics, GTM, Google Ads.
			'_ga',
			'_ga_*',
			'_gid',
			'_gat',
			'_gat_*',
			'_gcl_*',
			'__utm*',
			// Meta, Microsoft Clarity, Bing, LinkedIn, TikTok, Hotjar.
			'_fbp',
			'_fbc',
			'_clck',
			'_clsk',
			'_uetsid',
			'_uetvid',
			'_ttp',
			'_tt_*',
			'_hj*',
			'li_fat_id',
			'bcookie',
			'lidc',
			// Popular chat widgets (Tawk.to, Crisp, Intercom, HubSpot, Drift, Zendesk, LiveChat, Tidio).
			'TawkConnectionTime',
			'twk_*',
			'crisp-client*',
			'intercom-*',
			'hubspotutk',
			'__hs*',
			'driftt_*',
			'__zlcmid',
			'__lc*',
			'tidio_*',
			// Cookie consent banners & Cloudflare bot/CDN cookies.
			'cookielawinfo-*',
			'cmplz_*',
			'cookieyes-*',
			'wpconsent_*',
			'borlabs-cookie',
			'__cf_bm',
			'cf_clearance',
		);
	}

	/**
	 * Builds a backtracking-safe PCRE pattern (no literal spaces) matching an HTTP_COOKIE header
	 * where every cookie is present in the safe allowlist.
	 *
	 * @param string[] $patterns Exact names and prefix patterns (ending with "*").
	 */
	public static function build_cookie_allowlist_regex( array $patterns ): string {
		$exact    = array();
		$prefixes = array();

		foreach ( $patterns as $pattern ) {
			$pattern = trim( (string) $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			if ( '*' === substr( $pattern, -1 ) ) {
				$prefix = substr( $pattern, 0, -1 );
				if ( '' !== $prefix ) {
					$prefixes[] = preg_quote( $prefix, '/' );
				}
			} else {
				$exact[] = preg_quote( $pattern, '/' );
			}
		}

		$exact    = array_values( array_unique( $exact ) );
		$prefixes = array_values( array_unique( $prefixes ) );

		if ( empty( $exact ) && empty( $prefixes ) ) {
			return '^$';
		}

		$name_branches = array();
		if ( ! empty( $exact ) ) {
			$name_branches[] = '(?:' . implode( '|', $exact ) . ')=';
		}
		if ( ! empty( $prefixes ) ) {
			$name_branches[] = '(?:' . implode( '|', $prefixes ) . ')[^;=]*=';
		}

		return '^\s*(?:(?:' . implode( '|', $name_branches ) . ')[^;]*(?:;\s*|$))*$';
	}

	/**
	 * Builds the negative regex matching any sensitive WP/auth/commerce/session cookie.
	 */
	public static function build_sensitive_cookie_regex(): string {
		$escaped = array_map(
			static function ( string $prefix ): string {
				return preg_quote( $prefix, '/' );
			},
			self::sensitive_cookie_prefixes()
		);

		return '(^|;\s*)(' . implode( '|', $escaped ) . ')';
	}

	public function install( ?array $settings = null ) {
		$file = $this->htaccess_file();
		if ( ! $file ) {
			return new WP_Error( 'avinash_static_no_htaccess', __( 'Could not locate .htaccess.', 'site-settings-by-avinash' ) );
		}

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		$rules  = $this->rules( $settings );
		$exists = false;
		if ( file_exists( $file ) ) {
			$content = file_get_contents( $file );
			if ( false !== $content && false !== strpos( $content, '# BEGIN ' . self::MARKER ) ) {
				$exists = true;
			}
		}

		if ( ! $exists ) {
			$block   = array();
			$block[] = '# BEGIN ' . self::MARKER;
			foreach ( $rules as $rule ) {
				$block[] = $rule;
			}
			$block[]   = '# END ' . self::MARKER;
			$block_str = implode( "\n", $block ) . "\n\n";

			$existing_content = file_exists( $file ) ? file_get_contents( $file ) : '';
			$result           = file_put_contents( $file, $block_str . ( false !== $existing_content ? $existing_content : '' ), LOCK_EX );
		} else {
			$result = insert_with_markers( $file, self::MARKER, $rules );
		}

		return $result ? true : new WP_Error( 'avinash_static_rewrite_failed', __( 'Could not write static cache rules to .htaccess.', 'site-settings-by-avinash' ) );
	}

	public function remove() {
		$file = $this->htaccess_file();
		if ( ! $file || ! file_exists( $file ) ) {
			return true;
		}

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		insert_with_markers( $file, self::MARKER, array() );

		return true;
	}

	/**
	 * Generates Apache/LiteSpeed rewrite rules for serving static HTML directly.
	 *
	 * @param array|null $settings Optional static site settings override.
	 * @return string[]
	 */
	public function rules( ?array $settings = null ): array {
		$cache_path = $this->cache_url_path();

		if ( null === $settings ) {
			$stored   = get_option( Avinash_Static_Site_Module::SETTINGS_OPTION, array() );
			$settings = is_array( $stored ) ? $stored : array();
		}

		$cookie_mode = isset( $settings['cookie_mode'] ) && 'strict' === $settings['cookie_mode'] ? 'strict' : 'allow_safe';
		$cookie_conds = array();

		if ( 'strict' === $cookie_mode ) {
			$cookie_conds[] = 'RewriteCond %{HTTP_COOKIE} ^$';
		} else {
			$extra          = isset( $settings['ignored_cookies'] ) && is_array( $settings['ignored_cookies'] ) ? $settings['ignored_cookies'] : array();
			$patterns       = array_merge( self::default_ignored_cookies(), $extra );
			$allow_regex    = self::build_cookie_allowlist_regex( $patterns );
			$sensitive_deny = self::build_sensitive_cookie_regex();

			$cookie_conds[] = 'RewriteCond %{HTTP_COOKIE} !' . $sensitive_deny . ' [NC]';
			$cookie_conds[] = 'RewriteCond %{HTTP_COOKIE} ' . $allow_regex;
		}

		$common_prefix = array_merge(
			array(
				'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$ [NC]',
				'RewriteCond %{QUERY_STRING} ^$',
			),
			$cookie_conds,
			array(
				'RewriteCond %{REQUEST_URI} !^/wp-admin/ [NC]',
				'RewriteCond %{REQUEST_URI} !^/wp-json/? [NC]',
			)
		);

		$rules = array(
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
		);

		$rules = array_merge(
			$rules,
			$common_prefix,
			array(
				'RewriteCond %{DOCUMENT_ROOT}' . $cache_path . '/index.html -f',
				'RewriteRule ^$ ' . $cache_path . '/index.html [E=PSSC_HIT:1,L]',
			),
			$common_prefix,
			array(
				'RewriteCond %{DOCUMENT_ROOT}' . $cache_path . '/$1/index.html -f',
				'RewriteRule ^(.+?)/?$ ' . $cache_path . '/$1/index.html [E=PSSC_HIT:1,L]',
			),
			array(
				'</IfModule>',
				'<IfModule mod_headers.c>',
				'Header set X-Avinash-Static-Cache "STATIC-HIT" env=PSSC_HIT',
				'Header set X-Avinash-Static-Cache "STATIC-HIT" env=REDIRECT_PSSC_HIT',
				'</IfModule>',
			)
		);

		return $rules;
	}

	private function htaccess_file(): string {
		return defined( 'ABSPATH' ) ? trailingslashit( ABSPATH ) . '.htaccess' : '';
	}

	private function cache_url_path(): string {
		$uploads = wp_upload_dir();
		$path    = wp_parse_url( trailingslashit( $uploads['baseurl'] ) . 'pssc-cache', PHP_URL_PATH );

		return '/' . trim( (string) $path, '/' );
	}
}
