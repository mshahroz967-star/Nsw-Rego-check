<?php
/**
 * Public AJAX endpoints for the Fahrplan widget.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX handlers.
 */
class DBF_Ajax {

	/**
	 * Register WordPress AJAX actions.
	 *
	 * @return void
	 */
	public static function register() {
		$actions = array( 'dbf_stations', 'dbf_board', 'dbf_connections' );
		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, 'dispatch' ) );
			add_action( 'wp_ajax_nopriv_' . $action, array( __CLASS__, 'dispatch' ) );
		}
	}

	/**
	 * Route the current AJAX action.
	 *
	 * @return void
	 */
	public static function dispatch() {
		check_ajax_referer( 'dbf_fahrplan', 'nonce' );

		$service = new DBF_Service( DBF_Plugin::options() );
		$action  = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		try {
			switch ( $action ) {
				case 'dbf_stations':
					$query = isset( $_REQUEST['q'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['q'] ) ) : '';
					wp_send_json_success( $service->stations( $query ) );
					break;

				case 'dbf_board':
					$station  = isset( $_REQUEST['station'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['station'] ) ) : '';
					$mode     = isset( $_REQUEST['mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['mode'] ) ) : 'departures';
					$datetime = isset( $_REQUEST['datetime'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['datetime'] ) ) : '';
					$limit    = isset( $_REQUEST['limit'] ) ? (int) $_REQUEST['limit'] : 8;
					wp_send_json_success( $service->board( $station, $mode, $datetime, $limit ) );
					break;

				case 'dbf_connections':
					$from     = isset( $_REQUEST['from'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['from'] ) ) : '';
					$to       = isset( $_REQUEST['to'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['to'] ) ) : '';
					$datetime = isset( $_REQUEST['datetime'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['datetime'] ) ) : '';
					$limit    = isset( $_REQUEST['limit'] ) ? (int) $_REQUEST['limit'] : 8;
					wp_send_json_success( $service->connections( $from, $to, $datetime, $limit ) );
					break;

				default:
					wp_send_json_error( array( 'message' => 'Unbekannte Anfrage.' ), 400 );
			}
		} catch ( RuntimeException $exception ) {
			wp_send_json_error( array( 'message' => $exception->getMessage() ), 400 );
		}
	}
}
