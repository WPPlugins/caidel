<?php
/**
 * Converts rendered HTML into retrieval friendly Markdown.
 *
 * The knowledge export is consumed by retrieval pipelines, so structure
 * (headings, lists, tables, links) is preserved instead of being flattened
 * by strip_tags().
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal, dependency free HTML to Markdown converter.
 */
final class Caidel_Html_To_Markdown {

	/**
	 * Tags whose contents never carry public knowledge.
	 */
	const DROPPED_TAGS = array( 'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'head', 'link', 'meta', 'iframe', 'video', 'audio', 'source' );

	/**
	 * Ordered list counters, keyed by nesting depth.
	 *
	 * @var array
	 */
	private $counters = array();

	/**
	 * Current list nesting depth.
	 *
	 * @var int
	 */
	private $depth = 0;

	/**
	 * Base URL used to absolutize relative links.
	 *
	 * @var string
	 */
	private $base_url = '';

	/**
	 * Convert an HTML fragment to Markdown.
	 *
	 * @param string $html     HTML fragment.
	 * @param string $base_url Optional base URL for relative links.
	 * @return string
	 */
	public static function convert( $html, $base_url = '' ) {
		$html = (string) $html;

		if ( '' === trim( $html ) ) {
			return '';
		}

		$instance           = new self();
		$instance->base_url = $base_url ? $base_url : home_url( '/' );

		return $instance->run( $html );
	}

	/**
	 * Convert an HTML fragment to a single line of plain text.
	 *
	 * @param string $html HTML fragment.
	 * @return string
	 */
	public static function to_text( $html ) {
		$markdown = self::convert( $html );
		$markdown = preg_replace( '/\s+/u', ' ', $markdown );

		return trim( (string) $markdown );
	}

	/**
	 * Decode a plain text label such as a title, name or term.
	 *
	 * WordPress stores titles and term names with HTML entities intact, which
	 * would otherwise reach the corpus as literal "&amp;".
	 *
	 * @param string $text Raw label.
	 * @return string
	 */
	public static function decode( $text ) {
		$text = wp_strip_all_tags( (string) $text );

		return trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Parse and walk the document.
	 *
	 * @param string $html HTML fragment.
	 * @return string
	 */
	private function run( $html ) {
		$document = $this->load_document( $html );

		if ( null === $document ) {
			return trim( wp_strip_all_tags( $html ) );
		}

		$root = $document->getElementsByTagName( 'body' )->item( 0 );

		if ( ! $root ) {
			return trim( wp_strip_all_tags( $html ) );
		}

		return $this->tidy( $this->children( $root ) );
	}

	/**
	 * Build a DOMDocument for the fragment without emitting libxml warnings.
	 *
	 * @param string $html HTML fragment.
	 * @return DOMDocument|null
	 */
	private function load_document( $html ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return null;
		}

		// Encode non-ASCII as numeric entities so libxml keeps UTF-8 intact.
		if ( function_exists( 'mb_encode_numericentity' ) ) {
			$html = mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), 'UTF-8' );
		}

