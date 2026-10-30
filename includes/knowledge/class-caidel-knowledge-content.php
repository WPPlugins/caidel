<?php
/**
 * Editorial content extraction: pages, posts, custom post types, policies and FAQs.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports every publicly readable piece of written content on the site.
 */
final class Caidel_Knowledge_Content {

	/**
	 * How many posts are loaded per batch.
	 */
	const BATCH_SIZE = 100;

	/**
	 * Post types handled by other extractors or never public.
	 */
	const EXCLUDED_POST_TYPES = array( 'attachment', 'product', 'product_variation', 'shop_order', 'shop_coupon', 'shop_order_refund', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_navigation' );

	/**
	 * Slug and title fragments that identify each policy type.
	 */
	const POLICY_PATTERNS = array(
		'privacy'  => array( 'privacy', 'privacybeleid', 'datenschutz', 'confidentialite' ),
		'terms'    => array( 'terms', 'conditions', 'voorwaarden', 'agb', 'cgv' ),
		'returns'  => array( 'return', 'refund', 'retour', 'widerruf', 'herroeping', 'exchange' ),
		'shipping' => array( 'shipping', 'delivery', 'verzend', 'levering', 'versand', 'livraison' ),
		'cookies'  => array( 'cookie' ),
		'warranty' => array( 'warranty', 'guarantee', 'garantie', 'waarborg' ),
		'legal'    => array( 'imprint', 'impressum', 'disclaimer', 'legal', 'mentions-legales' ),
		'payment'  => array( 'payment', 'betaal', 'zahlung', 'paiement' ),
		'faq'      => array( 'faq', 'frequently-asked', 'veelgestelde', 'help-center', 'helpcenter', 'support' ),
		'about'    => array( 'about', 'over-ons', 'ueber-uns', 'a-propos', 'our-story' ),
		'contact'  => array( 'contact', 'kontakt' ),
		'sizing'   => array( 'size-guide', 'sizing', 'maattabel', 'size-chart' ),
	);

	/**
	 * Which detected page roles are legal/commercial policies, and which are
	 * simply key informational pages.
	 */
	const POLICY_CATEGORIES = array(
		'privacy'  => 'policy',
		'terms'    => 'policy',
		'returns'  => 'policy',
		'shipping' => 'policy',
		'cookies'  => 'policy',
		'warranty' => 'policy',
		'legal'    => 'policy',
		'payment'  => 'policy',
		'faq'      => 'info',
		'about'    => 'info',
		'contact'  => 'info',
		'sizing'   => 'info',
	);

	/**
	 * Policy pages found while walking the content, keyed by policy type.
	 *
	 * @var array
	 */
	private $policies = array();

	/**
	 * Question and answer pairs collected while walking the content.
	 *
	 * @var array
	 */
	private $faqs = array();

	/**
	 * File names already used, keyed by directory.
	 *
	 * @var array
	 */
	private $used_names = array();

	/**
	 * Export all content.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	public function export( Caidel_Knowledge_Writer $writer ) {
		$writer->open_csv(
			'content/index.csv',
			array( 'id', 'post_type', 'title', 'url', 'file', 'published_at', 'modified_at', 'author', 'word_count', 'noindex', 'policy_type', 'functional_page', 'excerpt' )
		);

		foreach ( $this->post_types() as $post_type ) {
			$this->export_post_type( $writer, $post_type );
		}

		$this->export_policies( $writer );
		$this->export_faqs( $writer );
		$this->export_media( $writer );
	}

	/**
	 * Public post types worth exporting.
	 *
	 * @return array
	 */
	private function post_types() {
		$types = array();

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( in_array( $post_type->name, self::EXCLUDED_POST_TYPES, true ) ) {
				continue;
			}

			$types[] = $post_type;
		}

		return $types;
	}

	/**
	 * Export every published post of one post type.
	 *
	 * @param Caidel_Knowledge_Writer $writer    Export writer.
	 * @param WP_Post_Type            $post_type Post type object.
	 */
	private function export_post_type( Caidel_Knowledge_Writer $writer, $post_type ) {
		$paged = 1;

		do {
			$posts = get_posts(
				array(
					'post_type'        => $post_type->name,
					'post_status'      => 'publish',
					'posts_per_page'   => self::BATCH_SIZE,
					'paged'            => $paged,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => false,
				)
			);

			foreach ( $posts as $post ) {
				if ( '' !== $post->post_password ) {
					continue;
				}

				$this->export_post( $writer, $post, $post_type );
			}

			++$paged;
			$found = count( $posts );
		} while ( self::BATCH_SIZE === $found );
	}

