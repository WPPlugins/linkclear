<?php
/**
 * Plugin Name:       LinkClear
 * Plugin URI:        https://www.artosstudio.com/linkclear/
 * Description:       100% local, shared-hosting-safe broken link checker with smart 3-bucket false-positive triage. Zero cloud accounts, zero URL limits, zero frontend bloat.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Artos Studio
 * Author URI:        https://www.artosstudio.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       linkclear
 *
 * @package LinkClear
 */

defined( 'ABSPATH' ) || exit;

define( 'LINKCLEAR_VERSION', '1.0.0' );
define( 'LINKCLEAR_DB_VERSION', '1.0.0' );
define( 'LINKCLEAR_PLUGIN_FILE', __FILE__ );
define( 'LINKCLEAR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LINKCLEAR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-database.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-url-canonicalizer.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-extractor.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-http-checker.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-batch-runner.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-remediator.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-rest.php';
require_once LINKCLEAR_PLUGIN_DIR . 'includes/class-linkclear-admin.php';

register_activation_hook( __FILE__, array( 'LinkClear\Database', 'install' ) );
register_deactivation_hook( __FILE__, array( 'LinkClear\Batch_Runner', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		LinkClear\Batch_Runner::init();
		LinkClear\Rest_Controller::init();
		if ( is_admin() ) {
			LinkClear\Admin::init();
		}
	}
);
