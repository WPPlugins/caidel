<?php
/**
 * Hard constraints an agent puts on a search.
 *
 * Ranking answers "what is this shopper asking for". It does not answer "under
 * thirty euros", "fragrance free", or "nothing with coconut in it". A retrieval
 * model asked to honour a budget treats it as a hint: a live test returned three
 * products at 31 to 33 euros for a query that said under 30. Asked to honour an
 * exclusion it does worse — the query "brightening glow serum for sensitive skin
 * no coconut oil" returned, as its single result, a scented citrus serum that is
 * not listed for sensitive skin. Negation is the hardest thing for a similarity
 * score to express and the most expensive thing for a shopper to get wrong.
 *
 * Constraints belong in the query string, where they are applied rather than
 * interpreted.
 *
 * Applied after retrieval, over the whole candidate set the ranker returned, so
 * ranking still decides the order and the filter only decides membership.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A set of constraints, and the test of one product against them.
 */
final class Caidel_Agent_Criteria {

	/**
	 * Minimum price, or null.
	 *
	 * @var float|null
	 */
	private $min_price;

	/**
	 * Maximum price, or null.
	 *
	 * @var float|null
	 */
	private $max_price;

	/**
	 * Whether to keep only buyable products.
	 *
	 * @var bool
	 */
	private $in_stock;

	/**
	 * Required attributes as label to accepted values.
	 *
	 * @var array
	 */
	private $attributes;

	/**
	 * Terms that must not appear anywhere in a product's text.
	 *
	 * @var array
	 */
	private $exclude;

	/**
	 * Constructor.
	 *
	 * @param float|null $min_price  Minimum price.
	 * @param float|null $max_price  Maximum price.
	 * @param bool       $in_stock   Whether to require stock.
	 * @param array      $attributes Required attributes.
	 * @param array      $exclude    Terms that disqualify a product.
	 */
	private function __construct( $min_price, $max_price, $in_stock, array $attributes, array $exclude ) {
		$this->min_price  = $min_price;
		$this->max_price  = $max_price;
		$this->in_stock   = $in_stock;
		$this->attributes = $attributes;
		$this->exclude    = $exclude;
	}

	/**
	 * Build from request parameters.
	 *
	 * @param array $params Raw parameters.
	 * @return Caidel_Agent_Criteria
	 */
	public static function from_params( array $params ) {
		$min = isset( $params['min_price'] ) && '' !== $params['min_price'] ? (float) $params['min_price'] : null;
		$max = isset( $params['max_price'] ) && '' !== $params['max_price'] ? (float) $params['max_price'] : null;

		$in_stock = ! empty( $params['in_stock'] );

		$attributes = array();

		if ( isset( $params['attributes'] ) && is_array( $params['attributes'] ) ) {
			foreach ( $params['attributes'] as $label => $value ) {
				$values = is_array( $value ) ? $value : explode( ',', (string) $value );
				$values = array_values( array_filter( array_map( 'trim', array_map( 'strval', $values ) ) ) );

				if ( $values ) {
					$attributes[ trim( (string) $label ) ] = $values;
				}
			}
		}

		$exclude = array();

		if ( isset( $params['exclude'] ) && '' !== $params['exclude'] ) {
			$raw = is_array( $params['exclude'] ) ? $params['exclude'] : explode( ',', (string) $params['exclude'] );

			foreach ( $raw as $term ) {
				$term = trim( strtolower( (string) $term ) );

				if ( '' !== $term ) {
					$exclude[] = $term;
				}
			}
		}

		return new self( $min, $max, $in_stock, $attributes, $exclude );
	}

	/**
	 * Whether nothing was constrained.
	 *
	 * @return bool
	 */
	public function is_empty() {
		return null === $this->min_price && null === $this->max_price && ! $this->in_stock && ! $this->attributes && ! $this->exclude;
	}

	/**
	 * The constraints, for echoing back so an agent can see what was understood.
	 *
	 * @return array
	 */
	public function to_array() {
		$out = array();

		if ( null !== $this->min_price ) {
			$out['min_price'] = $this->min_price;
		}

		if ( null !== $this->max_price ) {
			$out['max_price'] = $this->max_price;
		}

		if ( $this->in_stock ) {
			$out['in_stock'] = true;
		}

		if ( $this->attributes ) {
			$out['attributes'] = $this->attributes;
		}

		if ( $this->exclude ) {
			$out['exclude'] = $this->exclude;
		}

		return $out;
	}

	/**
	 * The constraints the retrieval service can apply for us.
	 *
	 * Sent upstream rather than applied here, because the service cuts its result
	 * set to the products it considers relevant before this plugin sees any of
	 * them. A filter applied afterwards can only subtract from that cut: on a live
	 * test the query "brightening glow serum for sensitive skin no coconut oil"
	 * came back as one product, so max_price=30 downstream left nothing at all,
	 * while the same constraint applied upstream returned forty.
	 *
	 * Attributes are absent on purpose — the service has no facet filter, so those
	 * stay local. Everything sent here is also re-applied locally, which costs one
	 * comparison per product and keeps the answer correct against a service too old
	 * to know these parameters.
	 *
	 * @return array
	 */
	public function service_args() {
		$args = array();

		if ( null !== $this->min_price ) {
			$args['min_price'] = $this->min_price;
		}

		if ( null !== $this->max_price ) {
			$args['max_price'] = $this->max_price;
		}

		if ( $this->in_stock ) {
			$args['in_stock'] = 'true';
		}

		if ( $this->exclude ) {
			$args['exclude'] = implode( ',', $this->exclude );
		}

		return $args;
	}

