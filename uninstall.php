<?php
/**
 * Uninstall handler for CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'caidel_settings' );
delete_site_option( 'caidel_settings' );
