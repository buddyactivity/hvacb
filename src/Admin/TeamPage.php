<?php
namespace HVACB\Admin;

use HVACB\Core\AccessControl;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;
use HVACB\Team\TeamAccess;
use HVACB\Team\TeamRules;
use HVACB\Team\TeamServices;
use HVACB\Team\TeamStore;

defined( 'ABSPATH' ) || exit;

/** HVACB > Team: who takes bookings, their weekly hours, time off, and the login they sign in with. */
final class TeamPage {
	const PAGE  = 'hvacb-team';
	const CAP   = 'hvacb_manage_staff';
	const NONCE = 'hvacb_team';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		foreach ( array( 'save', 'week', 'off_add', 'off_del' ) as $a ) {
			add_action( 'admin_post_hvacb_team_' . $a, array( __CLASS__, $a ) );
		}
		// The checkbox save has its own handler: self_service() is the getter.
		add_action( 'admin_post_hvacb_team_self_service', array( __CLASS__, 'self_service_save' ) );
		add_action( 'admin_post_hvacb_team_benefits', array( __CLASS__, 'benefits_save' ) );
		add_action( 'admin_post_hvacb_team_timing', array( __CLASS__, 'timing_save' ) );
		TeamProfile::register();
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Team', 'hvacb' ), __( 'Team', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Team logins land on their bookings, not on the WordPress dashboard. Only when no other page was asked for. */
	public static function login_redirect( $to, $requested, $user ) {
		if ( $user instanceof \WP_User && ! is_wp_error( $user ) && ! user_can( $user, 'manage_options' ) && user_can( $user, 'hvacb_manage_bookings' ) && ( empty( $requested ) || false !== strpos( (string) $requested, 'wp-admin/' ) && false === strpos( (string) $requested, 'page=' ) ) ) {
			return admin_url( 'admin.php?page=' . DashboardPage::PAGE );
		}
		return $to;
	}

	private static function guard(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
	}

	/** Hours forms: the team manager for anyone, or a team member for themselves when the owner allows it. */
	private static function guard_member( int $member_id ): void {
		$m  = $member_id ? TeamStore::find( $member_id ) : null;
		$ok = $m && TeamAccess::can_edit_hours( current_user_can( self::CAP ), (int) $m['wordpress_user_id'], get_current_user_id(), self::self_service() );
		if ( ! $ok || ! current_user_can( 'hvacb_manage_bookings' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
	}

	public static function self_service(): bool {
		return TeamAccess::enabled( get_option( TeamAccess::OPTION, false ) );
	}

	/** Back to the team screen, or to My hours when the form was posted from there. */
	private static function back( array $args ): void {
		$mine = ! empty( $_POST['mine'] ); // phpcs:ignore WordPress.Security.NonceVerification -- checked by guard_member() before any handler gets here
		$page = $mine ? MyHoursPage::PAGE : self::PAGE;
		if ( $mine ) {
			unset( $args['member'] );
		}
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function self_service_save(): void {
		self::guard();
		update_option( TeamAccess::OPTION, empty( $_POST['allow'] ) ? '0' : '1', false );
		self::back( array( 'saved' => 1 ) );
	}

	/** The owner's choice: who authorizes points, vouchers and plans on team bookings. */
	public static function benefits_save(): void {
		self::guard();
		$mode = sanitize_key( wp_unslash( $_POST['benefits_mode'] ?? '' ) );
		update_option(
			\HVACB\Loyalty\StaffBenefits::OPTION,
			\HVACB\Loyalty\StaffBenefits::TRUSTED_TEAM === $mode ? \HVACB\Loyalty\StaffBenefits::TRUSTED_TEAM : \HVACB\Loyalty\StaffBenefits::CUSTOMER_CODE,
			false
		);
		self::back( array( 'saved' => 1 ) );
	}

	/** Booking timing: how soon an appointment may be booked, and how far back a technician may record a finished visit. */
	public static function timing_save(): void {
		self::guard();
		$av = get_option( \HVACB\Availability\AvailabilityService::OPTION, array() );
		$av = is_array( $av ) ? $av : array();
		$av['min_notice'] = max( 0, min( 10080, absint( wp_unslash( $_POST['min_notice'] ?? 120 ) ) ) );
		$av['buffer_before'] = max( 0, min( 240, absint( wp_unslash( $_POST['buffer_before'] ?? 0 ) ) ) );
		$av['buffer_after']  = max( 0, min( 240, absint( wp_unslash( $_POST['buffer_after'] ?? 0 ) ) ) );
		$av['max_days']      = max( 0, min( 730, absint( wp_unslash( $_POST['max_days'] ?? 60 ) ) ) );
		$av['daily_limit']   = max( 0, min( 50, absint( wp_unslash( $_POST['daily_limit'] ?? 0 ) ) ) );
		update_option( \HVACB\Availability\AvailabilityService::OPTION, $av, false );
		update_option( 'hvacb_backdate_days', max( 0, min( 90, absint( wp_unslash( $_POST['backdate_days'] ?? 7 ) ) ) ), false );
		self::back( array( 'saved' => 1 ) );
	}

	/** Create a login for a new team member in a role the current user may hand out. */
	private static function new_login( string $email, string $role, string $name ) {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'email', __( 'Enter a valid email address for the login.', 'hvacb' ) );
		}
		if ( ! array_key_exists( $role, AccessControl::assignable_roles_for_current_user() ) ) {
			return new \WP_Error( 'role', __( 'You cannot give that role.', 'hvacb' ) );
		}
		if ( email_exists( $email ) || username_exists( $email ) ) {
			return new \WP_Error( 'exists', __( 'A login with that email already exists. Choose it from the list instead.', 'hvacb' ) );
		}
		$uid = wp_insert_user( array( 'user_login' => $email, 'user_email' => $email, 'user_pass' => wp_generate_password( 24 ), 'display_name' => $name, 'role' => $role ) );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}
		wp_new_user_notification( $uid, null, 'user' ); // sends the set-your-password link
		return (int) $uid;
	}

