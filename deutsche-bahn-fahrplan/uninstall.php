<?php
/**
 * Remove plugin options on uninstall.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'dbf_fahrplan_options' );
delete_option( 'dbf_stada_cache' );
