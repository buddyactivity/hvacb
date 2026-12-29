<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Makes FluentCart Free show its native "Map bundle items" card on the product editor.
 *
 * FluentCart hides the bundle-mapping card behind an app_config.isProActive flag that it
 * sets to true only when a Pro licence is active. The REST endpoint that saves the mapping
 * (save-bundle-info) ships in the free core and works without Pro — FluentCart just does not
 * display the card. Setting isProActive=true in the data the admin app receives reveals the
 * card and lets bundle mapping work through FluentCart's own UI.
 *
 * This filter is intentionally narrow:
 *   - Only applies on the FluentCart admin page (?page=fluent-cart).
 *   - Only applies when Pro is not already active (avoids touching a real Pro install).
 *   - Only applies when FluentCart is loaded; it is not pinned to a specific FluentCart version.
 *   - Does not add any menus, settings pages, or assets.
 *   - Does not touch licensing, payment flows, or REST permissions.
 *
 * Inspired by the HVACB Native FluentCart UI Lab plugin (v0.7.0, staging).
 */
final class NativeBundleMapper {

	public static function register(): void {
		add_filter( 'fluent_cart/admin_app_data', array( __CLASS__, 'expose_bundle_ui' ), 999 );
	}

	/**
	 * Returns true when it is safe to expose the bundle-mapping UI.
	 * Fails closed on any unexpected state.
	 */
	private static function should_apply(): bool {
		if ( ! is_admin() || ! is_user_logged_in() ) {
			return false;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( 'fluent-cart' !== $page ) {
			return false;
		}

		// Do not override a real Pro installation.
		if ( defined( 'FLUENTCART_PRO_PLUGIN_VERSION' ) ) {
			return false;
		}

		// FluentCart must be loaded. No exact-version pin: future Free updates continue to work
		// as long as FluentCart retains the existing admin_app_data/app_config contract.
		return defined( 'FLUENTCART_VERSION' );
	}

	/** @param mixed $data */
	public static function expose_bundle_ui( $data ) {
		if ( ! self::should_apply() ) {
			return $data;
		}

		if ( ! is_array( $data ) || ! isset( $data['app_config'] ) || ! is_array( $data['app_config'] ) ) {
			return $data;
		}

		$data['app_config']['isProActive'] = true;
		return $data;
	}
}
