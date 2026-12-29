<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/** Loads the "Points ledger" button and panel on the Bit CRM contact page. Bit CRM has no hook for tabs, so this watches the page address. */
final class ContactLedgerPanel {
	const CRM_PAGE = 'bit-crm-sales-marketing-automation';

	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function enqueue(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::CRM_PAGE !== $page || ! current_user_can( 'hvacb_manage_rewards' ) ) {
			return;
		}
		wp_enqueue_style( 'hvacb-ledger', HVACB_URL . 'assets/css/hvacb-ledger.css', array(), HVACB_VERSION );
		wp_enqueue_script( 'hvacb-contact-ledger', HVACB_URL . 'assets/js/hvacb-contact-ledger.js', array(), HVACB_VERSION, true );
		wp_localize_script(
			'hvacb-contact-ledger',
			'HVACB_LEDGER',
			array(
				'root'  => esc_url_raw( rest_url( HVACB_REST_NAMESPACE . '/ledger/contact/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => array(
					'button'   => __( 'Points ledger', 'hvacb' ),
					'close'    => __( 'Close', 'hvacb' ),
					'loading'  => __( 'Loading…', 'hvacb' ),
					'error'    => __( 'Could not load the points ledger.', 'hvacb' ),
					'empty'    => __( 'Nothing to show for this view.', 'hvacb' ),
					'all'      => __( 'All activity', 'hvacb' ),
					'earned'   => __( 'Earned', 'hvacb' ),
					'redeemed' => __( 'Redeemed', 'hvacb' ),
					'balance'  => __( 'Points balance', 'hvacb' ),
					'earnedT'  => __( 'Earned', 'hvacb' ),
					'spentT'   => __( 'Spent', 'hvacb' ),
					'waitingT' => __( 'Waiting', 'hvacb' ),
					'vouchers' => __( 'Vouchers ready', 'hvacb' ),
					'noacct'   => __( 'No website account yet, so points are waiting.', 'hvacb' ),
					'noemail'  => __( 'This contact has no email, so points cannot be added yet.', 'hvacb' ),
					'full'     => __( 'Open full ledger', 'hvacb' ),
					'more'     => __( 'Show more', 'hvacb' ),
					'bal'      => __( 'Balance', 'hvacb' ),
				),
			)
		);
	}
}
