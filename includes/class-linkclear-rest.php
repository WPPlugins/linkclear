<?php
/**
 * REST API endpoints for the Tools -> LinkClear interactive stepper and row actions.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Registers linkclear/v1 REST routes.
 */
class Rest_Controller {

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'linkclear/v1';

	/**
	 * Hooks REST route registration.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers all REST routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/scan/tick',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_scan_tick' ),
				'permission_callback' => array( __CLASS__, 'can_manage_options' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scan/reset',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_scan_reset' ),
				'permission_callback' => array( __CLASS__, 'can_manage_options' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/url/(?P<id>\d+)/recheck',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_recheck' ),
				'permission_callback' => array( __CLASS__, 'can_manage_options' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/url/(?P<id>\d+)/ignore',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_ignore' ),
				'permission_callback' => array( __CLASS__, 'can_manage_options' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/occurrence/edit-url',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_edit_url' ),
				'permission_callback' => array( __CLASS__, 'can_manage_options' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/occurrence/unlink',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_unlink' ),
				'permission_callback' => array( __CLASS__, 'can_manage_options' ),
			)
		);
	}

	/**
	 * Permission callback requiring manage_options.
	 *
	 * @return bool
	 */
	public static function can_manage_options() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Runs one micro-batch scan tick.
	 *
	 * @return \WP_REST_Response
	 */
	public static function handle_scan_tick() {
		update_option( 'linkclear_scan_status', 'running', false );
		$tick = Batch_Runner::run_tick();
		return rest_ensure_response( $tick );
	}

	/**
	 * Resets all LinkClear tables and the extraction cursor.
	 *
	 * @return \WP_REST_Response
	 */
	public static function handle_scan_reset() {
		Database::reset_all();
		delete_option( 'linkclear_extract_cursor' );
		update_option( 'linkclear_scan_status', 'idle', false );

		return rest_ensure_response(
			array(
				'reset'  => true,
				'counts' => Database::get_bucket_counts(),
			)
		);
	}

	/**
	 * Re-checks a single URL immediately.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_recheck( \WP_REST_Request $request ) {
		$url_id  = absint( $request->get_param( 'id' ) );
		$url_row = Database::get_url_by_id( $url_id );

		if ( ! $url_row ) {
			return new \WP_Error( 'linkclear_not_found', __( 'URL record not found.', 'linkclear' ), array( 'status' => 404 ) );
		}

		$timeout = (int) get_option( 'linkclear_timeout', 8 );
		$result  = Http_Checker::check( $url_row->url, $timeout );
		Database::update_url_result( $url_id, $result );

		/**
		 * Fires after a single URL has been re-checked.
		 *
		 * @param int   $url_id URL ID.
		 * @param array $result HTTP check result.
		 */
		do_action( 'linkclear_after_url_recheck', $url_id, $result );

		return rest_ensure_response(
			array(
				'url_id' => $url_id,
				'result' => $result,
				'counts' => Database::get_bucket_counts(),
			)
		);
	}

	/**
	 * Toggles a URL between 'ignored' and 'pending'.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_ignore( \WP_REST_Request $request ) {
		$url_id  = absint( $request->get_param( 'id' ) );
		$url_row = Database::get_url_by_id( $url_id );

		if ( ! $url_row ) {
			return new \WP_Error( 'linkclear_not_found', __( 'URL record not found.', 'linkclear' ), array( 'status' => 404 ) );
		}

		$new_bucket = ( 'ignored' === $url_row->bucket ) ? 'pending' : 'ignored';
		Database::set_bucket( $url_id, $new_bucket );

		return rest_ensure_response(
			array(
				'url_id' => $url_id,
				'bucket' => $new_bucket,
				'counts' => Database::get_bucket_counts(),
			)
		);
	}

	/**
	 * Replaces a broken URL inside a post.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_edit_url( \WP_REST_Request $request ) {
		$post_id     = absint( $request->get_param( 'post_id' ) );
		$old_raw_url = (string) $request->get_param( 'old_url' );
		$new_url     = (string) $request->get_param( 'new_url' );

		$result = Remediator::edit_url_in_post( $post_id, $old_raw_url, $new_url );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'updated' => $result['updated'],
				'counts'  => Database::get_bucket_counts(),
			)
		);
	}

	/**
	 * Unlinks a broken link inside a post while preserving anchor text.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_unlink( \WP_REST_Request $request ) {
		$post_id     = absint( $request->get_param( 'post_id' ) );
		$old_raw_url = (string) $request->get_param( 'old_url' );

		$result = Remediator::unlink_in_post( $post_id, $old_raw_url );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'unlinked' => $result['unlinked'],
				'counts'   => Database::get_bucket_counts(),
			)
		);
	}
}