	public static function save(): void {
		self::guard();
		$in      = wp_unslash( $_POST );
		$id      = absint( $in['member'] ?? 0 );
		$name    = sanitize_text_field( $in['name'] ?? '' );
		$status  = TeamRules::status( $in['status'] ?? 'active' );
		$user_id = absint( $in['user_id'] ?? 0 );
		$linked = $user_id ? get_userdata( $user_id ) : null;
		if ( $user_id && ( ! $linked || ! array_intersect( (array) $linked->roles, array_keys( AccessControl::assignable_roles() ) ) ) ) {
			self::back( array( 'error' => rawurlencode( __( 'That login is not a team role.', 'hvacb' ) ) ) );
		}
		if ( ! $user_id && ! empty( $in['new_email'] ) ) {
			$made = self::new_login( (string) $in['new_email'], sanitize_key( $in['new_role'] ?? '' ), $name );
			if ( is_wp_error( $made ) ) {
				self::back( array( 'error' => rawurlencode( $made->get_error_message() ) ) );
			}
			$user_id = $made;
		}
		if ( $id && 'inactive' === $status && TeamStore::upcoming_count( $id ) > 0 && empty( $in['confirm_off'] ) ) {
			self::back( array( 'member' => $id, 'error' => rawurlencode( __( 'This person still has bookings ahead. Move them first, or tick the box to switch them off anyway.', 'hvacb' ) ) ) );
		}
		$saved = TeamStore::save( $id, $name, $status, $user_id );
		if ( is_wp_error( $saved ) ) {
			self::back( array( 'member' => $id, 'error' => rawurlencode( $saved->get_error_message() ) ) );
		}
		self::back( array( 'member' => $saved, 'saved' => 1 ) );
	}

	public static function week(): void {
		self::guard_member( absint( $_POST['member'] ?? 0 ) );
		$in = wp_unslash( $_POST );
		$id = absint( $in['member'] ?? 0 );
		if ( ! TeamStore::find( $id ) ) {
			self::back( array() );
		}
		TeamStore::save_week( $id, TeamRules::week( (array) ( $in['week'] ?? array() ) ) );
		self::back( array( 'member' => $id, 'saved' => 1 ) );
	}

