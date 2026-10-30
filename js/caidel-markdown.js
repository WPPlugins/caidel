/**
 * Markdown from the agents, rendered into real elements — one createElement
 * at a time, never innerHTML, because the text is model output over shop
 * data and a product description that contains a <script> tag must stay
 * text. Shared by the AI Operator transcript and the Dashboard reports.
 *
 * window.caidelMarkdown( text ) -> HTMLElement
 */
( function () {
	'use strict';

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) { node.className = className; }
		if ( text ) { node.textContent = String( text ); }
		return node;
	}

	var INLINE = /(\*\*[^*]+\*\*|`[^`]+`|\[[^\]]+\]\((?:https?:\/\/|\/)[^)\s]+\)|(?:^|(?<=\s|\())\*[^*\s][^*]*\*|(?:^|(?<=\s|\())_[^_\s][^_]*_)/;

	function inline( text, into ) {
		var rest = String( text );
		while ( rest.length ) {
			var match = rest.match( INLINE );
			if ( ! match ) {
				into.appendChild( document.createTextNode( rest ) );
				break;
			}
			if ( match.index > 0 ) {
				into.appendChild( document.createTextNode( rest.slice( 0, match.index ) ) );
			}
			var token = match[ 0 ];
			var node;
			if ( token.indexOf( '**' ) === 0 ) {
				node = el( 'strong' );
				inline( token.slice( 2, -2 ), node );
			} else if ( token.charAt( 0 ) === '`' ) {
				node = el( 'code', '', token.slice( 1, -1 ) );
			} else if ( token.charAt( 0 ) === '[' ) {
				var close = token.indexOf( '](' );
				node = document.createElement( 'a' );
				node.href = token.slice( close + 2, -1 );
				node.rel = 'noopener noreferrer';
				node.target = '_blank';
				inline( token.slice( 1, close ), node );
			} else {
				node = el( 'em' );
				inline( token.slice( 1, -1 ), node );
			}
			into.appendChild( node );
			rest = rest.slice( match.index + token.length );
		}
	}

	function markdown( text ) {
		var out = el( 'div', 'caidel-operator__text caidel-operator__text--rich' );
		var lines = String( text ).replace( /\r\n?/g, '\n' ).split( '\n' );
		var i = 0;

		function paragraphUntilBlank() {
			var buffer = [];
			while ( i < lines.length && lines[ i ].trim() !== '' && ! /^(#{1,4} |```|\||\s*(?:[-*•]|\d+[.)]) )/.test( lines[ i ] ) ) {
				buffer.push( lines[ i ].trim() );
				i++;
			}
			return buffer.join( ' ' );
		}

		function cells( row ) {
			var trimmed = row.trim().replace( /^\|/, '' ).replace( /\|$/, '' );
			return trimmed.split( '|' ).map( function ( cell ) { return cell.trim(); } );
		}

		function isSeparator( row ) {
			return /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test( row );
		}

		/** A pipe table: a header row, a separator row that also sets alignment, then rows. */
		function table() {
			var head = cells( lines[ i ] );
			var aligns = cells( lines[ i + 1 ] ).map( function ( spec ) {
				var left = spec.charAt( 0 ) === ':';
				var right = spec.charAt( spec.length - 1 ) === ':';
				return left && right ? 'center' : right ? 'right' : '';
			} );
			i += 2;

			var wrap = el( 'div', 'caidel-operator__table' );
			var node = el( 'table' );
			var thead = el( 'thead' );
			var tr = el( 'tr' );
			head.forEach( function ( text, column ) {
				var th = el( 'th' );
				if ( aligns[ column ] ) { th.style.textAlign = aligns[ column ]; }
				inline( text, th );
				tr.appendChild( th );
			} );
			thead.appendChild( tr );
			node.appendChild( thead );

			var tbody = el( 'tbody' );
			while ( i < lines.length && lines[ i ].trim().indexOf( '|' ) === 0 ) {
				var row = el( 'tr' );
				cells( lines[ i ] ).forEach( function ( text, column ) {
					var td = el( 'td' );
					if ( aligns[ column ] ) { td.style.textAlign = aligns[ column ]; }
					inline( text, td );
					row.appendChild( td );
				} );
				tbody.appendChild( row );
				i++;
			}
			node.appendChild( tbody );
			wrap.appendChild( node );
			return wrap;
		}

		while ( i < lines.length ) {
			var line = lines[ i ];

			if ( line.trim() === '' ) { i++; continue; }

			if ( line.trim().indexOf( '|' ) === 0 && i + 1 < lines.length && isSeparator( lines[ i + 1 ] ) ) {
				out.appendChild( table() );
				continue;
			}

			if ( line.indexOf( '```' ) === 0 ) {
				var code = [];
				i++;
				while ( i < lines.length && lines[ i ].indexOf( '```' ) !== 0 ) { code.push( lines[ i ] ); i++; }
				i++;
				var pre = el( 'pre' );
				pre.appendChild( el( 'code', '', code.join( '\n' ) ) );
				out.appendChild( pre );
				continue;
			}

			var heading = line.match( /^(#{1,4}) (.+)$/ );
			if ( heading ) {
				var h = el( 'h' + ( heading[ 1 ].length + 2 ) );
				inline( heading[ 2 ].trim(), h );
				out.appendChild( h );
				i++;
				continue;
			}

			var item = line.match( /^\s*(?:([-*•])|(\d+)[.)]) (.*)$/ );
			if ( item ) {
				var ordered = !! item[ 2 ];
				var list = el( ordered ? 'ol' : 'ul' );
				while ( i < lines.length ) {
					var m = lines[ i ].match( /^\s*(?:([-*•])|(\d+)[.)]) (.*)$/ );
					if ( ! m || ( !! m[ 2 ] ) !== ordered ) { break; }
					var li = el( 'li' );
					var body = m[ 3 ];
					i++;
					// A wrapped item continues on indented lines.
					while ( i < lines.length && /^\s{2,}\S/.test( lines[ i ] ) && ! /^\s*(?:[-*•]|\d+[.)]) /.test( lines[ i ] ) ) {
						body += ' ' + lines[ i ].trim();
						i++;
					}
					inline( body, li );
					list.appendChild( li );
				}
				out.appendChild( list );
				continue;
			}

			var p = el( 'p' );
			inline( paragraphUntilBlank(), p );
			out.appendChild( p );
		}
		return out;
	}

	window.caidelMarkdown = markdown;

	// Anything PHP rendered with data-caidel-markdown holds markdown as text; swap it for elements.
	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '[data-caidel-markdown]' ).forEach( function ( node ) {
			var rendered = markdown( node.textContent );
			node.textContent = '';
			node.appendChild( rendered );
		} );
	} );
} )();
