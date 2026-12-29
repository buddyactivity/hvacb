<?php
namespace HVACB\Account;

use HVACB\Marketing\ServiceReturn;
use HVACB\Profiles\ProfileRules;
use HVACB\Profiles\ProfileSettings;
use HVACB\Profiles\ProfileStore;
use HVACB\Booking\BookingRepository;
use HVACB\Core\TerminologyRegistry;
use HVACB\Identity\BookingCustomerLogin;
use HVACB\Storefront\Shell;
use HVACB\Support\Currency;
use HVACB\Support\EmailVerification;
use HVACB\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * "My account": [hvacb_storefront view="account"]. Sign in with an emailed code (no CRM needed),
 * then see bookings, rewards, plans and own details. The page HTML is the same for everyone;
 * personal data arrives from the REST API after sign-in and is never cached.
 */
final class Account {
	const PROOF  = 'hvacb_email_proved';
	const OPTION = 'hvacb_account_page';
	const LIMIT  = 100;

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'hvacb_storefront_body', array( __CLASS__, 'body' ), 99, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 12 );
		add_filter( 'hvacb_storefront_signin_url', array( __CLASS__, 'signin_url' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'after_booking_verify' ), 10, 3 );
	}

	public static function signin_url( $url ) {
		$page = (int) get_option( self::OPTION, 0 );
		return $page && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : $url;
	}

	private static function is_account_page(): bool {
		$post = Shell::owns_request() ? get_queried_object() : null;
		return $post instanceof \WP_Post && (bool) preg_match( '/\[hvacb_storefront[^\]]*view=["\']account["\']/', (string) $post->post_content );
	}

	public static function routes(): void {
		$logged_in = static function () { return is_user_logged_in(); };
		register_rest_route( HVACB_REST_NAMESPACE, '/account', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'data' ), 'permission_callback' => $logged_in ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/account/details', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_details' ), 'permission_callback' => $logged_in ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/account/unit', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_unit' ), 'permission_callback' => $logged_in ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/account/verify', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'verify' ), 'permission_callback' => '__return_true' ) );
	}

	private static function remember( string $email ): void {
		$id = (int) email_exists( $email );
		if ( $id ) {
			update_user_meta( $id, self::PROOF, strtolower( $email ) );
		}
	}

	/** A customer signed in by the booking sheet has already proved the email; do not ask twice. */
	public static function after_booking_verify( $response, $server, $request ) {
		if ( '/' . HVACB_REST_NAMESPACE . '/otp/verify' === $request->get_route() && $response instanceof \WP_REST_Response ) {
			$data = $response->get_data();
			if ( ! empty( $data['verified'] ) && ! empty( $data['signed_in'] ) ) {
				self::remember( sanitize_email( (string) $request->get_param( 'email' ) ) );
			}
		}
		return $response;
	}

	public static function verify( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'otp_verify', 30, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many attempts. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$email  = sanitize_email( (string) $req['email'] );
		$result = EmailVerification::verify( 'booking', $email, (string) $req['code'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$login = BookingCustomerLogin::after_verified( $email );
		if ( empty( $login['signed_in'] ) ) {
			return new \WP_Error( 'account_unavailable', __( 'This email cannot be used for a customer account here. Please use another email or contact us.', 'hvacb' ), array( 'status' => 403 ) );
		}
		self::remember( $email );
		return self::no_store( array( 'signed_in' => true ) );
	}

	private static function no_store( array $data ) {
		$res = rest_ensure_response( $data );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	/** The signed-in, code-proved customer, or null. */
	private static function customer(): ?array {
		$who = BookingCustomerLogin::current();
		if ( ! $who || ! AccountRules::proved( (string) get_user_meta( get_current_user_id(), self::PROOF, true ), (string) $who['email'] ) ) {
			return null;
		}
		return $who;
	}

	/** The email this signed-in customer has proved with a code, or ''. */
	public static function proved_email(): string {
		$who = self::customer();
		return $who ? strtolower( (string) $who['email'] ) : '';
	}

	public static function data() {
		$who = BookingCustomerLogin::current();
		if ( ! $who ) {
			return self::no_store( array( 'state' => 'team' ) );
		}
		if ( ! self::customer() ) {
			return self::no_store( array( 'state' => 'confirm', 'email' => $who['email'] ) );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_bookings';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE business_id = %d AND customer_email = %s ORDER BY id DESC LIMIT %d", (int) get_option( 'hvacb_business_id', 1 ), strtolower( $who['email'] ), self::LIMIT ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// An account created by the emailed code has no name yet: take it from the latest booking.
		if ( '' === $who['name'] && $rows ) {
			$name = trim( (string) $rows[0]['customer_name'] );
			if ( '' !== $name ) {
				self::store_name( $name );
				$who['name'] = $name;
			}
		}
		$items = ( new BookingRepository() )->items_for( array_column( $rows, 'id' ) );
		$split = AccountRules::split( $rows, current_time( 'Y-m-d' ) );
		$out   = array( 'state' => 'ready', 'name' => $who['name'], 'email' => $who['email'] );
		$pay = array();
		$n   = 0;
		foreach ( $split as $group => $entries ) {
			$out[ $group ] = array();
			foreach ( $entries as $entry ) {
				$lines = $items[ (int) $entry['row']['id'] ] ?? array();
				$card  = self::card( $entry, $lines );
				$card['points'] = ++$n <= 25 ? self::points( $entry, $lines ) : array();
				$out[ $group ][] = $card;
				if ( AccountRules::has_payment( $entry['row'] ) ) {
					$b             = $entry['row'];
					list( $word, $tone ) = AccountRules::pay_word( $b );
					$cur           = (string) $b['currency'];
					$link          = (string) apply_filters( 'hvacb_invoice_link', Receipts::url( $b ), $b );
					$pay[]         = array(
						'ref' => $card['ref'], 'when' => $card['when'], 'services' => $card['services'], 'word' => $word, 'tone' => $tone,
						'total' => Currency::show( (int) $b['total_minor'], $cur ), 'paid' => Currency::show( (int) $b['paid_minor'], $cur ),
						'due' => $card['due'], 'invoice' => 0 === strpos( $link, 'https://' ) ? $link : '',
					);
				}
			}
		}
		$out['payments']  = $pay;
		$out['addresses'] = array_map( static function ( $a ) { return array( 'label' => $a['label'], 'line' => $a['line'] ); }, AccountRules::saved_addresses( \HVACB\Identity\VerifiedBookingPrefill::store_addresses( (string) $who['email'] ) ) );
		$out['units'] = self::units( (string) $who['email'] );
		return self::no_store( $out );
	}

	/**
	 * Loyalty on one booking, in customer words: what it earned, what is waiting, what was spent.
	 * Before the service is done there is nothing awarded yet, so the expected points are shown as "about".
	 *
	 * @return array[] label, value, chip, tone
	 */
	private static function points( array $entry, array $lines ): array {
		if ( ! class_exists( '\\HVACB\\Growth\\RewardsService' ) || ! \HVACB\Growth\RewardsService::enabled() ) {
			return array();
		}
		$b    = $entry['row'];
		$rows = array();
		if ( ! empty( $b['is_enquiry'] ) ) {
			return $rows;
		}
		$rep  = \HVACB\Loyalty\BookingLoyaltyReport::for_booking( $b );
		$have = false;
		foreach ( $rep['points_earned'] as $e ) {
			if ( 'muted' === $e['state'] ) {
				continue;
			}
			$have   = true;
			$rows[] = array( 'label' => (string) $e['label'], 'value' => '+' . number_format_i18n( (int) $e['points'] ), 'chip' => (string) $e['chip'], 'tone' => 'good' === $e['state'] ? 'good' : 'warn' );
		}
		foreach ( $rep['vouchers_earned'] as $v ) {
			$rows[] = array( 'label' => (string) $v['label'], 'value' => (string) $v['terms'], 'chip' => (string) $v['chip'], 'tone' => 'good' === $v['state'] ? 'good' : 'warn' );
		}
		if ( ! $have && ! in_array( $entry['status'], array( 'completed', 'cancelled', 'declined', 'missed' ), true ) ) {
			$cfg  = \HVACB\Growth\RewardsService::configuration();
			$vars = array_map( static function ( $l ) { return (int) ( $l['variant_id'] ?? 0 ); }, $lines );
			$plan = \HVACB\Loyalty\BookingLoyalty::sells_plan( $lines ) && ! \HVACB\Growth\RewardsService::plan_purchase_points();
			$est  = AccountRules::expected_points( $b, $cfg, $vars, $plan );
			if ( $est > 0 ) {
				$rows[] = array( 'label' => __( 'Points you will earn', 'hvacb' ), 'value' => '+' . number_format_i18n( $est ), 'chip' => __( 'After the service is completed', 'hvacb' ), 'tone' => 'info' );
			}
		}
		if ( (int) $rep['points_spent'] > 0 ) {
			$rows[] = array( 'label' => __( 'Points used', 'hvacb' ), 'value' => '−' . number_format_i18n( (int) $rep['points_spent'] ), 'chip' => '', 'tone' => 'muted' );
		}
		return $rows;
	}

	/** The customer's saved ACs, vehicles or pets with their next service dates. Private notes stay with the team. */
	private static function units( string $email ): array {
		$type = ProfileSettings::type();
		if ( ! $type ) {
			return array();
		}
		$repo = new BookingRepository();
		$out  = array();
		foreach ( ProfileStore::owned( strtolower( $email ), $type['key'] ) as $p ) {
			$flat    = ProfileRules::flat( $p['values'] );
			$history = ProfileStore::history( (int) $p['id'] );
			$latest  = array(); // product => the most recent visit of this unit
			foreach ( $history as $h ) {
				$latest += array( (int) $h['product_id'] => $h );
			}
			$next  = array();
			$again = array();
			foreach ( $latest as $product => $h ) {
				$again[] = (int) $h['variant_id'];
				$booking = $repo->find( (int) $h['id'] );
				foreach ( $booking ? ServiceReturn::rows( $booking ) : array() as $r ) {
					if ( (int) $r['product_id'] === $product && in_array( $r['state'], array( 'upcoming', 'due', 'overdue' ), true ) ) {
						$next[] = array( 'service' => $r['name'], 'date' => mysql2date( get_option( 'date_format' ), $r['due'] ) );
					}
				}
			}
			$facts = array();
			foreach ( $flat as $key => $value ) {
				if ( isset( $type['fields'][ $key ] ) && empty( $type['fields'][ $key ]['private'] ) ) {
					$facts[] = $type['fields'][ $key ]['label'] . ': ' . ProfileRules::display( $type, $key, $value );
				}
			}
			$cover = array();
			foreach ( ProfileStore::warranties( (int) $p['id'], current_time( 'Y-m-d' ) ) as $w ) {
				$cover[] = array( 'what' => (string) $w['warranty_note'], 'until' => mysql2date( get_option( 'date_format' ), (string) $w['warranty_until'] ) );
			}
			$visits = array();
			foreach ( array_slice( $history, 0, 4 ) as $h ) {
				$title    = get_the_title( (int) $h['product_id'] );
				$visits[] = array( 'date' => mysql2date( get_option( 'date_format' ), (string) ( $h['completed_at'] ?: $h['appointment_date'] ) ), 'service' => (string) $title );
			}
			$out[] = array(
				'visits'   => $visits,
				'warranty' => $cover,
				'id'    => (int) $p['id'],
				'name'  => ProfileRules::name( $type, (string) $p['label'], $flat ),
				'label' => (string) $p['label'],
				'facts' => $facts,
				'last'  => $history ? mysql2date( get_option( 'date_format' ), (string) ( $history[0]['completed_at'] ?: $history[0]['appointment_date'] ) ) : '',
				'next'  => $next,
				'again' => array_values( array_unique( $again ) ),
			);
		}
		return $out;
	}

	/** A customer may name their own unit; everything else is kept by the team. */
	public static function save_unit( \WP_REST_Request $req ) {
		$email = self::proved_email();
		$p     = '' !== $email && RateLimiter::hit( 'account_details', 20, HOUR_IN_SECONDS ) ? ProfileStore::find( absint( $req['id'] ) ) : null;
		if ( ! $p || 0 !== strcasecmp( (string) $p['owner_email'], $email ) ) {
			return new \WP_Error( 'not_allowed', __( 'Please sign in again.', 'hvacb' ), array( 'status' => 403 ) );
		}
		$label = trim( mb_substr( sanitize_text_field( (string) $req['label'] ), 0, 60 ) );
		ProfileStore::update( (int) $p['id'], array( 'label' => $label ) );
		return self::no_store( array( 'label' => $label ) );
	}

	private static function card( array $entry, array $lines ): array {
		$b    = $entry['row'];
		// Walk-in and immediate jobs have no appointment: show the day the work was done.
		$booked = (string) ( $b['appointment_date'] ?? '' );
		$date   = $booked ?: (string) ( $b['performed_on'] ?? '' );
		$when = __( 'Date to be confirmed', 'hvacb' );
		if ( '' !== $date ) {
			// Stored as business-local wall time, so format without shifting it.
			$utc  = new \DateTimeZone( 'UTC' );
			$time = $booked ? (string) ( $b['appointment_start_time'] ?? '' ) : '';
			$ts   = ( new \DateTime( $date . ' ' . ( $time ?: '12:00:00' ), $utc ) )->getTimestamp();
			$when = wp_date( 'D, ' . get_option( 'date_format' ), $ts, $utc ) . ( $time ? ' · ' . wp_date( get_option( 'time_format' ), $ts, $utc ) : '' );
		}
		$services = array();
		$again    = array();
		foreach ( $lines as $line ) {
			$qty        = (int) $line['quantity'];
			$services[] = (string) $line['product_name'] . ( $qty > 1 ? ' × ' . $qty : '' );
			if ( ! empty( $line['variant_id'] ) ) {
				$again[] = (int) $line['variant_id'];
			}
		}
		$due = AccountRules::due( $b );
		return array(
			'ref'      => (string) $b['booking_id'],
			'when'     => $when,
			'services' => $services,
			'status'   => self::status_word( $entry['status'] ),
			'tone'     => $entry['tone'],
			'total'    => ! empty( $b['is_enquiry'] ) ? '' : Currency::show( (int) $b['total_minor'], (string) $b['currency'] ),
			'due'      => $due ? Currency::show( $due, (string) $b['currency'] ) : '',
			'checking' => $due && 'reported' === ( $b['payment_evidence_status'] ?? '' ),
			'again'    => 'completed' === $entry['status'] || 'cancelled' === $entry['status'] ? array_values( array_unique( $again ) ) : array(),
		);
	}

	private static function status_word( string $status ): string {
		$words = array(
			'confirmed'        => __( 'Confirmed', 'hvacb' ),
			'waiting'          => __( 'Waiting for confirmation', 'hvacb' ),
			'enquiry'          => __( 'Price to be confirmed', 'hvacb' ),
			'in_progress'      => __( 'In progress', 'hvacb' ),
			'awaiting_payment' => __( 'Awaiting payment', 'hvacb' ),
			'completed'        => __( 'Completed', 'hvacb' ),
			'cancelled'        => __( 'Cancelled', 'hvacb' ),
			'declined'         => __( 'Declined', 'hvacb' ),
			'missed'           => __( 'Missed', 'hvacb' ),
			'awaiting_update'  => __( 'Awaiting update', 'hvacb' ),
		);
		return $words[ $status ] ?? $words['confirmed'];
	}

	public static function save_details( \WP_REST_Request $req ) {
		if ( ! self::customer() || ! RateLimiter::hit( 'account_details', 20, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'not_allowed', __( 'Please sign in again.', 'hvacb' ), array( 'status' => 403 ) );
		}
		$name = trim( mb_substr( sanitize_text_field( (string) $req['name'] ), 0, 100 ) );
		if ( '' === $name ) {
			return new \WP_Error( 'name_required', __( 'Enter your name.', 'hvacb' ), array( 'status' => 400 ) );
		}
		self::store_name( $name );
		return self::no_store( array( 'name' => $name ) );
	}

	private static function store_name( string $name ): void {
		$parts = explode( ' ', $name, 2 );
		update_user_meta( get_current_user_id(), 'first_name', $parts[0] );
		update_user_meta( get_current_user_id(), 'last_name', $parts[1] ?? '' );
		wp_update_user( array( 'ID' => get_current_user_id(), 'display_name' => $name ) );
	}

	public static function enqueue(): void {
		if ( ! self::is_account_page() ) {
			return;
		}
		$root = dirname( __DIR__, 2 );
		$ver  = static function ( string $f ) use ( $root ) { return HVACB_VERSION . '.' . (int) filemtime( $root . '/' . $f ); };
		wp_enqueue_style( 'hvacb-account', \HVACB\Support\Assets::url( 'assets/css/account.css' ), array( 'hvacb-storefront' ), $ver( 'assets/css/account.css' ) );
		wp_enqueue_script( 'hvacb-account', \HVACB\Support\Assets::url( 'assets/js/account.js' ), array( 'hvacb-storefront' ), $ver( 'assets/js/account.js' ), true );
		wp_localize_script( 'hvacb-account', 'hvacbAccount', array(
			'logout'  => is_user_logged_in() ? html_entity_decode( wp_logout_url( (string) get_permalink() ) ) : '',
			'home'    => Shell::home_url(),
			'rewards' => \HVACB\Storefront\Rewards::enabled(),
			'plans'   => \HVACB\Plans\PlanService::enabled(),
			'i18n'    => array(
				'units'     => ProfileSettings::type() ? ProfileSettings::type()['plural'] : '',
				'lastVisit' => __( 'Last service', 'hvacb' ),
				'history'   => __( 'Service history', 'hvacb' ),
				'payments'  => __( 'Payments', 'hvacb' ),
				'total'     => __( 'Total', 'hvacb' ),
				'paid'      => __( 'Paid', 'hvacb' ),
				'toPay'     => __( 'To pay', 'hvacb' ),
				'invoice'   => __( 'View receipt', 'hvacb' ),
				'addresses' => __( 'Saved addresses', 'hvacb' ),
				'addrNote'  => __( 'These come from your store account and are offered when you book. To use a new address, enter it when you next book.', 'hvacb' ),
				'dueOn'     => __( 'due', 'hvacb' ),
				'validUntil' => __( 'Valid until', 'hvacb' ),
				'activePlans' => __( 'Active plans', 'hvacb' ),
				'visitsOf'  => __( 'of', 'hvacb' ),
				'youCanUse' => __( 'Rewards you can use', 'hvacb' ),
				'pointsAct' => __( 'Points activity', 'hvacb' ),
				'warranty'  => __( 'Warranty', 'hvacb' ),
				'until'     => __( 'until', 'hvacb' ),
				'unitName'  => __( 'Name, e.g. Bedroom', 'hvacb' ),
				'bookings'  => TerminologyRegistry::plural( 'booking' ),
				'rewards'   => __( 'Rewards', 'hvacb' ),
				'plans'     => TerminologyRegistry::plural( 'plan' ),
				'details'   => __( 'My details', 'hvacb' ),
				'upcoming'  => __( 'Upcoming', 'hvacb' ),
				'past'      => __( 'Past', 'hvacb' ),
				'none'      => __( 'Nothing here yet.', 'hvacb' ),
				'bookNow'   => __( 'Book now', 'hvacb' ),
				'again'     => __( 'Book again', 'hvacb' ),
				'againNo'   => __( 'This is no longer available online. Please choose from the home page.', 'hvacb' ),
				'due'       => __( 'To pay', 'hvacb' ),
				'checking'  => __( 'Payment being checked', 'hvacb' ),
				'more'      => __( 'Show more', 'hvacb' ),
				'points'    => __( 'Points', 'hvacb' ),
				'activity'  => __( 'Recent activity', 'hvacb' ),
				'left'      => __( 'left', 'hvacb' ),
				'nextVisit' => __( 'Next visit', 'hvacb' ),
				'name'      => __( 'Name', 'hvacb' ),
				'email'     => __( 'Email', 'hvacb' ),
				'save'      => __( 'Save', 'hvacb' ),
				'saved'     => __( 'Saved.', 'hvacb' ),
				'signOut'   => __( 'Sign out', 'hvacb' ),
				'sent'      => __( 'We sent a 6-digit code to', 'hvacb' ),
				'team'      => __( 'You are signed in as a team member. Sign out to open a customer account.', 'hvacb' ),
				'error'     => __( 'Something went wrong. Please try again.', 'hvacb' ),
			),
		) );
	}

	public static function body( $html, $atts ) {
		if ( ! is_array( $atts ) || 'account' !== sanitize_key( $atts['view'] ?? '' ) ) {
			return $html;
		}
		add_filter( 'hvacb_storefront_current', static function () { return 'account'; }, 99 );
		ob_start();
		?>
		<div class="hvx-home hvx-page hvx-acc" data-hvx-account>
			<header class="hvx-pagehead"><h1 class="hvx-h1" data-acc-title><?php esc_html_e( 'My account', 'hvacb' ); ?></h1></header>
			<section class="hvx-panel hvx-acc-signin" data-acc-signin hidden>
				<form data-acc-email-form>
					<label for="hvx-acc-email"><?php esc_html_e( 'Email you book with', 'hvacb' ); ?></label>
					<input id="hvx-acc-email" type="email" autocomplete="email" required>
					<button type="submit" class="hvx-btn hvx-btn--accent"><?php esc_html_e( 'Email me a code', 'hvacb' ); ?></button>
				</form>
				<form data-acc-code-form hidden>
					<p data-acc-sent></p>
					<label for="hvx-acc-code"><?php esc_html_e( '6-digit code', 'hvacb' ); ?></label>
					<input id="hvx-acc-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
					<button type="submit" class="hvx-btn hvx-btn--accent"><?php esc_html_e( 'Sign in', 'hvacb' ); ?></button>
					<button type="button" class="hvx-acc-link" data-acc-back><?php esc_html_e( 'Use a different email', 'hvacb' ); ?></button>
				</form>
			</section>
			<p class="hvx-acc-msg" data-acc-msg role="status" aria-live="polite"></p>
			<div data-acc-app hidden>
				<div class="hvx-acc-tabs" role="tablist" data-acc-tabs></div>
				<div data-acc-panel role="tabpanel"></div>
			</div>
		</div>
		<div class="hvx-scrim" id="hvx-scrim" hidden></div>
		<?php
		return (string) ob_get_clean();
	}
}
