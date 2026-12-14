<?php
/**
 * Safe post-content remediation (Edit URL and Unlink) preserving WP revisions.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Updates or unlinks broken URLs inside post content cleanly.
 */
class Remediator {

	/**
	 * Replaces matching href/src attributes in a post's content and saves via wp_update_post().
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $old_raw_url Existing raw URL to replace.
	 * @param string $new_url     Replacement URL.
	 * @return array{updated: int}|\WP_Error
	 */
	public static function edit_url_in_post( $post_id, $old_raw_url, $new_url ) {
		$post_id = absint( $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'linkclear_forbidden', __( 'You do not have permission to edit this post.', 'linkclear' ), array( 'status' => 403 ) );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'linkclear_not_found', __( 'Post not found.', 'linkclear' ), array( 'status' => 404 ) );
		}

		$new_url = esc_url_raw( trim( (string) $new_url ) );
		if ( '' === $new_url ) {
			return new \WP_Error( 'linkclear_invalid_url', __( 'Please provide a valid replacement URL.', 'linkclear' ), array( 'status' => 400 ) );
		}

		$processor     = new \WP_HTML_Tag_Processor( $post->post_content );
		$replaced      = 0;
		$old_canonical = Url_Canonicalizer::canonicalize( $old_raw_url );

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( 'A' === $tag ) {
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $href ) && self::urls_match( $href, $old_raw_url, $old_canonical ) ) {
					$processor->set_attribute( 'href', $new_url );
					++$replaced;
				}
			} elseif ( 'IMG' === $tag ) {
				$src = $processor->get_attribute( 'src' );
				if ( is_string( $src ) && self::urls_match( $src, $old_raw_url, $old_canonical ) ) {
					$processor->set_attribute( 'src', $new_url );
					++$replaced;
				}
			}
		}

		if ( 0 === $replaced ) {
			return new \WP_Error( 'linkclear_no_match', __( 'The target URL was not found in this post.', 'linkclear' ), array( 'status' => 404 ) );
		}

		$updated_content = $processor->get_updated_html();
		$result          = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $updated_content ),
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$updated_post = get_post( $post_id );
		if ( $updated_post instanceof \WP_Post ) {
			Extractor::extract_post( $updated_post, (bool) get_option( 'linkclear_check_images', true ) );
		}

		return array( 'updated' => $replaced );
	}

	/**
	 * Strips <a href="..."> tags for a matching URL while preserving inner anchor text.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $old_raw_url Existing raw URL to unlink.
	 * @return array{unlinked: int}|\WP_Error
	 */
	public static function unlink_in_post( $post_id, $old_raw_url ) {
		$post_id = absint( $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'linkclear_forbidden', __( 'You do not have permission to edit this post.', 'linkclear' ), array( 'status' => 403 ) );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'linkclear_not_found', __( 'Post not found.', 'linkclear' ), array( 'status' => 404 ) );
		}

		$old_canonical = Url_Canonicalizer::canonicalize( $old_raw_url );
		$unlinked      = 0;

		$updated_content = preg_replace_callback(
			'/<a\b([^>]*)\bhref=(["\'])(.*?)\2([^>]*)>(.*?)<\/a>/is',
			static function ( $matches ) use ( $old_raw_url, $old_canonical, &$unlinked ) {
				$href = html_entity_decode( $matches[3], ENT_QUOTES, 'UTF-8' );
				if ( self::urls_match( $href, $old_raw_url, $old_canonical ) ) {
					++$unlinked;
					return $matches[5];
				}
				return $matches[0];
			},
			$post->post_content
		);

		if ( 0 === $unlinked || null === $updated_content ) {
			return new \WP_Error( 'linkclear_no_match', __( 'The target link was not found in this post.', 'linkclear' ), array( 'status' => 404 ) );
		}

		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $updated_content ),
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$updated_post = get_post( $post_id );
		if ( $updated_post instanceof \WP_Post ) {
			Extractor::extract_post( $updated_post, (bool) get_option( 'linkclear_check_images', true ) );
		}

		return array( 'unlinked' => $unlinked );
	}

	/**
	 * Checks whether an attribute URL matches the target raw URL or its canonical form.
	 *
	 * @param string     $candidate     Attribute value from post content.
	 * @param string     $old_raw_url   Target raw URL.
	 * @param array|null $old_canonical Canonicalized target URL array.
	 * @return bool
	 */
	private static function urls_match( $candidate, $old_raw_url, $old_canonical ) {
		if ( trim( $candidate ) === trim( $old_raw_url ) ) {
			return true;
		}

		if ( is_array( $old_canonical ) && ! empty( $old_canonical['url'] ) ) {
			$candidate_canonical = Url_Canonicalizer::canonicalize( $candidate );
			if ( is_array( $candidate_canonical ) && $candidate_canonical['url'] === $old_canonical['url'] ) {
				return true;
			}
		}

		return false;
	}
}
