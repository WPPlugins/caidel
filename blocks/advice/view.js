/**
 * Product finder: ask, read, ask again.
 *
 * The block already works without this file — the form is a GET and the server
 * renders the answer. What this adds is that the second question does not cost a
 * page load, because the second question is the one that finds the product.
 *
 * The search box is never re-rendered. It keeps its value, its selection and its
 * focus across a query, so editing "for dry hair" into "for dry curly hair" is
 * three keystrokes and Enter.
 */
( function () {
	'use strict';

	var config = window.caidelFinder || {};
	var strings = config.strings || {};

	function text( value ) {
		return value === null || value === undefined ? '' : String( value );
	}

	/** Build an element with text content. Never innerHTML: this renders shop data. */
	function el( tag, className, content ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( content !== undefined && content !== null && content !== '' ) {
			node.textContent = text( content );
		}
		return node;
	}

	function priceLabel( product ) {
		var currency = product.currency ? ' ' + product.currency : '';
		if ( product.price_from && product.price_to ) {
			return product.price_from + '–' + product.price_to + currency;
		}
		return product.price ? product.price + currency : '';
	}

	function card( product ) {
		var item = el( 'li', 'caidel-finder__card' );

		if ( product.image ) {
			var thumb = document.createElement( 'a' );
			thumb.className = 'caidel-finder__thumb';
			thumb.href = product.url;
			thumb.tabIndex = -1;
			thumb.setAttribute( 'aria-hidden', 'true' );
			var img = document.createElement( 'img' );
			img.src = product.image;
			img.alt = '';
			img.loading = 'lazy';
			thumb.appendChild( img );
			item.appendChild( thumb );
		}

		var body = el( 'div', 'caidel-finder__body' );

		var name = el( 'a', 'caidel-finder__name', product.name );
		name.href = product.url;
		body.appendChild( name );

		var meta = el( 'p', 'caidel-finder__meta' );
		var price = priceLabel( product );
		if ( price ) {
			meta.appendChild( el( 'span', 'caidel-finder__price', price ) );
		}
		if ( product.in_stock === false ) {
			meta.appendChild( el( 'span', 'caidel-finder__stock', strings.outOf || 'Out of stock' ) );
		}
		if ( meta.childNodes.length ) {
			body.appendChild( meta );
		}

		// Before the reason, never after: a caution read after the sales copy has
		// been read too late.
		if ( product.contains && product.contains.length ) {
			body.appendChild( el(
				'p',
				'caidel-finder__warning',
				( strings.contains || 'Contains %s, which you asked to avoid.' )
					.replace( '%s', product.contains.join( ', ' ) )
			) );
		}

		// Only a reason the model wrote for this question. `matched_on` is raw
		// catalogue text and reads as a claim the shop never made.
		var reason = product.reason || product.summary || '';
		if ( reason && ( ! product.reason_source || product.reason_source === 'model' ) ) {
			body.appendChild( el( 'p', 'caidel-finder__reason', reason ) );
		}

		item.appendChild( body );
		return item;
	}

	function render( results, payload ) {
		results.textContent = '';

		var products = ( payload && payload.products ) || [];

		if ( ! products.length ) {
			results.appendChild( el( 'p', 'caidel-finder__empty', strings.empty || 'Nothing matched that.' ) );
			return;
		}

		if ( payload.summary ) {
			results.appendChild( el( 'p', 'caidel-finder__summary', payload.summary ) );
		}

		// The shop's own preference moved something. Said in one plain line,
		// only when it did: a disclosed, bounded nudge keeps the panel worth
		// trusting; an undisclosed one gets discovered and discounted.
		if ( payload.steering && payload.steering.changed ) {
			var favours = ( payload.steering.favours || [] ).join( ', ' );
			results.appendChild( el(
				'p',
				'caidel-finder__steering',
				( strings.steered || 'Ordered with the shop\'s preference: %s.' ).replace( '%s', favours )
			) );
		}

		var list = el( 'ul', 'caidel-finder__list' );
		products.forEach( function ( product ) {
			if ( product && product.name && product.url ) {
				list.appendChild( card( product ) );
			}
		} );
		results.appendChild( list );
	}

	function fetchJson( url ) {
		// X-Caidel-Surface tells the shop that this is the on-page finder rather
		// than an agent calling the same endpoint, which the route cannot tell.
		// same-origin credentials keep the session cookie on the request, so a
		// shopper's search and their later click belong to one visit.
		return fetch( url, {
			headers: { Accept: 'application/json', 'X-Caidel-Surface': 'advice_block' },
			credentials: 'same-origin'
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'HTTP ' + response.status );
			}
			return response.json();
		} );
	}

	function ask( root, question ) {
		var results = root.querySelector( '[data-caidel-results]' );
		var limit = root.getAttribute( 'data-limit' ) || config.limit || 3;

		if ( ! results ) {
			return;
		}

		results.setAttribute( 'aria-busy', 'true' );
		results.textContent = '';
		results.appendChild( el( 'p', 'caidel-finder__status', strings.thinking || '…' ) );

		var advice = config.advice + '?q=' + encodeURIComponent( question ) +
			'&limit=' + encodeURIComponent( limit ) + '&hints=false';

		fetchJson( advice )
			.catch( function () {
				// The assistant service is optional and can be unreachable. Ranked
				// search depends on neither, so the shopper still gets products.
				var search = config.search + '?q=' + encodeURIComponent( question ) +
					'&limit=' + encodeURIComponent( limit ) + '&hints=false';
				return fetchJson( search );
			} )
			.then( function ( payload ) {
				render( results, payload );
			} )
			.catch( function () {
				results.textContent = '';
				results.appendChild( el( 'p', 'caidel-finder__empty', strings.failed || 'That search failed.' ) );
			} )
			.then( function () {
				results.setAttribute( 'aria-busy', 'false' );
			} );

		// The answer keeps a URL somebody can share or reload, without a navigation.
		if ( window.history && window.history.replaceState ) {
			var url = new URL( window.location.href );
			url.searchParams.set( config.queryVar || 'caidel_q', question );
			window.history.replaceState( {}, '', url.toString() );
		}
	}

	function setup( root ) {
		if ( root.dataset.caidelReady === '1' ) {
			return;
		}
		root.dataset.caidelReady = '1';

		var form = root.querySelector( '.caidel-finder__form' );
		var input = root.querySelector( '.caidel-finder__input' );

		if ( ! form || ! input || ! config.advice ) {
			return;
		}

		form.addEventListener( 'submit', function ( event ) {
			var question = input.value.trim();
			if ( ! question ) {
				return;
			}
			event.preventDefault();
			ask( root, question );
		} );

		root.querySelectorAll( '[data-caidel-suggestion]' ).forEach( function ( chip ) {
			chip.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				input.value = chip.textContent.trim();
				// Focus first: the shopper's next move is usually to edit this.
				input.focus();
				ask( root, input.value );
			} );
		} );
	}

	function boot() {
		document.querySelectorAll( '[data-caidel-finder]' ).forEach( setup );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
