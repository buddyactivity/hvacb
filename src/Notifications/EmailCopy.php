<?php
/**
 * What every customer email says, in one place.
 *
 * Pure. Each method takes the facts a sender already has and returns the subject plus a spec for EmailKit. The
 * copy follows one standard: a plain headline under eight words, two or three short sentences that lead with what
 * the customer needs, the one fact that matters set apart, and one verb-first button. Nothing here invents a price,
 * a time, an offer or a promise; every number and date arrives from the sender already formatted.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class EmailCopy {

	/** @return array brand name, logo, phone, address, website, color */
	public static function brand( array $v ): array {
		if ( isset( $v['brand'] ) && is_array( $v['brand'] ) ) {
			return $v['brand'];
		}
		try {
			if ( class_exists( '\\HVACB\\Marketing\\CampaignBuilder' ) && function_exists( 'get_option' ) ) {
				return (array) \HVACB\Marketing\CampaignBuilder::brand();
			}
		} catch ( \Throwable $e ) {
			// fall through to the plain brand
		}
		return array( 'name' => (string) ( $v['business'] ?? '' ), 'logo' => '', 'phone' => (string) ( $v['phone'] ?? '' ), 'address' => '', 'color' => '' );
	}

	/** One of the business-level links, or ''. Names: call, directions, book, rewards, plans. */
	public static function link( string $name, array $v ): string {
		if ( isset( $v['links'][ $name ] ) ) {
			return (string) $v['links'][ $name ];
		}
		try {
			if ( class_exists( '\\HVACB\\Notifications\\EmailActionLinks' ) && function_exists( 'home_url' ) ) {
				$kit = EmailActionLinks::kit();
				return (string) ( $kit[ $name ]['url'] ?? '' );
			}
		} catch ( \Throwable $e ) {
			// no link rather than a broken one
		}
		return '';
	}

	private static function tel( array $v ): string {
		$d = preg_replace( '/[^0-9+]/', '', (string) ( $v['phone'] ?? '' ) );
		return is_string( $d ) && strlen( preg_replace( '/\D/', '', $d ) ) >= 7 ? 'tel:' . $d : '';
	}

	private static function name( array $v ): string {
		$n = trim( (string) ( $v['name'] ?? '' ) );
		$n = '' !== $n ? (string) preg_split( '/\s+/u', $n )[0] : '';
		return sprintf( __( 'Hello %s,', 'hvacb' ), '' !== $n ? $n : __( 'there', 'hvacb' ) );
	}

	/** Rows with a value, dropping blanks. */
	private static function rows( array $pairs ): array {
		$out = array();
		foreach ( $pairs as $label => $value ) {
			if ( '' !== trim( (string) $value ) ) {
				$out[] = array( (string) $label, (string) $value );
			}
		}
		return $out;
	}

	/** The help row: how to reach the business. */
	private static function help( array $v, string $title ): array {
		if ( '' === trim( (string) ( $v['phone'] ?? '' ) ) ) {
			return array();
		}
		$h = array( 'title' => $title, 'text' => __( 'Call us on', 'hvacb' ), 'phone' => (string) $v['phone'] );
		if ( ! empty( $v['whatsapp'] ) ) {
			$h['whatsapp'] = (string) $v['whatsapp'];
			$h['wa_text']  = __( 'or message us on', 'hvacb' );
		}
		return $h;
	}

	/** Owner's own wording replaces our paragraphs. @param string[] $ours */
	private static function paras( array $ours, array $v ): array {
		$own = class_exists( '\\HVACB\\Notifications\\TransactionalLayout' ) && ! empty( $v['custom'] )
			? TransactionalLayout::custom_lines( (string) $v['custom'], $v ) : array();
		return $own ? $own : array_values( array_filter( $ours, 'strlen' ) );
	}

	private static function button( string $label, string $url ): array {
		return '' !== $url ? array( 'label' => $label, 'url' => $url ) : array();
	}

	/** Secondary outlined buttons: [[label,url]] or nothing. */
	private static function ghost( string $label, string $url ): array {
		return '' !== $url ? array( array( $label, $url ) ) : array();
	}

	/** Directions when the visit is at the business, otherwise a call. */
	private static function visit_button( array $v ): array {
		$map = trim( (string) ( $v['map'] ?? '' ) );
		if ( '' !== $map ) {
			return self::button( __( 'Get directions', 'hvacb' ), $map );
		}
		return self::button( __( 'Call us', 'hvacb' ), self::tel( $v ) );
	}

	/* -------------------------------------------------------------- bookings */

	/** @return array{subject:string,spec:array}|null */
	public static function booking( string $kind, array $v ): ?array {
		$word    = '' !== (string) ( $v['word'] ?? '' ) ? (string) $v['word'] : __( 'booking', 'hvacb' );
		$ref     = (string) ( $v['reference'] ?? '' );
		$eyebrow = strtoupper( sprintf( __( '%s update', 'hvacb' ), $word ) );
		$s       = array( 'eyebrow' => $eyebrow, 'greeting' => self::name( $v ), 'help' => self::help( $v, __( 'Need to change something?', 'hvacb' ) ) );
		$details = self::rows( array( __( 'Reference', 'hvacb' ) => $ref, __( 'Service', 'hvacb' ) => $v['services'] ?? '' ) );
		$visit   = self::rows( array( __( 'Service', 'hvacb' ) => $v['services'] ?? '', __( 'Time slot', 'hvacb' ) => $v['slot'] ?? '', __( 'Where', 'hvacb' ) => $v['where'] ?? '', __( 'With', 'hvacb' ) => $v['staff'] ?? '', __( 'Reference', 'hvacb' ) => $ref ) );
		$money   = static function ( $k ) use ( $v ) { return (string) ( $v[ $k ] ?? '' ); };

		switch ( $kind ) {
			case 'enquiry_received':
				$subject = sprintf( __( 'We have your enquiry (%s)', 'hvacb' ), $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Enquiry received', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'We have your enquiry', 'hvacb' ),
					'paras' => self::paras( array( __( 'Thank you for getting in touch. We will go through the details and come back to you with the final price shortly.', 'hvacb' ) ), $v ),
					'facts' => array( 'title' => __( 'Your enquiry', 'hvacb' ), 'rows' => $details ) );
				$s['help'] = self::help( $v, __( 'Want to add something?', 'hvacb' ) );
				break;
			case 'request_received':
				$base    = trim( wp_strip_all_tags( $word ) );
				$already = 1 === preg_match( '/(?:^|\s)request$/iu', $base );
				$subject = $already ? sprintf( __( 'We received your %1$s (%2$s)', 'hvacb' ), $base, $ref ) : sprintf( __( 'We received your %1$s request (%2$s)', 'hvacb' ), $base, $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Request received', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'We have your request', 'hvacb' ),
					'paras' => self::paras( array( __( 'Thank you. We are checking availability and will confirm shortly. There is nothing you need to do right now.', 'hvacb' ) ), $v ),
					'highlight' => '' !== (string) ( $v['when'] ?? '' ) ? array( 'label' => __( 'Requested time', 'hvacb' ), 'value' => (string) $v['when'] ) : array(),
					'facts' => array( 'title' => __( 'Your request', 'hvacb' ), 'rows' => self::rows( array( __( 'Service', 'hvacb' ) => $v['services'] ?? '', __( 'Reference', 'hvacb' ) => $ref, __( 'Total', 'hvacb' ) => $money( 'total' ) ) ) ) );
				break;
			case 'confirmed':
				$subject = sprintf( __( 'Your %1$s is confirmed (%2$s)', 'hvacb' ), $word, $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Confirmed', 'hvacb' ), 'tone' => 'success' ), 'headline' => sprintf( __( 'Your %s is confirmed', 'hvacb' ), $word ),
					'paras' => self::paras( array( __( 'Thank you. We have you booked in, so please keep the time free. If anything changes, let us know as early as you can.', 'hvacb' ) ), $v ),
					'highlight' => '' !== (string) ( $v['when'] ?? '' ) ? array( 'label' => __( 'Your appointment', 'hvacb' ), 'value' => (string) $v['when'] ) : array(),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => array_merge( $visit, '' !== $money( 'total' ) ? array( array( __( 'Total', 'hvacb' ), $money( 'total' ) ) ) : array() ) ),
					'button' => self::visit_button( $v ), 'ghost' => self::ghost( __( 'Add to calendar', 'hvacb' ), (string) ( $v['calendar'] ?? '' ) ) );
				if ( '' !== (string) ( $v['saved'] ?? '' ) ) {
					$s['notice'] = array( 'tone' => 'success', 'title' => sprintf( __( 'You saved %s with your rewards', 'hvacb' ), $v['saved'] ), 'text' => '' );
				}
				break;
			case 'declined':
				$base    = trim( wp_strip_all_tags( $word ) );
				$subject = 1 === preg_match( '/(?:^|\s)request$/iu', $base ) ? sprintf( __( 'We could not take your %1$s (%2$s)', 'hvacb' ), $base, $ref ) : sprintf( __( 'We could not take your %1$s request (%2$s)', 'hvacb' ), $base, $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Request declined', 'hvacb' ), 'tone' => 'neutral' ), 'headline' => __( 'We could not take this request', 'hvacb' ),
					'paras' => self::paras( array( __( 'Sorry, we are unable to take this request. Please contact us and we will find another time that works for you.', 'hvacb' ) ), $v ),
					'facts' => array( 'title' => __( 'Your request', 'hvacb' ), 'rows' => $details ),
					'button' => self::button( __( 'Book another time', 'hvacb' ), self::link( 'book', $v ) ) );
				$s['help'] = self::help( $v, __( 'Prefer to talk it through?', 'hvacb' ) );
				break;
			case 'rescheduled':
				$subject = sprintf( __( 'Your %1$s was moved (%2$s)', 'hvacb' ), $word, $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Time changed', 'hvacb' ), 'tone' => 'warning' ), 'headline' => __( 'Your appointment time has changed', 'hvacb' ),
					'paras' => self::paras( array( __( 'Your appointment now has a new time. Please check it below and let us know if it does not suit you.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'New time', 'hvacb' ), 'value' => (string) ( $v['when'] ?? '' ) ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $visit ),
					'button' => self::visit_button( $v ), 'ghost' => self::ghost( __( 'Add to calendar', 'hvacb' ), (string) ( $v['calendar'] ?? '' ) ) );
				break;
			case 'cancelled':
				$subject = sprintf( __( 'Your %1$s was cancelled (%2$s)', 'hvacb' ), $word, $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Cancelled', 'hvacb' ), 'tone' => 'neutral' ), 'headline' => sprintf( __( 'Your %s is cancelled', 'hvacb' ), $word ),
					'paras' => self::paras( array( sprintf( __( 'Your %s has been cancelled. If that comes as a surprise, please call us and we will sort it out.', 'hvacb' ), $word ) ), $v ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $details ),
					'button' => self::button( __( 'Book again', 'hvacb' ), self::link( 'book', $v ) ) );
				$s['help'] = self::help( $v, __( 'Was this a mistake?', 'hvacb' ) );
				break;
			case 'reminder_24h':
				$subject = '' !== (string) ( $v['when'] ?? '' ) ? sprintf( __( 'Reminder: your appointment, %s', 'hvacb' ), (string) $v['when'] ) : sprintf( __( 'Reminder: your upcoming %s', 'hvacb' ), $word );
				$s      += array( 'pill' => array( 'label' => __( 'Reminder', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'Your appointment is coming up', 'hvacb' ),
					'paras' => self::paras( array( __( 'A quick reminder about your appointment. Please check the time below and call us if you need to change it.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'Your appointment', 'hvacb' ), 'value' => (string) ( $v['when'] ?? '' ) ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $visit ),
					'button' => self::visit_button( $v ), 'ghost' => self::ghost( __( 'Add to calendar', 'hvacb' ), (string) ( $v['calendar'] ?? '' ) ) );
				break;
			case 'reminder_same_day':
				$subject = '' !== (string) ( $v['when'] ?? '' ) ? sprintf( __( 'See you soon: your appointment, %s', 'hvacb' ), (string) $v['when'] ) : sprintf( __( 'Reminder: your %s is approaching', 'hvacb' ), $word );
				$s      += array( 'pill' => array( 'label' => __( 'Reminder', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'We will see you soon', 'hvacb' ),
					'paras' => self::paras( array( __( 'We are looking forward to your appointment. Please check the time below.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'Your appointment', 'hvacb' ), 'value' => (string) ( $v['when'] ?? '' ) ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $visit ),
					'button' => self::visit_button( $v ), 'ghost' => self::ghost( __( 'Add to calendar', 'hvacb' ), (string) ( $v['calendar'] ?? '' ) ) );
				break;
			case 'completed':
				$subject = sprintf( __( 'Thank you for choosing us (%s)', 'hvacb' ), $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Completed', 'hvacb' ), 'tone' => 'success' ), 'headline' => __( 'Thank you for choosing us', 'hvacb' ),
					'paras' => self::paras( array( __( 'Your visit is complete. We hope everything went well, and we are here if you need anything else.', 'hvacb' ) ), $v ),
					'facts' => array( 'title' => __( 'Your visit', 'hvacb' ), 'rows' => $details ),
					'button' => self::button( __( 'Book another service', 'hvacb' ), self::link( 'book', $v ) ) );
				$s['help'] = array();
				if ( ! empty( $v['sat'] ) && is_array( $v['sat'] ) ) {
					$s['codes'] = self::codes( $v['sat'] );
				}
				break;
			case 'points_earned':
				$subject = sprintf( __( 'You earned %1$s at %2$s', 'hvacb' ), (string) ( $v['points_text'] ?? '' ), (string) ( $v['business'] ?? '' ) );
				$s      += array( 'pill' => array( 'label' => __( 'Points added', 'hvacb' ), 'tone' => 'success' ), 'headline' => sprintf( __( 'You earned %s', 'hvacb' ), (string) ( $v['points_text'] ?? '' ) ),
					'paras' => self::paras( array( sprintf( __( 'Thank you for your visit. We added %s to your rewards account.', 'hvacb' ), (string) ( $v['points_text'] ?? '' ) ) ), $v ),
					'highlight' => array( 'label' => __( 'Your balance', 'hvacb' ), 'value' => (string) ( $v['balance_text'] ?? '' ) ),
					'button' => self::button( __( 'See my rewards', 'hvacb' ), self::link( 'rewards', $v ) ) );
				$s['help'] = array();
				break;
			case 'no_show':
				$subject = sprintf( __( 'We missed you at your appointment (%s)', 'hvacb' ), $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Missed appointment', 'hvacb' ), 'tone' => 'neutral' ), 'headline' => __( 'We missed you', 'hvacb' ),
					'paras' => self::paras( array( sprintf( __( 'We were expecting you for your %s but could not reach you. If something came up, please contact us and we will find another time.', 'hvacb' ), $word ) ), $v ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $details ),
					'button' => self::button( __( 'Book another time', 'hvacb' ), self::link( 'book', $v ) ) );
				$s['help'] = self::help( $v, __( 'Need a hand?', 'hvacb' ) );
				break;
			case 'invoice':
				$no      = '' !== (string) ( $v['invoice_no'] ?? '' ) ? (string) $v['invoice_no'] : $ref;
				$subject = sprintf( __( 'Your invoice %1$s from %2$s', 'hvacb' ), $no, (string) ( $v['business'] ?? '' ) );
				$lines   = array();
				foreach ( (array) ( $v['lines'] ?? array() ) as $l ) {
					$lines[] = array( (string) $l[0], (string) $l[1] );
				}
				$totals = array();
				if ( '' !== (string) ( $v['tax'] ?? '' ) ) {
					$totals[] = array( __( 'Tax', 'hvacb' ), (string) $v['tax'] );
				}
				$totals[] = array( __( 'Total', 'hvacb' ), $money( 'total' ), 1 );
				$totals[] = array( __( 'Paid', 'hvacb' ), $money( 'paid' ) );
				if ( '' !== $money( 'due' ) && ! empty( $v['owes'] ) ) {
					$totals[] = array( __( 'Amount due', 'hvacb' ), $money( 'due' ), 1 );
				}
				$s      += array( 'pill' => array( 'label' => __( 'Invoice', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'Your invoice is ready', 'hvacb' ),
					'paras' => self::paras( array( __( 'Thank you for your business. Your invoice is below.', 'hvacb' ) ), $v ),
					'facts' => array( 'title' => sprintf( __( 'Invoice %s', 'hvacb' ), $no ), 'rows' => self::rows( array( __( 'Reference', 'hvacb' ) => $ref ) ) ),
					'table' => array( 'head' => array( __( 'Item', 'hvacb' ), __( 'Amount', 'hvacb' ) ), 'rows' => $lines, 'totals' => $totals ),
					'button' => self::button( __( 'View invoice', 'hvacb' ), (string) ( $v['invoice_link'] ?? '' ) ) );
				$s['help'] = array();
				break;
			case 'payment_received':
				$subject = sprintf( __( 'We received your payment (%s)', 'hvacb' ), $ref );
				$partial = ! empty( $v['payment_partial'] );
				$s      += array( 'pill' => array( 'label' => $partial ? __( 'Part payment received', 'hvacb' ) : __( 'Payment received', 'hvacb' ), 'tone' => 'success' ), 'headline' => __( 'We received your payment', 'hvacb' ),
					'paras' => self::paras( array( $partial
						? sprintf( __( 'We have recorded payments totaling %1$s. Your remaining balance is %2$s.', 'hvacb' ), $money( 'paid' ), $money( 'due' ) )
						: sprintf( __( 'We received your payment of %s. Thank you.', 'hvacb' ), $money( 'paid' ) ) ), $v ),
					'highlight' => array( 'label' => $partial ? __( 'Remaining balance', 'hvacb' ) : __( 'Amount received', 'hvacb' ), 'value' => $partial ? $money( 'due' ) : $money( 'paid' ) ),
					'facts' => array( 'title' => __( 'Payment', 'hvacb' ), 'rows' => self::rows( array( __( 'Service', 'hvacb' ) => $v['services'] ?? '', __( 'Reference', 'hvacb' ) => $ref, __( 'Total', 'hvacb' ) => $money( 'total' ), __( 'Payments received to date', 'hvacb' ) => $partial ? $money( 'paid' ) : '' ) ) ) );
				$s['help'] = array();
				break;
			case 'payment_due':
				$subject = sprintf( __( 'Payment due for your %1$s (%2$s)', 'hvacb' ), $word, $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Balance due', 'hvacb' ), 'tone' => 'warning' ), 'headline' => __( 'A balance is waiting', 'hvacb' ),
					'paras' => self::paras( array( sprintf( __( 'A balance of %1$s is still to be paid for your %2$s.', 'hvacb' ), $money( 'due' ), $word ), __( 'If you have already paid, thank you, and please ignore this message.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'Amount due', 'hvacb' ), 'value' => $money( 'due' ) ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => self::rows( array( __( 'Service', 'hvacb' ) => $v['services'] ?? '', __( 'Reference', 'hvacb' ) => $ref, __( 'Total', 'hvacb' ) => $money( 'total' ) ) ) ) );
				$s['help'] = self::help( $v, __( 'Questions about this balance?', 'hvacb' ) );
				break;
			case 'payment_failed':
				$subject = sprintf( __( 'Your payment did not go through (%s)', 'hvacb' ), $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Payment failed', 'hvacb' ), 'tone' => 'danger' ), 'headline' => __( 'Your payment did not go through', 'hvacb' ),
					'paras' => self::paras( array( __( 'A payment attempt was unsuccessful, so your payment has not been completed.', 'hvacb' ) ), $v ),
					'notice' => array( 'tone' => 'warning', 'title' => __( 'Before you try again', 'hvacb' ), 'text' => __( 'Please check your payment account first. If you see a pending charge, wait for it to clear or call us.', 'hvacb' ) ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $details ),
					'button' => self::button( __( 'Call us', 'hvacb' ), self::tel( $v ) ) );
				$s['help'] = array();
				break;
			case 'refunded':
				$subject = sprintf( __( 'Your refund for %s is on its way', 'hvacb' ), $ref );
				$s      += array( 'pill' => array( 'label' => __( 'Refund issued', 'hvacb' ), 'tone' => 'success' ), 'headline' => __( 'Your refund is on its way', 'hvacb' ),
					'paras' => self::paras( array( sprintf( __( 'We refunded %s. It can take a few days to show in your account.', 'hvacb' ), $money( 'refunded' ) ) ), $v ),
					'highlight' => array( 'label' => __( 'Refund amount', 'hvacb' ), 'value' => $money( 'refunded' ) ),
					'facts' => array( 'title' => __( 'Details', 'hvacb' ), 'rows' => $details ) );
				$s['help'] = self::help( $v, __( 'Questions about this refund?', 'hvacb' ) );
				break;
			default:
				return null;
		}
		return array( 'subject' => $subject, 'spec' => self::clean( $s ) );
	}

	/** The satisfaction codes card. @param array $sat ok, issue */
	public static function codes( array $sat ): array {
		return array(
			'title' => __( 'How was your visit?', 'hvacb' ),
			'text'  => __( 'If you are asked, tell the technician one of these codes. Please keep them to yourself until then.', 'hvacb' ),
			'rows'  => array( array( __( 'Satisfied', 'hvacb' ), (string) $sat['ok'] ), array( __( 'Not satisfied', 'hvacb' ), (string) $sat['issue'] ) ),
		);
	}

	/* ----------------------------------------------------- rewards and account */

	public static function account( string $kind, array $v ): ?array {
		$points  = (string) ( $v['points_text'] ?? '' );
		$balance = (string) ( $v['balance_text'] ?? '' );
		$s       = array( 'eyebrow' => __( 'REWARDS', 'hvacb' ), 'greeting' => self::name( $v ), 'button' => self::button( __( 'See my rewards', 'hvacb' ), '' !== (string) ( $v['link'] ?? '' ) ? (string) $v['link'] : self::link( 'rewards', $v ) ) );
		if ( 'welcome' === $kind ) {
			$subject = sprintf( __( 'Welcome to %s', 'hvacb' ), (string) ( $v['business'] ?? '' ) );
			$s      += array( 'pill' => array( 'label' => __( 'Welcome', 'hvacb' ), 'tone' => 'success' ), 'headline' => __( 'Welcome, and thank you', 'hvacb' ),
				'paras' => self::paras( array( __( 'Thank you for creating your account. We added a welcome bonus to get you started.', 'hvacb' ) ), $v ),
				'highlight' => array( 'label' => __( 'Welcome bonus', 'hvacb' ), 'value' => $points ),
				'facts' => array( 'title' => __( 'Your rewards', 'hvacb' ), 'rows' => self::rows( array( __( 'Balance', 'hvacb' ) => $balance ) ) ) );
		} elseif ( 'profile_bonus' === $kind ) {
			$subject = __( 'Thanks for completing your profile', 'hvacb' );
			$s      += array( 'pill' => array( 'label' => __( 'Points added', 'hvacb' ), 'tone' => 'success' ), 'headline' => __( 'Thanks for finishing your profile', 'hvacb' ),
				'paras' => self::paras( array( __( 'We added points to your account as a thank you for completing your profile.', 'hvacb' ) ), $v ),
				'highlight' => array( 'label' => __( 'Points added', 'hvacb' ), 'value' => $points ),
				'facts' => array( 'title' => __( 'Your rewards', 'hvacb' ), 'rows' => self::rows( array( __( 'Balance', 'hvacb' ) => $balance ) ) ) );
		} else {
			return null;
		}
		return array( 'subject' => $subject, 'spec' => self::clean( $s ) );
	}

	public static function expiry( string $kind, array $v ): ?array {
		$s = array( 'eyebrow' => __( 'REWARDS', 'hvacb' ), 'greeting' => self::name( $v ), 'button' => self::button( __( 'See my rewards', 'hvacb' ), '' !== (string) ( $v['link'] ?? '' ) ? (string) $v['link'] : self::link( 'rewards', $v ) ) );
		if ( 'points' === $kind ) {
			$subject = __( 'Your rewards points are about to expire', 'hvacb' );
			$s      += array( 'pill' => array( 'label' => __( 'Expiring soon', 'hvacb' ), 'tone' => 'warning' ), 'headline' => __( 'Your points are about to expire', 'hvacb' ),
				'paras' => self::paras( array( __( 'Use them on your next visit to keep them.', 'hvacb' ) ), $v ),
				'highlight' => array( 'label' => __( 'Points that will expire', 'hvacb' ), 'value' => (string) ( $v['points_text'] ?? '' ) ),
				'facts' => array( 'title' => __( 'Expiry', 'hvacb' ), 'rows' => self::rows( array( __( 'Expire on', 'hvacb' ) => $v['date'] ?? '' ) ) ) );
			$s['notice'] = array( 'tone' => 'info', 'title' => '', 'text' => sprintf( __( 'They expire on %s if there is no points activity before then.', 'hvacb' ), (string) ( $v['date'] ?? '' ) ) );
			unset( $s['facts'] );
		} elseif ( 'vouchers' === $kind && ! empty( $v['vouchers'] ) ) {
			$subject = _n( 'Your reward is about to expire', 'Your rewards are about to expire', count( $v['vouchers'] ), 'hvacb' );
			$rows    = array();
			foreach ( $v['vouchers'] as $r ) {
				$rows[] = array( (string) $r['label'], sprintf( __( 'Use by %s', 'hvacb' ), (string) $r['date'] ) );
			}
			$s += array( 'pill' => array( 'label' => __( 'Expiring soon', 'hvacb' ), 'tone' => 'warning' ), 'headline' => count( $v['vouchers'] ) > 1 ? __( 'Your rewards are about to expire', 'hvacb' ) : __( 'Your reward is about to expire', 'hvacb' ),
				'paras' => self::paras( array( __( 'These rewards are ready to use but will expire soon.', 'hvacb' ) ), $v ),
				'facts' => array( 'title' => __( 'Ready to use', 'hvacb' ), 'rows' => $rows ) );
		} else {
			return null;
		}
		return array( 'subject' => $subject, 'spec' => self::clean( $s ) );
	}

	public static function card( array $card, array $v ): array {
		$s = array( 'eyebrow' => __( 'REWARDS', 'hvacb' ), 'greeting' => self::name( $v ), 'pill' => array( 'label' => __( 'A gift for you', 'hvacb' ), 'tone' => 'success' ),
			'headline' => __( 'You have a scratch card waiting', 'hvacb' ),
			'paras' => array( __( 'Open your rewards page to scratch it and see what you have won.', 'hvacb' ) ),
			'highlight' => array( 'label' => __( 'Your gift', 'hvacb' ), 'value' => (string) ( $card['name'] ?? '' ) ),
			'button' => self::button( __( 'Scratch my card', 'hvacb' ), '' !== (string) ( $v['link'] ?? '' ) ? (string) $v['link'] : self::link( 'rewards', $v ) ) );
		if ( '' !== (string) ( $card['expires'] ?? '' ) ) {
			$s['notice'] = array( 'tone' => 'warning', 'title' => '', 'text' => sprintf( __( 'Please open it by %s.', 'hvacb' ), (string) $card['expires'] ) );
		}
		return array( 'subject' => __( 'You have a scratch card waiting', 'hvacb' ), 'spec' => self::clean( $s ) );
	}

	/* ----------------------------------------------------------------- plans */

	public static function plan( string $kind, array $v ): ?array {
		$plan   = (string) ( $v['plan'] ?? '' );
		$ends   = (string) ( $v['ends'] ?? '' );
		$left   = (string) ( $v['left'] ?? '' );
		$due    = (string) ( $v['due'] ?? '' );
		$link   = '' !== (string) ( $v['link'] ?? '' ) ? (string) $v['link'] : self::link( 'book', $v );
		$s      = array( 'eyebrow' => strtoupper( __( 'Service plan', 'hvacb' ) ), 'greeting' => self::name( $v ), 'help' => self::help( $v, __( 'Questions about your plan?', 'hvacb' ) ) );
		$book   = self::button( __( 'Book a visit', 'hvacb' ), $link );
		$plans  = self::rows( array( __( 'Plan', 'hvacb' ) => $plan, __( 'Visits left', 'hvacb' ) => $left, __( 'Valid until', 'hvacb' ) => $ends ) );
		switch ( $kind ) {
			case 'activated':
				$subject = sprintf( __( 'Your %s is active', 'hvacb' ), $plan );
				$s      += array( 'pill' => array( 'label' => __( 'Plan active', 'hvacb' ), 'tone' => 'success' ), 'headline' => __( 'Your plan is active', 'hvacb' ),
					'paras' => self::paras( array( __( 'Thank you. Your plan is ready to use. Mention it when you book and the saving shows before you confirm.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'Included in your plan', 'hvacb' ), 'value' => (string) ( $v['granted'] ?? '' ) ),
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => self::rows( array( __( 'Plan', 'hvacb' ) => $plan, __( 'Valid until', 'hvacb' ) => $ends ) ) ), 'button' => $book );
				break;
			case 'used':
				$subject = sprintf( __( 'Your %s was used', 'hvacb' ), $plan );
				$s      += array( 'pill' => array( 'label' => __( 'Plan used', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'Your plan was used', 'hvacb' ),
					'paras' => self::paras( array( sprintf( __( 'We applied your plan to %1$s %2$s.', 'hvacb' ), '' !== (string) ( $v['word'] ?? '' ) ? (string) $v['word'] : __( 'booking', 'hvacb' ), (string) ( $v['booking'] ?? '' ) ) ), $v ),
					'highlight' => array( 'label' => __( 'Visits left', 'hvacb' ), 'value' => $left ),
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => self::rows( array( __( 'Plan', 'hvacb' ) => $plan, __( 'Booking', 'hvacb' ) => $v['booking'] ?? '', __( 'Valid until', 'hvacb' ) => $ends ) ) ), 'button' => $book );
				break;
			case 'expiring':
				$subject = sprintf( __( 'Your %s ends soon', 'hvacb' ), $plan );
				$s      += array( 'pill' => array( 'label' => __( 'Ending soon', 'hvacb' ), 'tone' => 'warning' ), 'headline' => __( 'Your plan ends soon', 'hvacb' ),
					'paras' => self::paras( array( __( 'Book before it ends so none of your visits go to waste.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'Visits left', 'hvacb' ), 'value' => $left ),
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => $plans ), 'button' => $book );
				break;
			case 'expired':
				$subject = sprintf( __( 'Your %s has ended', 'hvacb' ), $plan );
				$s      += array( 'pill' => array( 'label' => __( 'Plan ended', 'hvacb' ), 'tone' => 'neutral' ), 'headline' => __( 'Your plan has ended', 'hvacb' ),
					'paras' => self::paras( array( __( 'We would be glad to set you up with a new one. Just ask us, or have a look at what is on offer.', 'hvacb' ) ), $v ),
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => self::rows( array( __( 'Plan', 'hvacb' ) => $plan ) ) ),
					'button' => self::button( __( 'View service plans', 'hvacb' ), self::link( 'plans', $v ) ) );
				break;
			case 'visit_due':
				$subject = sprintf( __( 'Time to book your %s visit', 'hvacb' ), $plan );
				$s      += array( 'pill' => array( 'label' => __( 'Visit due', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'Time to book your visit', 'hvacb' ),
					'paras' => self::paras( array( sprintf( __( 'A visit from your plan is due. Please book it by %s.', 'hvacb' ), (string) ( $v['window_end'] ?? '' ) ) ), $v ),
					'highlight' => array( 'label' => __( 'Visit due on', 'hvacb' ), 'value' => $due ),
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => self::rows( array( __( 'Plan', 'hvacb' ) => $plan, __( 'Visits left', 'hvacb' ) => $left, __( 'Book by', 'hvacb' ) => $v['window_end'] ?? '' ) ) ), 'button' => $book );
				break;
			case 'visit_overdue':
				$subject = sprintf( __( 'Your %s visit is overdue', 'hvacb' ), $plan );
				$s      += array( 'pill' => array( 'label' => __( 'Visit overdue', 'hvacb' ), 'tone' => 'warning' ), 'headline' => __( 'Your plan visit is overdue', 'hvacb' ),
					'paras' => self::paras( array( __( 'Your visit has not been booked yet. Book when you can and we will fit you in.', 'hvacb' ) ), $v ),
					'highlight' => array( 'label' => __( 'Was due on', 'hvacb' ), 'value' => $due ),
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => $plans ), 'button' => $book );
				break;
			case 'visit_offer':
				$subject = sprintf( __( 'Pick a time for your %s visit', 'hvacb' ), $plan );
				$slots   = array();
				foreach ( (array) ( $v['slots'] ?? array() ) as $slot ) {
					$slots[] = array( (string) $slot['label'], (string) $slot['url'] );
				}
				$s += array( 'pill' => array( 'label' => __( 'Choose a time', 'hvacb' ), 'tone' => 'info' ), 'headline' => __( 'Pick a time for your visit', 'hvacb' ),
					'paras' => self::paras( array( __( 'A visit from your plan is due. Choose a time that suits you and we will book it.', 'hvacb' ), isset( $v['hold'] ) ? sprintf( __( 'These times are held for you for %s.', 'hvacb' ), (string) $v['hold'] ) : '' ), $v ),
					'highlight' => array( 'label' => __( 'Visit due around', 'hvacb' ), 'value' => $due ),
					'slots' => $slots,
					'facts' => array( 'title' => __( 'Your plan', 'hvacb' ), 'rows' => self::rows( array( __( 'Plan', 'hvacb' ) => $plan, __( 'Visits left', 'hvacb' ) => $left ) ) ),
					'button' => self::button( __( 'Choose another time', 'hvacb' ), '' !== (string) ( $v['link'] ?? '' ) ? (string) $v['link'] : '' ) );
				break;
			default:
				return null;
		}
		return array( 'subject' => $subject, 'spec' => self::clean( $s ) );
	}

	/** Drop empty parts so the layout never prints an empty card. */
	private static function clean( array $s ): array {
		foreach ( array( 'highlight' ) as $k ) {
			if ( isset( $s[ $k ] ) && '' === trim( (string) ( $s[ $k ]['value'] ?? '' ) ) ) {
				unset( $s[ $k ] );
			}
		}
		foreach ( array( 'pill', 'button', 'ghost', 'help', 'notice', 'slots', 'codes', 'highlight' ) as $k ) {
			if ( isset( $s[ $k ] ) && ! $s[ $k ] ) {
				unset( $s[ $k ] );
			}
		}
		if ( isset( $s['facts'] ) && empty( $s['facts']['rows'] ) ) {
			unset( $s['facts'] );
		}
		return $s;
	}
}
