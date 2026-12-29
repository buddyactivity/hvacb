<?php
/**
 * Challenges: what a signed-in customer sees. Private to them: their own status, and the winners with names
 * partly hidden. A customer who did not win sees an honest, plain result; there is no scratch card, no
 * "try again". Nothing here shows a code, an order, an amount spent by anyone else, or a full name.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

use HVACB\Growth\CustomerDirectory;

defined( 'ABSPATH' ) || exit;

final class ChallengeResults {
	const OPT_OUT = 'hvacb_challenge_hide_name';

	public static function register(): void {
		add_shortcode( 'hvacb_challenge_results', array( __CLASS__, 'shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		$can = static function () { return is_user_logged_in(); };
		register_rest_route( HVACB_REST_NAMESPACE, '/challenges/mine', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_mine' ), 'permission_callback' => $can ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/challenges/name-choice', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_choice' ), 'permission_callback' => $can ) );
	}

	public static function rest_mine() {
		$res = rest_ensure_response( self::for_user( get_current_user_id() ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	/** The customer's own choice, honoured at display time: it applies to every round, past and future. */
	public static function rest_choice( \WP_REST_Request $req ) {
		$show = rest_sanitize_boolean( $req->get_param( 'show' ) );
		update_user_meta( get_current_user_id(), self::OPT_OUT, $show ? '0' : '1' );
		$res = rest_ensure_response( array( 'ok' => true, 'show' => $show ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	public static function shortcode(): string {
		if ( ! ChallengeEngine::enabled() ) {
			return '';
		}
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Sign in to see your challenge results.', 'hvacb' ) . '</p>';
		}
		$d = self::for_user( get_current_user_id() );
		if ( ! $d['rounds'] ) {
			return '';
		}
		nocache_headers();
		$o  = '<section class="hvacb-challenge-results"><h2>' . esc_html__( 'Challenge results', 'hvacb' ) . '</h2>';
		$o .= '<p><label><input type="checkbox" id="hvacb-ch-show"' . checked( $d['show_name'], true, false ) . '> ' . esc_html__( 'Show my partly hidden name in the winners list', 'hvacb' ) . '</label></p>';
		foreach ( $d['rounds'] as $r ) {
			$o .= '<article><h3>' . esc_html( $r['name'] ) . ' <small>' . esc_html( $r['period'] ) . '</small></h3><p>' . esc_html( $r['status'] ) . '</p>';
			if ( $r['next'] ) {
				$o .= '<p>' . esc_html( $r['next'] ) . '</p>';
			}
			if ( $r['winners'] ) {
				$o .= '<p><strong>' . esc_html__( 'Winners', 'hvacb' ) . '</strong></p><ul>';
				foreach ( $r['winners'] as $w ) {
					$o .= '<li>' . esc_html( $w ) . '</li>';
				}
				$o .= '</ul>';
			}
			$o .= '</article>';
		}
		$url = esc_url_raw( rest_url( HVACB_REST_NAMESPACE . '/challenges/name-choice' ) );
		$o  .= '<script>(function(){var c=document.getElementById("hvacb-ch-show");if(!c)return;c.addEventListener("change",function(){fetch(' . wp_json_encode( $url ) . ',{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":' . wp_json_encode( wp_create_nonce( 'wp_rest' ) ) . '},body:JSON.stringify({show:c.checked})});});})();</script></section>';
		return $o;
	}

	/** @return array{show_name:bool,rounds:array[]} */
	public static function for_user( int $user_id ): array {
		$out = array( 'show_name' => '1' !== (string) get_user_meta( $user_id, self::OPT_OUT, true ), 'rounds' => array() );
		if ( ! ChallengeEngine::enabled() ) {
			return $out;
		}
		$contact = (int) ( new CustomerDirectory() )->contact_id_for_user( $user_id );
		if ( $contact < 1 ) {
			return $out;
		}
		$store = new ChallengeStore();
		foreach ( $store->shown_rounds( 6 ) as $r ) {
			$snap  = json_decode( (string) $r['snapshot'], true );
			$final = in_array( $r['state'], array( RoundState::FINALIZED, RoundState::CLOSED ), true );
			$mine  = $store->count_contact_orders( (int) $r['id'], $contact, 'qualified' );
			if ( ! is_array( $snap ) || ( 0 === $mine && ! $final ) ) {
				continue; // nothing of theirs yet, and no results to show
			}
			$entry = $final ? $store->entry_for( (int) $r['id'], $contact ) : null;
			if ( $final && ! $entry ) {
				continue; // they never qualified: nothing is shown to them
			}
			$won   = $final && $entry && 'won' === $entry['result'];
			$alloc = $won ? $store->allocation_for( (int) $r['id'], $contact ) : null;
			if ( ! $final ) {
				/* translators: %d: number of orders */
				$status = sprintf( _n( 'So far %d of your orders counts. Results come after the round closes.', 'So far %d of your orders count. Results come after the round closes.', $mine, 'hvacb' ), $mine );
			} elseif ( $won ) {
				$status = ( $alloc && 'granted' === $alloc['status'] ) ? __( 'You won! Your prize has been added to your account.', 'hvacb' ) : __( 'You won! Your prize is being added to your account.', 'hvacb' );
			} else {
				$status = __( 'Results are out. You qualified, but you were not selected this time. Thank you for taking part.', 'hvacb' );
			}
			$next = '';
			$ch   = $store->challenge( (int) $snap['challenge_id'] );
			if ( $final && $ch && 'active' === $ch['status'] ) {
				$cfg = json_decode( (string) $ch['config'], true );
				$n   = (array) ( $cfg['norm'] ?? array() );
				if ( ! empty( $n['recurrence'] ) && 'once' !== $n['recurrence'] ) {
					$idx = ChallengeSchedule::latest_started( $n['recurrence'], $n['timezone'], $n['anchor'], time(), $n['once_end'], (int) $n['grace_days'] ) + 1;
					$nx  = ChallengeSchedule::round( $n['recurrence'], $n['timezone'], $n['anchor'], max( 1, $idx ), $n['once_end'], (int) $n['grace_days'] );
					/* translators: %s: start date */
					$next = $nx ? sprintf( __( 'The next round starts on %s.', 'hvacb' ), $nx['start_local'] ) : '';
				}
			}
			$out['rounds'][] = array(
				'name' => (string) $snap['name'], 'period' => (string) ( $snap['window']['start_local'] ?? '' ) . ' - ' . (string) ( $snap['window']['end_local'] ?? '' ),
				'status' => $status, 'next' => $next, 'winners' => $final && ! empty( $snap['show_names'] ) ? self::winners( $store, $r ) : array(),
			);
		}
		return $out;
	}

	/** Masked winner names. Anyone who opted out, or has no usable name, shows as "A customer". */
	private static function winners( ChallengeStore $store, array $round ): array {
		$by = array();
		foreach ( $store->allocations_of( (int) $round['id'] ) as $a ) {
			$entry = $store->entry_for( (int) $round['id'], (int) $a['contact_id'] );
			if ( ! $entry ) {
				continue;
			}
			$dir  = new CustomerDirectory();
			$mail = (string) $dir->contact_email( (int) $a['contact_id'] );
			$user = '' !== $mail ? (int) $dir->user_id_for_email( $mail ) : 0;
			$hide = $user > 0 && '1' === (string) get_user_meta( $user, self::OPT_OUT, true );
			$by[ (string) $a['id'] ] = array( 'name' => $hide ? '' : self::contact_name( (int) $a['contact_id'] ), 'ref' => substr( (string) $entry['entry_ref'], 0, 4 ) );
		}
		return array_values( NameMask::display( $by ) );
	}

	private static function contact_name( int $contact_id ): string {
		try {
			$c = \BitApps\Crm\Model\Contact::findOne( array( 'id' => $contact_id ) );
			return $c ? trim( (string) $c->first_name . ' ' . (string) $c->last_name ) : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
