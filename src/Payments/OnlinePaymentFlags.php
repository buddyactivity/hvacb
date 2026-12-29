<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Independent switches for each online payment mode.
 *
 * Every switch is OFF unless the stored option says otherwise, so a fresh
 * install, a failed read and a corrupt option all mean "do not charge".
 * Enabling a gateway inside FluentCart deliberately does NOT turn any of
 * these on: gateway readiness and HVACB policy are separate decisions.
 *
 * FULL is the only mode the installed FluentCart custom checkout can honour:
 * CheckoutProcessor always prepares transaction.total = order.total_amount,
 * so there is no partial-amount primitive to build ADVANCE or BALANCE on.
 * Both remain unavailable, and CustomCheckoutGuard enforces that regardless
 * of what is stored here.
 */
final class OnlinePaymentFlags {

	const OPTION = 'hvacb_online_payments';

	/** Pay the whole order online, at booking, on a fully unpaid order. */
	const FULL = 'online_full_payment';

	/** Pay a fraction online at booking. Needs a vendor partial-charge primitive. */
	const ADVANCE = 'online_advance';

	/** Pay the outstanding balance online later. Needs the same primitive. */
	const BALANCE = 'online_remaining_balance';

	/**
	 * Modes that cannot be honoured by the installed vendor code, whatever the
	 * stored option says. Keeping this in code rather than in settings means an
	 * owner cannot switch on a mode that would overcharge, and a restored
	 * database cannot either.
	 */
	const UNSUPPORTED = array( self::ADVANCE, self::BALANCE );

	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$out    = array();
		foreach ( array( self::FULL, self::ADVANCE, self::BALANCE ) as $flag ) {
			$out[ $flag ] = self::enabled( $flag, $stored );
		}
		return $out;
	}

	/**
	 * @param array|null $stored Pass the option array to avoid re-reading it in a loop.
	 */
	public static function enabled( string $flag, $stored = null ): bool {
		if ( in_array( $flag, self::UNSUPPORTED, true ) ) {
			return false;
		}
		if ( null === $stored ) {
			$stored = get_option( self::OPTION, array() );
		}
		if ( ! is_array( $stored ) ) {
			return false;
		}
		return ! empty( $stored[ $flag ] );
	}


	/** Persist only the supported switches; unsupported ones are never stored as on. */
	public static function save( array $raw ): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( array( self::FULL, self::ADVANCE, self::BALANCE ) as $flag ) {
			if ( in_array( $flag, self::UNSUPPORTED, true ) ) {
				$stored[ $flag ] = 0;
				continue;
			}
			if ( array_key_exists( $flag, $raw ) ) {
				$stored[ $flag ] = empty( $raw[ $flag ] ) ? 0 : 1;
			}
		}
		update_option( self::OPTION, $stored, false );
		return $stored;
	}
}
