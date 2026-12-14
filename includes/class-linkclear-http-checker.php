<?php
/**
 * 3-bucket HTTP link checker with HEAD -> GET false-positive killer.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Checks URLs safely using wp_safe_remote_head() and wp_safe_remote_get().
 */
class Http_Checker {

	/**
	 * Maximum redirect hops to follow manually.
	 */
	const MAX_REDIRECTS = 5;

	/**
	 * Realistic browser-compatible User-Agent to reduce false-positive WAF blocks.
	 */
	const USER_AGENT = 'Mozilla/5.0 (compatible; LinkClear/1.0; +https://www.artosstudio.com/linkclear/)';

	/**
	 * Status codes that trigger an automatic GET fallback retry.
	 *
	 * @var int[]
	 */
	private static $retry_statuses = array( 403, 405, 406, 429, 501, 503 );

	/**
	 * Redirect status codes.
	 *
	 * @var int[]
	 */
	private static $redirect_statuses = array( 301, 302, 303, 307, 308 );

	/**
	 * Bot-blocked / WAF challenge status codes after GET retry.
	 *
	 * @var int[]
	 */
	private static $bot_blocked_statuses = array( 403, 406, 429, 503 );

	/**
	 * Checks a single URL and classifies it into: ok, broken, bot_blocked, or redirect.
	 *
	 * @param string $url     Canonicalized HTTP(S) URL.
	 * @param int    $timeout Request timeout in seconds (default 8).
	 * @return array{
	 *     http_status: int|null,
	 *     bucket: string,
	 *     final_url: string|null,
	 *     redirect_count: int,
	 *     error_code: string|null,
	 *     retry_count: int
	 * }
	 */
	public static function check( $url, $timeout = 8 ) {
		$timeout = max( 3, min( 20, absint( $timeout ) ) );

		$head_args = array(
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => self::USER_AGENT,
			'sslverify'   => true,
		);

		$response = wp_safe_remote_head( $url, $head_args );

		if ( is_wp_error( $response ) ) {
			return array(
				'http_status'    => null,
				'bucket'         => 'broken',
				'final_url'      => null,
				'redirect_count' => 0,
				'error_code'     => $response->get_error_code(),
				'retry_count'    => 0,
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		// Handle redirect chains manually so we record exact hop count, final_url, and enforce SSRF per hop.
		if ( in_array( $status, self::$redirect_statuses, true ) ) {
			return self::follow_redirects( $url, $response, $status, $head_args );
		}

		// Retry with ranged GET on common HEAD-blocking / WAF / rate-limit statuses or Cloudflare challenges.
		if ( self::should_retry_with_get( $status, $response ) ) {
			return self::retry_with_get( $url, $timeout, false );
		}

		return array(
			'http_status'    => $status,
			'bucket'         => self::classify_final_status( $status ),
			'final_url'      => null,
			'redirect_count' => 0,
			'error_code'     => null,
			'retry_count'    => 0,
		);
	}

	/**
	 * Follows redirect hops up to MAX_REDIRECTS using wp_safe_remote_head().
	 *
	 * @param string $start_url      Initial URL.
	 * @param array  $first_response First HEAD response.
	 * @param int    $initial_status Initial 3xx HTTP status.
	 * @param array  $head_args      wp_safe_remote_head() args.
	 * @return array
	 */
	private static function follow_redirects( $start_url, $first_response, $initial_status, array $head_args ) {
		$current_url    = $start_url;
		$response       = $first_response;
		$status         = $initial_status;
		$redirect_count = 0;

		while ( in_array( $status, self::$redirect_statuses, true ) && $redirect_count < self::MAX_REDIRECTS ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( is_array( $location ) ) {
				$location = reset( $location );
			}

			if ( ! is_string( $location ) || '' === trim( $location ) ) {
				return array(
					'http_status'    => $initial_status,
					'bucket'         => 'broken',
					'final_url'      => $current_url,
					'redirect_count' => $redirect_count,
					'error_code'     => 'missing_location_header',
					'retry_count'    => 0,
				);
			}

			$resolved = Url_Canonicalizer::canonicalize( $location, $current_url );
			if ( null === $resolved ) {
				return array(
					'http_status'    => $initial_status,
					'bucket'         => 'broken',
					'final_url'      => $location,
					'redirect_count' => $redirect_count,
					'error_code'     => 'invalid_redirect_target',
					'retry_count'    => 0,
				);
			}

			++$redirect_count;
			$current_url = $resolved['url'];
			$response    = wp_safe_remote_head( $current_url, $head_args );

			if ( is_wp_error( $response ) ) {
				return array(
					'http_status'    => $initial_status,
					'bucket'         => 'broken',
					'final_url'      => $current_url,
					'redirect_count' => $redirect_count,
					'error_code'     => $response->get_error_code(),
					'retry_count'    => 0,
				);
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
		}

		// Exceeded max redirect hops.
		if ( in_array( $status, self::$redirect_statuses, true ) ) {
			return array(
				'http_status'    => $initial_status,
				'bucket'         => 'broken',
				'final_url'      => $current_url,
				'redirect_count' => $redirect_count,
				'error_code'     => 'too_many_redirects',
				'retry_count'    => 0,
			);
		}

		if ( self::should_retry_with_get( $status, $response ) ) {
			$get_result                   = self::retry_with_get( $current_url, (int) $head_args['timeout'], true );
			$get_result['final_url']      = $current_url;
			$get_result['redirect_count'] = $redirect_count;
			if ( 'redirect' === $get_result['bucket'] ) {
				$get_result['http_status'] = $initial_status;
			}
			return $get_result;
		}

		$final_bucket = self::classify_final_status( $status );
		if ( 'ok' === $final_bucket ) {
			return array(
				'http_status'    => $initial_status,
				'bucket'         => 'redirect',
				'final_url'      => $current_url,
				'redirect_count' => $redirect_count,
				'error_code'     => null,
				'retry_count'    => 0,
			);
		}

		return array(
			'http_status'    => $status,
			'bucket'         => $final_bucket,
			'final_url'      => $current_url,
			'redirect_count' => $redirect_count,
			'error_code'     => null,
			'retry_count'    => 0,
		);
	}

	/**
	 * Determines if a HEAD response should be retried once with a ranged GET.
	 *
	 * @param int   $status   HTTP status code.
	 * @param array $response HTTP response array.
	 * @return bool
	 */
	private static function should_retry_with_get( $status, $response ) {
		if ( in_array( $status, self::$retry_statuses, true ) ) {
			return true;
		}

		$cf_mitigated = wp_remote_retrieve_header( $response, 'cf-mitigated' );
		if ( is_string( $cf_mitigated ) && false !== stripos( $cf_mitigated, 'challenge' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Retries a URL using wp_safe_remote_get() with a 4KB Range header.
	 *
	 * @param string $url           URL to check.
	 * @param int    $timeout       Timeout in seconds.
	 * @param bool   $from_redirect Whether the request followed a redirect chain.
	 * @return array
	 */
	private static function retry_with_get( $url, $timeout, $from_redirect ) {
		$get_args = array(
			'timeout'     => $timeout,
			'redirection' => self::MAX_REDIRECTS,
			'user-agent'  => self::USER_AGENT,
			'sslverify'   => true,
			'headers'     => array(
				'Range' => 'bytes=0-4095',
			),
		);

		$response = wp_safe_remote_get( $url, $get_args );

		if ( is_wp_error( $response ) ) {
			return array(
				'http_status'    => null,
				'bucket'         => 'broken',
				'final_url'      => null,
				'redirect_count' => 0,
				'error_code'     => $response->get_error_code(),
				'retry_count'    => 1,
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( $status >= 200 && $status < 300 ) {
			return array(
				'http_status'    => $status,
				'bucket'         => $from_redirect ? 'redirect' : 'ok',
				'final_url'      => null,
				'redirect_count' => 0,
				'error_code'     => null,
				'retry_count'    => 1,
			);
		}

		if ( in_array( $status, self::$redirect_statuses, true ) ) {
			return array(
				'http_status'    => $status,
				'bucket'         => 'redirect',
				'final_url'      => null,
				'redirect_count' => 1,
				'error_code'     => null,
				'retry_count'    => 1,
			);
		}

		if ( in_array( $status, self::$bot_blocked_statuses, true ) ) {
			return array(
				'http_status'    => $status,
				'bucket'         => 'bot_blocked',
				'final_url'      => null,
				'redirect_count' => 0,
				'error_code'     => null,
				'retry_count'    => 1,
			);
		}

		return array(
			'http_status'    => $status,
			'bucket'         => 'broken',
			'final_url'      => null,
			'redirect_count' => 0,
			'error_code'     => null,
			'retry_count'    => 1,
		);
	}

	/**
	 * Maps a non-retry, non-redirect HTTP status to 'ok' or 'broken'.
	 *
	 * @param int $status HTTP status code.
	 * @return string
	 */
	private static function classify_final_status( $status ) {
		if ( $status >= 200 && $status < 300 ) {
			return 'ok';
		}

		return 'broken';
	}
}
