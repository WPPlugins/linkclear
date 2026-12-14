<?php
/**
 * HTML link and image extractor powered by WP_HTML_Tag_Processor.
 *
 * @package LinkClear
 */

namespace LinkClear;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts <a href> and <img src> occurrences from WordPress content.
 */
class Extractor {

	/**
	 * Extracts links and images from an HTML string using WP_HTML_Tag_Processor.
	 *
	 * @param string $html          HTML content to parse.
	 * @param bool   $check_images  Whether to extract <img src> tags.
	 * @param string $field_context Context label (e.g. 'post_content').
	 * @return array<int, array{raw_url: string, canonical: array, field_context: string, anchor_text: string}>
	 */
	public static function extract_from_html( $html, $check_images = true, $field_context = 'post_content' ) {
		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			return array();
		}

		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return array();
		}

		$results   = array();
		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			$tag_name = $processor->get_tag();

			if ( 'A' === $tag_name ) {
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $href ) && '' !== trim( $href ) ) {
					$canonical = Url_Canonicalizer::canonicalize( $href );
					if ( null !== $canonical ) {
						$anchor_text = $processor->get_attribute( 'title' );
						if ( ! is_string( $anchor_text ) || '' === trim( $anchor_text ) ) {
							$anchor_text = self::extract_anchor_text_near( $html, $href );
						}
						$results[] = array(
							'raw_url'       => $href,
							'canonical'     => $canonical,
							'field_context' => $field_context,
							'anchor_text'   => mb_substr( trim( wp_strip_all_tags( (string) $anchor_text ) ), 0, 255 ),
						);
					}
				}
			} elseif ( $check_images && 'IMG' === $tag_name ) {
				$src = $processor->get_attribute( 'src' );
				if ( is_string( $src ) && '' !== trim( $src ) ) {
					$canonical = Url_Canonicalizer::canonicalize( $src );
					if ( null !== $canonical ) {
						$alt       = $processor->get_attribute( 'alt' );
						$results[] = array(
							'raw_url'       => $src,
							'canonical'     => $canonical,
							'field_context' => 'img_src',
							'anchor_text'   => mb_substr( trim( wp_strip_all_tags( (string) $alt ) ), 0, 255 ),
						);
					}
				}
			}
		}

		return $results;
	}

	/**
	 * Extracts and persists all link occurrences for a single WP_Post.
	 *
	 * @param \WP_Post $post         Post object.
	 * @param bool     $check_images Whether to include <img src> tags.
	 * @return int Number of occurrences saved.
	 */
	public static function extract_post( \WP_Post $post, $check_images = true ) {
		$extracted = self::extract_from_html( $post->post_content, $check_images, 'post_content' );

		/**
		 * Filters extracted link items for a post or allows third-party extensions to append items.
		 *
		 * @param array    $extracted List of extracted items.
		 * @param \WP_Post $post      Post object.
		 */
		$extracted = apply_filters( 'linkclear_extractors', $extracted, $post );

		$occurrences = array();
		foreach ( $extracted as $item ) {
			if ( empty( $item['canonical']['url'] ) ) {
				continue;
			}

			$url_id = Database::upsert_url(
				$item['canonical']['url'],
				$item['canonical']['host'],
				$item['canonical']['is_internal']
			);

			if ( $url_id > 0 ) {
				$occurrences[] = array(
					'url_id'        => $url_id,
					'field_context' => $item['field_context'] ?? 'post_content',
					'anchor_text'   => $item['anchor_text'] ?? '',
					'raw_url'       => $item['raw_url'],
				);
			}
		}

		Database::replace_occurrences_for_object( $post->ID, $post->post_type, $occurrences );

		return count( $occurrences );
	}

	/**
	 * Best-effort extraction of inner anchor text for a given href in HTML.
	 *
	 * @param string $html HTML content.
	 * @param string $href Raw href attribute value.
	 * @return string
	 */
	private static function extract_anchor_text_near( $html, $href ) {
		$quoted = preg_quote( $href, '/' );
		if ( preg_match( '/<a\b[^>]*href=["\']' . $quoted . '["\'][^>]*>(.*?)<\/a>/is', $html, $match ) ) {
			return wp_strip_all_tags( $match[1] );
		}
		return '';
	}
}
