<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Shared deposit policy for every payment method. Gateways must opt in only
 * after their native order-payment path can collect a *part* of an order.
 * Always work with the final, tax-inclusive native order amount (minor units).
 */
final class PartialPayments {
	public static function defaults(): array {
		return array(
			'partial_enabled' => 0,
			'partial_type' => 'percent',
			'partial_value' => 20,
			'partial_minimum' => 100,
			'partial_editable' => 0,
		);
	}

	public static function config( array $raw ): array {
		$d = self::defaults();
		$type = (string) ( $raw['partial_type'] ?? $d['partial_type'] );
		$type = 'fixed' === $type ? 'fixed' : 'percent';
		$value = max( 0, min( $type === 'percent' ? 100 : 100000000, (float) ( $raw['partial_value'] ?? $d['partial_value'] ) ) );
		$minimum = max( 0, min( 100000000, (float) ( $raw['partial_minimum'] ?? $d['partial_minimum'] ) ) );
		return array(
			'partial_enabled' => ! empty( $raw['partial_enabled'] ) && $value > 0 ? 1 : 0,
			'partial_type' => $type,
			'partial_value' => $value,
			'partial_minimum' => $minimum,
			'partial_editable' => ! empty( $raw['partial_editable'] ) ? 1 : 0,
		);
	}

	public static function major_to_minor( $major, int $decimals ): int {
		$scale = (int) pow( 10, max( 0, min( 4, $decimals ) ) );
		return max( 0, (int) round( (float) $major * $scale ) );
	}

	/** Deposit not available if it cannot leave a positive outstanding balance. */
	public static function recommended_minor( int $total, array $settings, int $decimals ): int {
		$p = self::config( $settings );
		if ( empty( $p['partial_enabled'] ) || $total <= 1 ) { return 0;
		}
		$recommended = 'percent' === $p['partial_type']
			? (int) ceil( $total * (float) $p['partial_value'] / 100 )
			: self::major_to_minor( $p['partial_value'], $decimals );
		$minimum = self::major_to_minor( $p['partial_minimum'], $decimals );
		$recommended = max( $recommended, $minimum, 1 );
		return $recommended < $total ? $recommended : 0;
	}

	/** The same booking policy applies across all eligible ways to pay. */
	public static function planned_minor( int $total, string $choice, $requested_major, array $settings, int $decimals ): int {
		if ( 'partial' !== $choice ) { return $total;
		}
		$recommended = self::recommended_minor( $total, $settings, $decimals );
		if ( ! $recommended ) { return $total; // the price/discount made partial impossible
		}
		if ( empty( $settings['partial_editable'] ) || null === $requested_major || '' === (string) $requested_major ) {
			return $recommended;
		}
		// Customer input is never a payment receipt. Clamp against the native
		// order amount so changed taxes/discounts cannot produce overpayment.
		if ( ! is_numeric( $requested_major ) ) { return $recommended;
		}
		$value = self::major_to_minor( $requested_major, $decimals );
		return min( $total - 1, max( self::major_to_minor( $settings['partial_minimum'] ?? 0, $decimals ), $value, 1 ) );
	}
}
