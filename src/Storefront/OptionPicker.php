<?php
namespace HVACB\Storefront;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The "Choose option" sheet used by every product, plan and combo on the storefront: what each option
 * is, what it saves, the points it earns and how many are left. Every figure comes from the product
 * view-model (FluentCart price, compare price and stock); this class runs no queries.
 */
final class OptionPicker {

	/** "Only N left" shows at or below this many on stock-managed options (Settings; 0 = never). */
	public static function threshold(): int {
		return max( 0, (int) apply_filters( 'hvacb_low_stock_threshold', (int) Settings::get( 'low_stock', 5 ) ) );
	}

	/** A product with several options. $native renders the action for an option that cannot be booked. */
	public static function for_product( array $p, callable $native ): string {
		$opts = array();
		foreach ( (array) $p['variants'] as $v ) {
			$opts[] = self::option( $p, $v, false, ! empty( $v['bookable'] ) ? '' : (string) call_user_func( $native, $v ) );
		}
		return self::sheet( $p['name'], $opts, true );
	}

	/** A plan's purchase rows (built by Home::plan_rows). */
	public static function for_rows( $title, array $rows ): string {
		$opts = array();
		foreach ( $rows as $r ) {
			$opts[] = array(
				'cart_id' => $r['attr_id'], 'product_id' => $r['product_id'], 'id' => (int) $r['variant_id'], 'title' => $r['label'],
				'price' => (int) $r['price'], 'original' => (int) $r['original'], 'duration' => (int) ( $r['duration'] ?? 0 ),
				'mode' => (string) ( $r['pricing_mode'] ?? 'fixed' ), 'items' => array(), 'worth' => 0, 'left' => null, 'combo' => false, 'bookable' => true, 'action' => '',
				'interval' => (string) ( $r['interval'] ?? 'yearly' ), 'trial_days' => (int) ( $r['trial_days'] ?? 0 ),
				'times' => (int) ( $r['times'] ?? 0 ), 'signup_fee' => (int) ( $r['signup_fee'] ?? 0 ),
			);
		}
		return self::sheet( $title, $opts, false );
	}

	/** A combo: each option lists what it includes and what those services cost separately. */
	public static function for_combo( array $p ): string {
		$opts = array();
		foreach ( (array) $p['variants'] as $v ) {
			$opts[] = self::option( $p, $v, true, '' );
		}
		return self::sheet( $p['name'], $opts, true );
	}

	private static function option( array $p, array $v, bool $combo, string $action ): array {
		$bookable = ! empty( $v['bookable'] );
		return array(
			'cart_id' => $v['cart_id'], 'product_id' => $p['product_id'], 'id' => (int) $v['id'], 'title' => $v['title'],
			'price' => (int) $v['price'], 'original' => (int) $v['original'], 'duration' => ( $bookable && ! $combo ) ? (int) $v['duration'] : 0,
			'mode' => (string) $v['pricing_mode'], 'items' => $combo ? $v['bundle_items'] : array(), 'worth' => $combo ? (int) $v['worth'] : 0,
			'left' => $v['left'], 'combo' => $combo, 'bookable' => $bookable, 'action' => $action,
			'interval' => (string) ( $v['interval'] ?? 'yearly' ), 'trial_days' => (int) ( $v['trial_days'] ?? 0 ),
			'times' => (int) ( $v['times'] ?? 0 ), 'signup_fee' => (int) ( $v['signup_fee'] ?? 0 ),
		);
	}

