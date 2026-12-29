<?php
namespace HVACB\Admin;

use HVACB\Core\BusinessContext;
use HVACB\Core\TerminologyRegistry;
use HVACB\Plans\RedeemRules;
use HVACB\Plans\RedeemTerms;

defined( 'ABSPATH' ) || exit;

/**
 * The "Limits and quiet times" card of the plan editor: what one unit covers, how much a booking may spend, how often
 * a plan may be used, and the days and hours it may be used. Every control is optional and starts at "no limit"; the
 * owner decides whether to use any of it. Same card for every industry; only the words come from Terminology.
 * Plain inputs inside the plan form, so it saves without the script; plans-redeem.js adds quick-fill and the live line.
 */
final class PlansRedeemCard {

	private static function w( string $key, bool $plural = false ): string {
		$s = $plural ? TerminologyRegistry::plural( $key ) : TerminologyRegistry::singular( $key );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
	}

	/** A row in the same markup as the other editor cards. */
	private static function row( string $label, string $for = '', string $when = '', string $group = '' ): void {
		echo '<div class="hvacb-row"' . ( '' !== $when ? ' data-when="' . esc_attr( $when ) . '"' : '' ) . '>';
		if ( '' !== $for ) {
			echo '<label class="hvacb-lab" for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label><div class="hvacb-ctl">';
		} else {
			echo '<div class="hvacb-lab" id="' . esc_attr( $group ) . '">' . esc_html( $label ) . '</div><div class="hvacb-ctl" role="group" aria-labelledby="' . esc_attr( $group ) . '">';
		}
	}

	private static function row_end(): void {
		echo '</div></div>';
	}

	public static function enqueue(): void {
		$file = HVACB_PATH . 'assets/js/plans-redeem.js';
		wp_enqueue_script( 'hvacb-plans-redeem', \HVACB\Support\Assets::url( 'assets/js/plans-redeem.js' ), array( 'hvacb-plans-admin' ), is_readable( $file ) ? (string) filemtime( $file ) : HVACB_VERSION, true );
		$booking = self::w( 'booking' );
		$units   = self::w( 'plan_unit', true );
		wp_localize_script( 'hvacb-plans-redeem', 'hvacbRedeem', array(
			'days' => RedeemTerms::day_names(),
			'i18n' => array(
				/* translators: shown in the summary when the plan has no limits */
				'none'      => __( 'No limits', 'hvacb' ),
				'basisBooking' => sprintf( /* translators: %s: booking word */ __( 'One per %s', 'hvacb' ), $booking ),
				'basisLine'    => sprintf( /* translators: %s: service word */ __( 'Each %s once', 'hvacb' ), self::w( 'service' ) ),
				'basisItem'    => __( 'Each item', 'hvacb' ),
				/* translators: 1: unit word (plural), 2: booking word. %n is the number */
				'maxPer'    => sprintf( __( 'Up to %%n %1$s per %2$s', 'hvacb' ), $units, $booking ),
				/* translators: %1$s: booking word plural. %n = number */
				'periodDay' => sprintf( __( 'Up to %%n %1$s per day', 'hvacb' ), self::w( 'booking', true ) ),
				'periodDays' => sprintf( __( 'Up to %%n %1$s every %%d days', 'hvacb' ), self::w( 'booking', true ) ),
				'anyTime'   => __( 'Any day or time', 'hvacb' ),
				'noDays'    => __( 'Tick at least one day for each time you use.', 'hvacb' ),
				'only'      => __( 'Only', 'hvacb' ),
				'to'        => __( 'to', 'hvacb' ),
			),
		) );
	}