	public static function off_add(): void {
		self::guard_member( absint( $_POST['member'] ?? 0 ) );
		$in  = wp_unslash( $_POST );
		$id  = absint( $in['member'] ?? 0 );
		$row = TeamRules::time_off( array_map( 'sanitize_text_field', (array) ( $in['off'] ?? array() ) ) );
		if ( ! TeamStore::find( $id ) || ! $row ) {
			self::back( array( 'member' => $id, 'error' => rawurlencode( __( 'Choose a date. Extra hours also need a start and an end time.', 'hvacb' ) ) ) );
		}
		TeamStore::add_time_off( $id, $row );
		self::back( array( 'member' => $id, 'saved' => 1 ) );
	}

	public static function off_del(): void {
		self::guard_member( absint( $_POST['member'] ?? 0 ) );
		$in = wp_unslash( $_POST );
		TeamStore::delete_time_off( absint( $in['member'] ?? 0 ), absint( $in['row'] ?? 0 ) );
		self::back( array( 'member' => absint( $in['member'] ?? 0 ), 'saved' => 1 ) );
	}

	private static function open_form( string $action, int $member = 0, bool $mine = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_team_' . esc_attr( $action ) . '">';
		if ( $member ) {
			echo '<input type="hidden" name="member" value="' . (int) $member . '">';
		}
		if ( $mine ) {
			echo '<input type="hidden" name="mine" value="1">';
		}
		wp_nonce_field( self::NONCE );
	}

