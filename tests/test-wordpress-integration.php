<?php
/**
 * Lightweight WordPress-integration smoke tests.
 *
 * These stubs exercise rendering and cache-safe configuration without a full
 * WordPress bootstrap. Run with: php tests/test-wordpress-integration.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'APS_EMC_VERSION', '1.4.1' );
define( 'APS_EMC_FILE', dirname( __DIR__ ) . '/eseq-midi-converter.php' );
define( 'APS_EMC_DIR', dirname( __DIR__ ) . '/' );
define( 'APS_EMC_URL', 'https://example.com/wp-content/plugins/eseq-midi-converter/' );
define( 'MB_IN_BYTES', 1048576 );
define( 'MINUTE_IN_SECONDS', 60 );

$test_styles = array();
$test_scripts = array();
$test_script_dependencies = array();
$test_did_print_styles = false;
$test_unique_id = 0;
$test_assertions = 0;
$test_transients = array();
$test_filter_values = array();
$test_wp_max_upload = 20 * MB_IN_BYTES;

class WP_Post {
	public $post_content = '';
}

function add_action() {}
function add_filter() {}
function add_shortcode() {}
function add_management_page() {}
function apply_filters( $name, $value ) { global $test_filter_values; return array_key_exists( $name, $test_filter_values ) ? $test_filter_values[ $name ] : $value; }
function wp_max_upload_size() { global $test_wp_max_upload; return $test_wp_max_upload; }
function wp_register_style( $handle ) { global $test_styles; $test_styles[ $handle ] = 'registered'; }
function wp_register_script( $handle, $src = '', $dependencies = array() ) {
	global $test_scripts, $test_script_dependencies;
	$test_scripts[ $handle ]             = 'registered';
	$test_script_dependencies[ $handle ] = $dependencies;
}
function wp_enqueue_style( $handle ) { global $test_styles; $test_styles[ $handle ] = 'enqueued'; }
function wp_enqueue_script( $handle ) { global $test_scripts; $test_scripts[ $handle ] = 'enqueued'; }
function wp_style_is( $handle, $state ) {
	global $test_styles;
	if ( 'registered' === $state ) {
		return isset( $test_styles[ $handle ] );
	}
	return isset( $test_styles[ $handle ] ) && $state === $test_styles[ $handle ];
}
function wp_script_is( $handle, $state ) {
	global $test_scripts;
	if ( 'registered' === $state ) {
		return isset( $test_scripts[ $handle ] );
	}
	return isset( $test_scripts[ $handle ] ) && $state === $test_scripts[ $handle ];
}
function did_action( $name ) { global $test_did_print_styles; return 'wp_print_styles' === $name && $test_did_print_styles ? 1 : 0; }
function wp_print_styles( $handle ) { global $test_styles; $test_styles[ $handle ] = 'done'; echo '<link data-test-style="' . $handle . '">'; }
function shortcode_atts( $defaults, $attributes ) { return array_merge( $defaults, $attributes ); }
function __( $text ) { return $text; }
function esc_html__( $text ) { return $text; }
function esc_attr_e( $text ) { echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( $text ) { echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function admin_url( $path = '' ) { return 'https://example.com/wp-admin/' . ltrim( $path, '/' ); }
function home_url() { return 'https://example.com/'; }
function wp_unique_id() { global $test_unique_id; return (string) ++$test_unique_id; }
function size_format( $bytes ) { return ( $bytes / MB_IN_BYTES ) . ' MB'; }
function plugin_basename( $path ) { return basename( $path ); }
function has_shortcode( $content, $tag ) { return false !== strpos( $content, '[' . $tag ); }
function sanitize_file_name( $name ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( $name ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_salt() { return 'integration-test-salt'; }
function get_transient( $key ) { global $test_transients; return isset( $test_transients[ $key ] ) ? $test_transients[ $key ] : false; }
function set_transient( $key, $value ) { global $test_transients; $test_transients[ $key ] = $value; return true; }

require_once APS_EMC_DIR . 'includes/class-aps-emc-conversion-exception.php';
require_once APS_EMC_DIR . 'includes/class-aps-emc-converter.php';
require_once APS_EMC_DIR . 'includes/class-aps-emc-request-handler.php';
require_once APS_EMC_DIR . 'includes/class-aps-emc-plugin.php';

function integration_assert( $condition, $message ) {
	global $test_assertions;
	++$test_assertions;
	if ( ! $condition ) {
		throw new RuntimeException( 'Assertion failed: ' . $message );
	}
}

$plugin = APS_EMC_Plugin::instance();
$plugin->register_assets();
$html = $plugin->render_converter();

integration_assert( false !== strpos( $html, 'class="aps-emc"' ), 'shortcode renders the converter root' );
integration_assert( false !== strpos( $html, 'aria-label="Select files to convert"' ), 'file input has an accessible name' );
integration_assert( false !== strpos( $html, 'aria-label="Overall batch progress"' ), 'overall progress has an accessible name' );
integration_assert( false !== strpos( $html, 'Files are used only for this conversion and are not kept by this website.' ), 'privacy note uses plain public-facing language' );
integration_assert( false !== strpos( $html, 'Download all as ZIP' ), 'batch download is a single ZIP action' );
integration_assert( false !== strpos( $html, 'Convert E-SEQ to MIDI' ), 'direction buttons have explicit accessible labels' );
integration_assert( false !== strpos( $html, '<details class="aps-emc__options" data-options>' ), 'advanced controls use a native Options disclosure' );
integration_assert( false === strpos( $html, '<details class="aps-emc__options" data-options open' ), 'Options disclosure is collapsed by default' );
integration_assert( false !== strpos( $html, 'data-playback-fix checked' ), 'silent-MIDI repair is enabled by default' );
integration_assert( false !== strpos( $html, 'data-preserve-header checked' ), 'original E-SEQ header retention is enabled by default' );
integration_assert( false !== strpos( $html, 'data-preserve-timing>' ) && false !== strpos( $html, 'data-preserve-pedals>' ), 'timing and pedal preservation are available as opt-outs' );
integration_assert( false !== strpos( $html, 'data-disklavier-conversion-options hidden' ), 'Disklavier conversion controls are hidden for MIDI output' );
integration_assert( false !== strpos( $html, 'data-include-pianodir' ), 'Disklavier-ready package control is rendered' );
integration_assert( false !== strpos( $html, 'data-include-pianodir aria-describedby=' ) && false !== strpos( $html, 'aria-describedby="aps-emc-1-pianodir-help" checked' ), 'Disklavier-ready package is enabled by default' );
integration_assert( false !== strpos( $html, 'data-pianodir-options hidden' ), 'PIANODIR controls are initially concealed for E-SEQ-to-MIDI' );
integration_assert( false !== strpos( $html, 'maxlength="64"' ) && false !== strpos( $html, 'data-disk-title' ), 'optional disk title is bounded to the directory metadata field' );
integration_assert( false !== strpos( $html, 'Optional · 64 ASCII characters' ), 'disk title encoding limit is explained' );
foreach ( array( 'data-direction="rebuild"', 'data-disks', 'data-disk-number', 'data-track-number', 'data-wait', 'data-export', 'value="img"', 'value="hfe"', 'value="index"' ) as $control ) {
	integration_assert( false !== strpos( $html, $control ), 'Disk and batch control ' . $control . ' is available' );
}
$options_start = strpos( $html, '<details class="aps-emc__options"' );
$options_end   = strpos( $html, '</details>', $options_start );
$format_position = strpos( $html, 'data-format-options', $options_start );
$repair_position = strpos( $html, 'data-playback-option', $options_start );
$pianodir_position = strpos( $html, 'data-pianodir-options', $options_start );
integration_assert( false !== $format_position && $format_position < $options_end, 'E-SEQ output format is inside Options' );
integration_assert( false !== $repair_position && $repair_position < $options_end, 'MIDI playback repair is inside Options' );
integration_assert( false !== $pianodir_position && $pianodir_position < $options_end, 'Disklavier package settings are inside Options' );
integration_assert( 'enqueued' === $test_styles['aps-emc-converter'], 'shortcode enqueues its stylesheet' );
integration_assert( 'registered' === $test_scripts['aps-emc-disklav-package'], 'PIANODIR package builder is registered' );
integration_assert( 'enqueued' === $test_scripts['aps-emc-converter'], 'shortcode enqueues its script' );
integration_assert( array( 'aps-emc-disklav-package', 'aps-emc-disk-images', 'aps-emc-performance', 'aps-emc-review' ) === $test_script_dependencies['aps-emc-converter'], 'converter declares the package builder dependency' );

preg_match( '/data-config="([^"]+)"/', $html, $matches );
$config = json_decode( html_entity_decode( $matches[1], ENT_QUOTES, 'UTF-8' ), true );
integration_assert( is_array( $config ), 'shortcode configuration is valid JSON' );
integration_assert( ! isset( $config['requestToken'] ), 'cacheable shortcode markup contains no expiring request token' );
integration_assert( 'eseq-midi-conversions.zip' === $config['archiveName'], 'shortcode configures the ZIP filename' );
integration_assert( 'disklavier-eseq-set.zip' === $config['disklavArchiveName'], 'shortcode configures the Disklavier set filename' );
integration_assert( 'Download Disklavier set (.ZIP)' === $config['strings']['downloadDisklavSet'], 'shortcode localizes the Disklavier set action' );
integration_assert( 'Ready to convert' === $config['strings']['readyToConvert'], 'shortcode distinguishes selected files from the conversion queue' );
integration_assert( false !== strpos( $config['strings']['partialDisklavConfirm'], 'only the successfully converted' ), 'shortcode localizes partial-set confirmation' );
integration_assert( 'Moved to position %1$d of %2$d.' === $config['strings']['movedPosition'], 'shortcode localizes queue-order announcements' );

/* A dynamically rendered late shortcode prints its style handle exactly once. */
$test_did_print_styles = true;
$test_styles['aps-emc-converter'] = 'enqueued';
$late_html = $plugin->render_converter( array( 'default_direction' => 'midi-to-eseq' ) );
integration_assert( 0 === strpos( $late_html, '<link data-test-style="aps-emc-converter">' ), 'late shortcode emits its otherwise-missed stylesheet' );
integration_assert( 'done' === $test_styles['aps-emc-converter'], 'late stylesheet is marked done to prevent duplication' );
integration_assert( false !== strpos( $late_html, 'data-pianodir-options>' ), 'PIANODIR controls are initially available for MIDI-to-FIL' );

