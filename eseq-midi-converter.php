<?php
/**
 * Plugin Name:       E-SEQ MIDI Converter
 * Plugin URI:        https://www.alexanderpeppe.com/
 * Description:       Convert batches of Yamaha E-SEQ files to Standard MIDI files and MIDI files to E-SEQ directly on your website.
 * Version:           1.2.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Alexander Peppe
 * Author URI:        https://www.alexanderpeppe.com/
 * License:           Apache-2.0
 * License URI:       https://www.apache.org/licenses/LICENSE-2.0
 * Text Domain:       eseq-midi-converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'APS_EMC_VERSION', '1.2.0' );
define( 'APS_EMC_FILE', __FILE__ );
define( 'APS_EMC_DIR', plugin_dir_path( __FILE__ ) );
define( 'APS_EMC_URL', plugin_dir_url( __FILE__ ) );

require_once APS_EMC_DIR . 'includes/class-aps-emc-conversion-exception.php';
require_once APS_EMC_DIR . 'includes/class-aps-emc-converter.php';
require_once APS_EMC_DIR . 'includes/class-aps-emc-request-handler.php';
require_once APS_EMC_DIR . 'includes/class-aps-emc-plugin.php';

APS_EMC_Plugin::instance()->boot();
