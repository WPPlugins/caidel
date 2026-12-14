/**
 * The shop assistant panel.
 *
 * The conversation lives in sessionStorage and nowhere else. That is what makes
 * it follow the shopper from the shop page to a product page to the basket with
 * its memory intact — every page load is a fresh script that reads the same tab
 * — and it is why closing the tab is the whole of the privacy policy for it.
 */
( function () {
	'use strict';

	var config = window.caidelChat || {};
	var strings = config.strings || {};
	var STORE_KEY = 'caidel-chat-v1';
	var OPEN_KEY = 'caidel-chat-open-v1';
	var CONVERSATION_KEY = 'caidel-chat-id-v1';
	var MAX_TURNS = 12;
	// The sidebar pushes the page from this width up (the same number as the
	// media query in chat.css); below it, it covers the page.
	var PUSH_MIN = 960;
	var SHIFTED = 'caidel-chat-shifted';

	function read( key, fallback ) {
		try {
			var raw = window.sessionStorage.getItem( key );
			return raw ? JSON.parse( raw ) : fallback;
		} catch ( e ) {
			// Private mode, or storage disabled. The panel still works; it just
			// forgets when the page changes, which is better than not opening.
			return fallback;
		}
	}

	function write( key, value ) {
		try {
			window.sessionStorage.setItem( key, JSON.stringify( value ) );
		} catch ( e ) {}
	}

	// The id of this conversation, minted once per tab and kept beside the
	// turns it belongs to. It is sent so the shop can group the turns of one
	// conversation; it identifies the conversation, not the person, and it
	// dies with the tab like everything else here. The shop stores only a
	// salted hash of it.
	function conversationId() {
		var id = read( CONVERSATION_KEY, '' );
		if ( typeof id === 'string' && /^[0-9a-f]{32}$/.test( id ) ) { return id; }
		var bytes = new Uint8Array( 16 );
		if ( window.crypto && window.crypto.getRandomValues ) {
			window.crypto.getRandomValues( bytes );
		} else {
			for ( var i = 0; i < 16; i++ ) { bytes[ i ] = Math.floor( Math.random() * 256 ); }
		}
		id = '';
		for ( var j = 0; j < 16; j++ ) { id += ( bytes[ j ] + 256 ).toString( 16 ).slice( 1 ); }
		write( CONVERSATION_KEY, id );
		return id;
	}

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) { node.className = className; }
		if ( text ) { node.textContent = String( text ); }
		return node;
	}

	function priceLabel( product ) {
		var currency = product.currency ? ' ' + product.currency : '';
		if ( product.price_from && product.price_to ) {
			return product.price_from + '–' + product.price_to + currency;
		}
		return product.price ? product.price + currency : '';
	}

	/** A product, as a card inside an answer. Never innerHTML: this is shop data. */
	function card( product ) {
		var item = el( 'li', 'caidel-chat__card' );

		if ( product.image ) {
			var thumb = document.createElement( 'a' );
			thumb.className = 'caidel-chat__thumb';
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

		var body = el( 'div', 'caidel-chat__card-body' );
		var name = el( 'a', 'caidel-chat__card-name', product.name );
		name.href = product.url;
		body.appendChild( name );

		var meta = el( 'p', 'caidel-chat__card-meta' );
		var price = priceLabel( product );
		if ( price ) { meta.appendChild( el( 'span', 'caidel-chat__price', price ) ); }
		if ( product.in_stock === false ) {
			meta.appendChild( el( 'span', 'caidel-chat__stock', strings.outOf || 'Out of stock' ) );
		}
		if ( meta.childNodes.length ) { body.appendChild( meta ); }

		// Before the reason, always: a caution read after the sales copy has been
		// read too late.
		if ( product.contains && product.contains.length ) {
			body.appendChild( el(
				'p',
				'caidel-chat__warning',
				( strings.contains || 'Contains %s, which you asked to avoid.' )
					.replace( '%s', product.contains.join( ', ' ) )
			) );
		}

		var reason = product.reason || '';
		if ( reason && ( ! product.reason_source || product.reason_source === 'model' ) ) {
			body.appendChild( el( 'p', 'caidel-chat__reason', reason ) );
		}

		item.appendChild( body );
		return item;
	}

	function bubble( role, text ) {
		var wrap = el( 'div', 'caidel-chat__turn caidel-chat__turn--' + role );
		if ( text ) { wrap.appendChild( el( 'p', 'caidel-chat__text', text ) ); }
		return wrap;
	}

	function answer( payload ) {
		if ( payload.fallback === 'search' ) { return searched( payload ); }

		var wrap = bubble( 'assistant', payload.summary || payload.note || '' );

		if ( payload.products && payload.products.length ) {
			var list = el( 'ul', 'caidel-chat__cards' );
			payload.products.forEach( function ( product ) {
				if ( product && product.name && product.url ) { list.appendChild( card( product ) ); }
			} );
			wrap.appendChild( list );

			// The shop's own preference moved something in that list: one line,
			// only when it did, so the nudge is disclosed rather than discovered.
			if ( payload.steering && payload.steering.changed ) {
				wrap.appendChild( el(
					'p',
					'caidel-chat__steering',
					( strings.steered || 'Ordered with the shop\'s preference: %s.' )
						.replace( '%s', ( payload.steering.favours || [] ).join( ', ' ) )
				) );
			}
		}

		// The pages the answer leaned on, linked. An assistant that cites is one a
		// shopper can check, and checking is what makes the next answer credible.
		if ( payload.sources && payload.sources.length ) {
			var cite = el( 'p', 'caidel-chat__sources' );
			cite.appendChild( el( 'span', 'caidel-chat__sources-label', strings.sources || 'Based on:' ) );
			payload.sources.forEach( function ( source, index ) {
				if ( ! source.url ) { return; }
				if ( index ) { cite.appendChild( document.createTextNode( ' · ' ) ); }
				var link = el( 'a', 'caidel-chat__source', source.title || source.url );
				link.href = source.url;
				cite.appendChild( link );
			} );
			if ( cite.childNodes.length > 1 ) { wrap.appendChild( cite ); }
		}

		return wrap;
	}

	/**
	 * The assistant could not answer, and the shop's own search did instead. Said
	 * plainly, so the shopper reads the cards as search results rather than as a
	 * recommendation, with a way into the full search page either way.
	 */
	function searched( payload ) {
		var found = payload.products && payload.products.length;
		var wrap = bubble( 'assistant', found
			? ( strings.fallback || 'I cannot answer questions right now, but these products match what you asked.' )
			: ( strings.fallbackNone || 'I cannot answer questions right now, and the shop search found nothing for that.' ) );

		if ( found ) {
			var list = el( 'ul', 'caidel-chat__cards' );
			payload.products.forEach( function ( product ) {
				if ( product && product.name && product.url ) { list.appendChild( card( product ) ); }
			} );
			wrap.appendChild( list );
		}

		if ( payload.search_url ) {
			var more = el( 'p', 'caidel-chat__sources' );
			var link = el( 'a', 'caidel-chat__source', ( strings.searchShop || 'Search the shop for "%s"' )
				.replace( '%s', payload.search_query || payload.query || '' ) );
			link.href = payload.search_url;
			more.appendChild( link );
			wrap.appendChild( more );
		}

		return wrap;
	}

	function Panel( root ) {
		this.root = root;
		this.panel = root.querySelector( '[data-caidel-chat-panel]' );
		this.log = root.querySelector( '[data-caidel-chat-log]' );
		this.form = root.querySelector( '[data-caidel-chat-form]' );
		this.input = root.querySelector( '[data-caidel-chat-input]' );
		this.launcher = root.querySelector( '[data-caidel-chat-open]' );
		// The transcript, as the tab remembers it.
		this.turns = read( STORE_KEY, [] ) || [];
		this.busy = false;
	}

	Panel.prototype.scroll = function () {
		this.log.scrollTop = this.log.scrollHeight;
	};

	Panel.prototype.replay = function () {
		this.log.textContent = '';

		if ( ! this.turns.length && config.greeting ) {
			this.log.appendChild( bubble( 'assistant', config.greeting ) );
		}

		this.turns.forEach( function ( turn ) {
			if ( turn.role === 'user' ) {
				this.log.appendChild( bubble( 'user', turn.content ) );
			} else {
				// Replayed from the stored payload, so a shopper who navigates does
				// not lose the product cards from an answer they are still reading.
				this.log.appendChild( turn.payload ? answer( turn.payload ) : bubble( 'assistant', turn.content ) );
			}
		}, this );

		this.scroll();
	};

	/**
	 * Make room for the sidebar: a margin on the page, and the theme's fixed
	 * bars (a sticky header, a cookie bar) narrowed so they do not end up under
	 * the panel, which a margin on body cannot reach.
	 */
	Panel.prototype.push = function ( on ) {
		var html = document.documentElement;
		var width = parseInt( config.width, 10 ) || 400;
		var left = config.side === 'left';

		on = on && config.mode === 'sidebar' && window.innerWidth >= PUSH_MIN;
		html.classList.toggle( 'caidel-chat-push', on );
		html.classList.toggle( 'caidel-chat-push-left', on && left );
		html.style.setProperty( '--caidel-chat-width', width + 'px' );

		Array.prototype.forEach.call( document.querySelectorAll( '.' + SHIFTED ), function ( node ) {
			node.classList.remove( SHIFTED );
		} );
		if ( ! on ) { return; }

		var edge = left ? width : window.innerWidth - width;
		var root = this.root;
		Array.prototype.forEach.call( document.body.querySelectorAll( '*' ), function ( node ) {
			if ( root.contains( node ) || node.closest( '.' + SHIFTED ) ) { return; }
			if ( window.getComputedStyle( node ).position !== 'fixed' ) { return; }
			var box = node.getBoundingClientRect();
			if ( ! box.width || ! box.height ) { return; }
			// Only what reaches into the strip the panel takes.
			if ( left ? box.left < edge : box.right > edge ) {
				node.classList.add( SHIFTED );
			}
		} );
	};

	/**
	 * Step up out of the way of what the theme or another plugin fixes in the
	 * same bottom corner: a WhatsApp bubble, a back-to-top button, a cookie
	 * bar. Their z-index is usually far above ours, so without this they sit
	 * on the launcher and, once the popup is open, on the Send button.
	 *
	 * Measured, not configured: the root gets --caidel-chat-lift, the height
	 * of whatever reaches into the corner, and the CSS raises the launcher
	 * and the popup (and pads a sidebar that cannot push) by that much.
	 */
	Panel.prototype.lift = function () {
		var left = config.side === 'left';
		var height = window.innerHeight;
		var launcher = this.launcher.getBoundingClientRect();
		var reach = Math.max( launcher.width || 200, config.mode === 'popup' ? ( parseInt( config.width, 10 ) || 400 ) : 0 ) + 40;
		var root = this.root;
		var need = 0;

		Array.prototype.forEach.call( document.body.querySelectorAll( '*' ), function ( node ) {
			if ( root.contains( node ) ) { return; }
			var style = window.getComputedStyle( node );
			if ( style.position !== 'fixed' && style.position !== 'sticky' ) { return; }
			if ( style.visibility === 'hidden' || style.display === 'none' || parseFloat( style.opacity ) === 0 ) { return; }
			var box = node.getBoundingClientRect();
			if ( ! box.width || ! box.height ) { return; }
			// In the bottom part of the window and short: a corner widget or a
			// bar, never a full-height menu or the page itself.
			if ( box.top < height * 0.6 || box.height > height * 0.4 || box.bottom < height - 4 - 80 ) { return; }
			if ( left ? box.left > reach : box.right < window.innerWidth - reach ) { return; }
			need = Math.max( need, height - box.top );
		} );

		// The launcher sits 20px up already; keep 8px between the two.
		var lift = need ? Math.max( 0, Math.round( need + 8 - 20 ) ) : 0;
		root.style.setProperty( '--caidel-chat-lift', lift + 'px' );
	};

	Panel.prototype.open = function ( open ) {
		this.panel.hidden = ! open;
		this.launcher.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		this.root.classList.toggle( 'is-open', open );
		this.push( open );
		this.lift();
		write( OPEN_KEY, open );
		if ( open ) {
			this.scroll();
			this.input.focus();
		}
	};

	Panel.prototype.remember = function ( turn ) {
		this.turns.push( turn );
		// Bounded here as well as on the server: sessionStorage has a size limit,
		// and the transcript is the thing that grows without one.
		this.turns = this.turns.slice( -MAX_TURNS * 2 );
		write( STORE_KEY, this.turns );
	};

	/** What the server is sent: roles and text only, never the product payloads. */
	Panel.prototype.history = function () {
		return this.turns.map( function ( turn ) {
			return { role: turn.role, content: turn.content };
		} ).filter( function ( turn ) {
			return turn.content;
		} );
	};

	Panel.prototype.send = function ( message ) {
		if ( this.busy || ! message ) { return; }
		this.busy = true;

		var history = this.history();
		this.remember( { role: 'user', content: message } );
		this.log.appendChild( bubble( 'user', message ) );

		var pending = bubble( 'assistant', strings.thinking || '…' );
		pending.classList.add( 'is-pending' );
		this.log.appendChild( pending );
		this.scroll();

		var self = this;
		fetch( config.endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				Accept: 'application/json',
				// Says which surface this is: the assistant endpoint is public and
				// an agent may call it too, and the two should not be counted
				// together.
				'X-Caidel-Surface': 'chat',
				'X-Caidel-Session': conversationId()
			},
			body: JSON.stringify( {
				message: message,
				history: history,
				page: config.page || {},
				hints: false
			} )
		} ).then( function ( response ) {
			if ( ! response.ok ) { throw new Error( 'HTTP ' + response.status ); }
			return response.json();
		} ).then( function ( payload ) {
			pending.remove();
			self.log.appendChild( answer( payload ) );
			self.remember( {
				role: 'assistant',
				// A search fallback is not something the assistant said, so it is
				// kept out of the history the assistant is sent next time.
				content: payload.fallback === 'search' ? '' : ( payload.summary || payload.note || '' ),
				payload: payload
			} );
		} ).catch( function () {
			pending.remove();
			self.log.appendChild( bubble( 'assistant', strings.failed || 'That did not go through.' ) );
		} ).then( function () {
			self.busy = false;
			self.scroll();
			self.input.focus();
		} );
	};

	Panel.prototype.start = function () {
		var self = this;

		this.root.hidden = false;
		this.replay();

		// The panel follows the shopper across pages: if it was open on the last
		// page it is open on this one, which is the difference between an assistant
		// and a thing you have to keep summoning.
		this.open( read( OPEN_KEY, false ) === true );

		this.launcher.addEventListener( 'click', function () { self.open( true ); } );
		this.root.querySelector( '[data-caidel-chat-close]' ).addEventListener( 'click', function () {
			self.open( false );
			self.launcher.focus();
		} );
		this.root.querySelector( '[data-caidel-chat-restart]' ).addEventListener( 'click', function () {
			self.turns = [];
			write( STORE_KEY, [] );
			write( CONVERSATION_KEY, '' );
			self.replay();
			self.input.focus();
		} );

		this.form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var message = self.input.value.trim();
			if ( ! message ) { return; }
			self.input.value = '';
			self.input.style.height = '';
			self.send( message );
		} );

		// Enter sends, Shift+Enter is a new line: this is a message box, not a form
		// field, and a shopper typing a sentence should not have to reach for a
		// button they cannot see on a phone.
		this.input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' && ! event.shiftKey ) {
				event.preventDefault();
				self.form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
			}
		} );

		this.input.addEventListener( 'input', function () {
			self.input.style.height = 'auto';
			self.input.style.height = Math.min( self.input.scrollHeight, 140 ) + 'px';
		} );

		// The window crossing PUSH_MIN, or a theme's header changing size, moves
		// what has to make room.
		var resized;
		window.addEventListener( 'resize', function () {
			window.clearTimeout( resized );
			resized = window.setTimeout( function () {
				if ( ! self.panel.hidden ) { self.push( true ); }
				self.lift();
			}, 150 );
		} );

		// Corner widgets are often added by script after the page loads.
		self.lift();
		window.addEventListener( 'load', function () { self.lift(); } );
		window.setTimeout( function () { self.lift(); }, 2500 );

		document.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' && ! self.panel.hidden ) {
				self.open( false );
				self.launcher.focus();
			}
		} );
	};

	function boot() {
		var root = document.querySelector( '[data-caidel-chat]' );
		if ( root && config.endpoint ) {
			new Panel( root ).start();
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