$handler = APS_EMC_Request_Handler::instance();
$test_filter_values['aps_emc_max_file_size'] = 64 * MB_IN_BYTES;
$test_wp_max_upload = 64 * MB_IN_BYTES;
integration_assert( 32 * MB_IN_BYTES === $handler->max_file_size(), 'public upload limit cannot exceed the parser input ceiling' );
unset( $test_filter_values['aps_emc_max_file_size'] );
$test_wp_max_upload = 20 * MB_IN_BYTES;
$origin = new ReflectionMethod( $handler, 'normalized_origin' );
$origin->setAccessible( true );
integration_assert( 'https://example.com:443' === $origin->invoke( $handler, 'https://EXAMPLE.com/path' ), 'origin normalization includes the HTTPS default port' );
integration_assert( 'https://example.com:8443' === $origin->invoke( $handler, 'https://example.com:8443/path' ), 'origin normalization preserves a nondefault port' );
integration_assert( 'http://example.com:80' === $origin->invoke( $handler, 'http://example.com/' ), 'origin normalization distinguishes HTTP from HTTPS' );

$repair_policy = new ReflectionMethod( $handler, 'requested_cc7_policy' );
$repair_policy->setAccessible( true );
$_POST = array();
integration_assert( 'remove_startup_mutes' === $repair_policy->invoke( $handler, 'eseq-to-midi' ), 'missing repair option uses automatic repair for MIDI output' );
$_POST['playback_fix'] = '0';
integration_assert( 'preserve' === $repair_policy->invoke( $handler, 'eseq-to-midi' ), 'Options panel can request controller-exact preservation' );
$_POST['playback_fix'] = '1';
integration_assert( 'remove_startup_mutes' === $repair_policy->invoke( $handler, 'eseq-to-midi' ), 'checked repair option selects APS startup mute removal' );
$_POST['playback_fix'] = 'unexpected';
try {
	$repair_policy->invoke( $handler, 'eseq-to-midi' );
	integration_assert( false, 'invalid repair option is rejected' );
} catch ( APS_EMC_Conversion_Exception $exception ) {
	integration_assert( false !== stripos( $exception->getMessage(), 'repair option' ), 'invalid repair option returns a targeted error' );
}
integration_assert( 'preserve' === $repair_policy->invoke( $handler, 'midi-to-eseq' ), 'MIDI-to-E-SEQ keeps controller data unchanged' );
$_POST = array();

