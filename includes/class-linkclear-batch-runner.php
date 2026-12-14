<?php
/**
 * Shared-hosting-safe micro-batch extraction and URL checking runner.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates extraction and HTTP checking within strict time and rate limits.
 */
class Batch_Runner {

	/**
	 * Maximum posts to extract per tick.
	 */
	const EXTRACT_BATCH_SIZE = 20;

	/**
	 * Default unique URLs to check per tick.
	 */
	const DEFAULT_CHECK_BATCH_SIZE = 8;

	/**
	 * Hard execution time budget per tick in seconds.
	 */
	const TIME_BUDGET_SECONDS = 12.0;

	/**
	 * Minimum cooldown in seconds between requests to the same hostname.
	 */
	const HOST_COOLDOWN_SECONDS = 2;

	/**
	 * WP-Cron hook name.
	 */
	const CRON_HOOK = 'linkclear_cron_tick';

	/**
	 * Registers WP-Cron hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_tick' ) );
	}

	/**
	 * Clears scheduled cron events on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Runs a single micro-batch tick: extracts posts if needed, then checks pending URLs.
	 *
	 * @param array $args Optional overrides: extract_limit, check_limit, time_budget, check_images, timeout.
	 * @return array{
	 *     extracted_posts: int,
	 *     checked_urls: int,
	 *     skipped_cooldown: int,
	 *     time_elapsed: float,
	 *     has_more: bool,
	 *     counts: array<string, int>
	 * }
	 */
	public static function run_tick( array $args = array() ) {
		$start_time    = microtime( true );
		$extract_limit = isset( $args['extract_limit'] ) ? max( 1, absint( $args['extract_limit'] ) ) : self::EXTRACT_BATCH_SIZE;
		$check_limit   = isset( $args['check_limit'] ) ? max( 1, min( 15, absint( $args['check_limit'] ) ) ) : (int) get_option( 'linkclear_batch_size', self::DEFAULT_CHECK_BATCH_SIZE );
		$time_budget   = isset( $args['time_budget'] ) ? (float) $args['time_budget'] : self::TIME_BUDGET_SECONDS;
		$check_images  = isset( $args['check_images'] ) ? (bool) $args['check_images'] : (bool) get_option( 'linkclear_check_images', true );
		$timeout       = isset( $args['timeout'] ) ? max( 5, min( 15, absint( $args['timeout'] ) ) ) : (int) get_option( 'linkclear_timeout', 8 );

		$extracted_posts = self::extract_next_posts( $extract_limit, $check_images, $start_time, $time_budget );

		$checked_urls     = 0;
		$skipped_cooldown = 0;

		if ( ( microtime( true ) - $start_time ) < $time_budget ) {
			$pending_urls = Database::get_pending_urls( $check_limit * 2 );

			foreach ( $pending_urls as $url_row ) {
				if ( $checked_urls >= $check_limit ) {
					break;
				}
				if ( ( microtime( true ) - $start_time ) >= $time_budget ) {
					break;
				}

				if ( self::is_host_on_cooldown( $url_row->host ) ) {
					++$skipped_cooldown;
					continue;
				}

				self::mark_host_cooldown( $url_row->host );

				$result = Http_Checker::check( $url_row->url, $timeout );
				Database::update_url_result( (int) $url_row->id, $result );

				/**
				 * Fires after a single URL has been checked and updated.
				 *
				 * @param int   $url_id URL record ID.
				 * @param array $result HTTP check result array.
				 */
				do_action( 'linkclear_after_url_recheck', (int) $url_row->id, $result );

				++$checked_urls;
			}
		}

		$counts   = Database::get_bucket_counts();
		$has_more = ( $counts['pending'] > 0 ) || self::has_unscanned_posts();

		if ( ! $has_more ) {
			update_option( 'linkclear_scan_status', 'idle' );

			/**
			 * Fires when a LinkClear scan finishes all pending posts and URLs.
			 *
			 * @param array<string, int> $counts Bucket counts.
			 */
			do_action( 'linkclear_scan_complete', $counts );
		}

		return array(
			'extracted_posts'  => $extracted_posts,
			'checked_urls'     => $checked_urls,
			'skipped_cooldown' => $skipped_cooldown,
			'time_elapsed'     => round( microtime( true ) - $start_time, 4 ),
			'has_more'         => $has_more,
			'counts'           => $counts,
		);
	}