	/**
	 * Whether a product satisfies every constraint.
	 *
	 * @param WC_Product $product Product to test.
	 * @return bool
	 */
	public function matches( $product ) {
		if ( $this->in_stock && ! $product->is_in_stock() ) {
			return false;
		}

		if ( ! $this->matches_price( $product ) ) {
			return false;
		}

		if ( ! $this->matches_attributes( $product ) ) {
			return false;
		}

		return $this->matches_exclusions( $product );
	}

	/**
	 * Exclusion test.
	 *
	 * Plain case-insensitive substring matching over everything the product says
	 * about itself. Two things follow from that, and both are stated in the
	 * parameter description rather than left for an agent to discover:
	 *
	 * It errs toward excluding. A product whose text reads "coconut free" contains
	 * the word and is dropped. For the constraint this exists to serve — an
	 * ingredient that causes a reaction — a missed option is a far cheaper mistake
	 * than a recommended allergen.
	 *
	 * It matches text, not chemistry. Excluding "coconut" will not catch
	 * caprylic/capric triglyceride, which is usually coconut derived but never says
	 * so. This filter narrows a set; it does not certify one.
	 *
	 * @param WC_Product $product Product to test.
	 * @return bool
	 */
	private function matches_exclusions( $product ) {
		if ( ! $this->exclude ) {
			return true;
		}

		$haystack = strtolower( $this->searchable_text( $product ) );

		foreach ( $this->exclude as $term ) {
			if ( false !== strpos( $haystack, $term ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Everything a product says about itself, as one string.
	 *
	 * @param WC_Product $product Product to read.
	 * @return string
	 */
	private function searchable_text( $product ) {
		$parts = array(
			$product->get_name(),
			$product->get_sku(),
			$product->get_short_description(),
			$product->get_description(),
		);

		foreach ( Caidel_Agent_Formatter::visible_attributes( $product ) as $label => $values ) {
			$parts[] = $label;
			$parts[] = implode( ' ', $values );
		}

		return Caidel_Agent_Formatter::text( implode( ' ', $parts ) );
	}

	/**
	 * Price test.
	 *
	 * A variable product is judged on its range: it passes a budget when anything
	 * a shopper could actually buy falls inside it, which is what "show me something
	 * under thirty" means when the 30ml is 28 and the 100ml is 78.
	 *
	 * @param WC_Product $product Product to test.
	 * @return bool
	 */
	private function matches_price( $product ) {
		if ( null === $this->min_price && null === $this->max_price ) {
			return true;
		}

		$range = $this->price_range( $product );

		if ( null === $range ) {
			return false;
		}

		list( $low, $high ) = $range;

		if ( null !== $this->max_price && $low > $this->max_price ) {
			return false;
		}

		if ( null !== $this->min_price && $high < $this->min_price ) {
			return false;
		}

		return true;
	}

	/**
	 * Lowest and highest displayed price, or null when the product has no price.
	 *
	 * @param WC_Product $product Product to price.
	 * @return array|null
	 */
	private function price_range( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			$prices = $product->get_variation_prices( true );

			if ( empty( $prices['price'] ) ) {
				return null;
			}

			$values = array_map( 'floatval', $prices['price'] );

			return array( min( $values ), max( $values ) );
		}

		if ( '' === (string) $product->get_price() ) {
			return null;
		}

		$price = (float) wc_get_price_to_display( $product );

		return array( $price, $price );
	}

	/**
	 * Attribute test.
	 *
	 * Every requested attribute must be present, and one of the requested values
	 * must match: AND across facets, OR within one, which is how a shopper reads
	 * "fragrance free, in either 30ml or 50ml".
	 *
	 * @param WC_Product $product Product to test.
	 * @return bool
	 */
	private function matches_attributes( $product ) {
		if ( ! $this->attributes ) {
			return true;
		}

		$have = array();

		foreach ( Caidel_Agent_Formatter::visible_attributes( $product ) as $label => $values ) {
			$have[ strtolower( $label ) ] = array_map( 'strtolower', $values );
		}

		foreach ( $this->attributes as $label => $wanted ) {
			$key = strtolower( $label );

			if ( ! isset( $have[ $key ] ) ) {
				return false;
			}

			$hit = false;

			foreach ( $wanted as $value ) {
				if ( in_array( strtolower( $value ), $have[ $key ], true ) ) {
					$hit = true;
					break;
				}
			}

			if ( ! $hit ) {
				return false;
			}
		}

		return true;
	}
}