$conversion_policy = new ReflectionMethod( $handler, 'requested_policy' );
$conversion_policy->setAccessible( true );
foreach ( array( 'metadata_policy' => array( 'archival', 'clean' ), 'timing_policy' => array( 'auto', 'preserve', 'mid2eseq' ), 'pedal_policy' => array( 'auto', 'preserve', 'yamaha' ) ) as $key => $allowed ) {
	$_POST = array();
	integration_assert( $allowed[0] === $conversion_policy->invoke( $handler, $key, $allowed, $allowed[0] ), 'missing ' . $key . ' uses the default' );
	foreach ( $allowed as $value ) {
		$_POST[ $key ] = $value;
		integration_assert( $value === $conversion_policy->invoke( $handler, $key, $allowed, $allowed[0] ), 'requested ' . $key . ' reaches the converter' );
	}
	foreach ( array( 'invalid', array( 'auto' ) ) as $value ) {
		$_POST[ $key ] = $value;
		try {
			$conversion_policy->invoke( $handler, $key, $allowed, $allowed[0] );
			integration_assert( false, 'invalid ' . $key . ' is rejected' );
		} catch ( APS_EMC_Conversion_Exception $exception ) {
			integration_assert( true, 'invalid conversion policy rejected' );
		}
	}
}
$_POST = array();

