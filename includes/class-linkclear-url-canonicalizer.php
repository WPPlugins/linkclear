<?php
/**
 * URL canonicalization and hashing utilities.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes URLs and computes deterministic SHA-256 hashes for deduplication.
 */
class Url_Canonicalizer {

	/**
	 * Non-HTTP URI schemes that should be ignored by the link checker.
	 *
	 * @var string[]
	 */
	private static $ignored_schemes = array(
		'mailto',
		'tel',
		'sms',
		'javascript',
		'data',
		'blob',
		'about',
		'skype',
		'whatsapp',
	);

	/**
	 * Canonicalizes a raw URL extracted from HTML.
	 *
	 * Returns null if the URL is empty, a fragment-only link (#section),
	 * or uses a non-HTTP(S) scheme (mailto:, tel:, javascript:, data:, etc.).
	 *
	 * @param string      $raw_url  Raw URL from href/src attribute.
	 * @param string|null $base_url Optional base URL (defaults to home_url()).
	 * @return array{url: string, host: string, is_internal: bool, url_hash: string}|null
	 */
	public static function canonicalize( $raw_url, $base_url = null ) {
		$raw_url = trim( html_entity_decode( (string) $raw_url, ENT_QUOTES, 'UTF-8' ) );

		if ( '' === $raw_url || '#' === $raw_url[0] ) {
			return null;
		}

		if ( null === $base_url ) {
			$base_url = home_url( '/' );
		}

		$base_parts  = wp_parse_url( $base_url );
		$base_scheme = isset( $base_parts['scheme'] ) ? strtolower( $base_parts['scheme'] ) : 'https';
		$base_host   = isset( $base_parts['host'] ) ? strtolower( $base_parts['host'] ) : '';

		// Check for explicit scheme (e.g., mailto:, tel:, javascript:, data:, http:, https:).
		if ( preg_match( '/^([a-zA-Z][a-zA-Z0-9+\-.]*):/', $raw_url, $matches ) ) {
			$scheme = strtolower( $matches[1] );
			if ( in_array( $scheme, self::$ignored_schemes, true ) ) {
				return null;
			}
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return null;
			}
		} elseif ( 0 === strpos( $raw_url, '//' ) ) {
			// Protocol-relative URL.
			$raw_url = $base_scheme . ':' . $raw_url;
		} else {
			// Relative URL: resolve against base_url.
			$raw_url = self::resolve_relative_url( $raw_url, $base_url );
		}

		$parts = wp_parse_url( $raw_url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}

		$host = strtolower( $parts['host'] );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : null;

		// Strip default ports.
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = null;
		}

		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		$canonical  = $scheme . '://';
		$canonical .= $host;
		if ( null !== $port ) {
			$canonical .= ':' . $port;
		}
		$canonical .= $path;

		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$canonical .= '?' . $parts['query'];
		}
		// Intentionally strip #fragment so HTTP checks are deduplicated.

		$is_internal = ( '' !== $base_host && $host === $base_host );

		return array(
			'url'         => $canonical,
			'host'        => $host,
			'is_internal' => $is_internal,
			'url_hash'    => self::hash( $canonical ),
		);
	}

	/**
	 * Computes the SHA-256 hash of a canonicalized URL.
	 *
	 * @param string $canonical_url Canonicalized URL.
	 * @return string 64-char hex SHA-256 hash.
	 */
	public static function hash( $canonical_url ) {
		return hash( 'sha256', (string) $canonical_url );
	}

	/**
	 * Resolves a root-relative or path-relative URL against a base URL.
	 *
	 * @param string $relative Relative URL.
	 * @param string $base_url Base URL.
	 * @return string
	 */
	private static function resolve_relative_url( $relative, $base_url ) {
		$base_parts = wp_parse_url( $base_url );
		if ( ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
			return $relative;
		}

		$origin = strtolower( $base_parts['scheme'] ) . '://' . strtolower( $base_parts['host'] );
		if ( ! empty( $base_parts['port'] ) ) {
			$origin .= ':' . (int) $base_parts['port'];
		}

		if ( '/' === $relative[0] ) {
			return $origin . $relative;
		}

		$base_path = isset( $base_parts['path'] ) ? $base_parts['path'] : '/';
		$dir       = trailingslashit( dirname( $base_path ) );
		if ( '\\' === $dir || '//' === $dir ) {
			$dir = '/';
		}

		return $origin . $dir . ltrim( $relative, '/' );
	}
}
