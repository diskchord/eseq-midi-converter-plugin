<?php
/**
 * Minimal HTTP harness for exercising the public binary request handler with
 * PHP's built-in server. This is not distributed in the plugin ZIP.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MB_IN_BYTES', 1048576 );
define( 'MINUTE_IN_SECONDS', 60 );

function add_action() {}
function apply_filters( $name, $value ) { return $value; }
function __( $text ) { return $text; }
function wp_generate_password( $length ) { return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_file_name( $value ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $value ) ); }
function home_url() {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '127.0.0.1:18765';

	return 'http://' . $host . '/';
}
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_salt() { return 'http-harness-test-salt'; }
function get_transient() {
	// Exercise the actual rolling-window response over HTTP without sleeping ten minutes.
	return isset( $_SERVER['HTTP_X_APS_TEST_RATE_LIMIT'] ) ? array_fill( 0, 75, time() - 599 ) : false;
}
function set_transient() { return true; }
function wp_max_upload_size() { return 20 * MB_IN_BYTES; }
function size_format( $bytes ) { return round( $bytes / MB_IN_BYTES, 1 ) . ' MB'; }
function status_header( $status ) { http_response_code( $status ); }
function nocache_headers() { header( 'Cache-Control: no-store, no-cache, must-revalidate' ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function wp_send_json_error( $data, $status ) {
	http_response_code( $status );
	header( 'Content-Type: application/json; charset=UTF-8' );
	echo json_encode( array( 'success' => false, 'data' => $data ) );
	exit;
}

require_once dirname( __DIR__ ) . '/includes/class-aps-emc-conversion-exception.php';
require_once dirname( __DIR__ ) . '/includes/class-aps-emc-converter.php';
require_once dirname( __DIR__ ) . '/includes/class-aps-emc-request-handler.php';

APS_EMC_Request_Handler::instance()->handle();