	private static function sheet( string $title, array $opts, bool $show_points ): string {
		$savings = array();
		foreach ( $opts as $i => $o ) {
			$savings[ $i ] = 'fixed' === $o['mode'] ? max( 0, $o['original'] - $o['price'] ) : 0;
		}
		$best = null;
		if ( count( $opts ) > 1 ) {
			$top = max( $savings );
			if ( $top > 0 && 1 === count( array_keys( $savings, $top ) ) ) {
				$best = array_search( $top, $savings, true );
			}
		}
		$low = self::threshold();
		$out = '<div class="hvx-picker" role="dialog" aria-modal="true" aria-label="' . esc_attr( $title ) . '" hidden>' .
			'<div class="hvx-picker-head"><div><strong>' . esc_html( $title ) . '</strong><small>' . esc_html__( 'Choose the option that suits you', 'hvacb' ) . '</small></div>' .
			'<button type="button" class="hvx-x" data-hvx-action="close-picker" aria-label="' . esc_attr__( 'Close', 'hvacb' ) . '">&times;</button></div>' .
			'<div class="hvx-picker-list">';
		foreach ( $opts as $i => $o ) {
			$save = $savings[ $i ];
			$note = '';
			if ( $save > 0 ) {
				$note .= '<span class="hvx-opt-pill">' . esc_html( sprintf( /* translators: %s: amount saved */ __( 'Save %s', 'hvacb' ), Currency::show( $save ) ) ) . '</span>';
			}
			$pts = ( $show_points && $o['bookable'] && 'fixed' === $o['mode'] ) ? Rewards::earn_for( $o['price'] ) : 0;
			if ( $pts ) {
				$note .= '<span class="hvx-opt-muted">+' . (int) $pts . ' ' . esc_html( Rewards::pointword() ) . '</span>';
			}
			if ( $o['duration'] > 0 && \HVACB\Booking\ServiceTime::shown() ) {
				$note .= '<span class="hvx-opt-muted">' . (int) $o['duration'] . ' min</span>';
			}
			// "Worth" is shown only when it matches the compare price the saving is based on, so the two never disagree.
			if ( $o['combo'] && $o['worth'] > $o['price'] && abs( $o['worth'] - $o['original'] ) < ( 10 ** Currency::decimals() ) ) {
				$note .= '<span class="hvx-opt-muted">' . esc_html( sprintf( /* translators: %s: total price of the services bought separately */ __( 'Worth %s separately', 'hvacb' ), Currency::show( $o['worth'] ) ) ) . '</span>';
			}
			if ( null !== $o['left'] && $o['left'] > 0 && $o['left'] <= $low ) {
				$note .= '<span class="hvx-opt-low">' . esc_html( sprintf( /* translators: %d: how many can still be booked */ __( 'Only %d left', 'hvacb' ), $o['left'] ) ) . '</span>';
			}
			$items = '';
			foreach ( $o['items'] as $name ) {
				$items .= '<li>' . esc_html( $name ) . '</li>';
			}
			if ( 'subscription' === $o['mode'] ) {
				$interval = (string) $o['interval'];
				$terms = array( 'daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year' );
				$price = esc_html( Currency::show( $o['price'] ) . ' / ' . ( $terms[ $interval ] ?? $interval ) );
				if ( $o['trial_days'] > 0 ) { $note .= '<span class="hvx-opt-muted">' . esc_html( $o['trial_days'] . '-day trial' ) . '</span>';
				}
				if ( $o['signup_fee'] > 0 ) { $note .= '<span class="hvx-opt-muted">' . esc_html( 'Setup ' . Currency::show( $o['signup_fee'] ) ) . '</span>';
				}
				if ( $o['times'] > 0 ) { $note .= '<span class="hvx-opt-muted">' . esc_html( $o['times'] . ' billing cycles' ) . '</span>';
				}
			} else {
				$price = ( 'estimate' === $o['mode'] ? esc_html__( 'Estimated', 'hvacb' ) . ' ' : '' ) . esc_html( Currency::show( $o['price'] ) ) .
					( $save > 0 ? ' <del>' . esc_html( Currency::show( $o['original'] ) ) . '</del>' : '' );
			}
			$attrs = $o['bookable']
				? ' class="sc-card hvx-opt' . ( $best === $i ? ' is-best' : '' ) . '" data-id="' . esc_attr( $o['cart_id'] ) . '" data-product-id="' . esc_attr( $o['product_id'] ) .
				  '" data-variant-id="' . esc_attr( $o['id'] ) . '" data-combo="' . ( $o['combo'] ? '1' : '0' ) . '"'
				: ' class="hvx-opt hvx-commerce-opt"';
			$action = $o['bookable']
				? '<button type="button" class="sc-add-btn hvx-addbtn hvx-addbtn--sm" data-action="add">' . esc_html__( 'Add', 'hvacb' ) . '</button>'
				: $o['action'];
			$out .= '<article' . $attrs . '><div class="hvx-opt-main"><div class="hvx-opt-top"><strong>' . esc_html( $o['title'] ) . '</strong>' .
				( $best === $i ? '<span class="hvx-opt-tag">' . esc_html__( 'Best value', 'hvacb' ) . '</span>' : '' ) . '</div>' .
				( $items ? '<ul class="hvx-opt-incl">' . $items . '</ul>' : '' ) .
				( $note ? '<div class="hvx-opt-notes">' . $note . '</div>' : '' ) . '</div>' .
				'<div class="hvx-opt-side"><span class="hvx-opt-price">' . $price . '</span>' . $action . '</div></article>';
		}
		return $out . '</div></div>';
	}
}
