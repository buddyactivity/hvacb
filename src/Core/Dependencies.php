<?php
/**
 * Says which other plugins HVACB needs, and what is switched off without them.
 *
 * Every integration in this plugin is guarded (class_exists, or a hook only the other plugin
 * fires), so nothing here prevents a fatal error: deactivating FluentCart, myCred, MailerPress
 * and Bit CRM together was tested and HVACB kept working. The problem that remains is silence.
 * Without the store, the Payments screen reports "The store is unavailable", booking submission
 * is blocked, and the storefront renders an empty page -- none of which name the plugin that is
 * missing or say what to do. An owner reads that as HVACB being broken.
 *
 * So this is not a crash guard. It is the explanation that was missing.
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class Dependencies {

	/**
	 * Without this one, bookings cannot be taken at all: a booking is stored as a store order,
	 * and Payments blocks submission until the native gateway is ready.
	 *
	 * @return array<string,array{name:string,slug:string,file:string,detect:string,why:string}>
	 */
	public static function required(): array {
		return array(
			'fluent-cart' => array(
				'name'   => 'FluentCart',
				'slug'   => 'fluent-cart',
				'file'   => 'fluent-cart/fluent-cart.php',
				'detect' => '\FluentCart\App\Models\Order',
				'why'    => __( 'Bookings, services and payments are stored as store orders. Without it the booking form cannot be completed and the storefront has nothing to show.', 'hvacb' ),
			),
		);
	}

	/**
	 * Each of these switches off one feature and nothing else.
	 *
	 * @return array<string,array{name:string,slug:string,file:string,detect:string,why:string}>
	 */
	public static function optional(): array {
		return array(
			'mycred'      => array(
				'name'   => 'myCred',
				'slug'   => 'mycred',
				'file'   => 'mycred/mycred.php',
				'detect' => 'mycred',
				'why'    => __( 'Points balances and the points history shown to customers.', 'hvacb' ),
			),
			'mailerpress' => array(
				'name'   => 'MailerPress',
				'slug'   => 'mailerpress',
				'file'   => 'mailerpress/mailerpress.php',
				'detect' => '\MailerPress\Api\Campaigns',
				'why'    => __( 'Customer engagement campaigns and the marketing emails they send.', 'hvacb' ),
			),
			'bit-crm'     => array(
				'name'   => 'Bit CRM',
				'slug'   => 'bit-crm-sales-marketing-automation',
				'file'   => 'bit-crm-sales-marketing-automation/bit-crm-sales-marketing-automation.php',
				'detect' => '\BitApps\Crm\Model\Note',
				'why'    => __( 'Contact records and notes written back to the CRM.', 'hvacb' ),
			),
		);
	}

	/** A plugin counts as present when the symbol HVACB actually calls is loadable. */
	public static function is_present( array $plugin ): bool {
		$detect = $plugin['detect'];
		return ( 0 === strpos( $detect, '\\' ) ) ? class_exists( $detect ) : function_exists( $detect );
	}

	/**
	 * @param array<string,array> $plugins
	 * @return array<string,array> Those that are not available on this site.
	 */
	public static function missing( array $plugins ): array {
		return array_filter( $plugins, static fn( $plugin ) => ! self::is_present( $plugin ) );
	}

	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$missing_required = self::missing( self::required() );
		$missing_optional = self::missing( self::optional() );

		if ( array() !== $missing_required ) {
			self::render(
				'error',
				__( 'HVACB cannot take bookings yet.', 'hvacb' ),
				__( 'It needs the following plugin, which is not active on this site:', 'hvacb' ),
				$missing_required
			);
		}

		// The optional ones are only worth raising where someone is already working on HVACB;
		// everywhere else they would be noise on a site that has deliberately gone without them.
		if ( array() !== $missing_optional && self::on_hvacb_screen() ) {
			self::render(
				'info',
				__( 'Some HVACB features are switched off.', 'hvacb' ),
				__( 'Everything else works. These features need a plugin that is not active:', 'hvacb' ),
				$missing_optional
			);
		}
	}

	private static function on_hvacb_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		return ( '' !== $screen->id && false !== strpos( (string) $screen->id, 'hvacb' ) ) || 'plugins' === $screen->base;
	}

	/** @param array<string,array> $plugins */
	private static function render( string $type, string $heading, string $lead, array $plugins ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p><strong>' . esc_html( $heading ) . '</strong> ' . esc_html( $lead ) . '</p><ul style="margin-left:1.5em;list-style:disc">';

		foreach ( $plugins as $plugin ) {
			echo '<li><strong>' . esc_html( $plugin['name'] ) . '</strong> &mdash; ' . esc_html( $plugin['why'] );
			$action = self::action_link( $plugin );
			if ( '' !== $action ) {
				echo ' ' . wp_kses( $action, array( 'a' => array( 'href' => array() ) ) );
			}
			echo '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * "Activate" when the plugin is on disk, "Install" when it is not, and nothing at all when
	 * this user may not do either -- a link that leads to a permission error is worse than none.
	 *
	 * @param array{name:string,slug:string,file:string,detect:string,why:string} $plugin
	 */
	private static function action_link( array $plugin ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed = array_key_exists( $plugin['file'], get_plugins() );

		if ( $installed ) {
			$url = wp_nonce_url(
				self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $plugin['file'] ) ),
				'activate-plugin_' . $plugin['file']
			);
			/* translators: %s: plugin name. */
			return '<a href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Activate %s', 'hvacb' ), $plugin['name'] ) ) . '</a>';
		}

		if ( ! current_user_can( 'install_plugins' ) ) {
			return '';
		}

		$url = wp_nonce_url(
			self_admin_url( 'update.php?action=install-plugin&plugin=' . rawurlencode( $plugin['slug'] ) ),
			'install-plugin_' . $plugin['slug']
		);
		/* translators: %s: plugin name. */
		return '<a href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Install %s', 'hvacb' ), $plugin['name'] ) ) . '</a>';
	}
}