	/** Logins in a team role that are not yet linked to anyone (plus the one already linked here). */
	private static function free_users( int $keep ): array {
		$linked = array();
		foreach ( TeamStore::all() as $m ) {
			if ( $m['wordpress_user_id'] && (int) $m['wordpress_user_id'] !== $keep ) {
				$linked[] = (int) $m['wordpress_user_id'];
			}
		}
		return get_users( array( 'role__in' => array_keys( AccessControl::assignable_roles() ), 'exclude' => $linked, 'orderby' => 'display_name', 'number' => 200 ) );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Team', 'hvacb' ) . '</h1></div>';
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( ! empty( $_GET['error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) . '</p></div>';
		}
		$mid = absint( $_GET['member'] ?? 0 );
		$m   = $mid ? TeamStore::find( $mid ) : null;
		if ( $m ) {
			self::member( $m );
		} else {
			self::listing();
		}
		echo '</div>';
	}

	private static function listing(): void {
		$rows = TeamStore::all();
		echo '<p class="hvacb-sub">' . esc_html__( 'People who take bookings. Each person sees only their own bookings when they sign in. How bookings reach them is set under Booking rules.', 'hvacb' ) . '</p>';
		echo '<div class="hvacb-card">';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No team members yet. Add the first one below.', 'hvacb' ) . '</p>';
		} else {
			self::team_table( $rows );
		}
		echo '</div>';
		$benefits = \HVACB\Loyalty\StaffBenefits::mode();
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Rewards & plans on team bookings', 'hvacb' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'When your team records a booking for a customer, who authorizes using that customer\'s points, vouchers and service plan?', 'hvacb' ) . '</p>';
		self::open_form( 'benefits' );
		echo '<p><label><input type="radio" name="benefits_mode" value="' . esc_attr( \HVACB\Loyalty\StaffBenefits::CUSTOMER_CODE ) . '"' . checked( $benefits, \HVACB\Loyalty\StaffBenefits::CUSTOMER_CODE, false ) . '> <strong>' . esc_html__( 'Ask the customer to approve', 'hvacb' ) . '</strong></label><br><span class="description">' . esc_html__( 'The customer verifies their email with a one-time code first. Their rewards and plan then appear for the booking, exactly as on their own phone.', 'hvacb' ) . '</span></p>';
		echo '<p><label><input type="radio" name="benefits_mode" value="' . esc_attr( \HVACB\Loyalty\StaffBenefits::TRUSTED_TEAM ) . '"' . checked( $benefits, \HVACB\Loyalty\StaffBenefits::TRUSTED_TEAM, false ) . '> <strong>' . esc_html__( 'Trust my team', 'hvacb' ) . '</strong></label><br><span class="description">' . esc_html__( 'Your team applies a customer\'s points, vouchers and service plan directly. Asking the customer to verify stays optional.', 'hvacb' ) . '</span></p>';
		echo '<p class="description">' . esc_html__( 'Either way, every benefit a team member applies is recorded on the booking.', 'hvacb' ) . '</p>';
		echo '<p><button class="button">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';
		$av = \HVACB\Availability\AvailabilityService::settings();
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Booking timing', 'hvacb' ) . '</h2>';
		self::open_form( 'timing' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="hb-min-notice">' . esc_html__( 'Minimum notice for appointments', 'hvacb' ) . '</label></th><td><input type="number" id="hb-min-notice" name="min_notice" min="0" max="10080" step="5" value="' . (int) $av['min_notice'] . '" class="small-text"> ' . esc_html__( 'minutes', 'hvacb' ) . '<p class="description">' . esc_html__( 'Time slots closer than this are not offered. It gives your team time to prepare or to step away. For example, 120 means nobody can book an appointment that starts within the next 2 hours.', 'hvacb' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hb-buf-before">' . esc_html__( 'Gap between bookings', 'hvacb' ) . '</label></th><td><input type="number" id="hb-buf-before" name="buffer_before" min="0" max="240" step="5" value="' . (int) $av['buffer_before'] . '" class="small-text"> ' . esc_html__( 'minutes before and', 'hvacb' ) . ' <input type="number" id="hb-buf-after" name="buffer_after" min="0" max="240" step="5" value="' . (int) $av['buffer_after'] . '" class="small-text" aria-label="' . esc_attr__( 'Minutes after a booking', 'hvacb' ) . '"> ' . esc_html__( 'minutes after each booking', 'hvacb' ) . '<p class="description">' . esc_html__( 'Keeps a technician free around each job, for travel or a job that runs long. Customers never see this time; it only removes slots that would sit too close to another booking.', 'hvacb' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hb-daily">' . esc_html__( 'Bookings per person per day', 'hvacb' ) . '</label></th><td><input type="number" id="hb-daily" name="daily_limit" min="0" max="50" step="1" value="' . (int) $av['daily_limit'] . '" class="small-text"><p class="description">' . esc_html__( 'The most appointments one team member takes in a day. Leave it at 0 for no limit. A person who has reached it is not offered any more slots that day.', 'hvacb' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hb-max-days">' . esc_html__( 'How far ahead customers can book', 'hvacb' ) . '</label></th><td><input type="number" id="hb-max-days" name="max_days" min="0" max="730" step="1" value="' . (int) $av['max_days'] . '" class="small-text"> ' . esc_html__( 'days', 'hvacb' ) . '<p class="description">' . esc_html__( 'Dates further away than this are not offered. Leave it at 0 for no limit.', 'hvacb' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hb-backdate">' . esc_html__( 'Recording finished visits', 'hvacb' ) . '</label></th><td><input type="number" id="hb-backdate" name="backdate_days" min="0" max="90" step="1" value="' . (int) get_option( 'hvacb_backdate_days', 7 ) . '" class="small-text"> ' . esc_html__( 'days', 'hvacb' ) . '<p class="description">' . esc_html__( 'How far back a team member may record a visit that is already done. Managers and owners can always go further.', 'hvacb' ) . '</p></td></tr>';
		echo '</tbody></table><p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Their own hours', 'hvacb' ) . '</h2>';
		self::open_form( 'self_service' );
		echo '<p><label><input type="checkbox" name="allow" value="1"' . checked( self::self_service(), true, false ) . '> ' . esc_html__( 'Let each team member change their own weekly hours and time off', 'hvacb' ) . '</label></p><p class="description">' . esc_html__( 'They find it under My hours. They cannot change anyone else\'s hours, their own name, login or status.', 'hvacb' ) . '</p><p><button class="button">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Add a team member', 'hvacb' ) . '</h2>';
		self::open_form( 'save' );
		self::identity_fields( null );
		echo '<p><button class="button button-primary">' . esc_html__( 'Add', 'hvacb' ) . '</button> <span class="description">' . esc_html__( 'New people start with Monday to Friday, 09:00 to 18:00 and every service. Change it on the next screen.', 'hvacb' ) . '</span></p></form></div>';
	}

