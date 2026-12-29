<?php
namespace HVACB\Admin\Bookings;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Shared presentation only: the same product/service picker for fixed-price
 * native orders and draft estimate quotations. Each caller owns its own form,
 * permissions, pricing rules, approval checks and persistence.
 *
 * Never writes FluentCart, quotations or booking data.
 */
final class WorkItemFields {
	private static function step( string $currency ): string {
		$decimals = Currency::decimals( $currency );
		return $decimals ? '0.' . str_repeat( '0', max( 0, $decimals - 1 ) ) . '1' : '1';
	}

	/** Render controls inside the caller's existing form (no nested forms). */
	public static function catalogue( string $currency, array $selected, string $field_variation,
		string $field_qty, string $field_price, bool $required = false, int $max_qty = 99 ): void {
		$selected = array_fill_keys( array_map( 'intval', $selected ), true );
		$variations = class_exists( '\FluentCart\App\Models\ProductVariation' )
			? \FluentCart\App\Models\ProductVariation::query()->where( 'item_status', 'active' )->orderBy( 'post_id' )->limit( 500 )->get()
			: array();
		echo '<div class="hvacb-item-fields hvacb-item-fields--catalogue">';
		echo '<div class="hvacb-item-fields__field hvacb-item-fields__field--wide"><label><strong>' .
			esc_html__( 'Choose a product, service or part', 'hvacb' ) . '</strong><br>';
		echo '<select name="' . esc_attr( $field_variation ) . '" ' . ( $required ? 'required ' : '' ) . '>';
		echo '<option value="">' . esc_html__( 'Select catalogue item', 'hvacb' ) . '</option>';
		$available = 0;
		foreach ( $variations as $v ) {
			if ( 'onetime' !== (string) $v->payment_type ||
				'publish' !== get_post_status( (int) $v->post_id ) ||
				isset( $selected[ (int) $v->id ] ) ) { continue;
			}
			$title = get_the_title( (int) $v->post_id );
			if ( '' !== (string) $v->variation_title && $v->variation_title !== $title ) { $title .= ' — ' . (string) $v->variation_title;
			}
			echo '<option value="' . (int) $v->id . '">' .
				esc_html( $title . ' · ' . Currency::format( (int) $v->item_price, $currency ) ) . '</option>';
			$available++;
		}
		echo '</select></label></div>';
		echo '<div class="hvacb-item-fields__field"><label><strong>' . esc_html__( 'Quantity', 'hvacb' ) .
			'</strong><br><input type="number" name="' . esc_attr( $field_qty ) . '" min="1" max="' . (int) $max_qty . '" value="1"' .
			( $required ? ' required' : '' ) . '></label></div>';
		echo '<div class="hvacb-item-fields__field"><label><strong>' .
			esc_html__( 'Unit price override (optional)', 'hvacb' ) .
			'</strong><br><input type="number" name="' . esc_attr( $field_price ) .
			'" min="0.01" step="' . esc_attr( self::step( $currency ) ) .
			'" placeholder="' . esc_attr__( 'Use catalogue price', 'hvacb' ) .
			'"></label></div>';
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'The catalogue price is used unless you specify a job-specific unit price. This does not change the catalogue.', 'hvacb' ) . '</p>';
		if ( 0 === $available ) {
			echo '<p class="description">' . esc_html__( 'No additional published one-time catalogue items are currently available.', 'hvacb' ) . '</p>';
		}
	}

	/** Native custom labour or material, without creating a catalogue entry. */
	public static function custom( string $currency, string $field_kind, string $field_name,
		string $field_qty, string $field_price, bool $required = false, int $max_qty = 99 ): void {
		echo '<div class="hvacb-item-fields hvacb-item-fields--custom">';
		echo '<div class="hvacb-item-fields__field"><label><strong>' . esc_html__( 'Charge type', 'hvacb' ) .
			'</strong><br><select name="' . esc_attr( $field_kind ) .
			'"><option value="labour">' . esc_html__( 'Labour / service', 'hvacb' ) .
			'</option><option value="part">' . esc_html__( 'Part / material', 'hvacb' ) . '</option></select></label></div>';
		echo '<div class="hvacb-item-fields__field hvacb-item-fields__field--wide"><label><strong>' .
			esc_html__( 'Labour or part name', 'hvacb' ) . '</strong><br><input type="text" name="' .
			esc_attr( $field_name ) . '" maxlength="191"' . ( $required ? ' required' : '' ) . '></label></div>';
		echo '<div class="hvacb-item-fields__field"><label><strong>' . esc_html__( 'Quantity', 'hvacb' ) .
			'</strong><br><input type="number" name="' . esc_attr( $field_qty ) . '" min="1" max="' .
			(int) $max_qty . '" value="1"' . ( $required ? ' required' : '' ) . '></label></div>';
		echo '<div class="hvacb-item-fields__field"><label><strong>' . esc_html__( 'Unit price', 'hvacb' ) .
			'</strong><br><input type="number" name="' . esc_attr( $field_price ) .
			'" min="0.01" step="' . esc_attr( self::step( $currency ) ) .
			'"' . ( $required ? ' required' : '' ) . '></label></div>';
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'One-off charge for this booking only. It will not create a catalogue product.', 'hvacb' ) . '</p>';
	}
}
