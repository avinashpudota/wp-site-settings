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
	 * Marketing and attribution query parameters safe to ignore when serving cached HTML.
	 *
	 * @return string[]
	 */
	public static function ignored_query_params(): array {
		return array(
			'utm_*',
			'fbclid',
			'gclid',
			'gclsrc',
			'dclid',
			'msclkid',
			'mc_cid',
			'mc_eid',
			'yclid',
			'_gl',
			'ref',
		);
	}

	/**
	 * Splits exact names and trailing-"*" prefix patterns into deduplicated lists.
	 *
	 * @param string[] $patterns Raw pattern list.
	 * @return array{exact:string[],prefixes:string[]}
	 */
	public static function parse_patterns( array $patterns ): array {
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
					$prefixes[] = $prefix;
				}
			} else {
				$exact[] = $pattern;
			}
		}

		return array(
			'exact'    => array_values( array_unique( $exact ) ),
			'prefixes' => array_values( array_unique( $prefixes ) ),
		);
	}

	/**
	 * Builds a backtracking-safe PCRE pattern (no literal spaces) matching an HTTP_COOKIE header
	 * where every cookie is present in the safe allowlist.
	 *
	 * @param string[] $patterns Exact names and prefix patterns (ending with "*").
	 */
	public static function build_cookie_allowlist_regex( array $patterns ): string {
		$parsed   = self::parse_patterns( $patterns );
		$branches = self::pattern_name_branches( $parsed, '[^;=]*' );

		if ( empty( $branches ) ) {
			return '^$';
		}

		return '^\s*(?:(?:' . implode( '|', $branches ) . ')[^;]*(?:;\s*|$))*$';
	}

	/**
	 * Builds a backtracking-safe PCRE pattern (no literal spaces) matching an empty query string
	 * or one containing only safe marketing/attribution parameters.
	 *
	 * @param string[]|null $patterns Optional override list; defaults to ignored_query_params().
	 */
	public static function build_query_allowlist_regex( ?array $patterns = null ): string {
		$parsed   = self::parse_patterns( null !== $patterns ? $patterns : self::ignored_query_params() );
		$branches = self::pattern_name_branches( $parsed, '[^&=]*' );

		if ( empty( $branches ) ) {
			return '^$';
		}

		return '^(?:(?:' . implode( '|', $branches ) . ')[^&]*(?:&|$))*$';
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

	/**
	 * Helper to compile exact and prefix name patterns ending in "=".
	 *
	 * @param array{exact:string[],prefixes:string[]} $parsed     Parsed pattern groups.
	 * @param string                                  $prefix_chr Character class matching prefix suffixes.
	 * @return string[]
	 */
	private static function pattern_name_branches( array $parsed, string $prefix_chr ): array {
		$branches = array();
		if ( ! empty( $parsed['exact'] ) ) {
			$branches[] = '(?:' . implode( '|', array_map( static function ( string $item ): string { return preg_quote( $item, '/' ); }, $parsed['exact'] ) ) . ')=';
		}
		if ( ! empty( $parsed['prefixes'] ) ) {
			$branches[] = '(?:' . implode( '|', array_map( static function ( string $item ): string { return preg_quote( $item, '/' ); }, $parsed['prefixes'] ) ) . ')' . $prefix_chr . '=';
		}

		return $branches;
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
	 * Generates optimized single-pass Apache/LiteSpeed rewrite rules for serving static HTML directly.
	 *
	 * @param array|null $settings Optional static site settings override.
	 * @return string[]
	 */
	public function rules( ?array $settings = null ): array {
		$cache_path = $this->cache_url_path();
		$home_parts = wp_parse_url( home_url( '/' ) );
		$home_path  = is_array( $home_parts ) && ! empty( $home_parts['path'] ) ? rtrim( (string) $home_parts['path'], '/' ) : '';
		$host_match = $this->expected_host_pattern( is_array( $home_parts ) ? $home_parts : array() );

		if ( null === $settings ) {
			$stored   = get_option( Avinash_Static_Site_Module::SETTINGS_OPTION, array() );
			$settings = is_array( $stored ) ? $stored : array();
		}

		$cookie_mode = isset( $settings['cookie_mode'] ) && 'strict' === $settings['cookie_mode'] ? 'strict' : 'allow_safe';
		$query_regex = self::build_query_allowlist_regex();
		$uri_prefix  = '' !== $home_path ? preg_quote( $home_path ) : '';
		$cache_regex = preg_quote( $cache_path );

		$rules = array(
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{THE_REQUEST} \s+' . $cache_regex . '(?:/|\s|\?) [NC]',
			'RewriteRule ^ - [E=PSSC_DIRECT:1]',
			'RewriteCond %{REQUEST_METHOD} !^(GET|HEAD)$ [NC,OR]',
		);

		if ( '' !== $host_match ) {
			$rules[] = 'RewriteCond %{HTTP_HOST} !^' . $host_match . '$ [NC,OR]';
		}

		$rules[] = 'RewriteCond %{REQUEST_FILENAME} -f [OR]';
		$rules[] = 'RewriteCond %{REQUEST_URI} ^(?:(?:' . $uri_prefix . ')/(?:wp-admin/|wp-json(?:/|$))|' . $cache_regex . '(?:/|$)) [NC,OR]';
		$rules[] = 'RewriteCond %{REQUEST_URI} \.(?:css|js|mjs|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|eot|map|json|xml|txt|pdf)$ [NC,OR]';
		$rules[] = 'RewriteCond %{QUERY_STRING} !' . $query_regex . ' [NC,OR]';

		if ( 'strict' === $cookie_mode ) {
			$rules[] = 'RewriteCond %{HTTP_COOKIE} !^$';
		} else {
			$extra          = isset( $settings['ignored_cookies'] ) && is_array( $settings['ignored_cookies'] ) ? $settings['ignored_cookies'] : array();
			$patterns       = array_merge( self::default_ignored_cookies(), $extra );
			$allow_regex    = self::build_cookie_allowlist_regex( $patterns );
			$sensitive_deny = self::build_sensitive_cookie_regex();

			$rules[] = 'RewriteCond %{HTTP_COOKIE} ' . $sensitive_deny . ' [NC,OR]';
			$rules[] = 'RewriteCond %{HTTP_COOKIE} !' . $allow_regex;
		}

		// Skip the two cache-serving rules whenever any guard above triggers.
		$rules[] = 'RewriteRule ^ - [S=2]';
		$rules[] = 'RewriteCond %{DOCUMENT_ROOT}' . $cache_path . '/index.html -f';
		$rules[] = 'RewriteRule ^$ ' . $cache_path . '/index.html [E=PSSC_HIT:1,L]';
		$rules[] = 'RewriteCond %{DOCUMENT_ROOT}' . $cache_path . '/$1/index.html -f';
		$rules[] = 'RewriteRule ^(.+?)/?$ ' . $cache_path . '/$1/index.html [E=PSSC_HIT:1,L]';
		$rules[] = '</IfModule>';
		$rules[] = '<IfModule mod_headers.c>';
		$rules[] = 'Header set X-Avinash-Static-Cache "STATIC-HIT" env=PSSC_HIT';
		$rules[] = 'Header set X-Avinash-Static-Cache "STATIC-HIT" env=REDIRECT_PSSC_HIT';
		$rules[] = 'Header set Cache-Control "public, max-age=0, must-revalidate" env=PSSC_HIT';
		$rules[] = 'Header set Cache-Control "public, max-age=0, must-revalidate" env=REDIRECT_PSSC_HIT';
		$rules[] = 'Header merge Vary "Accept-Encoding" env=PSSC_HIT';
		$rules[] = 'Header merge Vary "Accept-Encoding" env=REDIRECT_PSSC_HIT';
		$rules[] = 'Header set X-Robots-Tag "noindex, nofollow" env=PSSC_DIRECT';
		$rules[] = 'Header set X-Robots-Tag "noindex, nofollow" env=REDIRECT_PSSC_DIRECT';
		$rules[] = '</IfModule>';

		return $rules;
	}

	/**
	 * Builds the escaped HTTP_HOST match pattern from home_url() components.
	 *
	 * @param array $home_parts Result of wp_parse_url( home_url( '/' ) ).
	 */
	private function expected_host_pattern( array $home_parts ): string {
		if ( empty( $home_parts['host'] ) ) {
			return '';
		}

		$host   = strtolower( (string) $home_parts['host'] );
		$scheme = isset( $home_parts['scheme'] ) ? strtolower( (string) $home_parts['scheme'] ) : '';
		$port   = isset( $home_parts['port'] ) ? (int) $home_parts['port'] : 0;

		if ( $port > 0 && ! ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) ) {
			$host .= ':' . $port;
		}

		return preg_quote( $host, '/' );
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
