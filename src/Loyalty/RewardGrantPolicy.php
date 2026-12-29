<?php
/**
 * Give a Reward: the pure rules. No WordPress, no database, so every rule can be unit tested.
 *
 * A "grant" is one gift from the business to one customer. This class decides what a valid gift looks
 * like, builds the immutable draft that is stored and hashed, names the states a grant may move through,
 * and turns a draft into the reward definition the existing voucher issuer already understands.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

use HVACB\Commerce\Money;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class RewardGrantPolicy {

	const KIND_POINTS  = 'points';
	const KIND_FIXED   = 'fixed_discount';
	const KIND_PERCENT = 'percentage_discount';
	const KIND_ADDON   = 'free_addon';
	const KIND_ADJUST  = 'adjust_points';

	const STATE_RESERVED     = 'reserved';
	const STATE_ALLOCATED    = 'allocated';
	const STATE_ISSUING      = 'issuing';
	const STATE_ISSUED       = 'issued';
	const STATE_CANCELLED    = 'cancelled';
	const STATE_NEEDS_REVIEW = 'needs_review';
	const STATE_WITHDRAWN    = 'withdrawn';

	const DELIVERY_IMMEDIATE = 'immediate';
	const DELIVERY_SCRATCH   = 'scratch';
	const MAX_REVEAL_DAYS    = 365;

	const SOURCE_MANUAL = 'manual';

	const MAX_POINTS     = 100000;
	const MAX_MINOR      = 100000000; // 1,000,000.00 in a two-decimal currency.
	const MAX_VALID_DAYS = 3650;
	const MAX_MESSAGE    = 280;
	const MAX_NOTE       = 500;

	/** Allowed internal reasons (the screen supplies the words). */
	public static function reason_codes(): array {
		return array( 'appreciation', 'service_recovery', 'vip', 'occasion', 'other' );
	}

	/** Allowed reasons for taking points back (the screen supplies the words). */
	public static function adjust_reason_codes(): array {
		return array( 'correction', 'duplicate', 'misuse', 'other' );
	}

	/** Kinds that can be typed in. A free service is only ever given from the reward list, and only by the owner. */
	public static function giftable_kinds(): array {
		return array( self::KIND_POINTS, self::KIND_FIXED, self::KIND_PERCENT );
	}

	/** @return array<string,string[]> from-state => allowed to-states */
	private static function transitions(): array {
		return array(
			self::STATE_RESERVED     => array( self::STATE_ALLOCATED, self::STATE_CANCELLED ),
			self::STATE_ALLOCATED    => array( self::STATE_ISSUING, self::STATE_CANCELLED ),
			self::STATE_ISSUING      => array( self::STATE_ISSUED, self::STATE_ALLOCATED, self::STATE_NEEDS_REVIEW ),
			self::STATE_NEEDS_REVIEW => array( self::STATE_ISSUED, self::STATE_ALLOCATED ),
			self::STATE_ISSUED       => array( self::STATE_WITHDRAWN ),
			self::STATE_CANCELLED    => array(),
			self::STATE_WITHDRAWN    => array(),
		);
	}

	/**
	 * Whether an owner may still take a given gift back. Only a delivered, immediate voucher or catalogue
	 * reward qualifies, and only while its voucher record is the stored reference. Points are taken back with
	 * Adjust points and a scratch card is a different record, so neither is withdrawable here. Whether the
	 * voucher is still unused is decided against the voucher itself, at the moment of withdrawal.
	 *
	 * @param array $g A grant row.
	 */
	public static function is_withdrawable( array $g ): bool {
		return self::STATE_ISSUED === (string) ( $g['state'] ?? '' )
			&& self::DELIVERY_IMMEDIATE === (string) ( $g['delivery'] ?? '' )
			&& in_array( (string) ( $g['kind'] ?? '' ), array( self::KIND_FIXED, self::KIND_PERCENT, self::KIND_ADDON ), true )
			&& 1 === preg_match( '/^redemption:[1-9][0-9]*$/', (string) ( $g['child_ref'] ?? '' ) );
	}

	public static function can_transition( string $from, string $to ): bool {
		return in_array( $to, self::transitions()[ $from ] ?? array(), true );
	}

	/**
	 * Why a voucher the customer holds cannot be withdrawn, or an empty string when it can. Any rule's voucher
	 * qualifies while it is ready to use, with three exceptions: one the customer bought with points (taking it
	 * back would keep their points, so it goes through the reward-rejection flow that returns them), a scratch
	 * prize (the card would still show it), and one with no customer account behind it.
	 *
	 * @param array $row A redemption row.
	 */
	public static function voucher_withdraw_block( array $row ): string {
		$key = (string) ( $row['redemption_key'] ?? '' );
		if ( (int) ( $row['wp_user_id'] ?? 0 ) < 1 ) {
			return 'not_withdrawable';
		}
		if ( 'issued' !== (string) ( $row['status'] ?? '' ) ) {
			return 'in_use';
		}
		if ( (int) ( $row['points_cost'] ?? 0 ) > 0 ) {
			return 'paid_with_points';
		}
		if ( 0 === strpos( $key, 'scratch_' ) ) {
			return 'scratch_prize';
		}
		return '';
	}

	/** Only a gift that has not started being delivered may be cancelled. */
	public static function is_cancellable( string $state ): bool {
		return self::can_transition( $state, self::STATE_CANCELLED );
	}

	/**
	 * Check one gift request and build the draft that gets stored.
	 *
	 * $in keys: kind (points|fixed|percent|catalogue), points, amount (decimal text, major units),
	 * percent, max_discount (decimal text), valid_days, reward (a catalogue reward row, when kind is
	 * catalogue), reason_code, reason_note, public_message, origin_booking_id.
	 *
	 * @return array{ok:bool,errors:string[],draft:array}
	 */
	public static function normalize( array $in, int $contact_id, int $decimals, string $currency, int $default_valid_days, int $default_reveal_days = 30 ): array {
		$errors = array();
		$draft  = array(
			'v'                   => 1,
			'source'              => self::SOURCE_MANUAL,
			'contact_id'          => $contact_id,
			'kind'                => '',
			'points'              => 0,
			'value_minor'         => 0,
			'percent'             => '0.00',
			'max_discount_minor'  => 0,
			'variation_id'        => 0,
			'eligible_variations' => array(),
			'excluded_variations' => array(),
			'valid_days'          => 0,
			'label'               => '',
			'catalogue_id'        => '',
			'currency'            => $currency,
			'decimals'            => $decimals,
			'delivery'            => self::DELIVERY_IMMEDIATE,
			'reveal_days'         => 0,
			'notify'              => ! empty( $in['notify'] ),
			'reason_code'         => '',
			'reason_note'         => '',
			'public_message'      => '',
			'origin_booking_id'   => max( 0, (int) ( $in['origin_booking_id'] ?? 0 ) ),
		);
		if ( $contact_id < 1 ) {
			$errors[] = 'no_customer';
		}

		$choice = (string) ( $in['kind'] ?? '' );
		if ( 'catalogue' === $choice ) {
			$reward = isset( $in['reward'] ) && is_array( $in['reward'] ) ? $in['reward'] : array();
			$type   = (string) ( $reward['type'] ?? '' );
			if ( array() === $reward || '' === (string) ( $reward['id'] ?? '' ) ) {
				$errors[] = 'reward_not_found';
			} elseif ( ! in_array( $type, array( self::KIND_FIXED, self::KIND_PERCENT, self::KIND_ADDON ), true ) ) {
				$errors[] = 'reward_type_unsupported';
			} else {
				$draft['kind']                = $type;
				$draft['catalogue_id']        = (string) $reward['id'];
				$draft['label']               = trim( (string) ( $reward['label'] ?? '' ) );
				$draft['valid_days']          = max( 0, min( self::MAX_VALID_DAYS, (int) ( $reward['valid_days'] ?? 0 ) ) );
				$draft['eligible_variations'] = self::ids( $reward['eligible_variations'] ?? array() );
				$draft['excluded_variations'] = self::ids( $reward['excluded_variations'] ?? array() );
				if ( self::KIND_ADDON === $type ) {
					$draft['variation_id'] = max( 0, (int) ( $reward['variation_id'] ?? 0 ) );
					if ( $draft['variation_id'] < 1 ) {
						$errors[] = 'reward_not_found';
					}
				}
				try {
					if ( self::KIND_FIXED === $type ) {
						$draft['value_minor'] = Money::to_minor( (string) ( $reward['value'] ?? '0' ), $decimals );
					} elseif ( self::KIND_PERCENT === $type ) {
						$draft['percent']            = self::percent_text( (string) ( $reward['percent'] ?? '0' ) );
						$draft['max_discount_minor'] = Money::to_minor( (string) ( $reward['max_discount'] ?? '0' ), $decimals );
					}
				} catch ( \InvalidArgumentException $e ) {
					$errors[] = 'amount_invalid';
				}
				if ( '' === $draft['label'] ) {
					$errors[] = 'reward_not_found';
				}
			}
		} elseif ( 'adjust' === $choice ) {
			$draft['kind'] = self::KIND_ADJUST;
			$raw           = trim( (string) ( $in['points'] ?? '' ) );
			if ( ! preg_match( '/^\d+$/', $raw ) ) {
				$errors[] = 'points_invalid';
			} else {
				$draft['points'] = (int) $raw;
			}
		} elseif ( 'points' === $choice ) {
			$draft['kind'] = self::KIND_POINTS;
			$raw           = trim( (string) ( $in['points'] ?? '' ) );
			if ( ! preg_match( '/^\d+$/', $raw ) ) {
				$errors[] = 'points_invalid';
			} else {
				$draft['points'] = (int) $raw;
			}
		} elseif ( 'fixed' === $choice ) {
			$draft['kind']       = self::KIND_FIXED;
			$draft['valid_days'] = self::days( $in['valid_days'] ?? '', $default_valid_days );
			try {
				$draft['value_minor'] = Money::to_minor( trim( (string) ( $in['amount'] ?? '' ) ), $decimals );
			} catch ( \InvalidArgumentException $e ) {
				$errors[] = 'amount_invalid';
			}
		} elseif ( 'percent' === $choice ) {
			$draft['kind']       = self::KIND_PERCENT;
			$draft['valid_days'] = self::days( $in['valid_days'] ?? '', $default_valid_days );
			try {
				$draft['percent']            = self::percent_text( trim( (string) ( $in['percent'] ?? '' ) ) );
				$draft['max_discount_minor'] = Money::to_minor( trim( (string) ( $in['max_discount'] ?? '' ) ), $decimals );
			} catch ( \InvalidArgumentException $e ) {
				$errors[] = 'amount_invalid';
			}
		} else {
			$errors[] = 'kind_invalid';
		}

		// Range checks apply to whichever kind was chosen.
		if ( in_array( $draft['kind'], array( self::KIND_POINTS, self::KIND_ADJUST ), true ) && ( $draft['points'] < 1 || $draft['points'] > self::MAX_POINTS ) ) {
			$errors[] = 'points_range';
		}
		if ( self::KIND_FIXED === $draft['kind'] && ( $draft['value_minor'] < 1 || $draft['value_minor'] > self::MAX_MINOR ) ) {
			$errors[] = 'amount_range';
		}
		if ( self::KIND_PERCENT === $draft['kind'] ) {
			$pct = (float) $draft['percent'];
			if ( $pct <= 0 || $pct > 100 ) {
				$errors[] = 'percent_range';
			}
			if ( $draft['max_discount_minor'] < 1 || $draft['max_discount_minor'] > self::MAX_MINOR ) {
				$errors[] = 'cap_required';
			}
		}
		if ( ! in_array( $draft['kind'], array( self::KIND_POINTS, self::KIND_ADJUST ), true ) && '' === $draft['catalogue_id'] && ( $draft['valid_days'] < 1 || $draft['valid_days'] > self::MAX_VALID_DAYS ) ) {
			$errors[] = 'validity_range';
		}

		// Delivery: given at once, or sent as a scratch card that opens by itself at the deadline.
		if ( 'scratch' === (string) ( $in['delivery'] ?? '' ) && self::KIND_ADJUST !== $draft['kind'] && '' !== $draft['kind'] ) {
			$draft['delivery'] = self::DELIVERY_SCRATCH;
			$raw               = trim( (string) ( $in['reveal_days'] ?? '' ) );
			$days              = '' === $raw ? $default_reveal_days : ( preg_match( '/^\d+$/', $raw ) ? (int) $raw : 0 );
			if ( $days < 1 || $days > self::MAX_REVEAL_DAYS ) {
				$errors[] = 'reveal_range';
			}
			$draft['reveal_days'] = max( 0, min( self::MAX_REVEAL_DAYS, $days ) );
		}
		$adjust  = self::KIND_ADJUST === $draft['kind'];
		$allowed = $adjust ? self::adjust_reason_codes() : self::reason_codes();
		$reason  = (string) ( $in['reason_code'] ?? '' );
		if ( ! in_array( $reason, $allowed, true ) ) {
			$errors[] = 'reason_required';
		}
		$note = self::clean_text( (string) ( $in['reason_note'] ?? '' ), self::MAX_NOTE );
		if ( ( 'other' === $reason || $adjust ) && '' === $note ) {
			$errors[] = 'reason_note_required'; // taking points back always needs a written reason
		}
		if ( $adjust ) {
			$draft['notify'] = false; // an adjustment never sends a message from here
			$in['public_message'] = '';
		}
		$draft['reason_code'] = in_array( $reason, $allowed, true ) ? $reason : '';
		$draft['reason_note'] = $note;

		$msg = self::clean_text( (string) ( $in['public_message'] ?? '' ), self::MAX_MESSAGE + 1 );
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $msg ) > self::MAX_MESSAGE : strlen( $msg ) > self::MAX_MESSAGE ) {
			$errors[] = 'message_too_long';
		}
		$draft['public_message'] = $msg;

		return array( 'ok' => array() === $errors, 'errors' => array_values( array_unique( $errors ) ), 'draft' => $draft );
	}

	/** Collapse whitespace and drop control characters; the screen escapes on output. */
	public static function clean_text( string $text, int $max ): string {
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		$text = trim( (string) preg_replace( '/[ \t]+/', ' ', str_replace( array( "\r\n", "\r" ), "\n", (string) $text ) ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max );
		}
		return substr( $text, 0, $max );
	}

	/** Validity in days: blank means the default. */
	private static function days( $given, int $default ): int {
		$given = trim( (string) $given );
		if ( '' === $given ) {
			return max( 0, min( self::MAX_VALID_DAYS, $default ) );
		}
		return preg_match( '/^\d+$/', $given ) ? min( self::MAX_VALID_DAYS + 1, (int) $given ) : 0;
	}

	/** A percentage as fixed two-decimal text, so 10 and 10.0 are the same gift. */
	private static function percent_text( string $raw ): string {
		if ( ! preg_match( '/^\d+(?:\.\d+)?$/', trim( $raw ) ) ) {
			throw new \InvalidArgumentException( 'Not a percentage' );
		}
		return number_format( round( (float) $raw, 2 ), 2, '.', '' );
	}

	/** @return int[] sorted unique positive ids */
	private static function ids( $values ): array {
		$out = array();
		foreach ( (array) $values as $v ) {
			$n = (int) $v;
			if ( $n > 0 ) {
				$out[ $n ] = $n;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/** Stable text for a draft: same gift, same text, whatever order the keys arrived in. */
	public static function canonical( array $draft ): string {
		return (string) json_encode( self::sorted( $draft ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public static function fingerprint( array $draft ): string {
		return hash( 'sha256', self::canonical( $draft ) );
	}

	private static function sorted( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value );
		}
		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::sorted( $v );
		}
		return $value;
	}

	/** One stored key per business and per confirmation, so a repeat of the same confirmation finds the same gift. */
	public static function grant_key( int $business_id, string $idempotency_key ): string {
		return 'mg_' . substr( hash( 'sha256', $business_id . '|' . $idempotency_key ), 0, 40 );
	}

	/** The key the voucher is stored under. Derived from the grant, so a retry cannot create a second voucher. */
	public static function voucher_key( string $grant_key ): string {
		return 'hvacb_gift_' . $grant_key;
	}

	/**
	 * Customer-facing name of the gift. $money is callable( int minor ): string.
	 */
	public static function label( array $draft, callable $money ): string {
		switch ( $draft['kind'] ) {
			case self::KIND_POINTS:
			case self::KIND_ADJUST:
				return (string) (int) $draft['points'];
			case self::KIND_FIXED:
				return '' !== $draft['label'] ? $draft['label'] : $money( (int) $draft['value_minor'] ) . ' off';
			case self::KIND_ADDON:
				return '' !== $draft['label'] ? $draft['label'] : 'Free service';
			case self::KIND_PERCENT:
				return '' !== $draft['label'] ? $draft['label'] : rtrim( rtrim( (string) $draft['percent'], '0' ), '.' ) . '% off (up to ' . $money( (int) $draft['max_discount_minor'] ) . ')';
		}
		return '';
	}

	/**
	 * The reward definition the existing issuer reads (the same shape as a saved catalogue reward), taken
	 * from the frozen draft. It is never read back from the live catalogue, so editing or archiving the
	 * catalogue reward afterwards cannot change what was promised.
	 */
	public static function frozen_reward( array $draft, string $grant_key, string $label ): array {
		$row = array(
			'id'                  => 'gift_' . substr( $grant_key, 3, 16 ),
			'type'                => $draft['kind'],
			'label'               => $label,
			'description'         => '',
			'cost'                => 0,
			'active'              => true,
			'claimable'           => false,
			'valid_days'          => (int) $draft['valid_days'],
			'eligible_variations' => $draft['eligible_variations'],
			'excluded_variations' => $draft['excluded_variations'],
		);
		if ( self::KIND_FIXED === $draft['kind'] ) {
			$row['value'] = Money::to_decimal( (int) $draft['value_minor'], (int) $draft['decimals'] );
		} elseif ( self::KIND_ADDON === $draft['kind'] ) {
			$row['variation_id'] = (int) $draft['variation_id'];
		} elseif ( self::KIND_PERCENT === $draft['kind'] ) {
			$row['percent']      = (float) $draft['percent'];
			$row['max_discount'] = Money::to_decimal( (int) $draft['max_discount_minor'], (int) $draft['decimals'] );
		}
		return $row;
	}
}
