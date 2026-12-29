<?php
/**
 * Plugin Name:       HVACB
 * Description:       Bookings, customers, orders, plans and rewards for service businesses.
 * Version:           3.15.4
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

define( 'HVACB_VERSION', '3.15.4' );
define( 'HVACB_FILE', __FILE__ );
define( 'HVACB_PATH', plugin_dir_path( __FILE__ ) );
define( 'HVACB_URL', plugin_dir_url( __FILE__ ) );
define( 'HVACB_REST_NAMESPACE', 'hvacb/v1' );
define( 'HVACB_MIN_PHP', '7.4' );

// Composer carries one runtime dependency: the GitHub update checker. Guarded because
// vendor/ is built at release time and is absent from a plain checkout of the repository,
// where the plugin still has to load.
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';

	// wpb-updater-checker-github 0.0.1 (and its main branch) import
	// YahnisElsts\PluginUpdateChecker\v5\PucFactory, but pin plugin-update-checker to
	// dev-master, which now ships only v6 and v6p0. The class the package calls therefore
	// does not exist, and its admin_init hook would fatal on every wp-admin request. v6's
	// factory takes the same arguments and carries setBranch(), setAuthentication() and
	// getVcsApi(), the three methods the package uses, so aliasing it is enough. Remove
	// this once the package imports a version that is actually installed.
	if ( ! class_exists( 'YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory' )
		&& class_exists( 'YahnisElsts\\PluginUpdateChecker\\v6\\PucFactory' ) ) {
		class_alias( 'YahnisElsts\\PluginUpdateChecker\\v6\\PucFactory', 'YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory' );
	}
}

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

// Updates are served from the plugin's own GitHub repository rather than WordPress.org.
// The class only registers an admin_init hook, so constructing it here is cheap; it is
// absent whenever vendor/ is (see the guard above), which is why this is conditional.
if ( class_exists( 'WPBoilerplate_Updater_Checker_Github' ) ) {
	new WPBoilerplate_Updater_Checker_Github(
		array(
			'repo'           => 'https://github.com/buddyactivity/hvacb',
			'file_path'      => __FILE__,
			'name_slug'      => 'hvacb',
			'release_branch' => 'main',
			// Update from the zip attached to the release, not GitHub's source archive. The
			// archive is generated from the repository, where vendor/ is not committed, so
			// updating through it would strip the update checker itself and leave a plugin
			// that can no longer see its own updates.
			'release-assets' => true,
		)
	);
}
