<?php
/**
 * Database inspection, cleanup, and table optimization utilities.
 *
 * @package Site_Settings_By_Avinash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Avinash_DB_Optimizer {
	/**
	 * Whether the current user may inspect or optimize database-wide tables.
	 * On multisite, shared database tables require network administrator privileges.
	 */
	public function can_manage_shared_tables(): bool {
		return ! is_multisite() || current_user_can( 'manage_network_options' );
	}

	/**
	 * Deletes post revisions in batches and automatically optimizes posts & postmeta tables.
	 *
	 * @return array{deleted:int,optimized_tables:string[],failed_tables:string[],skipped_optimize:bool,message:string,type:string}
	 */
	public function delete_post_revisions(): array {
		global $wpdb;

		$deleted = 0;

		do {
			$batch_deleted = 0;
			$revision_ids  = get_posts(
				array(
					'post_type'      => 'revision',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 200,
					'no_found_rows'  => true,
				)
			);

			if ( ! is_array( $revision_ids ) ) {
				break;
			}

			foreach ( $revision_ids as $revision_id ) {
				if ( wp_delete_post_revision( (int) $revision_id ) ) {
					++$deleted;
					++$batch_deleted;
				}
			}
		} while ( 200 === count( $revision_ids ) && $batch_deleted > 0 );

		$optimized_tables = array();
		$failed_tables    = array();
		$skipped_optimize = false;

		if ( $this->can_manage_shared_tables() ) {
			$targets = array_values( array_unique( array_filter( array( (string) $wpdb->posts, (string) $wpdb->postmeta ) ) ) );

			foreach ( $targets as $table_name ) {
				$result = $this->optimize_table( $table_name );
				if ( ! empty( $result['success'] ) ) {
					$optimized_tables[] = $table_name;
				} else {
					$failed_tables[] = $table_name;
				}
			}
		} else {
			$skipped_optimize = true;
		}

		$message = sprintf(
			/* translators: %d: Number of deleted revisions. */
			_n( '%d post revision deleted.', '%d post revisions deleted.', $deleted, 'site-settings-by-avinash' ),
			$deleted
		);

		$type = 'success';

		if ( ! empty( $optimized_tables ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: Comma-separated database table names. */
				__( 'Automatically optimized: %s.', 'site-settings-by-avinash' ),
				implode( ', ', $optimized_tables )
			);
		}

		if ( ! empty( $failed_tables ) ) {
			$type     = 'error';
			$message .= ' ' . sprintf(
				/* translators: %s: Comma-separated database table names. */
				__( 'Could not optimize: %s. Check database permissions.', 'site-settings-by-avinash' ),
				implode( ', ', $failed_tables )
			);
		} elseif ( $skipped_optimize ) {
			$message .= ' ' . __( 'Shared posts and postmeta table optimization requires network administrator privileges.', 'site-settings-by-avinash' );
		}

		return array(
			'deleted'          => $deleted,
			'optimized_tables' => $optimized_tables,
			'failed_tables'    => $failed_tables,
			'skipped_optimize' => $skipped_optimize,
			'message'          => $message,
			'type'             => $type,
		);
	}

	/**
	 * Deletes unapproved comments in batches.
	 *
	 * @return array{deleted:int,message:string,type:string}
	 */
	public function delete_unapproved_comments(): array {
		$deleted = 0;

		do {
			$batch_deleted = 0;
			$comment_ids   = get_comments(
				array(
					'status' => 'hold',
					'fields' => 'ids',
					'number' => 200,
				)
			);

			if ( ! is_array( $comment_ids ) ) {
				break;
			}

			foreach ( $comment_ids as $comment_id ) {
				if ( wp_delete_comment( (int) $comment_id, true ) ) {
					++$deleted;
					++$batch_deleted;
				}
			}
		} while ( 200 === count( $comment_ids ) && $batch_deleted > 0 );

		return array(
			'deleted' => $deleted,
			'message' => sprintf(
				/* translators: %d: Number of deleted comments. */
				_n( '%d unapproved comment deleted.', '%d unapproved comments deleted.', $deleted, 'site-settings-by-avinash' ),
				$deleted
			),
			'type'    => 'success',
		);
	}

	/**
	 * Removes expired transient options and their timeout entries.
	 *
	 * @return array{deleted:int,message:string,type:string}
	 */
	public function delete_expired_transients(): array {
		$expired = $this->get_expired_transient_timeout_names();

		foreach ( $expired as $timeout_name ) {
			$transient_name = str_replace(
				array( '_transient_timeout_', '_site_transient_timeout_' ),
				array( '_transient_', '_site_transient_' ),
				$timeout_name
			);

			delete_option( $transient_name );
			delete_option( $timeout_name );
		}

		$count = count( $expired );

		return array(
			'deleted' => $count,
			'message' => sprintf(
				/* translators: %d: Number of expired transients. */
				_n( '%d expired transient removed.', '%d expired transients removed.', $count, 'site-settings-by-avinash' ),
				$count
			),
			'type'    => 'success',
		);
	}

	/**
	 * Runs OPTIMIZE TABLE on a validated table in the current database.
	 *
	 * @return array{success:bool,table:string,message:string}
	 */
	public function optimize_table( string $table_name ): array {
		global $wpdb;

		if ( '' === $table_name || ! $this->database_table_exists( $table_name ) ) {
			return array(
				'success' => false,
				'table'   => $table_name,
				'message' => __( 'Select a valid database table to optimize.', 'site-settings-by-avinash' ),
			);
		}

		$escaped_table = '`' . str_replace( '`', '``', $table_name ) . '`';
		$sql           = "OPTIMIZE TABLE {$escaped_table}";

		if ( method_exists( $wpdb, 'get_results' ) ) {
			$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! empty( $wpdb->last_error ) || false === $rows || null === $rows ) {
				return array(
					'success' => false,
					'table'   => $table_name,
					'message' => __( 'Table optimization failed. Check database permissions.', 'site-settings-by-avinash' ),
				);
			}

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$msg_type = strtolower( (string) ( $row['Msg_type'] ?? '' ) );
					if ( 'error' === $msg_type ) {
						$detail = (string) ( $row['Msg_text'] ?? __( 'Unknown error.', 'site-settings-by-avinash' ) );
						return array(
							'success' => false,
							'table'   => $table_name,
							'message' => sprintf(
								/* translators: 1: Table name, 2: Database error message. */
								__( 'Could not optimize %1$s: %2$s', 'site-settings-by-avinash' ),
								$table_name,
								$detail
							),
						);
					}
				}
			}

			return array(
				'success' => true,
				'table'   => $table_name,
				'message' => sprintf(
					/* translators: %s: Database table name. */
					__( '%s optimized successfully.', 'site-settings-by-avinash' ),
					$table_name
				),
			);
		}

		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( false === $result || ! empty( $wpdb->last_error ) ) {
			return array(
				'success' => false,
				'table'   => $table_name,
				'message' => __( 'Table optimization failed. Check database permissions.', 'site-settings-by-avinash' ),
			);
		}

		return array(
			'success' => true,
			'table'   => $table_name,
			'message' => sprintf(
				/* translators: %s: Database table name. */
				__( '%s optimized successfully.', 'site-settings-by-avinash' ),
				$table_name
			),
		);
	}

	/**
	 * Optimizes every table in the current database.
	 *
	 * @return array{optimized:int,failed:int,message:string,type:string}
	 */
	public function optimize_all_tables(): array {
		$tables    = $this->get_database_tables();
		$optimized = 0;
		$failed    = 0;

		foreach ( $tables as $table ) {
			$result = $this->optimize_table( (string) $table['name'] );
			if ( ! empty( $result['success'] ) ) {
				++$optimized;
			} else {
				++$failed;
			}
		}

		if ( empty( $tables ) ) {
			return array(
				'optimized' => 0,
				'failed'    => 0,
				'message'   => __( 'No database tables were available to optimize.', 'site-settings-by-avinash' ),
				'type'      => 'error',
			);
		}

		$message = sprintf(
			/* translators: 1: Optimized count, 2: Total table count. */
			__( 'Optimized %1$d of %2$d database table(s).', 'site-settings-by-avinash' ),
			$optimized,
			count( $tables )
		);

		if ( $failed > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: Failed count. */
				__( '%d table(s) could not be optimized.', 'site-settings-by-avinash' ),
				$failed
			);
		}

		return array(
			'optimized' => $optimized,
			'failed'    => $failed,
			'message'   => $message,
			'type'      => 0 === $failed ? 'success' : 'error',
		);
	}

	/**
	 * Returns compact metrics for the Move to Live dashboard widget and overview.
	 *
	 * @return array{revision_count:?int,db_size:string,error:bool}
	 */
	public function get_metrics( ?array $tables = null ): array {
		$revision_count = $this->get_revision_count();

		return array(
			'revision_count' => $revision_count,
			'db_size'        => $this->get_database_size( $tables ),
			'error'          => null === $revision_count,
		);
	}

	/**
	 * Returns the current post revision count, or null if the query failed.
	 */
	public function get_revision_count(): ?int {
		global $wpdb;
		$raw = $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'revision'" );

		if ( ! empty( $wpdb->last_error ) || null === $raw || false === $raw ) {
			return null;
		}

		return max( 0, (int) $raw );
	}

	/**
	 * Returns the number of unapproved comments waiting moderation.
	 */
	public function get_unapproved_comment_count(): int {
		global $wpdb;

		return max( 0, (int) $wpdb->get_var( "SELECT COUNT(comment_ID) FROM {$wpdb->comments} WHERE comment_approved = '0'" ) );
	}

	/**
	 * Returns expired and total transient timeout option counts.
	 *
	 * @return array{expired:int,total:int}
	 */
	public function get_transient_counts(): array {
		global $wpdb;

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(option_id) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' ) . '%'
			)
		);

		return array(
			'expired' => count( $this->get_expired_transient_timeout_names() ),
			'total'   => $total,
		);
	}

	/**
	 * Returns option names for expired transient timeouts.
	 *
	 * @return string[]
	 */
	public function get_expired_transient_timeout_names(): array {
		global $wpdb;

		$now   = time();
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				WHERE (option_name LIKE %s OR option_name LIKE %s)
				AND option_value < %d",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' ) . '%',
				$now
			)
		);

		return is_array( $names ) ? $names : array();
	}

	/**
	 * Computes total database size from a prefetched table list or information_schema.
	 */
	public function get_database_size( ?array $tables = null ): string {
		if ( ! $this->can_manage_shared_tables() ) {
			return __( 'Network administrator access required', 'site-settings-by-avinash' );
		}

		$bytes = 0.0;

		if ( is_array( $tables ) ) {
			foreach ( $tables as $table ) {
				$bytes += max( 0, (float) ( $table['size'] ?? 0 ) );
			}
		} else {
			global $wpdb;
			$bytes = (float) $wpdb->get_var( 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = DATABASE()' );
			if ( ! empty( $wpdb->last_error ) ) {
				return __( 'Unavailable', 'site-settings-by-avinash' );
			}
		}

		if ( $bytes <= 0 ) {
			return __( 'Unavailable', 'site-settings-by-avinash' );
		}

		return size_format( $bytes, 1 );
	}

	/**
	 * Lists tables and storage stats for the current database.
	 */
	public function get_database_tables(): array {
		if ( ! $this->can_manage_shared_tables() ) {
			return array();
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			'SELECT table_name, engine, table_rows, data_length, index_length, data_free
			FROM information_schema.TABLES
			WHERE table_schema = DATABASE()
			ORDER BY table_name ASC',
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$tables = array();

		foreach ( $rows as $row ) {
			$data_length  = max( 0, (int) ( $row['data_length'] ?? 0 ) );
			$index_length = max( 0, (int) ( $row['index_length'] ?? 0 ) );
			$overhead     = max( 0, (int) ( $row['data_free'] ?? 0 ) );

			$tables[] = array(
				'name'         => (string) ( $row['table_name'] ?? '' ),
				'engine'       => (string) ( $row['engine'] ?? __( 'Unknown', 'site-settings-by-avinash' ) ),
				'rows'         => max( 0, (int) ( $row['table_rows'] ?? 0 ) ),
				'data_length'  => $data_length,
				'index_length' => $index_length,
				'size'         => $data_length + $index_length,
				'overhead'     => $overhead,
			);
		}

		return $tables;
	}

	/**
	 * Checks whether a table exists in the current database schema.
	 */
	public function database_table_exists( string $table_name ): bool {
		global $wpdb;

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT table_name FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name = %s LIMIT 1',
				$table_name
			)
		);

		return $found === $table_name;
	}
}