	public static function render( array $p ): void {
		$r = ! empty( $p['id'] ) ? RedeemRules::sanitize( $p['redeem'] ?? array() ) : RedeemRules::preset( BusinessContext::type() );
		$booking  = self::w( 'booking' );
		$bookings = self::w( 'booking', true );
		$service  = self::w( 'service' );
		$unit     = self::w( 'plan_unit' );
		$units    = self::w( 'plan_unit', true );
		$plan     = self::w( 'plan' );
		$names    = RedeemTerms::day_names();
		$limited  = ! empty( $r['windows'] );
		$wins     = array_values( $r['windows'] );

		echo '<section id="limits" class="hvacb-card hvacb-card--rows" aria-labelledby="h-limits"><h2 id="h-limits">' . esc_html__( 'Limits and quiet times', 'hvacb' ) . '</h2>';
		echo '<p class="hvacb-card-intro">' . esc_html( sprintf(
			/* translators: 1: plan word, 2: booking word (plural) */
			__( 'Optional. Leave everything here as it is and a %1$s works with no limits. Use it to steer %2$s into the days and hours you want to fill.', 'hvacb' ), $plan, $bookings ) ) . '</p>';

		// What one unit covers.
		self::row( sprintf( /* translators: %s: unit word */ __( 'One %s covers', 'hvacb' ), $unit ), '', '', 'g-basis' );
		$opts = array(
			'booking' => array(
				sprintf( /* translators: %s: booking word */ __( 'The whole %s', 'hvacb' ), $booking ),
				sprintf( /* translators: 1: unit word, 2: booking word */ __( 'One %1$s covers everything the %2$s includes that the plan can be used on. Best for jobs, call-outs and moves.', 'hvacb' ), $unit, $booking ),
			),
			'line'    => array(
				sprintf( /* translators: %s: service word */ __( 'Each %s once', 'hvacb' ), $service ),
				sprintf( /* translators: 1: unit word, 2: service word */ __( 'One %1$s covers a whole %2$s, however many of it are booked.', 'hvacb' ), $unit, $service ),
			),
			'item'    => array(
				__( 'Each item', 'hvacb' ),
				sprintf( /* translators: 1: service word, 2: unit word (plural) */ __( 'Booking two of the same %1$s uses two %2$s. Best for sessions, meals and nights.', 'hvacb' ), $service, $units ),
			),
		);
		echo '<div class="hvacb-cards">';
		foreach ( $opts as $key => $o ) {
			echo '<label class="hvacb-radio-card"><input type="radio" name="redeem[basis]" value="' . esc_attr( $key ) . '"' . checked( $r['basis'], $key, false ) . '><span><strong>' . esc_html( $o[0] ) . '</strong><small>' . esc_html( $o[1] ) . '</small></span></label>';
		}
		echo '</div>';
		self::row_end();

		// Most per booking (not for the whole-booking basis, which is always one).
		self::row( sprintf( /* translators: %s: booking word */ __( 'Most in one %s', 'hvacb' ), $booking ), 'pl-mu', 'redeem[basis]!=booking' );
		echo '<div class="hvacb-inline"><input id="pl-mu" type="number" min="0" max="999" name="redeem[max_units]" value="' . ( (int) $r['max_units'] > 0 ? (int) $r['max_units'] : '' ) . '" placeholder="' . esc_attr__( 'No limit', 'hvacb' ) . '"><span>' . esc_html( $units ) . '</span></div>';
		echo '<p class="hvacb-help">' . esc_html( sprintf( /* translators: 1: booking word, 2: unit word (plural) */ __( 'Stops a single %1$s from using up the whole balance of %2$s. The customer can always use fewer.', 'hvacb' ), $booking, $units ) ) . '</p>';
		self::row_end();

		// How often.
		self::row( __( 'How often', 'hvacb' ), 'pl-pu' );
		echo '<div class="hvacb-inline"><span>' . esc_html__( 'At most', 'hvacb' ) . '</span><input id="pl-pu" type="number" min="0" max="999" name="redeem[period_uses]" value="' . ( (int) $r['period_uses'] > 0 ? (int) $r['period_uses'] : '' ) . '" placeholder="' . esc_attr__( 'No limit', 'hvacb' ) . '"><span>' . esc_html( $bookings ) . '</span><span>' . esc_html__( 'in any', 'hvacb' ) . '</span><input id="pl-pd" type="number" min="1" max="365" name="redeem[period_days]" value="' . (int) $r['period_days'] . '" aria-label="' . esc_attr__( 'Number of days', 'hvacb' ) . '" style="width:84px"><span>' . esc_html__( 'day(s)', 'hvacb' ) . '</span></div>';
		echo '<p class="hvacb-help">' . esc_html( sprintf( /* translators: %s: booking word */ __( 'For example 1 %1$s in any 1 day, or 1 %1$s in any 30 days. Leave the first box empty for no limit.', 'hvacb' ), $booking ) ) . '</p>';
		self::row_end();

		// When.
		self::row( __( 'Days and times', 'hvacb' ), '', '', 'g-when' );
		echo '<div class="hvacb-seg"><label><input type="radio" name="redeem[when]" value="any"' . checked( $limited, false, false ) . '><span>' . esc_html__( 'Any day or time', 'hvacb' ) . '</span></label><label><input type="radio" name="redeem[when]" value="limited"' . checked( $limited, true, false ) . '><span>' . esc_html__( 'Only on chosen days and times', 'hvacb' ) . '</span></label></div>';
		echo '<div data-when="redeem[when]=limited" style="margin-top:16px">';
		echo '<p class="hvacb-help" style="margin:0 0 10px">' . esc_html( sprintf(
			/* translators: 1: plan word, 2: booking word */
			__( 'Pick when a %1$s can be used, for example weekdays only, or only in your quieter hours. A %2$s counts when it starts inside a chosen time.', 'hvacb' ), $plan, $booking ) ) . '</p>';
		echo '<div class="hvacb-presets" aria-label="' . esc_attr__( 'Quick fill', 'hvacb' ) . '"><span class="hvacb-help" style="margin:0">' . esc_html__( 'Quick fill:', 'hvacb' ) . '</span>';
		$presets = array(
			array( __( 'Weekdays', 'hvacb' ), '1,2,3,4,5', '', '' ),
			array( __( 'Weekends', 'hvacb' ), '6,7', '', '' ),
			array( __( 'Weekday daytime', 'hvacb' ), '1,2,3,4,5', '10:00', '16:00' ),
		);
		foreach ( $presets as $pr ) {
			echo '<button type="button" class="button" data-preset data-days="' . esc_attr( $pr[1] ) . '" data-from="' . esc_attr( $pr[2] ) . '" data-to="' . esc_attr( $pr[3] ) . '">' . esc_html( $pr[0] ) . '</button>';
		}
		echo '<button type="button" class="button-link" data-preset-clear>' . esc_html__( 'Clear', 'hvacb' ) . '</button></div>';

		for ( $i = 0; $i < RedeemRules::MAX_WINDOWS; $i++ ) {
			$w    = $wins[ $i ] ?? array( 'days' => array(), 'from' => '', 'to' => '' );
			$from = ( '00:00' === $w['from'] && '23:59' === $w['to'] ) ? '' : $w['from'];
			$to   = ( '00:00' === $w['from'] && '23:59' === $w['to'] ) ? '' : $w['to'];
			echo '<div class="hvacb-win" data-win><div class="hvacb-chiplist" role="group" aria-label="' . esc_attr( sprintf( /* translators: %d: number of the time */ __( 'Days for time %d', 'hvacb' ), $i + 1 ) ) . '">';
			foreach ( $names as $n => $label ) {
				echo '<label class="hvacb-tchip"><input type="checkbox" name="redeem[windows][' . (int) $i . '][days][]" value="' . (int) $n . '"' . checked( in_array( $n, $w['days'], true ), true, false ) . '><span>' . esc_html( $label ) . '</span></label>';
			}
			echo '</div><div class="hvacb-inline"><label>' . esc_html__( 'From', 'hvacb' ) . ' <input type="time" name="redeem[windows][' . (int) $i . '][from]" value="' . esc_attr( $from ) . '"></label><label>' . esc_html__( 'to', 'hvacb' ) . ' <input type="time" name="redeem[windows][' . (int) $i . '][to]" value="' . esc_attr( $to ) . '"></label><button type="button" class="button-link" data-win-clear>' . esc_html__( 'Remove', 'hvacb' ) . '</button></div></div>';
		}
		echo '<p><button type="button" class="button" data-win-add>' . esc_html__( 'Add another time', 'hvacb' ) . '</button></p>';
		echo '<p class="hvacb-help" data-win-note aria-live="polite"></p>';
		echo '<p class="hvacb-help">' . esc_html( sprintf(
			/* translators: %s: time zone name */
			__( 'Times are in your business time zone (%s). Leave the times empty for the whole day. Your team can still book a customer in outside these times.', 'hvacb' ), wp_timezone_string() ) ) . '</p>';
		echo '</div>';
		self::row_end();
		echo '</section>';
	}
}