	/**
	 * Returns the sanitized list of scannable public post types.
	 *
	 * Defaults to all public post types excluding attachments unless customized
	 * via Settings or the `linkclear_post_types` filter.
	 *
	 * @return string[]
	 */
	public static function get_scannable_post_types() {
		$saved = get_option( 'linkclear_post_types', false );
		if ( is_array( $saved ) ) {
			$post_types = $saved;
		} else {
			$post_types = get_post_types( array( 'public' => true ), 'names' );
			unset( $post_types['attachment'] );
			$post_types = array_values( $post_types );
		}

		/**
		 * Filters the post types scanned by LinkClear.
		 *
		 * @param string[] $post_types Post type slugs.
		 */
		$post_types = apply_filters( 'linkclear_post_types', $post_types );
		$post_types = array_filter( array_map( 'sanitize_key', (array) $post_types ) );

		return array_values( array_unique( $post_types ) );
	}

	/**
	 * Extracts the next batch of published posts starting from the cursor.
	 *
	 * @param int   $limit        Max posts to extract.
	 * @param bool  $check_images Whether to extract <img src>.
	 * @param float $start_time   Tick start timestamp.
	 * @param float $time_budget  Hard time budget in seconds.
	 * @return int Number of posts extracted.
	 */
	private static function extract_next_posts( $limit, $check_images, $start_time, $time_budget ) {
		global $wpdb;

		$cursor     = (int) get_option( 'linkclear_extract_cursor', 0 );
		$post_types = self::get_scannable_post_types();

		if ( empty( $post_types ) ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$params       = array_merge( array( $wpdb->posts, $cursor ), $post_types, array( $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$placeholders}) ORDER BY ID ASC LIMIT %d",
				$params
			)
		);

		if ( empty( $post_ids ) ) {
			return 0;
		}

		$count = 0;
		foreach ( $post_ids as $post_id ) {
			if ( ( microtime( true ) - $start_time ) >= $time_budget ) {
				break;
			}

			$post = get_post( (int) $post_id );
			if ( $post instanceof \WP_Post ) {
				Extractor::extract_post( $post, $check_images );
				update_option( 'linkclear_extract_cursor', (int) $post_id, false );
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Checks whether there are still published posts above the extraction cursor.
	 *
	 * @return bool
	 */
	private static function has_unscanned_posts() {
		global $wpdb;

		$cursor     = (int) get_option( 'linkclear_extract_cursor', 0 );
		$post_types = self::get_scannable_post_types();

		if ( empty( $post_types ) ) {
			return false;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$params       = array_merge( array( $wpdb->posts, $cursor ), $post_types );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$next_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$placeholders}) ORDER BY ID ASC LIMIT 1",
				$params
			)
		);

		return ! empty( $next_id );
	}

	/**
	 * Checks if a hostname is currently on rate-limit cooldown.
	 *
	 * @param string $host Hostname.
	 * @return bool
	 */
	public static function is_host_on_cooldown( $host ) {
		if ( '' === $host ) {
			return false;
		}
		return false !== get_transient( 'linkclear_host_lock_' . md5( strtolower( $host ) ) );
	}

	/**
	 * Marks a hostname as recently queried for HOST_COOLDOWN_SECONDS.
	 *
	 * @param string $host Hostname.
	 * @return void
	 */
	public static function mark_host_cooldown( $host ) {
		if ( '' === $host ) {
			return;
		}
		set_transient( 'linkclear_host_lock_' . md5( strtolower( $host ) ), 1, self::HOST_COOLDOWN_SECONDS );
	}
}
