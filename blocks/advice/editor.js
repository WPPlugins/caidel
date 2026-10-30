/**
 * Editor UI for the product finder block.
 *
 * Plain JavaScript against the wp globals, with no build step, because this
 * plugin ships no toolchain and a block that needs one is a block that stops
 * building the day the toolchain moves.
 *
 * The preview is the real form, inert. A merchant placing this needs to see where
 * it sits and how wide it is; running a live query in the editor would spend a
 * retrieval call on every keystroke of a heading edit.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n ? wp.i18n.__ : function ( s ) { return s; };
	var blockEditor = wp.blockEditor || wp.editor;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var components = wp.components;

	function control( Component, props ) {
		return el( Component, props );
	}

	// The same robot as the admin menu, so the block is recognisably CAIDEL's.
	var robot = el(
		'svg',
		{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 20 20', width: 24, height: 24, 'aria-hidden': true },
		el( 'path', {
			fill: 'currentColor',
			fillRule: 'evenodd',
			d: 'M10 .8a1.4 1.4 0 0 1 .6 2.67V5h2.9A3.5 3.5 0 0 1 17 8.5v5a3.5 3.5 0 0 1-3.5 3.5h-7A3.5 3.5 0 0 1 3 13.5v-5A3.5 3.5 0 0 1 6.5 5h2.9V3.47A1.4 1.4 0 0 1 10 .8ZM1 9.5a1 1 0 0 1 1-1h1v5H2a1 1 0 0 1-1-1v-3Zm18 0v3a1 1 0 0 1-1 1h-1v-5h1a1 1 0 0 1 1 1ZM7.25 8.5a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2Zm5.5 0a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2ZM7 13.2h6a.7.7 0 0 1 0 1.4H7a.7.7 0 0 1 0-1.4ZM7.5 17.5h5a.75.75 0 0 1 0 1.5h-5a.75.75 0 0 1 0-1.5Z'
		} )
	);

	wp.blocks.registerBlockType( 'caidel/advice', {
		icon: robot,
		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = useBlockProps ? useBlockProps( { className: 'caidel-finder' } ) : { className: 'caidel-finder' };

			var inspector = el(
				InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __( 'Product finder', 'caidel' ) },
					control( components.TextControl, {
						label: __( 'Heading', 'caidel' ),
						value: a.heading,
						onChange: function ( value ) { set( { heading: value } ); },
						help: __( 'Leave empty for the default.', 'caidel' )
					} ),
					control( components.TextControl, {
						label: __( 'Placeholder', 'caidel' ),
						value: a.placeholder,
						onChange: function ( value ) { set( { placeholder: value } ); }
					} ),
					control( components.TextControl, {
						label: __( 'Button label', 'caidel' ),
						value: a.buttonLabel,
						onChange: function ( value ) { set( { buttonLabel: value } ); }
					} ),
					control( components.RangeControl, {
						label: __( 'Products to show', 'caidel' ),
						value: a.limit,
						min: 1,
						max: 10,
						onChange: function ( value ) { set( { limit: value } ); }
					} ),
					control( components.TextareaControl, {
						label: __( 'Example questions', 'caidel' ),
						value: a.suggestions,
						onChange: function ( value ) { set( { suggestions: value } ); },
						help: __( 'One per line. Shown as clickable examples — the fastest way to show a shopper that this box takes sentences.', 'caidel' )
					} )
				)
			);

			var chips = ( a.suggestions || '' )
				.split( '\n' )
				.map( function ( s ) { return s.trim(); } )
				.filter( Boolean )
				.map( function ( s, i ) {
					return el( 'span', { className: 'caidel-finder__chip', key: i }, s );
				} );

			var preview = el(
				'div',
				blockProps,
				el( 'h2', { className: 'caidel-finder__title' }, a.heading || __( 'Describe what you need, in your own words', 'caidel' ) ),
				el(
					'div',
					{ className: 'caidel-finder__form' },
					el( 'input', {
						className: 'caidel-finder__input',
						type: 'search',
						disabled: true,
						placeholder: a.placeholder || __( 'e.g. a gentle cleanser that will not make my skin red', 'caidel' )
					} ),
					el( 'button', { className: 'caidel-finder__submit', type: 'button', disabled: true }, a.buttonLabel || __( 'Ask', 'caidel' ) )
				),
				chips.length
					? el( 'p', { className: 'caidel-finder__chips' }, el( 'span', { className: 'caidel-finder__chips-label' }, __( 'Try:', 'caidel' ) ), chips )
					: null,
				el( 'p', { className: 'caidel-finder__empty' }, __( 'Answers appear here, on this page.', 'caidel' ) )
			);

			return el( wp.element.Fragment, null, inspector, preview );
		},

		// Dynamic: the answer depends on the shopper's question and on live stock,
		// so nothing is stored in post content.
		save: function () {
			return null;
		}
	} );
} )( window.wp );