		$document       = new DOMDocument( '1.0', 'UTF-8' );
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML(
			'<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
			LIBXML_NONET
		);

		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		return $loaded ? $document : null;
	}

	/**
	 * Render every child node of an element.
	 *
	 * @param DOMNode $node Parent node.
	 * @return string
	 */
	private function children( $node ) {
		$output = '';

		foreach ( $node->childNodes as $child ) {
			$output .= $this->render( $child );
		}

		return $output;
	}

	/**
	 * Render a single node.
	 *
	 * @param DOMNode $node Node to render.
	 * @return string
	 */
	private function render( $node ) {
		if ( XML_TEXT_NODE === $node->nodeType ) {
			return preg_replace( '/[ \t\r\n]+/u', ' ', $node->nodeValue );
		}

		if ( XML_CDATA_SECTION_NODE === $node->nodeType ) {
			return (string) $node->nodeValue;
		}

		if ( XML_ELEMENT_NODE !== $node->nodeType ) {
			return '';
		}

		$tag = strtolower( $node->nodeName );

		if ( in_array( $tag, self::DROPPED_TAGS, true ) ) {
			return '';
		}

		if ( $this->is_hidden( $node ) ) {
			return '';
		}

		switch ( $tag ) {
			case 'br':
				return "  \n";

			case 'hr':
				return "\n\n---\n\n";

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$level = (int) substr( $tag, 1 );
				$text  = $this->inline( $node );

				return '' === $text ? '' : "\n\n" . str_repeat( '#', $level ) . ' ' . $text . "\n\n";

			case 'strong':
			case 'b':
				return $this->wrap_inline( $node, '**' );

			case 'em':
			case 'i':
				return $this->wrap_inline( $node, '*' );

			case 'del':
			case 's':
			case 'strike':
				return $this->wrap_inline( $node, '~~' );

			case 'code':
				return $this->is_inside( $node, 'pre' ) ? $this->children( $node ) : $this->wrap_inline( $node, '`' );

			case 'pre':
				return "\n\n```\n" . trim( $node->textContent ) . "\n```\n\n";

			case 'a':
				return $this->render_link( $node );

			case 'img':
				return $this->render_image( $node );

			case 'ul':
			case 'ol':
				return $this->render_list( $node, $tag );

			case 'li':
				return $this->children( $node );

			case 'dl':
				return "\n\n" . $this->children( $node ) . "\n\n";

			case 'dt':
				return "\n\n**" . trim( $this->inline( $node ) ) . "**\n";

			case 'dd':
				return trim( $this->inline( $node ) ) . "\n";

			case 'blockquote':
				return $this->render_blockquote( $node );

			case 'table':
				return $this->render_table( $node );

			case 'details':
				return $this->render_details( $node );

			case 'summary':
				return $this->children( $node );

			case 'form':
				return $this->render_form( $node );

			case 'input':
			case 'textarea':
			case 'select':
				return $this->render_field( $node );

			case 'option':
			case 'button':
			case 'label':
				return $this->children( $node );

			case 'p':
			case 'div':
			case 'section':
			case 'article':
			case 'header':
			case 'footer':
			case 'main':
			case 'aside':
			case 'nav':
			case 'figure':
			case 'figcaption':
			case 'address':
			case 'tr':
				return "\n\n" . trim( $this->children( $node ) ) . "\n\n";

			default:
				return $this->children( $node );
		}
	}

	/**
	 * Render inline content, collapsed to a single line.
	 *
	 * @param DOMNode $node Node to render.
	 * @return string
	 */
	private function inline( $node ) {
		$text = preg_replace( '/\s+/u', ' ', $this->children( $node ) );

		return trim( (string) $text );
	}

	/**
	 * Wrap inline content in a Markdown marker, preserving surrounding spaces.
	 *
	 * @param DOMNode $node   Node to render.
	 * @param string  $marker Markdown marker.
	 * @return string
	 */
	private function wrap_inline( $node, $marker ) {
		$raw  = $this->children( $node );
		$text = trim( $raw );

		if ( '' === $text ) {
			return '';
		}

		$lead  = ( '' !== $raw && ' ' === substr( $raw, 0, 1 ) ) ? ' ' : '';
		$trail = ( '' !== $raw && ' ' === substr( $raw, -1 ) ) ? ' ' : '';

		return $lead . $marker . $text . $marker . $trail;
	}

	/**
	 * Render an anchor.
	 *
	 * @param DOMElement $node Anchor element.
	 * @return string
	 */
	private function render_link( $node ) {
		$text = $this->inline( $node );
		$href = $this->absolutize( $node->getAttribute( 'href' ) );

		if ( '' === $text ) {
			return '';
		}

		if ( '' === $href || 0 === strpos( $href, '#' ) || 0 === strpos( $href, 'javascript:' ) ) {
			return $text;
		}

		return '[' . $text . '](' . $href . ')';
	}

	/**
	 * Render an image as a Markdown image with its alt text.
	 *
	 * @param DOMElement $node Image element.
	 * @return string
	 */
	private function render_image( $node ) {
		$src = $this->absolutize( $node->getAttribute( 'src' ) );
		$alt = trim( $node->getAttribute( 'alt' ) );

		if ( '' === $src ) {
			return '' === $alt ? '' : $alt;
		}

		return '![' . $alt . '](' . $src . ')';
	}

	/**
	 * Render an ordered or unordered list.
	 *
	 * @param DOMElement $node List element.
	 * @param string     $tag  Either ul or ol.
	 * @return string
	 */
	private function render_list( $node, $tag ) {
		$indent = str_repeat( '    ', $this->depth );
		$items  = array();

		++$this->depth;
		$this->counters[ $this->depth ] = 0;

		foreach ( $node->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType || 'li' !== strtolower( $child->nodeName ) ) {
				continue;
			}

			++$this->counters[ $this->depth ];

			$marker  = 'ol' === $tag ? $this->counters[ $this->depth ] . '.' : '-';
			$content = trim( $this->children( $child ) );
			$content = preg_replace( '/\n{2,}/u', "\n", (string) $content );
			$content = str_replace( "\n", "\n" . $indent . '    ', $content );

			if ( '' === $content ) {
				continue;
			}

			$items[] = $indent . $marker . ' ' . $content;
		}

		unset( $this->counters[ $this->depth ] );
		--$this->depth;

		if ( empty( $items ) ) {
			return '';
		}

		return "\n\n" . implode( "\n", $items ) . "\n\n";
	}

	/**
	 * Render a blockquote.
	 *
	 * @param DOMElement $node Blockquote element.
	 * @return string
	 */
	private function render_blockquote( $node ) {
		$content = trim( $this->children( $node ) );

		if ( '' === $content ) {
			return '';
		}

		$lines = explode( "\n", $content );

		foreach ( $lines as $index => $line ) {
			$lines[ $index ] = '> ' . trim( $line );
		}

		return "\n\n" . implode( "\n", $lines ) . "\n\n";
	}

	/**
	 * Render a table as a Markdown table.
	 *
	 * @param DOMElement $node Table element.
	 * @return string
	 */
	private function render_table( $node ) {
		$rows = array();

		foreach ( $node->getElementsByTagName( 'tr' ) as $row ) {
			$cells = array();

			foreach ( $row->childNodes as $cell ) {
				if ( XML_ELEMENT_NODE !== $cell->nodeType ) {
					continue;
				}

				$cell_tag = strtolower( $cell->nodeName );

				if ( 'td' !== $cell_tag && 'th' !== $cell_tag ) {
					continue;
				}

				$cells[] = str_replace( '|', '\\|', $this->inline( $cell ) );
			}

			if ( ! empty( $cells ) ) {
				$rows[] = $cells;
			}
		}

		if ( empty( $rows ) ) {
			return '';
		}

		$width = 0;

		foreach ( $rows as $row ) {
			$width = max( $width, count( $row ) );
		}

		$lines = array();

		foreach ( $rows as $index => $row ) {
			$row     = array_pad( $row, $width, '' );
			$lines[] = '| ' . implode( ' | ', $row ) . ' |';

			if ( 0 === $index ) {
				$lines[] = '|' . str_repeat( ' --- |', $width );
			}
		}

		return "\n\n" . implode( "\n", $lines ) . "\n\n";
	}

	/**
	 * Render a details/summary block as a question and answer pair.
	 *
	 * @param DOMElement $node Details element.
	 * @return string
	 */
	private function render_details( $node ) {
		$summary = '';
		$body    = '';

		foreach ( $node->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType && 'summary' === strtolower( $child->nodeName ) ) {
				$summary = $this->inline( $child );
				continue;
			}

			$body .= $this->render( $child );
		}

		$body = trim( $body );

		if ( '' === $summary && '' === $body ) {
			return '';
		}

		if ( '' === $summary ) {
			return "\n\n" . $body . "\n\n";
		}

		return "\n\n**" . $summary . "**\n\n" . $body . "\n\n";
	}

	/**
	 * Render a form as a labelled field list.
	 *
	 * Field labels describe what a shop asks visitors for, which is useful
	 * knowledge for an agent even though the values are not public.
	 *
	 * @param DOMElement $node Form element.
	 * @return string
	 */
	private function render_form( $node ) {
		$fields = trim( $this->children( $node ) );

		if ( '' === $fields ) {
			return '';
		}

		return "\n\n" . $fields . "\n\n";
	}

	/**
	 * Render a single form control.
	 *
	 * @param DOMElement $node Form control element.
	 * @return string
	 */
	private function render_field( $node ) {
		$tag  = strtolower( $node->nodeName );
		$type = 'input' === $tag ? strtolower( $node->getAttribute( 'type' ) ) : $tag;

		if ( in_array( $type, array( 'hidden', 'submit', 'button', 'image', 'reset' ), true ) ) {
			return '';
		}

		$label = $this->field_label( $node );
		$parts = array();

		if ( '' !== $type ) {
			$parts[] = $type;
		}

		if ( 'true' === $node->getAttribute( 'aria-required' ) || $node->hasAttribute( 'required' ) ) {
			$parts[] = 'required';
		}

		if ( 'select' === $tag ) {
			$options = array();

			foreach ( $node->getElementsByTagName( 'option' ) as $option ) {
				$value = trim( $option->textContent );

				if ( '' !== $value ) {
					$options[] = $value;
				}
			}

			if ( ! empty( $options ) ) {
				$parts[] = 'options: ' . implode( ', ', $options );
			}
		}

		if ( '' === $label ) {
			return '';
		}

		return "\n- " . $label . ' (' . implode( '; ', $parts ) . ')';
	}

	/**
	 * Best effort label for a form control.
	 *
	 * @param DOMElement $node Form control element.
	 * @return string
	 */
	private function field_label( $node ) {
		foreach ( array( 'aria-label', 'placeholder', 'name', 'id' ) as $attribute ) {
			$value = trim( $node->getAttribute( $attribute ) );

			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Detect nodes hidden from visitors.
	 *
	 * @param DOMElement $node Element to inspect.
	 * @return bool
	 */
	private function is_hidden( $node ) {
		if ( $node->hasAttribute( 'hidden' ) || 'true' === $node->getAttribute( 'aria-hidden' ) ) {
			return true;
		}

		$style = strtolower( str_replace( ' ', '', $node->getAttribute( 'style' ) ) );

		if ( false !== strpos( $style, 'display:none' ) || false !== strpos( $style, 'visibility:hidden' ) ) {
			return true;
		}

		$class = ' ' . strtolower( $node->getAttribute( 'class' ) ) . ' ';

		return false !== strpos( $class, ' screen-reader-text ' );
	}

	/**
	 * Check whether a node has an ancestor with the given tag.
	 *
	 * @param DOMNode $node Node to inspect.
	 * @param string  $tag  Ancestor tag name.
	 * @return bool
	 */
	private function is_inside( $node, $tag ) {
		$parent = $node->parentNode;

		while ( $parent instanceof DOMNode ) {
			if ( XML_ELEMENT_NODE === $parent->nodeType && strtolower( $parent->nodeName ) === $tag ) {
				return true;
			}

			$parent = $parent->parentNode;
		}

		return false;
	}

	/**
	 * Turn a relative URL into an absolute one.
	 *
	 * @param string $url Raw URL.
	 * @return string
	 */
	private function absolutize( $url ) {
		$url = trim( (string) $url );

		if ( '' === $url ) {
			return '';
		}

		if ( preg_match( '#^(https?:)?//#i', $url ) || preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) ) {
			return $url;
		}

		if ( 0 === strpos( $url, '#' ) ) {
			return $url;
		}

		if ( function_exists( 'wp_make_link_relative' ) ) {
			return untrailingslashit( $this->base_url ) . '/' . ltrim( $url, '/' );
		}

		return $url;
	}

	/**
	 * Normalise whitespace in the final Markdown.
	 *
	 * @param string $markdown Raw Markdown.
	 * @return string
	 */
	private function tidy( $markdown ) {
		$markdown = str_replace( "\xc2\xa0", ' ', (string) $markdown );
		$markdown = preg_replace( '/[ \t]+\n/u', "\n", $markdown );
		$markdown = preg_replace( '/\n{3,}/u', "\n\n", (string) $markdown );
		$markdown = preg_replace( '/^[ \t]+$/mu', '', (string) $markdown );
		$markdown = preg_replace( '/[ \t]{2,}/u', ' ', (string) $markdown );

		return trim( (string) $markdown );
	}
}