	/**
	 * Export a single post as a Markdown document with YAML front matter.
	 *
	 * @param Caidel_Knowledge_Writer $writer    Export writer.
	 * @param WP_Post                 $post      Post object.
	 * @param WP_Post_Type            $post_type Post type object.
	 */
	private function export_post( Caidel_Knowledge_Writer $writer, $post, $post_type ) {
		$url         = (string) get_permalink( $post );
		$html        = $this->render_content( $post );
		$markdown    = Caidel_Html_To_Markdown::convert( $html, $url );
		$seo         = $this->seo_meta( $post->ID );
		$title       = Caidel_Html_To_Markdown::decode( get_the_title( $post ) );
		$policy_type = $this->policy_type( $post );
		$functional  = $this->is_functional_page( $post );
		$directory   = 'content/' . $post_type->name;
		$file        = $directory . '/' . $this->unique_name( $directory, $post ) . '.md';

		$front_matter = array(
			'title'           => $title,
			'url'             => $url,
			'post_type'       => $post_type->name,
			'id'              => $post->ID,
			'slug'            => $post->post_name,
			'published_at'    => mysql2date( DATE_ATOM, $post->post_date_gmt ),
			'modified_at'     => mysql2date( DATE_ATOM, $post->post_modified_gmt ),
			'author'          => get_the_author_meta( 'display_name', $post->post_author ),
			'excerpt'         => Caidel_Html_To_Markdown::to_text( $post->post_excerpt ),
			'parent_url'      => $post->post_parent ? (string) get_permalink( $post->post_parent ) : '',
			'noindex'         => $seo['noindex'],
			'seo_title'       => $seo['title'],
			'seo_description' => $seo['description'],
			'policy_type'     => $policy_type,
			'functional_page' => $functional,
			'is_front_page'   => (int) get_option( 'page_on_front' ) === $post->ID,
			'taxonomies'      => $this->taxonomies_for( $post, $post_type ),
		);

		$writer->add_string( $file, $this->front_matter( $front_matter ) . "\n# " . $title . "\n\n" . $markdown . "\n" );

		$writer->write_csv_row(
			'content/index.csv',
			array(
				$post->ID,
				$post_type->name,
				$title,
				$url,
				$file,
				$front_matter['published_at'],
				$front_matter['modified_at'],
				$front_matter['author'],
				$this->word_count( $markdown ),
				$seo['noindex'],
				$policy_type,
				$functional,
				$front_matter['excerpt'],
			)
		);

		if ( '' !== $policy_type && ! $functional && ! isset( $this->policies[ $policy_type ] ) ) {
			$this->policies[ $policy_type ] = array(
				'title'    => $title,
				'url'      => $url,
				'file'     => $file,
				'markdown' => $markdown,
			);
		}

		$this->collect_faqs( $html, $url, $title, 'faq' === $policy_type );
	}

