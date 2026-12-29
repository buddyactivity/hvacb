<?php
/**
 * Plugin Name:       HVACB
 * Description:       Bookings, customers, orders, plans and rewards for service businesses.
 * Version:           3.15.8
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

define( 'HVACB_VERSION', '3.15.8' );
define( 'HVACB_FILE', __FILE__ );
define( 'HVACB_PATH', plugin_dir_path( __FILE__ ) );
define( 'HVACB_URL', plugin_dir_url( __FILE__ ) );
define( 'HVACB_REST_NAMESPACE', 'hvacb/v1' );
define( 'HVACB_MIN_PHP', '7.4' );

// Composer carries one runtime dependency: the GitHub update checker. Guarded because
// vendor/ is built at release time and is absent from a plain checkout of the repository,
// where the plugin still has to load.
if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	// Without vendor/ there is no update checker, and the plugin otherwise carries on working
	// perfectly while never mentioning an update again. That silence is how a copy installed
	// from a source archive goes unnoticed, so say it out loud.
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'update_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HVACB is not receiving updates.', 'hvacb' ) . '</strong> '
				. esc_html__( 'This copy has no vendor directory, so it was installed from a source archive rather than a release build. The plugin works, but it cannot see new versions.', 'hvacb' )
				. ' <a href="' . esc_url( 'https://github.com/buddyactivity/hvacb/releases/latest' ) . '" target="_blank" rel="noopener">'
				. esc_html__( 'Install hvacb.zip from the latest release to restore updates.', 'hvacb' )
				. '</a></p></div>';
		}
	);
}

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

	// Only a published GitHub release may offer an update.
	//
	// With release_branch 'main', plugin-update-checker tries three strategies in order
	// (GitHubApi::getUpdateDetectionStrategies): the latest release, then the highest-numbered
	// tag, then the branch itself -- and the last one simply reads the Version: header off main.
	// So a tag pushed without a release, or a plain commit that bumps the header, would be
	// offered as an update, and it would come from the source archive, which carries no vendor/.
	// Restricting the list to the release strategy means no release, no update: the check stops
	// instead of falling through to something that was never published.
	//
	// The asset check below stays as well. This decides WHICH reference is considered; that one
	// decides what may be downloaded, and a release can still carry no usable zip.
	add_filter(
		'puc_vcs_update_detection_strategies-hvacb',
		static function ( $strategies ) {
			// 'latest_release' is Api::STRATEGY_LATEST_RELEASE. Spelled out because the class
			// name carries the library's version (v6p0) and this must not follow it.
			return array_intersect_key( (array) $strategies, array( 'latest_release' => true ) );
		}
	);

	// Refuse any update that is not a GitHub release asset.
	//
	// plugin-update-checker is told to PREFER release assets, not to require them, and with
	// that preference it silently falls back to GitHub's generated source archive when a
	// release carries no matching asset (the REQUIRE_RELEASE_ASSETS branch in
	// Puc/v6p0/Vcs/GitHubApi.php). That archive has no vendor/ directory, so installing it
	// would delete this very update checker and the site would never see another version --
	// which is precisely what happened between 3.15.2 and 3.15.3.
	//
	// The package calls enableReleaseAssets() with no arguments and offers no way to pass
	// REQUIRE_RELEASE_ASSETS, and returning null from puc_pre_inject_update is not an option
	// either: that filter runs inside a !empty($update) block whose next line calls
	// $update->toWpFormat() unconditionally. Dropping the entry from the transient instead
	// turns "install an update that breaks updating" into "offer no update", which is the
	// safe way to fail.
	add_filter(
		'site_transient_update_plugins',
		static function ( $value ) {
			if ( ! is_object( $value ) || empty( $value->response ) || ! is_array( $value->response ) ) {
				return $value;
			}

			$file = plugin_basename( __FILE__ );
			if ( ! isset( $value->response[ $file ] ) ) {
				return $value;
			}

			$package = isset( $value->response[ $file ]->package ) ? (string) $value->response[ $file ]->package : '';

			// The two forms GitHub serves an asset as: the public browser download, and the
			// REST asset endpoint used when the checker authenticates against a private repo.
			$is_release_asset = (bool) preg_match(
				'#^https://(github\.com/[^/]+/[^/]+/releases/download/|api\.github\.com/repos/[^/]+/[^/]+/releases/assets/)#',
				$package
			);

			if ( ! $is_release_asset ) {
				unset( $value->response[ $file ] );
			}

			return $value;
		},
		100
	);
}
