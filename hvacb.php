<?php
/**
 * Plugin Name:       HVACB
 * Description:       Bookings, customers, orders, plans and rewards for service businesses.
 * Version:           3.14.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            HVACB
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hvacb
 * Domain Path:       /languages
 *
 * @package HVACB
 */

defined( 'ABSPATH' ) || exit;

// Another copy of HVACB (for example the retired build under a different folder) is already running.
if ( defined( 'HVACB_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Another copy of HVACB is active. Deactivate it before using this one.', 'hvacb' ) . '</p></div>';
		}
	);
	return;
}

define( 'HVACB_VERSION', '3.14.0' );
define( 'HVACB_FILE', __FILE__ );
define( 'HVACB_PATH', plugin_dir_path( __FILE__ ) );
define( 'HVACB_URL', plugin_dir_url( __FILE__ ) );
define( 'HVACB_REST_NAMESPACE', 'hvacb/v1' );
define( 'HVACB_MIN_PHP', '7.4' );

// The bootstrap stays tiny: requirement check, autoloader, then one entry point.
require_once HVACB_PATH . 'src/Core/Requirements.php';

if ( ! \HVACB\Core\Requirements::met() ) {
	add_action( 'admin_notices', array( '\HVACB\Core\Requirements', 'notice' ) );
	return;
}

require_once HVACB_PATH . 'src/Core/Autoloader.php';
\HVACB\Core\Autoloader::register( HVACB_PATH . 'src/' );

register_activation_hook( HVACB_FILE, array( '\HVACB\Core\Lifecycle', 'activate' ) );
register_deactivation_hook( HVACB_FILE, array( '\HVACB\Core\Lifecycle', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\HVACB\Core\Plugin', 'boot' ), 20 );

// Modules added after 3.14.0 register themselves in one place, so adding one needs
// no change to this file. Fold them into Plugin::boot() when next editing it.
add_action( 'plugins_loaded', array( '\HVACB\Core\Modules', 'register' ), 21 );