	/**
	 * Render a post through the normal content filters so blocks, shortcodes
	 * and page builder markup resolve to the text a visitor would read.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function render_content( $post ) {
		global $wp_query;

		$previous_post  = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$previous_query = $wp_query;

		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$content = $post->post_content;

		try {
			$content = apply_filters( 'the_content', $content );
		} catch ( Throwable $error ) {
			$content = do_shortcode( do_blocks( $post->post_content ) );
		}

		$wp_query = $previous_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_reset_postdata();

		$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return (string) $content;
	}

	/**
	 * SEO title, description and indexing directive from the common SEO plugins.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private function seo_meta( $post_id ) {
		$title       = (string) get_post_meta( $post_id, '_yoast_wpseo_title', true );
		$description = (string) get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
		$noindex     = '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );

		if ( '' === $title ) {
			$title = (string) get_post_meta( $post_id, 'rank_math_title', true );
		}

		if ( '' === $description ) {
			$description = (string) get_post_meta( $post_id, 'rank_math_description', true );
		}

		$rank_math_robots = get_post_meta( $post_id, 'rank_math_robots', true );

		if ( is_array( $rank_math_robots ) && in_array( 'noindex', $rank_math_robots, true ) ) {
			$noindex = true;
		}

		if ( '' === $title ) {
			$title = (string) get_post_meta( $post_id, '_seopress_titles_title', true );
		}

		if ( '' === $description ) {
			$description = (string) get_post_meta( $post_id, '_seopress_titles_desc', true );
		}

		if ( 'yes' === (string) get_post_meta( $post_id, '_seopress_robots_index', true ) ) {
			$noindex = true;
		}

		return array(
			'title'       => $title,
			'description' => $description,
			'noindex'     => $noindex,
		);
	}

	/**
	 * Identify which policy, if any, a page represents.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function policy_type( $post ) {
		return self::detect_policy_type( $post );
	}

	/**
	 * Which policy a page is the canonical copy of, by setting first, then by name.
	 *
	 * Shared with the sync records and the agent guide. The sync builder used to
	 * carry its own copy with `shipping` and `returns` hardcoded to page id 0,
	 * so those two pages — the ones a shopper asks about most — arrived at the
	 * backend untagged and were never found by the policy-aware rules.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	public static function detect_policy_type( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		if ( (int) get_option( 'wp_page_for_privacy_policy' ) === $post->ID ) {
			return 'privacy';
		}

		if ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'terms' ) === $post->ID ) {
			return 'terms';
		}

		if ( 'page' !== $post->post_type ) {
			return '';
		}

		$haystack = strtolower( $post->post_name . ' ' . $post->post_title );

		foreach ( self::POLICY_PATTERNS as $type => $needles ) {
			foreach ( $needles as $needle ) {
				if ( false !== strpos( $haystack, $needle ) ) {
					return $type;
				}
			}
		}

		return '';
	}

	/**
	 * Cart, checkout and account pages are interactive tools rather than
	 * knowledge. Their text is still exported, but flagged so a retrieval
	 * index can weight or skip it.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	private function is_functional_page( $post ) {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}

		foreach ( array( 'cart', 'checkout', 'myaccount' ) as $key ) {
			if ( (int) wc_get_page_id( $key ) === $post->ID ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Terms attached to a post, grouped by taxonomy.
	 *
	 * @param WP_Post      $post      Post object.
	 * @param WP_Post_Type $post_type Post type object.
	 * @return array
	 */
	private function taxonomies_for( $post, $post_type ) {
		$grouped = array();

		foreach ( get_object_taxonomies( $post_type->name, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->public ) {
				continue;
			}

			$terms = wp_get_post_terms( $post->ID, $taxonomy->name );

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			$grouped[ $taxonomy->name ] = array_map( array( 'Caidel_Html_To_Markdown', 'decode' ), wp_list_pluck( $terms, 'name' ) );
		}

		return $grouped;
	}

	/**
	 * Pull question and answer pairs out of rendered page markup.
	 *
	 * @param string $html        Rendered HTML.
	 * @param string $url         Source URL.
	 * @param string $title       Source title.
	 * @param bool   $is_faq_page Whether the page itself is an FAQ page.
	 */
	private function collect_faqs( $html, $url, $title, $is_faq_page ) {
		if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return;
		}

		$document = new DOMDocument( '1.0', 'UTF-8' );

