<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * The guided "get alerts on this phone" set-up for the team (owner, manager, staff,
 * administrator): the prompt, the sheet, the proof alert, and the owner's list of
 * who has set up. Browsers only allow alerts after the person's own tap, so this
 * guides and proves; it never subscribes anyone silently.
 */
final class TeamAlerts {
	const META     = 'hvacb_alerts_prompt'; // 'never' or 'later:<unix time>'
	const LATER    = 7 * DAY_IN_SECONDS;
	const TEST_MAX = 5;                      // proof alerts per person per ten minutes

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_footer', array( __CLASS__, 'footer' ) );
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'sign_in_length' ), 20, 3 );
	}

	/**
	 * Team members stay signed in for 30 days so a tap on an alert opens the booking
	 * instead of a login screen. Everyone else keeps WordPress's normal length.
	 */
	public static function sign_in_length( $length, $user_id = 0, $remember = false ) {
		$user_id = (int) $user_id;
		if ( $user_id > 0 && user_can( $user_id, 'hvacb_manage_bookings' ) ) {
			return max( (int) $length, 30 * DAY_IN_SECONDS );
		}
		return $length;
	}

	/** One of our own team screens, opened by someone who works bookings. */
	public static function is_team_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 0 === strpos( $page, 'hvacb' ) && current_user_can( 'hvacb_manage_bookings' ) && self::is_team_member( get_current_user_id() );
	}

	private static function is_team_member( int $uid ): bool {
		$principal = RecipientAccess::principal_for( $uid );
		return $principal && 'team' === (string) $principal['type'];
	}

	/** ask | later | never. A snooze that has run out counts as ask. */
	public static function prompt_state( int $uid ): string {
		$value = (string) get_user_meta( $uid, self::META, true );
		if ( 'never' === $value ) {
			return 'never';
		}
		if ( 0 === strpos( $value, 'later:' ) && (int) substr( $value, 6 ) > time() ) {
			return 'later';
		}
		return 'ask';
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/push/prompt', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( PushApi::class, 'permitted' ),
			'callback'            => array( __CLASS__, 'set_prompt' ),
		) );
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/push/test', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( PushApi::class, 'permitted' ),
			'callback'            => array( __CLASS__, 'send_test' ),
		) );
	}

	public static function set_prompt( \WP_REST_Request $request ) {
		$uid    = get_current_user_id();
		$choice = sanitize_key( (string) $request->get_param( 'choice' ) );
		if ( 'never' === $choice ) {
			update_user_meta( $uid, self::META, 'never' );
		} elseif ( 'later' === $choice ) {
			update_user_meta( $uid, self::META, 'later:' . ( time() + self::LATER ) );
		} elseif ( 'ask' === $choice ) {
			delete_user_meta( $uid, self::META );
		} else {
			return new \WP_Error( 'hvacb_prompt_invalid', __( 'Invalid choice.', 'hvacb' ), array( 'status' => 400 ) );
		}
		return self::private_response( array( 'state' => self::prompt_state( $uid ) ) );
	}

	/** The proof: a real alert to this person's own registered phones. */
	public static function send_test() {
		if ( ! PushConfiguration::ready() ) {
			return new \WP_Error( 'hvacb_push_unavailable', __( 'Phone alerts are not switched on yet.', 'hvacb' ), array( 'status' => 503 ) );
		}
		$uid       = get_current_user_id();
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal || 'team' !== (string) $principal['type'] ) {
			return new \WP_Error( 'hvacb_push_wrong_audience', __( 'Not available for this account.', 'hvacb' ), array( 'status' => 403 ) );
		}
		$key      = 'hvacb_ptest_' . $uid;
		$attempts = (int) get_transient( $key );
		if ( $attempts >= self::TEST_MAX ) {
			return new \WP_Error( 'hvacb_push_rate_limited', __( 'Too many test alerts. Please try again in a few minutes.', 'hvacb' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $attempts + 1, 10 * MINUTE_IN_SECONDS );

		$devices = PushDevices::active_for( (int) $principal['business_id'], $uid );
		$sent    = 0;
		foreach ( $devices as $device ) {
			$result = PushTransport::send( $device, array(
				'title' => __( 'Alerts are on', 'hvacb' ),
				'body'  => __( 'You will be alerted here when a job needs you.', 'hvacb' ),
				'url'   => admin_url( 'admin.php?page=hvacb-inbox' ),
				'icon'  => HVACB_URL . 'assets/images/pwa-192.png',
				'tag'   => 'test-' . $uid,
			) );
			if ( ! empty( $result['ok'] ) ) {
				$sent++;
			} elseif ( ! empty( $result['expired'] ) ) {
				PushDevices::expire( (int) $device['id'] );
			}
		}
		return self::private_response( array( 'devices' => count( $devices ), 'sent' => $sent ) );
	}

	private static function private_response( array $data ) {
		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	public static function enqueue(): void {
		if ( ! self::is_team_page() ) {
			return;
		}
		$uid  = get_current_user_id();
		$file = HVACB_PATH . 'assets/js/hvacb-team-alerts.js';
		$css  = HVACB_PATH . 'assets/css/team-alerts.css';
		wp_enqueue_style( 'hvacb-team-alerts', \HVACB\Support\Assets::url( 'assets/css/team-alerts.css' ), array(), file_exists( $css ) ? (string) filemtime( $css ) : HVACB_VERSION );
		wp_enqueue_script( 'hvacb-team-alerts', \HVACB\Support\Assets::url( 'assets/js/hvacb-team-alerts.js' ), array( 'hvacb-push-client' ), file_exists( $file ) ? (string) filemtime( $file ) : HVACB_VERSION, true );
		wp_add_inline_script( 'hvacb-team-alerts', 'window.hvacbTeamAlerts=' . wp_json_encode( array(
			'api'       => rest_url( HVACB_REST_NAMESPACE . '/notifications/push/' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'ready'     => PushConfiguration::ready(),
			'prompt'    => self::prompt_state( $uid ),
			'hasDevice' => (bool) PushDevices::list_for( $uid ),
		) ) . ';', 'before' );
	}

	/** The banner and the sheet. Present on every team screen once alerts are switched on. */
	public static function footer(): void {
		if ( ! self::is_team_page() || ! PushConfiguration::ready() ) {
			return;
		}
		?>
		<div class="hvt-banner" data-team-alerts-banner hidden role="region" aria-label="<?php echo esc_attr__( 'Phone alerts', 'hvacb' ); ?>">
			<div class="hvt-banner-text">
				<strong><?php echo esc_html__( 'Get job alerts on this phone', 'hvacb' ); ?></strong>
				<span><?php echo esc_html__( 'Know straight away when a request, payment or cancellation needs you.', 'hvacb' ); ?></span>
			</div>
			<div class="hvt-banner-actions">
				<button type="button" class="button button-primary" data-ta="open"><?php echo esc_html__( 'Set it up', 'hvacb' ); ?></button>
				<button type="button" class="button" data-ta="later"><?php echo esc_html__( 'Not now', 'hvacb' ); ?></button>
			</div>
		</div>
		<dialog class="hvt-sheet" data-team-alerts-sheet aria-labelledby="hvt-title">
			<h2 id="hvt-title"><?php echo esc_html__( 'Get job alerts on this phone', 'hvacb' ); ?></h2>
			<p class="hvt-muted"><?php echo esc_html__( 'You will be alerted when a new request, a payment to check or a cancellation needs you. It takes under a minute.', 'hvacb' ); ?></p>
			<ol class="hvt-steps">
				<li data-step="install">
					<h3><?php echo esc_html__( '1. Add the app to your Home Screen', 'hvacb' ); ?></h3>
					<p data-install-text></p>
					<button type="button" class="button" data-ta="install" hidden><?php echo esc_html__( 'Install the app', 'hvacb' ); ?></button>
				</li>
				<li data-step="allow">
					<h3><?php echo esc_html__( '2. Allow alerts', 'hvacb' ); ?></h3>
					<p data-allow-text></p>
					<button type="button" class="button button-primary" data-ta="allow"><?php echo esc_html__( 'Yes, send me alerts', 'hvacb' ); ?></button>
				</li>
				<li data-step="proof">
					<h3><?php echo esc_html__( '3. Check it works', 'hvacb' ); ?></h3>
					<p data-proof-text><?php echo esc_html__( 'We will send you one alert straight away so you can see it arrive.', 'hvacb' ); ?></p>
				</li>
			</ol>
			<p class="hvt-status" data-team-alerts-message role="status" aria-live="polite"></p>
			<div class="hvt-foot">
				<button type="button" class="button" data-ta="close"><?php echo esc_html__( 'Close', 'hvacb' ); ?></button>
				<button type="button" class="button" data-ta="later"><?php echo esc_html__( 'Not now', 'hvacb' ); ?></button>
				<button type="button" class="button-link" data-ta="never"><?php echo esc_html__( 'No thanks, do not ask again', 'hvacb' ); ?></button>
			</div>
		</dialog>
		<?php
	}

	/**
	 * The owner's view: every person who works bookings, and whether any phone of theirs
	 * is registered for alerts.
	 *
	 * @return array[] each: name, role, phones (int), since (string, '' when none)
	 */
	public static function team_overview(): array {
		global $wpdb;
		$users = get_users( array( 'capability' => 'hvacb_manage_bookings', 'orderby' => 'display_name', 'number' => 200, 'fields' => array( 'ID', 'display_name' ) ) );
		if ( ! $users ) {
			return array();
		}
		$table = $wpdb->prefix . 'hvacb_notification_devices';
		$rows  = $wpdb->get_results( "SELECT recipient_user_id AS uid, COUNT(*) AS phones, MIN(created_at) AS since FROM {$table} WHERE status='active' AND recipient_type='team' GROUP BY recipient_user_id", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by    = array();
		foreach ( $rows as $row ) {
			$by[ (int) $row['uid'] ] = $row;
		}
		$out   = array();
		$names = wp_roles()->get_names();
		foreach ( $users as $user ) {
			$u      = get_userdata( (int) $user->ID );
			$role   = $u && $u->roles ? (string) reset( $u->roles ) : '';
			$out[]  = array(
				'name'   => (string) $user->display_name,
				'role'   => isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role,
				'phones' => (int) ( $by[ (int) $user->ID ]['phones'] ?? 0 ),
				'since'  => (string) ( $by[ (int) $user->ID ]['since'] ?? '' ),
			);
		}
		return $out;
	}
}