/* The per-address limiter retains only accepted requests from the last ten minutes. */
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$rate_limit = new ReflectionMethod( $handler, 'enforce_rate_limit' );
$rate_limit->setAccessible( true );
$rate_limit->invoke( $handler );
$rate_key = array_keys( $test_transients )[0];
$test_transients[ $rate_key ] = array( time() - 601, time() - 1 );
$rate_limit->invoke( $handler );
integration_assert( 2 === count( $test_transients[ $rate_key ] ), 'rate limiter prunes requests outside its rolling window' );
$test_transients[ $rate_key ] = array_fill( 0, 75, time() );
try {
	$rate_limit->invoke( $handler );
	integration_assert( false, 'rate limiter rejects the seventy-sixth request' );
} catch ( ReflectionException $exception ) {
	throw $exception;
} catch ( APS_EMC_Conversion_Exception $exception ) {
	integration_assert( 429 === $exception->getCode(), 'rate limiter returns HTTP 429 at the configured limit' );
}

$retry_after = new ReflectionProperty( $handler, 'retry_after' );
$retry_after->setAccessible( true );
integration_assert( $retry_after->getValue( $handler ) >= 599 && $retry_after->getValue( $handler ) <= 600, 'rolling limit advertises the full wait for a burst' );
$test_transients[ $rate_key ] = array( time() - 10, time() - 595, time() - 570 );
$test_filter_values['aps_emc_rate_limit'] = 2;
try {
	$rate_limit->invoke( $handler );
	integration_assert( false, 'reduced limiter still applies' );
} catch ( APS_EMC_Conversion_Exception $exception ) {
	integration_assert( 429 === $exception->getCode() && abs( $retry_after->getValue( $handler ) - 30 ) <= 1, 'next opening honors lowered limit and unsorted timestamps' );
}
integration_assert( 150 === $config['maxFiles'], 'default batch can fill multiple disks' );
integration_assert( false !== strpos( $plugin->render_converter( array( 'default_direction' => 'rebuild' ) ), 'data-direction="rebuild" aria-pressed="true"' ), 'shortcode can open directly in local rebuild mode' );

echo 'WordPress integration tests passed: ' . $test_assertions . " assertions.\n";