		if ( function_exists( 'mb_encode_numericentity' ) ) {
			$html = mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), 'UTF-8' );
		}

		$state  = libxml_use_internal_errors( true );
		$loaded = $document->loadHTML( '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET );

		libxml_clear_errors();
		libxml_use_internal_errors( $state );

		if ( ! $loaded ) {
			return;
		}

		$this->collect_details_faqs( $document, $url, $title );
		$this->collect_class_faqs( $document, $url, $title );

		if ( $is_faq_page ) {
			$this->collect_heading_faqs( $document, $url, $title );
		}
	}

	/**
	 * Extract details/summary accordions.
	 *
	 * @param DOMDocument $document Parsed document.
	 * @param string      $url      Source URL.
	 * @param string      $title    Source title.
	 */
	private function collect_details_faqs( $document, $url, $title ) {
		foreach ( $document->getElementsByTagName( 'details' ) as $details ) {
			$question = '';
			$answer   = '';

			foreach ( $details->childNodes as $child ) {
				if ( XML_ELEMENT_NODE === $child->nodeType && 'summary' === strtolower( $child->nodeName ) ) {
					$question = trim( preg_replace( '/\s+/u', ' ', $child->textContent ) );
					continue;
				}

				$answer .= $document->saveHTML( $child );
			}

			$this->add_faq( $question, Caidel_Html_To_Markdown::convert( $answer, $url ), $url, $title, 'details' );
		}
	}

	/**
	 * Extract FAQ blocks emitted by the common SEO plugins.
	 *
	 * @param DOMDocument $document Parsed document.
	 * @param string      $url      Source URL.
	 * @param string      $title    Source title.
	 */
	private function collect_class_faqs( $document, $url, $title ) {
		$pairs = array(
			array( 'schema-faq-question', 'schema-faq-answer' ),
			array( 'rank-math-question', 'rank-math-answer' ),
			array( 'wp-block-yoast-faq-block-question', 'wp-block-yoast-faq-block-answer' ),
		);

		$xpath = new DOMXPath( $document );

		foreach ( $pairs as $pair ) {
			$questions = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ' . $pair[0] . ' ")]' );

			if ( ! $questions ) {
				continue;
			}

			foreach ( $questions as $question_node ) {
				$answer_node = $question_node->nextSibling;

				while ( $answer_node && XML_ELEMENT_NODE !== $answer_node->nodeType ) {
					$answer_node = $answer_node->nextSibling;
				}

				if ( ! $answer_node ) {
					continue;
				}

				$this->add_faq(
					trim( preg_replace( '/\s+/u', ' ', $question_node->textContent ) ),
					Caidel_Html_To_Markdown::convert( $document->saveHTML( $answer_node ), $url ),
					$url,
					$title,
					'faq-block'
				);
			}
		}
	}

	/**
	 * On dedicated FAQ pages, treat headings that end in a question mark as questions.
	 *
	 * @param DOMDocument $document Parsed document.
	 * @param string      $url      Source URL.
	 * @param string      $title    Source title.
	 */
	private function collect_heading_faqs( $document, $url, $title ) {
		foreach ( array( 'h2', 'h3', 'h4' ) as $tag ) {
			foreach ( $document->getElementsByTagName( $tag ) as $heading ) {
				$question = trim( preg_replace( '/\s+/u', ' ', $heading->textContent ) );

				if ( '' === $question || '?' !== substr( $question, -1 ) ) {
					continue;
				}

				$answer  = '';
				$sibling = $heading->nextSibling;

				while ( $sibling ) {
					if ( XML_ELEMENT_NODE === $sibling->nodeType && in_array( strtolower( $sibling->nodeName ), array( 'h1', 'h2', 'h3', 'h4' ), true ) ) {
						break;
					}

					$answer .= $document->saveHTML( $sibling );
					$sibling = $sibling->nextSibling;
				}

				$this->add_faq( $question, Caidel_Html_To_Markdown::convert( $answer, $url ), $url, $title, 'heading' );
			}
		}
	}

	/**
	 * Record a question and answer pair, ignoring duplicates and empties.
	 *
	 * @param string $question Question text.
	 * @param string $answer   Answer Markdown.
	 * @param string $url      Source URL.
	 * @param string $title    Source title.
	 * @param string $method   How the pair was detected.
	 */
	private function add_faq( $question, $answer, $url, $title, $method ) {
		$question = trim( $question );
		$answer   = trim( $answer );

		if ( '' === $question || '' === $answer ) {
			return;
		}

		$key = md5( strtolower( $question ) . '|' . $url );

		if ( isset( $this->faqs[ $key ] ) ) {
			return;
		}

		$this->faqs[ $key ] = array(
			'question'     => $question,
			'answer'       => $answer,
			'source_url'   => $url,
			'source_title' => $title,
			'method'       => $method,
		);
	}

	/**
	 * Write the policy index and a copy of each policy document.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_policies( Caidel_Knowledge_Writer $writer ) {
		$index = array();

		foreach ( $this->policies as $type => $policy ) {
			$category = isset( self::POLICY_CATEGORIES[ $type ] ) ? self::POLICY_CATEGORIES[ $type ] : 'policy';
			$file     = ( 'policy' === $category ? 'policies/' : 'key-pages/' ) . $type . '.md';

			$writer->add_string(
				$file,
				'# ' . $policy['title'] . "\n\n> Source: " . $policy['url'] . "\n\n" . $policy['markdown'] . "\n"
			);

			$index[ $type ] = array(
				'category'     => $category,
				'title'        => $policy['title'],
				'url'          => $policy['url'],
				'file'         => $file,
				'content_file' => $policy['file'],
			);
		}

		$writer->add_json( 'policies/policies.json', $index, count( $index ) );
	}

	/**
	 * Write the collected FAQ pairs.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_faqs( Caidel_Knowledge_Writer $writer ) {
		$writer->open_csv( 'faq/faq.csv', array( 'question', 'answer', 'source_url', 'source_title', 'detected_by' ) );

		$markdown = "# Frequently asked questions\n";

		foreach ( $this->faqs as $faq ) {
			$writer->write_csv_row(
				'faq/faq.csv',
				array( $faq['question'], $faq['answer'], $faq['source_url'], $faq['source_title'], $faq['method'] )
			);

			$markdown .= "\n## " . $faq['question'] . "\n\n" . $faq['answer'] . "\n\n> Source: " . $faq['source_url'] . "\n";
		}

		$writer->add_string( 'faq/faq.md', $markdown, count( $this->faqs ) );
	}

	/**
	 * Write the media index. Only URLs and alt text are exported, never binaries.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_media( Caidel_Knowledge_Writer $writer ) {
		$writer->open_csv(
			'media/media.csv',
			array( 'id', 'url', 'mime_type', 'title', 'alt_text', 'caption', 'description', 'width', 'height', 'attached_to_id', 'attached_to_url' )
		);

		$paged = 1;

		do {
			$attachments = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => self::BATCH_SIZE,
					'paged'          => $paged,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);

			foreach ( $attachments as $attachment ) {
				$meta = wp_get_attachment_metadata( $attachment->ID );

				$writer->write_csv_row(
					'media/media.csv',
					array(
						$attachment->ID,
						wp_get_attachment_url( $attachment->ID ),
						get_post_mime_type( $attachment->ID ),
						Caidel_Html_To_Markdown::decode( $attachment->post_title ),
						Caidel_Html_To_Markdown::decode( get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true ) ),
						Caidel_Html_To_Markdown::to_text( $attachment->post_excerpt ),
						Caidel_Html_To_Markdown::to_text( $attachment->post_content ),
						isset( $meta['width'] ) ? $meta['width'] : '',
						isset( $meta['height'] ) ? $meta['height'] : '',
						$attachment->post_parent,
						$attachment->post_parent ? get_permalink( $attachment->post_parent ) : '',
					)
				);
			}

			++$paged;
			$found = count( $attachments );
		} while ( self::BATCH_SIZE === $found );
	}

	/**
	 * Build a collision free file name for a post.
	 *
	 * @param string  $directory Target directory inside the archive.
	 * @param WP_Post $post      Post object.
	 * @return string
	 */
	private function unique_name( $directory, $post ) {
		$name = sanitize_file_name( '' !== $post->post_name ? $post->post_name : sanitize_title( get_the_title( $post ) ) );
		$name = '' !== $name ? $name : 'post';

		if ( isset( $this->used_names[ $directory ][ $name ] ) ) {
			$name .= '-' . $post->ID;
		}

		$this->used_names[ $directory ][ $name ] = true;

		return $name;
	}

	/**
	 * Count words in Markdown, UTF-8 safe.
	 *
	 * @param string $text Markdown text.
	 * @return int
	 */
	private function word_count( $text ) {
		return preg_match_all( '/\S+/u', $text );
	}

	/**
	 * Render a YAML front matter block.
	 *
	 * @param array $data Front matter fields.
	 * @return string
	 */
	private function front_matter( array $data ) {
		$lines = array( '---' );

		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( empty( $value ) ) {
					continue;
				}

				$lines[] = $key . ':';

				foreach ( $value as $sub_key => $sub_value ) {
					if ( is_array( $sub_value ) ) {
						$lines[] = '  ' . $sub_key . ':';

						foreach ( $sub_value as $item ) {
							$lines[] = '    - ' . self::yaml_scalar( $item );
						}

						continue;
					}

					$lines[] = '  ' . $sub_key . ': ' . self::yaml_scalar( $sub_value );
				}

				continue;
			}

			$lines[] = $key . ': ' . self::yaml_scalar( $value );
		}

		$lines[] = '---';

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Quote a scalar for YAML.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function yaml_scalar( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		$value = str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $value );
		$value = str_replace( array( '\\', '"' ), array( '\\\\', '\"' ), $value );

		return '"' . $value . '"';
	}
}
