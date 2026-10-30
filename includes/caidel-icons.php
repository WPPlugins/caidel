<?php
/**
 * The plugin's icons, inline and in the current colour.
 *
 * A small set on purpose. An admin screen is not an icon font's showcase:
 * the CAIDEL mark, the robot that says "the agent", one picture per menu
 * entry, a chevron that says "this opens", a check, an alert and a spark
 * cover every place a picture beats a word. Each is one 20×20 drawing in
 * `currentColor`, so it takes the colour of the text beside it and needs no
 * image request. The CAIDEL mark is read from `ico.svg` at the plugin root,
 * the one file the brand lives in.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The SVG markup for one icon.
 *
 * @param string $name  caidel, robot, gauge, bubble, tag, bulb, buoy, cog, chevron, check, alert or spark.
 * @param array  $attrs Optional `class` and `fill` overrides.
 * @return string Empty for an unknown name.
 */
function caidel_icon_svg( $name, array $attrs = array() ) {
	static $mark = null;

	if ( null === $mark ) {
		$svg  = file_get_contents( dirname( __DIR__ ) . '/ico.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file shipped with the plugin.
		$mark = $svg && preg_match( '/<path[^>]*>/', $svg, $found ) ? $found[0] : '';
	}

	$paths = array(
		'caidel'  => $mark,
		'gauge'   => '<path d="M10 3.5a7.5 7.5 0 0 0-7.5 7.5c0 1.55.47 3 1.28 4.2h12.44A7.47 7.47 0 0 0 17.5 11 7.5 7.5 0 0 0 10 3.5Zm0 2a5.5 5.5 0 0 1 5.5 5.5c0 .8-.17 1.56-.48 2.25H4.98A5.5 5.5 0 0 1 10 5.5Z"/><path d="M13.6 7.2l-2.7 3.9a1.3 1.3 0 1 1-1.15-.75l3.85-3.15Z"/>',
		'tag'     => '<path d="M3.5 3.5h5.9a1.5 1.5 0 0 1 1.06.44l6.1 6.1a1.5 1.5 0 0 1 0 2.12l-4.4 4.4a1.5 1.5 0 0 1-2.12 0l-6.1-6.1A1.5 1.5 0 0 1 3.5 9.4Z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/><circle cx="7.25" cy="7.25" r="1.4"/>',
		'bubble'  => '<path d="M4 3.5h12A1.5 1.5 0 0 1 17.5 5v7.5A1.5 1.5 0 0 1 16 14h-5.5L6.5 17.5V14H4a1.5 1.5 0 0 1-1.5-1.5V5A1.5 1.5 0 0 1 4 3.5Z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/><path d="M6.5 7.5h7M6.5 10.5h4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
		'bulb'    => '<path d="M10 2.25a5.25 5.25 0 0 0-3.2 9.4c.7.55 1.2 1.3 1.2 2.15v.7h4v-.7c0-.85.5-1.6 1.2-2.15a5.25 5.25 0 0 0-3.2-9.4Z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/><path d="M8 16.75h4M8.75 18.75h2.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
		'cog'     => '<g transform="scale(.8333)"><path d="M19.14 12.94c.04-.3.06-.61.06-.94 0-.32-.02-.64-.07-.94l2.03-1.58c.18-.14.23-.41.12-.61l-1.92-3.32c-.12-.22-.37-.29-.59-.22l-2.39.96c-.5-.38-1.03-.7-1.62-.94l-.36-2.54c-.04-.24-.24-.41-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96c-.22-.08-.47 0-.59.22L2.74 8.87c-.12.21-.08.47.12.61l2.03 1.58c-.05.3-.09.63-.09.94s.02.64.07.94l-2.03 1.58c-.18.14-.23.41-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58ZM12 15.6a3.6 3.6 0 1 1 0-7.2 3.6 3.6 0 0 1 0 7.2Z"/></g>',
		'robot'   => '<path d="M10 .8a1.4 1.4 0 0 1 .6 2.67V5h2.9A3.5 3.5 0 0 1 17 8.5v5a3.5 3.5 0 0 1-3.5 3.5h-7A3.5 3.5 0 0 1 3 13.5v-5A3.5 3.5 0 0 1 6.5 5h2.9V3.47A1.4 1.4 0 0 1 10 .8ZM1 9.5a1 1 0 0 1 1-1h1v5H2a1 1 0 0 1-1-1v-3Zm18 0v3a1 1 0 0 1-1 1h-1v-5h1a1 1 0 0 1 1 1ZM7.25 8.5a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2Zm5.5 0a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2ZM7 13.2h6a.7.7 0 0 1 0 1.4H7a.7.7 0 0 1 0-1.4ZM7.5 17.5h5a.75.75 0 0 1 0 1.5h-5a.75.75 0 0 1 0-1.5Z"/>',
		'buoy'    => '<circle cx="10" cy="10" r="7.25" fill="none" stroke="currentColor" stroke-width="1.75"/><circle cx="10" cy="10" r="3" fill="none" stroke="currentColor" stroke-width="1.75"/><path d="M4.9 4.9l3 3M12.1 12.1l3 3M15.1 4.9l-3 3M7.9 12.1l-3 3" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
		'chevron' => '<path d="M7.5 4.5l5 5.5-5 5.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
		'check'   => '<path d="M4 10.5l4 4 8-8.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
		'alert'   => '<path d="M10 2.5 18 17H2z" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/><path d="M10 8v4M10 14.5h.01" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
		'spark'   => '<path d="M10 2l1.8 5.2L17 9l-5.2 1.8L10 16l-1.8-5.2L3 9l5.2-1.8z"/>',
	);

	if ( ! isset( $paths[ $name ] ) ) {
		return '';
	}

	$class = isset( $attrs['class'] ) ? ' class="' . esc_attr( $attrs['class'] ) . '"' : '';
	$fill  = isset( $attrs['fill'] ) ? esc_attr( $attrs['fill'] ) : 'currentColor';

	return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="20" height="20" fill="' . $fill . '" aria-hidden="true" focusable="false"' . $class . '>' . $paths[ $name ] . '</svg>';
}

/**
 * Print one icon.
 *
 * @param string $name  Icon name.
 * @param array  $attrs Optional `class` and `fill` overrides.
 */
function caidel_icon( $name, array $attrs = array() ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assembled from literal paths; the attributes are escaped in caidel_icon_svg().
	echo caidel_icon_svg( $name, $attrs );
}
