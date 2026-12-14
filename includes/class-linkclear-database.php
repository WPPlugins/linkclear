<?php
/**
 * Database schema and query repository for LinkClear.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Manages custom indexed tables for deduplicated URLs and post occurrences.
 */
class Database {

	/**
	 * Returns the prefixed URLs table name.
	 *
	 * @return string
	 */
	public static function urls_table() {
		global $wpdb;
		return $wpdb->prefix . 'linkclear_urls';
	}

	/**
	 * Returns the prefixed occurrences table name.
	 *
	 * @return string
	 */
	public static function occurrences_table() {
		global $wpdb;
		return $wpdb->prefix . 'linkclear_occurrences';
	}

	/**
	 * Creates or updates custom database tables via dbDelta.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate   = $wpdb->get_charset_collate();
		$urls_table        = self::urls_table();
		$occurrences_table = self::occurrences_table();

		$sql_urls = "CREATE TABLE {$urls_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(64) NOT NULL,
			url text NOT NULL,
			host varchar(255) NOT NULL DEFAULT '',
			is_internal tinyint(1) NOT NULL DEFAULT 0,
			http_status smallint(6) DEFAULT NULL,
			bucket varchar(24) NOT NULL DEFAULT 'pending',
			final_url text DEFAULT NULL,
			redirect_count tinyint(3) unsigned NOT NULL DEFAULT 0,
			error_code varchar(64) DEFAULT NULL,
			retry_count tinyint(3) unsigned NOT NULL DEFAULT 0,
			last_checked_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY host (host),
			KEY bucket (bucket),
			KEY last_checked_at (last_checked_at)
		) {$charset_collate};";

		$sql_occurrences = "CREATE TABLE {$occurrences_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_id bigint(20) unsigned NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			object_type varchar(32) NOT NULL DEFAULT 'post',
			field_context varchar(64) NOT NULL DEFAULT 'post_content',
			anchor_text varchar(255) NOT NULL DEFAULT '',
			raw_url text NOT NULL,
			PRIMARY KEY  (id),
			KEY url_id (url_id),
			KEY object_id (object_id)
		) {$charset_collate};";

		dbDelta( $sql_urls );
		dbDelta( $sql_occurrences );

		update_option( 'linkclear_db_version', LINKCLEAR_DB_VERSION );
	}

	/**
	 * Inserts or retrieves an existing deduplicated URL record by its SHA-256 hash.
	 *
	 * @param string $canonical_url Canonicalized URL.
	 * @param string $host          Parsed hostname.
	 * @param bool   $is_internal   Whether the URL belongs to the local site.
	 * @return int URL record ID, or 0 on failure.
	 */
	public static function upsert_url( $canonical_url, $host, $is_internal ) {
		global $wpdb;

		$table    = self::urls_table();
		$url_hash = Url_Canonicalizer::hash( $canonical_url );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE url_hash = %s LIMIT 1',
				$table,
				$url_hash
			)
		);

		if ( $existing_id ) {
			return (int) $existing_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table,
			array(
				'url_hash'    => $url_hash,
				'url'         => $canonical_url,
				'host'        => substr( strtolower( $host ), 0, 255 ),
				'is_internal' => $is_internal ? 1 : 0,
				'bucket'      => 'pending',
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			// Handle race condition if another process inserted the same hash concurrently.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$race_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE url_hash = %s LIMIT 1',
					$table,
					$url_hash
				)
			);
			return $race_id ? (int) $race_id : 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Replaces all occurrences for a given object (post, page, etc.) cleanly.
	 *
	 * @param int    $object_id   Object ID.
	 * @param string $object_type Object type (e.g. 'post', 'page').
	 * @param array  $items       List of extracted occurrence arrays.
	 * @return void
	 */
	public static function replace_occurrences_for_object( $object_id, $object_type, array $items ) {
		global $wpdb;

		$table = self::occurrences_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			array(
				'object_id'   => (int) $object_id,
				'object_type' => sanitize_key( $object_type ),
			),
			array( '%d', '%s' )
		);

		foreach ( $items as $item ) {
			if ( empty( $item['url_id'] ) || empty( $item['raw_url'] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$table,
				array(
					'url_id'        => (int) $item['url_id'],
					'object_id'     => (int) $object_id,
					'object_type'   => sanitize_key( $object_type ),
					'field_context' => sanitize_key( $item['field_context'] ?? 'post_content' ),
					'anchor_text'   => mb_substr( sanitize_text_field( $item['anchor_text'] ?? '' ), 0, 255 ),
					'raw_url'       => $item['raw_url'],
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s' )
			);
		}
	}

	/**
	 * Fetches pending URLs to check in the current micro-batch.
	 *
	 * @param int $limit Maximum number of URLs to fetch.
	 * @return array<int, object>
	 */
	public static function get_pending_urls( $limit = 8 ) {
		global $wpdb;

		$table = self::urls_table();
		$limit = max( 1, min( 50, absint( $limit ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE bucket = %s ORDER BY id ASC LIMIT %d',
				$table,
				'pending',
				$limit
			)
		);
	}

	/**
	 * Retrieves a single URL row by ID.
	 *
	 * @param int $url_id URL ID.
	 * @return object|null
	 */
	public static function get_url_by_id( $url_id ) {
		global $wpdb;

		$table = self::urls_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d LIMIT 1',
				$table,
				absint( $url_id )
			)
		);
	}

	/**
	 * Updates the HTTP check result for a URL record.
	 *
	 * @param int   $url_id URL ID.
	 * @param array $data   Result fields: http_status, bucket, final_url, redirect_count, error_code, retry_count.
	 * @return bool
	 */
	public static function update_url_result( $url_id, array $data ) {
		global $wpdb;

		$table = self::urls_table();

		$update_data = array(
			'http_status'     => isset( $data['http_status'] ) ? (int) $data['http_status'] : null,
			'bucket'          => sanitize_key( $data['bucket'] ?? 'broken' ),
			'final_url'       => isset( $data['final_url'] ) ? $data['final_url'] : null,
			'redirect_count'  => isset( $data['redirect_count'] ) ? absint( $data['redirect_count'] ) : 0,
			'error_code'      => isset( $data['error_code'] ) ? substr( sanitize_text_field( $data['error_code'] ), 0, 64 ) : null,
			'retry_count'     => isset( $data['retry_count'] ) ? absint( $data['retry_count'] ) : 0,
			'last_checked_at' => current_time( 'mysql', true ),
		);

		$formats = array(
			is_null( $update_data['http_status'] ) ? '%s' : '%d',
			'%s',
			is_null( $update_data['final_url'] ) ? '%s' : '%s',
			'%d',
			'%s',
			'%d',
			'%s',
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$table,
			$update_data,
			array( 'id' => absint( $url_id ) ),
			$formats,
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Returns counts grouped by bucket.
	 *
	 * @return array<string, int>
	 */
	public static function get_bucket_counts() {
		global $wpdb;

		$table  = self::urls_table();
		$counts = array(
			'pending'     => 0,
			'ok'          => 0,
			'broken'      => 0,
			'bot_blocked' => 0,
			'redirect'    => 0,
			'ignored'     => 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT bucket, COUNT(*) AS total FROM %i GROUP BY bucket',
				$table
			)
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $counts[ $row->bucket ] ) ) {
					$counts[ $row->bucket ] = (int) $row->total;
				}
			}
		}

		return $counts;
	}

	/**
	 * Truncates both LinkClear tables for a fresh scan.
	 *
	 * @return void
	 */
	public static function reset_all() {
		global $wpdb;

		$urls_table        = self::urls_table();
		$occurrences_table = self::occurrences_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $occurrences_table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $urls_table ) );
	}

	/**
	 * Updates a URL's bucket (e.g. 'ignored' or 'pending').
	 *
	 * @param int    $url_id URL ID.
	 * @param string $bucket Target bucket.
	 * @return bool
	 */
	public static function set_bucket( $url_id, $bucket ) {
		global $wpdb;

		$allowed = array( 'pending', 'ok', 'broken', 'bot_blocked', 'redirect', 'ignored' );
		$bucket  = sanitize_key( $bucket );
		if ( ! in_array( $bucket, $allowed, true ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			self::urls_table(),
			array( 'bucket' => $bucket ),
			array( 'id' => absint( $url_id ) ),
			array( '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Queries URLs with optional filtering and pagination for the admin list table.
	 *
	 * @param array $args Filter args: bucket, http_status, is_internal, post_type, search, per_page, page.
	 * @return array{items: array<int, object>, total: int}
	 */
	public static function query_urls( array $args = array() ) {
		global $wpdb;

		$urls_table = self::urls_table();
		$occ_table  = self::occurrences_table();

		$where  = array( '1=1' );
		$params = array( $urls_table );

		if ( ! empty( $args['bucket'] ) && 'all' !== $args['bucket'] ) {
			$where[]  = 'u.bucket = %s';
			$params[] = sanitize_key( $args['bucket'] );
		}

		if ( isset( $args['http_status'] ) && '' !== $args['http_status'] ) {
			$where[]  = 'u.http_status = %d';
			$params[] = absint( $args['http_status'] );
		}

		if ( isset( $args['is_internal'] ) && '' !== $args['is_internal'] ) {
			$where[]  = 'u.is_internal = %d';
			$params[] = ( '1' === (string) $args['is_internal'] ) ? 1 : 0;
		}

		if ( ! empty( $args['post_type'] ) ) {
			$where[]  = 'EXISTS (SELECT 1 FROM %i op WHERE op.url_id = u.id AND op.object_type = %s)';
			$params[] = $occ_table;
			$params[] = sanitize_key( $args['post_type'] );
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( sanitize_text_field( $args['search'] ) ) . '%';
			$where[]  = '(u.url LIKE %s OR EXISTS (SELECT 1 FROM %i os WHERE os.url_id = u.id AND os.anchor_text LIKE %s))';
			$params[] = $like;
			$params[] = $occ_table;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i u WHERE {$where_sql}", $params ) );

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, absint( $args['per_page'] ) ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$offset   = ( $page - 1 ) * $per_page;

		$list_params   = $params;
		$list_params[] = $per_page;
		$list_params[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$items = $wpdb->get_results( $wpdb->prepare( "SELECT u.* FROM %i u WHERE {$where_sql} ORDER BY u.id DESC LIMIT %d OFFSET %d", $list_params ) );

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Fetches all occurrences for a given list of URL IDs.
	 *
	 * @param int[] $url_ids URL IDs.
	 * @return array<int, array<int, object>> Grouped by url_id.
	 */
	public static function get_occurrences_for_urls( array $url_ids ) {
		global $wpdb;

		$url_ids = array_values( array_filter( array_map( 'absint', $url_ids ) ) );
		if ( empty( $url_ids ) ) {
			return array();
		}

		$occ_table    = self::occurrences_table();
		$placeholders = implode( ', ', array_fill( 0, count( $url_ids ), '%d' ) );
		$params       = array_merge( array( $occ_table ), $url_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE url_id IN ({$placeholders}) ORDER BY id ASC", $params ) );

		$grouped = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$grouped[ (int) $row->url_id ][] = $row;
			}
		}

		return $grouped;
	}

	/**
	 * Deletes a single occurrence by ID, and removes its parent URL if orphaned.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @return void
	 */
	public static function delete_occurrence( $occurrence_id ) {
		global $wpdb;

		$occ_table = self::occurrences_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$url_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT url_id FROM %i WHERE id = %d LIMIT 1', $occ_table, absint( $occurrence_id ) )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $occ_table, array( 'id' => absint( $occurrence_id ) ), array( '%d' ) );

		if ( $url_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$remaining = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE url_id = %d', $occ_table, $url_id )
			);
			if ( 0 === $remaining ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( self::urls_table(), array( 'id' => $url_id ), array( '%d' ) );
			}
		}
	}
}