	/** What a login can do in HVACB, worked out from its roles and capabilities. It only READS: nothing here grants or changes access. */
	private static function access( $u ) {
		$out = array( 'roles' => array(), 'bookings' => __( 'No login', 'hvacb' ), 'assign' => '—', 'manage' => '—' );
		if ( ! $u ) { return $out;
		}
		$names = wp_roles()->get_names();
		foreach ( (array) $u->roles as $slug ) { $out['roles'][] = isset( $names[ $slug ] ) ? $names[ $slug ] : $slug;
		}
		$limited = in_array( AccessControl::STAFF_ROLE, (array) $u->roles, true ); // the same rule as Bookings\Scope::staff_id()
		$shared  = AssignmentRules::SHARED === Assignment::mode();
		if ( ! user_can( $u, 'hvacb_manage_bookings' ) ) {
			$out['bookings'] = __( 'No access', 'hvacb' );
			$out['assign']   = __( 'No', 'hvacb' );
		} elseif ( $limited ) {
			$out['bookings'] = $shared ? __( 'Own bookings and the shared queue', 'hvacb' ) : __( 'Own bookings only', 'hvacb' );
			$out['assign']   = $shared ? __( 'Takes from the shared queue', 'hvacb' ) : __( 'No', 'hvacb' );
		} else {
			$out['bookings'] = __( 'All bookings', 'hvacb' );
			$out['assign']   = __( 'Yes', 'hvacb' );
		}
		if ( user_can( $u, 'manage_options' ) ) { $out['manage'] = __( 'Full (administrator)', 'hvacb' );
		} elseif ( user_can( $u, 'hvacb_manage_settings' ) ) { $out['manage'] = __( 'Yes', 'hvacb' );
		} else { $out['manage'] = __( 'No', 'hvacb' );
		}
		return $out;
	}

	/** Is this person working today? From their weekly hours and today's time off or extra hours. */
	private static function today_label( int $id, string $status ): string {
		if ( 'active' !== $status ) { return __( 'Switched off', 'hvacb' );
		}
		$today = current_time( 'Y-m-d' );
		$dow   = (int) current_time( 'w' );
		$week  = TeamStore::week( $id );
		$slots = array();
		$away  = array();
		foreach ( (array) ( $week[ $dow ] ?? array() ) as $s ) {
			if ( ! empty( $s[0] ) && ! empty( $s[1] ) ) { $slots[] = $s[0] . '–' . $s[1];
			}
		}
		foreach ( TeamStore::time_off( $id, $today ) as $o ) {
			if ( $o['on_date'] !== $today ) { continue;
			}
			if ( 'extra' === $o['kind'] ) { $slots[] = substr( (string) $o['start_time'], 0, 5 ) . '–' . substr( (string) $o['end_time'], 0, 5 ) . ' ' . __( '(extra)', 'hvacb' );
			} elseif ( empty( $o['start_time'] ) ) { return __( 'Away today', 'hvacb' );
			} else { $away[] = substr( (string) $o['start_time'], 0, 5 ) . '–' . substr( (string) $o['end_time'], 0, 5 );
			}
		}
		if ( ! $slots ) { return __( 'Not working today', 'hvacb' );
		}
		return implode( ', ', $slots ) . ( $away ? ' · ' . sprintf( __( 'away %s', 'hvacb' ), implode( ', ', $away ) ) : '' );
	}

