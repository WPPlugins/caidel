/**
 * The Operator screen: a transcript, a change set to review, and a poll while
 * the agent works.
 *
 * Nothing here decides anything. The backend runs the agent and holds the
 * state; this renders what it reports and sends back two things — a message,
 * or the merchant's decisions on proposed changes. Every node is built with
 * createElement, never innerHTML: the transcript is shop data and model output.
 */
( function ( $ ) {
	'use strict';

	var config = window.caidelOperator || {};
	var strings = config.i18n || {};
	var root = document.querySelector( '[data-caidel-operator]' );

	// The Activity tab's Undo buttons, bound before the conversation check
	// because that tab has no conversation. Rendered by PHP; each carries the
	// activity id the backend logged, and the reversal reloads the page so
	// both the change and its undo show as PHP renders them.
	$( document ).on( 'click', '.caidel-operator__undo', function ( event ) {
		event.preventDefault();
		if ( ! window.confirm( strings.confirmUndo || 'Put this change back the way it was?' ) ) {
			return;
		}
		var $button = $( this );
		var $note = $button.siblings( '.caidel-operator__undo-note' );
		if ( ! $note.length ) {
			$note = $( '<span class="caidel-operator__undo-note caidel-helper-text"></span>' ).insertAfter( $button );
		}
		$button.prop( 'disabled', true );
		$note.text( ' ' + ( strings.undoing || 'Putting it back…' ) );
		$.post( config.ajaxUrl, { action: 'caidel_operator_undo', nonce: config.nonce, activity: $button.attr( 'data-activity' ) } )
			.done( function ( reply ) {
				if ( ! reply || ! reply.success || ! reply.data || reply.data.status !== 'done' ) {
					$note.text( ' ' + ( strings.failed || 'That did not go through:' ) + ' ' + ( ( reply && reply.data && reply.data.message ) || '' ) );
					$button.prop( 'disabled', false );
					return;
				}
				$note.text( ' ' + reply.data.message );
				window.setTimeout( function () { window.location.reload(); }, 900 );
			} )
			.fail( function () {
				$note.text( ' ' + ( strings.failed || 'That did not go through:' ) + ' no reply' );
				$button.prop( 'disabled', false );
			} );
	} );

	if ( ! root ) {
		return;
	}

	var log = root.querySelector( '[data-caidel-operator-log]' );
	var review = root.querySelector( '[data-caidel-operator-review]' );
	var status = root.querySelector( '[data-caidel-operator-status]' );
	var form = root.querySelector( '[data-caidel-operator-form]' );
	var input = root.querySelector( '[data-caidel-operator-input]' );
	var thread = root.getAttribute( 'data-thread' );
	var runId = root.getAttribute( 'data-run' ) || '';
	var busy = false;
	var pollTimer = null;

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) { node.className = className; }
		if ( text ) { node.textContent = String( text ); }
		return node;
	}

	function post( action, data ) {
		return $.post( config.ajaxUrl, $.extend( { action: 'caidel_operator_' + action, nonce: config.nonce }, data || {} ) );
	}

	function say( text, isError ) {
		status.textContent = text || '';
		status.classList.toggle( 'caidel-error', !! isError );
	}

	function scroll() {
		log.scrollTop = log.scrollHeight;
	}

	function bubble( role, text ) {
		var wrap = el( 'div', 'caidel-operator__turn caidel-operator__turn--' + role );
		if ( role === 'assistant' && window.caidelMarkdown ) {
			wrap.appendChild( window.caidelMarkdown( text ) );
		} else {
			wrap.appendChild( el( 'p', 'caidel-operator__text', text ) );
		}
		return wrap;
	}

	function renderTranscript( messages ) {
		log.textContent = '';
		messages.forEach( function ( turn ) {
			if ( turn.role === 'tools' ) {
				log.appendChild( el( 'p', 'caidel-operator__looked', ( strings.looking || 'Looked at:' ) + ' ' + turn.content ) );
				return;
			}
			log.appendChild( bubble( turn.role === 'user' ? 'user' : 'assistant', turn.content ) );
		} );
		scroll();
	}

	function riskBadge( risk ) {
		var label = risk === 'destructive' ? ( strings.destructive || 'cannot be undone' )
			: risk === 'sensitive' ? ( strings.sensitive || 'needs you' )
			: ( strings.write || 'can be undone' );
		return el( 'span', 'caidel-operator__risk caidel-operator__risk--' + risk, label );
	}

	/**
	 * The sentence under a change that says what approving it means: the
	 * disclaimer for one that cannot be undone, or that this one can be put
	 * back from Activity. Said per change rather than once at the top,
	 * because the top is what nobody reads twice.
	 */
	function consequence( change ) {
		if ( change.risk === 'destructive' ) {
			return el( 'p', 'caidel-operator__consequence caidel-operator__consequence--destructive', change.disclaimer || strings.noUndo || 'This cannot be undone.' );
		}
		if ( change.undoable ) {
			return el( 'p', 'caidel-operator__consequence', strings.canUndo || 'Can be put back from the Activity tab.' );
		}
		return el( 'p', 'caidel-operator__consequence', strings.noUndoQuiet || 'No undo for this one; it is not money-related, but check it before approving.' );
	}

	function format( template, a, b ) {
		return String( template ).replace( '%1$s', a ).replace( '%2$s', b );
	}

	/**
	 * A batch change: one checkbox per item beneath the headline. Ticked for a
	 * plain change, unticked for a destructive one; the counter says how many.
	 * What the expand shows is rebuilt from the ticked items, so it is always
	 * the request that would actually be sent.
	 */
	function renderItems( change, item, detailPre ) {
		var wrap = el( 'div', 'caidel-operator__batch' );
		var counter = el( 'p', 'caidel-operator__count' );
		var list = el( 'ul', 'caidel-operator__items' );
		var boxes = [];

		function refresh() {
			var ticked = boxes.filter( function ( box ) { return box.checked; } );
			counter.textContent = format( strings.selected || '%1$s of %2$s ticked', ticked.length, boxes.length ) + ' — ' + ( strings.itemsIntro || '' );
			var body = {};
			body[ change.items_key || 'update' ] = ticked.map( function ( box ) { return change.items[ box.dataset.index ].args; } );
			detailPre.textContent = JSON.stringify( body, null, 2 );
		}

		change.items.forEach( function ( entry, index ) {
			var row = el( 'li', 'caidel-operator__item' );
			var label = el( 'label', '' );
			var box = document.createElement( 'input' );
			box.type = 'checkbox';
			box.value = entry.id;
			box.dataset.index = index;
			box.checked = change.risk !== 'destructive';
			box.addEventListener( 'change', refresh );
			label.appendChild( box );
			label.appendChild( document.createTextNode( ' ' + entry.summary ) );
			row.appendChild( label );
			list.appendChild( row );
			boxes.push( box );
		} );

		var tools = el( 'p', 'caidel-operator__batch-tools' );
		[ [ 'tickAll', true ], [ 'untickAll', false ] ].forEach( function ( pair ) {
			var button = el( 'button', 'button-link', strings[ pair[ 0 ] ] || pair[ 0 ] );
			button.type = 'button';
			button.addEventListener( 'click', function () {
				boxes.forEach( function ( box ) { box.checked = pair[ 1 ]; } );
				refresh();
			} );
			tools.appendChild( button );
		} );

		wrap.appendChild( counter );
		wrap.appendChild( list );
		wrap.appendChild( tools );
		item.appendChild( wrap );
		item.caidelBoxes = boxes;
		item.caidelRefresh = refresh;
		refresh();
	}

	/** The change set, with a decision per row. Destructive rows start rejected. */
	function renderReview( run ) {
		review.textContent = '';
		review.hidden = false;
		review.appendChild( el( 'p', 'caidel-operator__review-intro', strings.review || 'The agent proposes these changes.' ) );

		var list = el( 'ul', 'caidel-operator__changes' );
		run.changes.forEach( function ( change ) {
			var item = el( 'li', 'caidel-operator__change' );
			var batch = Array.isArray( change.items ) && change.items.length > 0;
			item.setAttribute( 'data-change', change.id );
			item.setAttribute( 'data-risk', change.risk );
			if ( batch ) { item.setAttribute( 'data-batch', '1' ); }

			var head = el( 'div', 'caidel-operator__change-head' );
			head.appendChild( riskBadge( change.risk ) );
			head.appendChild( el( 'span', 'caidel-operator__change-summary', change.summary ) );
			item.appendChild( head );
			item.appendChild( consequence( change ) );

			var detail = el( 'details', 'caidel-operator__request' );
			detail.appendChild( el( 'summary', '', ( strings.showRequest || 'what it will send' ) + ' — ' + change.method + ' ' + change.path ) );
			var pre = el( 'pre', '', JSON.stringify( change.body || change.params || change.args || {}, null, 2 ) );
			detail.appendChild( pre );

			if ( batch ) {
				renderItems( change, item, pre );
				item.appendChild( detail );
				list.appendChild( item );
				return;
			}
			item.appendChild( detail );

			var decide = el( 'div', 'caidel-operator__decide' );
			[ 'approve', 'reject' ].forEach( function ( verdict ) {
				var label = el( 'label', 'caidel-operator__verdict caidel-operator__verdict--' + verdict );
				var radio = document.createElement( 'input' );
				radio.type = 'radio';
				radio.name = 'decision-' + change.id;
				radio.value = verdict;
				radio.checked = verdict === ( change.risk === 'destructive' ? 'reject' : 'approve' );
				label.appendChild( radio );
				label.appendChild( document.createTextNode( ' ' + ( strings[ verdict ] || verdict ) ) );
				decide.appendChild( label );
			} );
			item.appendChild( decide );
			list.appendChild( item );
		} );
		review.appendChild( list );

		var note = document.createElement( 'input' );
		note.type = 'text';
		note.className = 'regular-text caidel-operator__note';
		note.placeholder = strings.notePlace || '';
		note.maxLength = 500;
		review.appendChild( note );

		var actions = el( 'div', 'caidel-operator__review-actions' );
		// The button says how many it will tick, and above a handful asks
		// again: one click on a hundred price changes should not be quiet.
		var reversible = 0;
		run.changes.forEach( function ( change ) {
			if ( change.risk === 'destructive' ) { return; }
			reversible += Array.isArray( change.items ) && change.items.length ? change.items.length : 1;
		} );
		var approveAll = el( 'button', 'button', format( strings.approveAll || 'Approve all %1$s that can be undone', reversible, '' ) );
		approveAll.type = 'button';
		approveAll.addEventListener( 'click', function () {
			if ( reversible > 10 && ! window.confirm( format( strings.confirmApproveAll || 'Approve %1$s changes without reading each one?', reversible, '' ) ) ) {
				return;
			}
			list.querySelectorAll( '.caidel-operator__change' ).forEach( function ( item ) {
				var destructive = item.getAttribute( 'data-risk' ) === 'destructive';
				if ( item.caidelBoxes ) {
					item.caidelBoxes.forEach( function ( box ) { box.checked = ! destructive; } );
					item.caidelRefresh();
					return;
				}
				item.querySelector( 'input[value="' + ( destructive ? 'reject' : 'approve' ) + '"]' ).checked = true;
			} );
		} );
		var rejectAll = el( 'button', 'button', strings.rejectAll || 'Reject all' );
		rejectAll.type = 'button';
		rejectAll.addEventListener( 'click', function () {
			list.querySelectorAll( 'input[value="reject"]' ).forEach( function ( radio ) { radio.checked = true; } );
			list.querySelectorAll( '.caidel-operator__change' ).forEach( function ( item ) {
				if ( item.caidelBoxes ) {
					item.caidelBoxes.forEach( function ( box ) { box.checked = false; } );
					item.caidelRefresh();
				}
			} );
		} );
		var apply = el( 'button', 'button button-primary', strings.apply || 'Apply my decisions' );
		apply.type = 'button';
		apply.addEventListener( 'click', function () {
			var decisions = {};
			list.querySelectorAll( '.caidel-operator__change' ).forEach( function ( item ) {
				var id = item.getAttribute( 'data-change' );
				if ( item.caidelBoxes ) {
					// A batch: the ticked item ids. jQuery sends it as
					// decisions[c1][approve][]=…; an empty list is sent as
					// decisions[c1][approve]="" and read as "none ticked".
					var ticked = item.caidelBoxes.filter( function ( box ) { return box.checked; } ).map( function ( box ) { return box.value; } );
					decisions[ id ] = { approve: ticked.length ? ticked : [ '' ] };
					return;
				}
				var chosen = item.querySelector( 'input:checked' );
				decisions[ id ] = chosen ? chosen.value : 'reject';
			} );
			submitReview( decisions, note.value );
		} );
		actions.appendChild( approveAll );
		actions.appendChild( rejectAll );
		actions.appendChild( apply );
		review.appendChild( actions );
	}

	function renderOutcome( run ) {
		review.textContent = '';
		review.hidden = true;

		if ( run.status === 'refused' || run.status === 'error' ) {
			say( ( strings.refused || 'The agent stopped:' ) + ' ' + ( run.error || run.status ), true );
		} else if ( run.status === 'expired' ) {
			say( strings.expired || '', true );
		} else if ( run.credits ) {
			say( run.credits + ' ' + ( strings.credits || 'credits used' ), false );
		} else {
			say( '', false );
		}
	}

	function render( run ) {
		renderTranscript( run.messages || [] );
		if ( run.status === 'awaiting_review' ) {
			renderReview( run );
			say( '', false );
		} else {
			renderOutcome( run );
		}
		setBusy( run.status === 'running' );
	}

	function setBusy( value ) {
		busy = value;
		// An automation's thread has no composer: it is read and reviewed, not talked to.
		if ( form ) {
			form.querySelector( 'button' ).disabled = value;
			input.disabled = value;
		}
		if ( value ) {
			say( strings.thinking || 'Working…', false );
		}
	}

	function poll() {
		if ( ! runId ) { return; }
		post( 'poll', { run: runId } ).done( function ( reply ) {
			if ( ! reply || ! reply.success ) {
				say( ( strings.failed || 'That did not go through:' ) + ' ' + ( ( reply && reply.data && reply.data.message ) || '' ), true );
				setBusy( false );
				return;
			}
			var run = reply.data;
			render( run );
			if ( run.status === 'running' ) {
				pollTimer = window.setTimeout( poll, 2000 );
			}
		} ).fail( function () {
			say( ( strings.failed || 'That did not go through:' ) + ' no reply', true );
			setBusy( false );
		} );
	}

	function send( message ) {
		if ( busy || ! message ) { return; }
		log.appendChild( bubble( 'user', message ) );
		log.appendChild( bubble( 'assistant', strings.thinking || '…' ) ).classList.add( 'is-pending' );
		scroll();
		setBusy( true );
		review.hidden = true;

		post( 'send', { thread: thread, message: message } ).done( function ( reply ) {
			if ( ! reply || ! reply.success ) {
				say( ( strings.failed || 'That did not go through:' ) + ' ' + ( ( reply && reply.data && reply.data.message ) || '' ), true );
				setBusy( false );
				return;
			}
			runId = reply.data.runId;
			root.setAttribute( 'data-run', runId );
			pollTimer = window.setTimeout( poll, 1500 );
		} ).fail( function () {
			say( ( strings.failed || 'That did not go through:' ) + ' no reply', true );
			setBusy( false );
		} );
	}

	function submitReview( decisions, note ) {
		setBusy( true );
		post( 'review', { run: runId, decisions: decisions, note: note } ).done( function ( reply ) {
			if ( ! reply || ! reply.success ) {
				say( ( strings.failed || 'That did not go through:' ) + ' ' + ( ( reply && reply.data && reply.data.message ) || '' ), true );
				setBusy( false );
				return;
			}
			review.hidden = true;
			pollTimer = window.setTimeout( poll, 1500 );
		} ).fail( function () {
			say( ( strings.failed || 'That did not go through:' ) + ' no reply', true );
			setBusy( false );
		} );
	}

	if ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var message = input.value.trim();
			if ( ! message ) { return; }
			input.value = '';
			send( message );
		} );

		input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' && ! event.shiftKey ) {
				event.preventDefault();
				form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
			}
		} );
	}

	window.addEventListener( 'beforeunload', function () {
		if ( pollTimer ) { window.clearTimeout( pollTimer ); }
	} );

	// A thread with a run already: show it, and keep polling if it is still going.
	if ( runId ) {
		poll();
	}
} )( window.jQuery );
