<?php
namespace HVACB\Admin\Bookings;

use HVACB\Commerce\ReceiptLink;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** Cards of the booking page: services and parts, payment, customer, and the manager-only side cards. */
final class BookingPanels {

	/**
	 * Services and parts: the table and totals, with the "Add item" panel behind the header button.
	 *
	 * @param array{panel:string,note:string} $edit from ExistingOrderEditor::workspace(), or empty parts
	 */
	public static function items_card( array $b, array $lines, array $edit = array() ): void {
		$cur   = (string) $b['currency'];
		$panel = (string) ( $edit['panel'] ?? '' );
		echo '<section class="hvacb-card hvacb-bp-items" aria-labelledby="hvacb-items-h"><div class="hvacb-bp-cardhead"><h2 id="hvacb-items-h">' . esc_html__( 'Work and items', 'hvacb' ) . '</h2>';
		if ( '' !== $panel ) {
			echo '<button type="button" class="button sm" data-bp-add aria-expanded="false" aria-controls="hvacb-add-panel">+ ' . esc_html__( 'Add item', 'hvacb' ) . '</button>';
		}
		echo '</div>';
		echo $panel; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in ExistingOrderEditor::workspace()
		echo '<div class="hvacb-bp-scroll"><table class="hvacb-bp-table"><thead><tr><th>' . esc_html__( 'Item', 'hvacb' ) . '</th><th class="n">' . esc_html__( 'Qty', 'hvacb' ) . '</th><th class="n">' . esc_html__( 'Rate', 'hvacb' ) . '</th><th class="n">' . esc_html__( 'Amount', 'hvacb' ) . '</th></tr></thead><tbody>';
		foreach ( $lines as $l ) {
			$qty = max( 1, (int) $l['quantity'] );
			echo '<tr><td><strong>' . esc_html( (string) $l['product_name'] ) . '</strong>';
			$parts = json_decode( (string) $l['components'], true );
			if ( is_array( $parts ) && $parts ) {
				echo '<span class="hvacb-cell-sub">' . esc_html( sprintf( /* translators: %s: part names */ __( 'Includes %s', 'hvacb' ), implode( ', ', array_filter( array_map( static function ( $c ) { return is_array( $c ) ? ( $c['name'] ?? '' ) : ''; }, $parts ) ) ) ) ) . '</span>';
			}
			if ( 'estimate' === (string) $l['pricing_mode'] ) {
				echo '<span class="hvacb-cell-sub">' . esc_html__( 'Estimate, final price after inspection', 'hvacb' ) . '</span>';
			}
			echo '</td><td class="n">' . (int) $qty . '</td><td class="n">' . esc_html( Currency::format( (int) round( (int) $l['line_minor'] / $qty ), $cur ) ) . '</td><td class="n">' . esc_html( Currency::format( (int) $l['line_minor'], $cur ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		$rows = array( ! empty( $b['is_enquiry'] ) ? __( 'Indicative subtotal', 'hvacb' ) : __( 'Subtotal', 'hvacb' ) => (int) $b['subtotal_minor'] );
		if ( (int) $b['discount_minor'] > 0 ) {
			$rows[ __( 'Discounts (points and rewards)', 'hvacb' ) ] = -(int) $b['discount_minor'];
		}
		if ( (int) $b['plan_discount_minor'] > 0 ) {
			$rows[ __( 'Covered by plan', 'hvacb' ) ] = -(int) $b['plan_discount_minor'];
		}
		if ( (int) $b['tax_minor'] > 0 ) {
			$rows[ __( 'Tax', 'hvacb' ) ] = (int) $b['tax_minor'];
		}
		if ( empty( $b['is_enquiry'] ) ) {
			$rows[ __( 'Total', 'hvacb' ) ] = (int) $b['total_minor'];
		}
		echo '<dl class="hvacb-bp-totals">';
		foreach ( $rows as $label => $amt ) {
			echo '<div' . ( __( 'Total', 'hvacb' ) === $label ? ' class="is-grand"' : '' ) . '><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( Currency::format( $amt, $cur ) ) . '</dd></div>';
		}
		echo '</dl>';
		if ( ! empty( $b['is_enquiry'] ) ) {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'Catalogue amounts at booking are indicative only. No order or payment is due until the quotation is approved and converted.', 'hvacb' ) . '</p>';
		}
		echo (string) ( $edit['note'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in ExistingOrderEditor::workspace()
		echo '</section>';
	}

	/** Money first, details folded. The record-payment form stays visible. */
	public static function payment_panel( array $b, $link ): void {
		$cur     = (string) $b['currency'];
		$total   = (int) $b['total_minor'];
		$paid    = (int) $b['paid_minor'];
		$balance = max( 0, $total - $paid );
		$pct     = $total > 0 ? max( 0, min( 100, (int) round( $paid / $total * 100 ) ) ) : 0;
		if ( ! empty( $b['is_enquiry'] ) && ! ( $link && ! empty( $link['order_id'] ) ) ) {
			echo '<section class="hvacb-card"><h2>' . esc_html__( 'Payment', 'hvacb' ) . '</h2><p class="hvacb-cell-sub">' . esc_html__( 'No order yet. When the customer approves the quotation you create the order here, then record payments against it.', 'hvacb' ) . '</p></section>';
			return;
		}
		ob_start();
		BookingDetail::payment_card( $b, $link );
		$html   = (string) ob_get_clean();
		$record = '';
		if ( preg_match( '#<div class="hvacb-callout"><h3>[^<]*</h3>.*?</form></div>#s', $html, $m ) ) {
			$record = $m[0];
			$html   = str_replace( $m[0], '', $html );
		}
		$html = preg_replace( '#^<div class="hvacb-card"><h2>[^<]*</h2>#', '', $html, 1 );
		$html = preg_replace( '#</div>\s*$#', '', $html, 1 );
		$links = '';
		if ( $link && ! empty( $link['order_id'] ) ) {
			$oid   = (int) $link['order_id'];
			$links = '<a href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/orders/' . $oid . '/view' ) ) . '">' . esc_html( sprintf( /* translators: %d: order number */ __( 'Order #%d', 'hvacb' ), $oid ) ) . '</a>';
			$hash  = BookingDetail::order_hash( $oid );
			if ( $hash ) {
				$links .= ' &middot; <a href="' . esc_url( ReceiptLink::url( home_url(), $hash ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Receipt', 'hvacb' ) . '</a>';
			}
		}
		echo '<section class="hvacb-card hvacb-bp-pay"><div class="hvacb-bp-cardhead"><h2>' . esc_html__( 'Payment', 'hvacb' ) . '</h2><span>' . $links . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- links escaped above
		echo '<div class="hvacb-bp-money"><div><span>' . esc_html__( 'Paid', 'hvacb' ) . '</span><strong>' . esc_html( Currency::format( $paid, $cur ) ) . '</strong></div>';
		echo '<div class="' . ( $balance > 0 ? 'is-due' : 'is-clear' ) . '"><span>' . esc_html__( 'Balance', 'hvacb' ) . '</span><strong>' . esc_html( Currency::format( $balance, $cur ) ) . '</strong></div>';
		echo '<div><span>' . esc_html__( 'Total', 'hvacb' ) . '</span><strong>' . esc_html( Currency::format( $total, $cur ) ) . '</strong></div></div>';
		echo '<div class="hvacb-bp-meter" role="img" aria-label="' . esc_attr( sprintf( /* translators: %d: percent */ __( '%d percent paid', 'hvacb' ), $pct ) ) . '"><i style="width:' . (int) $pct . '%"></i></div>';
		echo $record; // phpcs:ignore WordPress.Security.EscapeOutput -- rendered by the escaped BookingDetail method
		echo '<details class="hvacb-bp-more"><summary>' . esc_html__( 'Order details, tax breakdown and transactions', 'hvacb' ) . '</summary><div class="hvacb-bp-more-body">' . $html . '</div></details></section>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function initials( string $name ): string {
		$out = '';
		foreach ( preg_split( '/\s+/', trim( $name ) ) as $p ) {
			if ( '' !== $p ) {
				$out .= mb_strtoupper( mb_substr( $p, 0, 1 ) );
			}
		}
		return mb_substr( $out, 0, 2 );
	}

	/** Who they are and how to reach them: Call, WhatsApp and Email buttons, and the two send forms for managers. */
	public static function customer_card( array $b ): void {
		$phone  = trim( (string) ( $b['customer_phone'] ?? '' ) );
		$email  = trim( (string) ( $b['customer_email'] ?? '' ) );
		$digits = preg_replace( '/\D+/', '', $phone );
		$src    = 'online' === (string) ( $b['source'] ?? '' ) ? __( 'Online booking', 'hvacb' ) : __( 'Entered by the team', 'hvacb' );
		echo '<section class="hvacb-card hvacb-bp-cust"><div class="hvacb-bp-cardhead"><h2>' . esc_html__( 'Customer', 'hvacb' ) . '</h2></div>';
		echo '<div class="hvacb-bp-person"><span class="hvacb-bp-av">' . esc_html( self::initials( (string) $b['customer_name'] ) ) . '</span><div><strong>' . esc_html( (string) $b['customer_name'] ) . '</strong><span>' . esc_html( $src ) . '</span></div></div>';
		echo '<dl class="hvacb-dl">';
		if ( '' !== $phone ) {
			echo '<dt>' . esc_html__( 'Phone', 'hvacb' ) . '</dt><dd>' . esc_html( $phone ) . '</dd>';
		}
		if ( ! empty( $b['customer_alt_phone'] ) ) {
			echo '<dt>' . esc_html__( 'Alt. phone', 'hvacb' ) . '</dt><dd>' . esc_html( (string) $b['customer_alt_phone'] ) . '</dd>';
		}
		if ( '' !== $email ) {
			echo '<dt>' . esc_html__( 'Email', 'hvacb' ) . '</dt><dd>' . esc_html( $email ) . ' ' . ( ! empty( $b['email_verified'] ) ? BookingDetail::badge( __( 'Verified', 'hvacb' ), 'success' ) : BookingDetail::badge( __( 'Not verified', 'hvacb' ), 'warning' ) ) . '</dd>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes
		}
		echo '</dl><div class="hvacb-bp-links">';
		if ( '' !== $phone ) {
			echo '<a class="button sm" href="' . esc_attr( 'tel:' . $phone ) . '">' . esc_html__( 'Call', 'hvacb' ) . '</a>';
		}
		if ( strlen( $digits ) >= 8 ) {
			echo '<a class="button sm" href="' . esc_url( 'https://wa.me/' . $digits ) . '" target="_blank" rel="noopener">' . esc_html__( 'WhatsApp', 'hvacb' ) . '</a>';
		}
		if ( '' !== $email ) {
			echo '<a class="button sm" href="' . esc_attr( 'mailto:' . $email ) . '">' . esc_html__( 'Email', 'hvacb' ) . '</a>';
		}
		echo '</div>';
		if ( current_user_can( 'hvacb_manage_bookings' ) ) {
			$forms = '';
			if ( \HVACB\Identity\EmailIdentityRules::needs_confirmation( $b ) ) {
				$forms .= self::send_form( $b, 'send_verify', __( 'Send confirmation email', 'hvacb' ), '' );
			}
			if ( \HVACB\Notifications\InvoiceRules::SKIP !== \HVACB\Notifications\InvoiceRules::decide( $b, true, false ) ) {
				$held   = \HVACB\Notifications\BookingMail::invoice_held( (int) $b['id'] ) ? ' <span class="description">' . esc_html__( 'Waiting for the customer to confirm their email.', 'hvacb' ) . '</span>' : '';
				$forms .= self::send_form( $b, 'send_invoice', __( 'Email invoice', 'hvacb' ), $held );
			}
			if ( '' !== $forms ) {
				echo '<div class="hvacb-bp-cact">' . $forms . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built by send_form()
			}
		}
		echo '</section>';
	}

	/** A small post form to the booking-action endpoint (send the confirmation email, email the invoice). */
	private static function send_form( array $b, string $do, string $label, string $after_html ): string {
		$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		$out .= wp_nonce_field( BookingActions::nonce( (int) $b['id'], $do ), '_wpnonce', true, false );
		return $out . '<button class="button sm">' . esc_html( $label ) . '</button>' . $after_html . '</form>';
	}

	/** Manager-only side cards: location and billing, the customer record, and the collapsed policies. */
	public static function manager_cards( array $b, $link ): void {
		if ( 0 !== (int) Scope::staff_id() || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return;
		}
		echo '<details class="hvacb-bp-fold"><summary>' . esc_html__( 'Admin details', 'hvacb' ) . '</summary>';
		BookingDetail::addresses_card( $b, $link );
		BookingDetail::crm_card( $b );
		BookingDetail::workflow_card( $b );
		echo '</details>';
	}
}