	/** The team list: one row per person, with role and what that role allows. Display only. */
	private static function team_table( array $rows ): void {
		echo '<table class="widefat striped hvacb-team-table"><thead><tr><th>' . esc_html__( 'Name', 'hvacb' ) . '</th><th>' . esc_html__( 'Role', 'hvacb' ) . '</th><th>' . esc_html__( 'Bookings and status changes', 'hvacb' ) . '</th><th>' . esc_html__( 'Assigns technicians', 'hvacb' ) . '</th><th>' . esc_html__( 'Management access', 'hvacb' ) . '</th><th>' . esc_html__( 'Available today', 'hvacb' ) . '</th><th>' . esc_html__( 'Status', 'hvacb' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$u     = $r['wordpress_user_id'] ? get_userdata( (int) $r['wordpress_user_id'] ) : null;
			$a     = self::access( $u );
			$roles = array_merge( $a['roles'], array( __( 'Technician', 'hvacb' ) ) ); // everyone on this list takes bookings
			$phone = TeamProfile::phone( (int) $r['id'] );
			$sub   = array_filter( array( $phone, TeamServices::summary( (int) $r['id'] ) ), 'strlen' );
			echo '<tr><td class="hvt-name"><strong>' . esc_html( $r['name'] ) . '</strong>' . ( $sub ? '<br><span class="description">' . esc_html( implode( ' · ', $sub ) ) . '</span>' : '' ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Role', 'hvacb' ) . '">' . esc_html( implode( ', ', $roles ) ) . '<br><span class="description">' . ( $u ? esc_html( $u->user_email ) : esc_html__( 'No login', 'hvacb' ) ) . '</span></td>';
			echo '<td data-label="' . esc_attr__( 'Bookings and status changes', 'hvacb' ) . '">' . esc_html( $a['bookings'] ) . '</td><td data-label="' . esc_attr__( 'Assigns technicians', 'hvacb' ) . '">' . esc_html( $a['assign'] ) . '</td><td data-label="' . esc_attr__( 'Management access', 'hvacb' ) . '">' . esc_html( $a['manage'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Available today', 'hvacb' ) . '">' . esc_html( self::today_label( (int) $r['id'], (string) $r['status'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Status', 'hvacb' ) . '">' . ( 'active' === $r['status'] ? esc_html__( 'Active', 'hvacb' ) : esc_html__( 'Switched off', 'hvacb' ) ) . '</td>';
			echo '<td class="hvt-act"><a class="button" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'member' => (int) $r['id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Edit', 'hvacb' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Roles and access are read from each person\'s login, so this list always matches what they can really do. To change a role or permission, use Users or Permissions; nothing on this list changes access.', 'hvacb' ) . '</p>';

	}
	/** Name, login choice (existing or new). */
	private static function identity_fields( ?array $m ): void {
		$uid = $m ? (int) $m['wordpress_user_id'] : 0;
		echo '<p><label><strong>' . esc_html__( 'Name', 'hvacb' ) . '</strong><br><input type="text" name="name" class="regular-text" required value="' . esc_attr( $m['name'] ?? '' ) . '"></label></p>';
		echo '<p><label><strong>' . esc_html__( 'Login', 'hvacb' ) . '</strong><br><select name="user_id"><option value="0">' . esc_html__( 'No login (appears for booking only)', 'hvacb' ) . '</option>';
		foreach ( self::free_users( $uid ) as $u ) {
			echo '<option value="' . (int) $u->ID . '"' . selected( $uid, (int) $u->ID, false ) . '>' . esc_html( $u->display_name . ' (' . $u->user_email . ')' ) . '</option>';
		}
		echo '</select></label></p>';
		if ( ! $uid ) {
			$roles = AccessControl::assignable_roles_for_current_user();
			echo '<p><strong>' . esc_html__( 'Or create a login', 'hvacb' ) . '</strong><br><input type="email" name="new_email" class="regular-text" placeholder="' . esc_attr__( 'Email address', 'hvacb' ) . '"> <select name="new_role">';
			foreach ( $roles as $slug => $label ) {
				echo '<option value="' . esc_attr( $slug ) . '"' . selected( $slug, AccessControl::STAFF_ROLE, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select><br><span class="description">' . esc_html__( 'They get an email to set their password. Staff see only their own bookings; managers see everything.', 'hvacb' ) . '</span></p>';
		}
	}

	private static function member( array $m ): void {
		$id = (int) $m['id'];
		echo '<p><a href="' . esc_url( add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) ) ) . '">&larr; ' . esc_html__( 'All team members', 'hvacb' ) . '</a></p>';
		echo '<div class="hvacb-card"><h2>' . esc_html( $m['name'] ) . '</h2>';
		self::open_form( 'save', $id );
		self::identity_fields( $m );
		echo '<p><label><strong>' . esc_html__( 'Status', 'hvacb' ) . '</strong><br><select name="status"><option value="active"' . selected( $m['status'], 'active', false ) . '>' . esc_html__( 'Active', 'hvacb' ) . '</option><option value="inactive"' . selected( $m['status'], 'inactive', false ) . '>' . esc_html__( 'Switched off', 'hvacb' ) . '</option></select></label></p>';
		$ahead = TeamStore::upcoming_count( $id );
		if ( $ahead ) {
			/* translators: %d: number of bookings */
			echo '<p><label><input type="checkbox" name="confirm_off" value="1"> ' . esc_html( sprintf( _n( 'Switch off even though %d booking is still ahead', 'Switch off even though %d bookings are still ahead', $ahead, 'hvacb' ), $ahead ) ) . '</label></p>';
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';

		TeamProfile::render( $m );
		self::hours_cards( $m, false );
	}

	/** Weekly hours and time off for one member. Used by the Team screen and by My hours. */
	public static function hours_cards( array $m, bool $mine ): void {
		$id = (int) $m['id'];
		$week  = TeamStore::week( $id );
		$names = array( 0 => __( 'Sunday', 'hvacb' ), 1 => __( 'Monday', 'hvacb' ), 2 => __( 'Tuesday', 'hvacb' ), 3 => __( 'Wednesday', 'hvacb' ), 4 => __( 'Thursday', 'hvacb' ), 5 => __( 'Friday', 'hvacb' ), 6 => __( 'Saturday', 'hvacb' ) );
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Weekly hours', 'hvacb' ) . '</h2><p class="description">' . esc_html__( 'Leave a row empty for a day off. Use the second row for a split day, for example a lunch break.', 'hvacb' ) . '</p>';
		self::open_form( 'week', $id, $mine );
		echo '<table class="widefat striped hvacb-narrow"><tbody>';
		foreach ( TeamRules::WEEK_ORDER as $d ) {
			$w = $week[ $d ] ?? array();
			echo '<tr><th class="hvacb-daycol">' . esc_html( $names[ $d ] ) . '</th><td>';
			for ( $i = 0; $i < 2; $i++ ) {
				$s = $w[ $i ][0] ?? '';
				$e = $w[ $i ][1] ?? '';
				echo '<input type="time" name="week[' . (int) $d . '][' . $i . '][start]" value="' . esc_attr( $s ) . '"> &ndash; <input type="time" name="week[' . (int) $d . '][' . $i . '][end]" value="' . esc_attr( $e ) . '"> ';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">' . esc_html__( 'Save hours', 'hvacb' ) . '</button></p></form></div>';

		$off = TeamStore::time_off( $id, current_time( 'Y-m-d' ) );
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Time off and extra hours', 'hvacb' ) . '</h2>';
		if ( $off ) {
			echo '<table class="widefat striped hvacb-wide"><tbody>';
			foreach ( $off as $o ) {
				$label = 'extra' === $o['kind'] ? __( 'Extra hours', 'hvacb' ) : ( $o['start_time'] ? __( 'Away', 'hvacb' ) : __( 'Day off', 'hvacb' ) );
				$span  = $o['start_time'] ? ' ' . substr( $o['start_time'], 0, 5 ) . '&ndash;' . substr( $o['end_time'], 0, 5 ) : '';
				echo '<tr><td>' . esc_html( $o['on_date'] ) . '</td><td>' . esc_html( $label ) . $span . ( $o['note'] ? ' &middot; ' . esc_html( $o['note'] ) : '' ) . '</td><td>';
				self::open_form( 'off_del', $id, $mine );
				echo '<input type="hidden" name="row" value="' . (int) $o['id'] . '"><button class="button-link-delete">' . esc_html__( 'Remove', 'hvacb' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		self::open_form( 'off_add', $id, $mine );
		echo '<p><input type="date" name="off[date]" required> <select name="off[kind]"><option value="off">' . esc_html__( 'Away (leave the times empty for the whole day)', 'hvacb' ) . '</option><option value="extra">' . esc_html__( 'Extra hours (needs times)', 'hvacb' ) . '</option></select> <input type="time" name="off[start]"> &ndash; <input type="time" name="off[end]"> <input type="text" name="off[note]" maxlength="191" placeholder="' . esc_attr__( 'Note (optional)', 'hvacb' ) . '"> <button class="button">' . esc_html__( 'Add', 'hvacb' ) . '</button></p></form></div>';
	}
}
