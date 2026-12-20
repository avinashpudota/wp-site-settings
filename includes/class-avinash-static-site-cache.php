<?php
/**
 * Static HTML cache storage for Site Settings.
 *
 * @package Site_Settings_By_Avinash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Avinash_Static_Site_Cache {
	private $root = '';
	private $normalized_root = '';
	private $base_url = '';
	private $home_path = '';

	public function __construct() {
		$uploads               = wp_upload_dir();
		$this->root            = trailingslashit( $uploads['basedir'] ) . 'pssc-cache';
		$this->normalized_root = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $this->root ) : str_replace( '\\', '/', $this->root );
		$this->base_url        = trailingslashit( $uploads['baseurl'] ) . 'pssc-cache';
		$home_path             = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$this->home_path       = $home_path ? rtrim( (string) $home_path, '/' ) : '';
	}

	public function root(): string {
		return $this->root;
	}

	public function base_url(): string {
		return $this->base_url;
	}

	public function ensure_cache_dir(): void {
		if ( ! is_dir( $this->root ) ) {
			wp_mkdir_p( $this->root );
		}

		$index = trailingslashit( $this->root ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	public function write( string $url, string $html ) {
		$this->ensure_cache_dir();

		$file = $this->path_for_url( $url );
		$dir  = dirname( $file );

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$tmp = tempnam( $dir, 'avinash-' );
		if ( false === $tmp ) {
			return new WP_Error( 'avinash_static_write_failed', __( 'Could not create a cache file.', 'site-settings-by-avinash' ) );
		}
		$written = file_put_contents( $tmp, $html, LOCK_EX );
		// tempnam creates mode 0600; static web servers may use a separate user.
		chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		if ( strlen( $html ) !== $written || ! rename( $tmp, $file ) ) {
			@unlink( $tmp );
			return new WP_Error( 'avinash_static_write_failed', __( 'Could not write the cache file.', 'site-settings-by-avinash' ) );
		}

		clearstatcache( true, $file );

		return $file;
	}

	public function delete_url( string $url ): void {
		$file = $this->path_for_url( $url );
		if ( file_exists( $file ) ) {
			@unlink( $file );
			clearstatcache( true, $file );
		}
	}

	public function clear(): void {
		$this->ensure_cache_dir();
		$this->remove_files_except( array() );
	}

	/**
	 * Deletes cached HTML files not in $keep_files and removes empty subdirectories.
	 *
	 * @param string[] $keep_files Absolute paths to retain.
	 * @return int Number of deleted cache files.
	 */
	public function prune_except( array $keep_files ): int {
		if ( ! is_dir( $this->root ) ) {
			return 0;
		}

		$keep = array();
		foreach ( $keep_files as $path ) {
			$keep[ $this->normalize_path( (string) $path ) ] = true;
		}

		return $this->remove_files_except( $keep );
	}

	/**
	 * Returns total cached file count and cumulative size in bytes.
	 *
	 * @param array|null $files Optional prefetched output from list_files().
	 * @return array{count:int,size:int}
	 */
	public function get_stats( ?array $files = null ): array {
		if ( null === $files && ! is_dir( $this->root ) ) {
			return array(
				'count' => 0,
				'size'  => 0,
			);
		}
		$list = null !== $files ? $files : $this->list_files();
		$size = 0;

		foreach ( $list as $file ) {
			$size += max( 0, (int) ( $file['size'] ?? 0 ) );
		}

		return array(
			'count' => count( $list ),
			'size'  => $size,
		);
	}

	public function list_files(): array {
		if ( ! is_dir( $this->root ) ) {
			return array();
		}

		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->root, FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() || 'html' !== strtolower( $item->getExtension() ) ) {
				continue;
			}

			$path    = $item->getPathname();
			$files[] = array(
				'url'          => $this->url_for_file( $path ),
				'path'         => $path,
				'relative'     => $this->relative_path( $path ),
				'generated_at' => $item->getMTime(),
				'size'         => $item->getSize(),
			);
		}

		usort(
			$files,
			static function ( array $a, array $b ): int {
				return (int) $b['generated_at'] - (int) $a['generated_at'];
			}
		);

		return $files;
	}

	public function path_for_url( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$path = $path ? (string) $path : '/';

		if ( $this->home_path && 0 === strpos( $path, $this->home_path . '/' ) ) {
			$path = substr( $path, strlen( $this->home_path ) );
		} elseif ( $this->home_path && $path === $this->home_path ) {
			$path = '/';
		}

		$path     = trim( $path, '/' );
		$segments = array();

		if ( '' !== $path ) {
			foreach ( explode( '/', $path ) as $segment ) {
				$segment = sanitize_file_name( rawurldecode( $segment ) );
				if ( '' !== $segment && '.' !== $segment && '..' !== $segment ) {
					$segments[] = $segment;
				}
			}
		}

		if ( empty( $segments ) ) {
			return trailingslashit( $this->root ) . 'index.html';
		}

		return trailingslashit( $this->root ) . implode( '/', $segments ) . '/index.html';
	}

	/**
	 * @param array<string,bool> $keep Map of normalized absolute file paths to retain.
	 */
	private function remove_files_except( array $keep ): int {
		if ( ! is_dir( $this->root ) ) {
			return 0;
		}

		$deleted  = 0;
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( 'index.php' === $item->getFilename() ) {
				continue;
			}

			$pathname = $item->getPathname();
			if ( $item->isDir() ) {
				@rmdir( $pathname );
			} elseif ( ! isset( $keep[ $this->normalize_path( $pathname ) ] ) ) {
				if ( @unlink( $pathname ) ) {
					++$deleted;
				}
			}
		}

		return $deleted;
	}

	private function normalize_path( string $path ): string {
		return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
	}

	private function relative_path( string $path ): string {
		return ltrim( str_replace( $this->normalized_root, '', $this->normalize_path( $path ) ), '/' );
	}

	private function url_for_file( string $file ): string {
		$relative = $this->relative_path( $file );
		$relative = preg_replace( '#/index\.html$#', '/', $relative );

		if ( 'index.html' === $relative ) {
			$relative = '';
		}

		return home_url( '/' . ltrim( (string) $relative, '/' ) );
	}
}
