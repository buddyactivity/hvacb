<?php
namespace HVACB\Admin;

use HVACB\Core\TerminologyRegistry;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\PlanRules;
use HVACB\Plans\PlanService;
use HVACB\Plans\PlanStore;
use HVACB\Plans\VisitRules;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Plans. Three tabs: Plans (the templates the business sells or gives), Customer plans (who holds what,
 * with the owner's exceptions) and Visits due. Hidden until the Plans feature is switched on.
 * The words come from Terminology (Plan / Package / Lesson Pack, Visit / Session / Lesson).
 *
 * Layout: shared patterns live in admin-shell.css (tabs, switch, controls, cards); this screen's own layout is
 * assets/css/plans-admin.css and its behaviour assets/js/plans-admin.js (editor) and plans-lists.js (customer
 * plans). The Customer plans and Visits due tabs are drawn by PlansLists. Every field stays a real input in a
 * real form, so saving works without the scripts.
 */
final class PlansPage {
	const PAGE   = 'hvacb-plans';
	const CAP    = 'hvacb_manage_services';
	const NONCE  = 'hvacb_plans_save';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_hvacb_plan_save', array( __CLASS__, 'save_plan' ) );
		add_action( 'admin_post_hvacb_plan_delete', array( __CLASS__, 'delete_plan' ) );
		add_action( 'admin_post_hvacb_plan_toggle', array( __CLASS__, 'toggle_plan' ) );
		add_action( 'admin_post_hvacb_plan_duplicate', array( __CLASS__, 'duplicate_plan' ) );
		add_action( 'admin_post_hvacb_plans_enable', array( __CLASS__, 'enable' ) );
		add_action( 'admin_post_hvacb_plan_example', array( __CLASS__, 'example_plan' ) );
		add_action( 'admin_post_hvacb_entitlement_action', array( __CLASS__, 'entitlement_action' ) );
		add_action( 'wp_ajax_hvacb_plan_preview', array( __CLASS__, 'ajax_preview' ) );
	}

	public static function add_menu(): void {
		$label = TerminologyRegistry::plural( 'plan' );
		add_submenu_page( Menu::SLUG, $label, $label, self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function asset_version( string $rel ): string {
		$file = HVACB_PATH . $rel;
		return file_exists( $file ) ? (string) filemtime( $file ) : HVACB_VERSION;
	}

	/** The screen's own stylesheet and scripts, only on this page. */
	public static function assets(): void {
		if ( ! isset( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		wp_enqueue_style( 'hvacb-plans-admin', \HVACB\Support\Assets::url( 'assets/css/plans-admin.css' ), array(), self::asset_version( 'assets/css/plans-admin.css' ) );
		wp_enqueue_script( 'hvacb-plans-admin', \HVACB\Support\Assets::url( 'assets/js/plans-admin.js' ), array(), self::asset_version( 'assets/js/plans-admin.js' ), true );
		wp_enqueue_script( 'hvacb-plans-lists', \HVACB\Support\Assets::url( 'assets/js/plans-lists.js' ), array(), self::asset_version( 'assets/js/plans-lists.js' ), true );
		\HVACB\Admin\PlansRedeemCard::enqueue();
		wp_localize_script( 'hvacb-plans-admin', 'hvacbPlans', array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'action' => 'hvacb_plan_preview',
			'nonce'  => wp_create_nonce( self::NONCE ),
			'i18n'   => array(
				'on'          => __( 'On', 'hvacb' ),
				'off'         => __( 'Off', 'hvacb' ),
				'onHelp'      => __( 'Customers can buy this and staff can give it.', 'hvacb' ),
				'offHelp'     => __( 'Nobody can buy it. Customers who already hold it keep it.', 'hvacb' ),
				'unsaved'     => __( 'You have unsaved changes.', 'hvacb' ),
				'remove'      => __( 'Remove', 'hvacb' ),
				'untitled'    => __( 'Untitled', 'hvacb' ),
				'units'       => strtolower( TerminologyRegistry::plural( 'plan_unit' ) ),
				'valid'       => __( 'valid for', 'hvacb' ),
				'months'      => __( 'months', 'hvacb' ),
				'days'        => __( 'days', 'hvacb' ),
				'noEnd'       => __( 'no end date', 'hvacb' ),
				'byHand'      => __( 'Given by hand only', 'hvacb' ),
				'usedAll'     => __( 'Everything we offer', 'hvacb' ),
				'usedSome'    => __( 'Chosen categories and services', 'hvacb' ),
				'ofPrice'     => __( 'of the price', 'hvacb' ),
				'fullPrice'   => __( 'full price', 'hvacb' ),
				'onDemand'    => __( 'Whenever the customer books', 'hvacb' ),
				/* translators: %d: number of months */
				'every'       => __( 'Every %d months, with reminders', 'hvacb' ),
				'atMonths'    => __( 'At months', 'hvacb' ),
				'spread'      => __( 'Spread evenly over the validity', 'hvacb' ),
				/* translators: %s: a date */
				'endsOn'      => __( 'If bought today it ends on %s.', 'hvacb' ),
				'neverEnds'   => __( 'It has no end date.', 'hvacb' ),
				'due'         => __( 'Due', 'hvacb' ),
				'remindFrom'  => __( 'First reminder', 'hvacb' ),
				'overdueAfter' => __( 'overdue after', 'hvacb' ),
				'warnOnEnd'   => __( 'Falls due on the day the plan ends, so the customer has no time to book.', 'hvacb' ),
				'warnWindow'  => __( 'The booking window is cut short by the plan end date.', 'hvacb' ),
				'noDates'     => __( 'No visit dates yet. Check the months, the number of visits and the validity.', 'hvacb' ),
				/* translators: %d: number of visits */
				'dropped'     => __( '%d scheduled visit(s) would fall after the plan ends and will not be scheduled.', 'hvacb' ),
			),
		) );
	}

	private static function guard( $cap = self::CAP ): void {
		if ( ! PlanService::enabled() || ! current_user_can( $cap ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
	}

	/** Switch the feature on (it is off until the owner wants it). */
	public static function enable(): void {
		if ( ! current_user_can( 'hvacb_manage_settings' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$cfg  = \HVACB\Core\BusinessConfiguration::get();
		$caps = $cfg['capabilities'];
		$caps['plans'] = true;
		\HVACB\Core\BusinessConfiguration::save( array( 'industry' => $cfg['industry'], 'capabilities' => $caps, 'terminology' => $cfg['terminology'] ) );
		self::back( array( 'note' => 'enabled' ) );
	}

	private static function back( array $args ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function to_minor( $major ): int {
		return max( 0, (int) round( (float) $major * ( 10 ** Currency::decimals() ) ) );
	}

	private static function scope_from_post( array $in, $key ): array {
		$rows = array();
		foreach ( (array) ( $in[ $key . '_services' ] ?? array() ) as $id ) {
			$rows[] = array( 'ref_type' => 'service', 'ref_id' => absint( $id ) );
		}
		foreach ( (array) ( $in[ $key . '_categories' ] ?? array() ) as $id ) {
			$rows[] = array( 'ref_type' => 'category', 'ref_id' => absint( $id ) );
		}
		if ( ! empty( $in[ $key . '_all' ] ) ) {
			$rows[] = array( 'ref_type' => 'all', 'ref_id' => 0 );
		}
		return $rows;
	}

	public static function save_plan(): void {
		self::guard();
		$in  = wp_unslash( $_POST );
		// The editor sends one choice (everything, or chosen items); chosen items are then ignored when it is everything.
		if ( isset( $in['use_scope'] ) ) {
			$in['use_all'] = 'all' === $in['use_scope'] ? 1 : 0;
			if ( 'all' === $in['use_scope'] ) {
				$in['use_services']   = array();
				$in['use_categories'] = array();
			}
		}
		$in['max_cover_minor'] = self::to_minor( $in['max_cover'] ?? 0 );
		$clean = PlanRules::sanitize( $in );
		if ( ! $clean ) {
			self::back( array( 'note' => 'name_needed' ) );
		}
		$id = PlanStore::save( absint( $in['plan_id'] ?? 0 ), $clean, self::scope_from_post( $in, 'use' ), self::scope_from_post( $in, 'grant' ) );
		// How the plan looks on the storefront: its photo and the "Most Popular" badge.
		if ( \HVACB\Profiles\ProfileSettings::type() && isset( $in['unit_scope'] ) ) {
			\HVACB\Profiles\ProfileSettings::set_plan_scope( (int) $id, 'unit' === $in['unit_scope'] ? 'unit' : 'shared' );
		}
		\HVACB\Plans\PlanGrants::save_display( (int) $id, absint( $in['plan_image_id'] ?? 0 ), ! empty( $in['plan_popular'] ), ! empty( $in['plan_hide_service'] ) );
		self::back( array( 'plan' => $id, 'note' => 'saved' ) );
	}

	public static function delete_plan(): void {
		self::guard();
		$gone = PlanStore::remove( absint( $_POST['plan_id'] ?? 0 ) );
		self::back( array( 'note' => $gone ? 'deleted' : 'switched_off' ) );
	}

	/** Switch one plan on or off from the list. Held plans keep what customers hold. */
	public static function toggle_plan(): void {
		self::guard();
		global $wpdb;
		$id = absint( $_POST['plan_id'] ?? 0 );
		$to = sanitize_key( wp_unslash( $_POST['to'] ?? '' ) );
		if ( $id && PlanStore::find( $id ) ) {
			$wpdb->update( $wpdb->prefix . 'hvacb_plans', array( 'active' => ( 'on' === $to ) ? 1 : 0, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
		}
		self::back( array( 'note' => 'toggled' ) );
	}

	/** A copy of a plan, switched off, with the same services and rules. */
	public static function duplicate_plan(): void {
		self::guard();
		$src = PlanStore::find( absint( $_POST['plan_id'] ?? 0 ) );
		if ( ! $src ) {
			self::back( array() );
		}
		$in           = $src;
		$in['name']   = PlanRules::text( $src['name'] . ' ' . __( '(copy)', 'hvacb' ), 80 );
		$in['active'] = 0;
		unset( $in['slug'] );
		$clean = PlanRules::sanitize( $in );
		$id    = $clean ? PlanStore::save( 0, $clean, PlanStore::scope( $src['id'], 'use' ), PlanStore::scope( $src['id'], 'grant' ) ) : 0;
		self::back( $id ? array( 'plan' => $id, 'note' => 'duplicated' ) : array() );
	}

	/** Starter plans for this kind of business, in its own words. Inactive drafts; names already in use are skipped. */
	public static function example_plan(): void {
		self::guard();
		$words = array( 'plan' => TerminologyRegistry::singular( 'plan' ), 'unit' => TerminologyRegistry::singular( 'plan_unit' ) );
		$have  = array_map( static function ( $p ) { return strtolower( $p['name'] ); }, PlanStore::all() );
		$made  = 0;
		foreach ( \HVACB\Plans\PlanStarters::for_industry( \HVACB\Core\BusinessContext::type(), $words ) as $in ) {
			$clean = PlanRules::sanitize( $in );
			if ( $clean && ! in_array( strtolower( $clean['name'] ), $have, true ) ) {
				PlanStore::save( 0, $clean, array(), array() );
				++$made;
			}
		}
		self::back( array( 'note' => $made ? 'example' : 'example_none' ) );
	}

	public static function entitlement_action(): void {
		self::guard( 'hvacb_manage_payments' );
		$in     = wp_unslash( $_POST );
		$id     = absint( $in['entitlement_id'] ?? 0 );
		$reason = sanitize_text_field( (string) ( $in['reason'] ?? '' ) );
		switch ( sanitize_key( $in['op'] ?? '' ) ) {
			case 'grant':
				$r = PlanService::grant_manual( absint( $in['plan_id'] ?? 0 ), sanitize_email( (string) ( $in['email'] ?? '' ) ), sanitize_text_field( (string) ( $in['name'] ?? '' ) ), (string) ( $in['phone'] ?? '' ), $reason );
				break;
			case 'adjust':
				$r = PlanService::adjust( $id, (int) ( $in['delta'] ?? 0 ), $reason );
				break;
			case 'extend':
				$r = PlanService::extend( $id, sanitize_text_field( (string) ( $in['date'] ?? '' ) ), $reason );
				break;
			case 'override':
				$r = PlanService::override( $id, $reason );
				break;
			case 'withdraw':
				$r = PlanService::withdraw( $id, $reason );
				break;
			default:
				$r = new \WP_Error( 'bad_op', __( 'Unknown action.', 'hvacb' ) );
		}
		if ( is_wp_error( $r ) ) {
			set_transient( 'hvacb_plan_err_' . get_current_user_id(), $r->get_error_message(), 60 );
			self::back( array( 'tab' => 'customers', 'note' => 'error' ) );
		}
		self::back( array( 'tab' => 'customers', 'note' => 'done', 's' => (string) ( $in['q'] ?? '' ) ) );
	}

	// ---------------------------------------------------------------- schedule preview

	private static function pretty( string $ymd ): string {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return $t ? gmdate( 'j M Y', $t ) : $ymd;
	}

	/**
	 * The editor's preview. It cleans the unsaved form exactly as saving would and runs the real schedule
	 * engine (VisitRules::schedule) for a plan started today, so the preview cannot disagree with the visits
	 * customers get. Nothing is written.
	 */
	public static function ajax_preview(): void {
		if ( ! PlanService::enabled() || ! current_user_can( self::CAP ) || ! check_ajax_referer( self::NONCE, '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$in = wp_unslash( $_POST );
		if ( '' === trim( (string) ( $in['name'] ?? '' ) ) ) {
			$in['name'] = 'Plan';
		}
		$clean = PlanRules::sanitize( $in );
		if ( ! $clean ) {
			wp_send_json_error( array( 'message' => 'invalid' ), 400 );
		}
		$today   = PlanService::today();
		$exp     = PlanRules::expiry( $today, $clean['validity_mode'], $clean['validity_value'] );
		$v       = $clean['visits'];
		$rows    = array();
		$planned = 0;
		if ( VisitRules::is_scheduled( $v ) ) {
			$planned = (int) $v['count'] > 0 ? min( (int) $v['count'], (int) $clean['quantity'] ) : (int) $clean['quantity'];
			if ( 'offsets' === $v['type'] ) {
				// Only as many visits as there are months in the list.
				$planned = min( $planned, count( $v['offsets'] ) );
			}
			foreach ( VisitRules::schedule( $v, $today, $exp, $clean['quantity'] ) as $s ) {
				$due  = $s['due_on'];
				$warn = '';
				if ( $exp && $due === $exp ) {
					$warn = 'on_end';
				} elseif ( $exp && gmdate( 'Y-m-d', strtotime( $due . ' +' . (int) $v['window_days'] . ' days' ) ) > $exp ) {
					$warn = 'window';
				}
				$rows[] = array(
					'seq'     => (int) $s['seq'],
					'due'     => self::pretty( $due ),
					'remind'  => self::pretty( gmdate( 'Y-m-d', strtotime( $due . ' -' . (int) $v['lead_days'] . ' days' ) ) ),
					'overdue' => self::pretty( $s['window_ends_on'] ),
					'warn'    => $warn,
				);
			}
		}
		wp_send_json_success( array(
			'ends'      => $exp ? self::pretty( $exp ) : '',
			'scheduled' => VisitRules::is_scheduled( $v ),
			'rows'      => $rows,
			'dropped'   => max( 0, $planned - count( $rows ) ),
		) );
	}

	// ---------------------------------------------------------------- views

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( ! PlanService::enabled() ) {
			self::intro();
			return;
		}
		$tab     = sanitize_key( $_GET['tab'] ?? '' );
		$tab     = in_array( $tab, array( 'customers', 'visits' ), true ) ? $tab : 'plans';
		$label   = TerminologyRegistry::plural( 'plan' );
		$word    = TerminologyRegistry::singular( 'plan' );
		$edit_id = absint( $_GET['plan'] ?? 0 );
		$plan    = ( 'plans' === $tab && $edit_id ) ? PlanStore::find( $edit_id ) : null;
		$new     = 'plans' === $tab && ! $plan && isset( $_GET['new'] );
		$editing = (bool) ( $plan || $new );
		$base    = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );

		echo '<div class="wrap hvacb-admin hvacb-plans hvacb-form">';
		if ( $editing ) {
			$title = $plan ? $plan['name'] : '';
			echo '<nav class="hvacb-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'hvacb' ) . '"><a href="' . esc_url( $base ) . '">' . esc_html( $label ) . '</a> <span aria-hidden="true">/</span> <span id="hvacb-crumb-name">' . esc_html( '' !== $title ? $title : __( 'New', 'hvacb' ) ) . '</span></nav>';
			echo '<div class="hvacb-title-row"><h1>' . esc_html( $plan ? sprintf( /* translators: %s: plan word */ __( 'Edit %s', 'hvacb' ), strtolower( $word ) ) : sprintf( /* translators: %s: plan word */ __( 'Add %s', 'hvacb' ), strtolower( $word ) ) ) . '</h1>';
			$on = $plan ? ! empty( $plan['active'] ) : true;
			echo '<span id="hvacb-status-pill" class="hvacb-badge ' . ( $on ? 'hvacb-badge--success' : 'hvacb-badge--muted' ) . '">' . esc_html( $on ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ) ) . '</span></div>';
		} else {
			$subs = array(
				'plans'     => sprintf( /* translators: %s: the word for a plan */ __( 'A %s is a balance a customer spends on bookings until a date. Sell it as a normal service, or give it by hand.', 'hvacb' ), strtolower( $word ) ),
				'customers' => __( 'Everyone who holds a plan, what is left and when it ends. Open a row to see its history or make an exception.', 'hvacb' ),
				'visits'    => __( 'Scheduled visits that still need a booking, with the most urgent first.', 'hvacb' ),
			);
			echo '<div class="hvacb-head-row"><div><h1>' . esc_html( $label ) . '</h1><p class="hvacb-sub">' . esc_html( $subs[ $tab ] ) . '</p></div>';
			if ( 'plans' === $tab ) {
				echo '<div class="hvacb-head-actions">';
				self::open_form( 'hvacb_plan_example' );
				echo '<button class="button">' . esc_html__( 'Add starter plans for my business', 'hvacb' ) . '</button></form>';
				echo '<a class="button button-primary" href="' . esc_url( add_query_arg( 'new', 1, $base ) ) . '">' . esc_html( sprintf( /* translators: %s: plan word */ __( 'Add %s', 'hvacb' ), strtolower( $word ) ) ) . '</a></div>';
			}
			echo '</div>';
		}
		self::tabs( $tab, $label );
		self::notice();
		if ( 'customers' === $tab ) {
			PlansLists::customers();
		} elseif ( 'visits' === $tab ) {
			PlansLists::visits();
		} elseif ( $editing ) {
			self::builder( $plan ?: PlanRules::defaults() + array( 'id' => 0 ) );
		} else {
			self::tab_plans();
		}
		echo '</div>';
	}

	private static function tabs( string $tab, string $label ): void {
		$items = array( 'plans' => $label, 'customers' => __( 'Customer plans', 'hvacb' ), 'visits' => __( 'Visits due', 'hvacb' ) );
		$due   = 0;
		$late  = false;
		try {
			$limit = ( new \DateTimeImmutable( PlanService::today() ) )->modify( '+14 days' )->format( 'Y-m-d' );
			foreach ( \HVACB\Plans\VisitStore::open( 300, $limit ) as $s ) {
				if ( in_array( $s['status'], array( 'due', 'missed' ), true ) ) {
					++$due;
					$late = $late || 'missed' === $s['status'];
				}
			}
		} catch ( \Throwable $e ) {
			$due = 0;
		}
		echo '<nav class="hvacb-tabs" aria-label="' . esc_attr__( 'Plans sections', 'hvacb' ) . '">';
		foreach ( $items as $k => $l ) {
			$badge = ( 'visits' === $k && $due > 0 ) ? '<span class="count">' . (int) $due . '</span>' : '';
			printf(
				'<a class="hvacb-tab%s%s" href="%s"%s>%s%s</a>',
				$k === $tab ? ' is-active' : '',
				( 'visits' === $k && $late ) ? ' is-alert' : '',
				esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => $k ), admin_url( 'admin.php' ) ) ),
				$k === $tab ? ' aria-current="page"' : '',
				esc_html( $l ),
				$badge // phpcs:ignore WordPress.Security.EscapeOutput -- built above from an int
			);
		}
		echo '</nav>';
	}

	private static function intro(): void {
		$label = TerminologyRegistry::plural( 'plan' );
		$word  = TerminologyRegistry::singular( 'plan' );
		echo '<div class="wrap hvacb-admin hvacb-plans"><div class="hvacb-page-head"><h1>' . esc_html( $label ) . '</h1></div><div class="hvacb-card"><p>' . esc_html( sprintf( /* translators: %s: plan word */ __( 'A %s is a balance of visits, sessions or lessons a customer buys once and spends on later bookings until a date. For example: a five-session pack, or two on-demand visits after an installation.', 'hvacb' ), strtolower( $word ) ) ) . '</p><p>' . esc_html__( 'It is switched off until you need it. Nothing changes for customers until you add a plan and switch it on.', 'hvacb' ) . '</p>';
		if ( current_user_can( 'hvacb_manage_settings' ) ) {
			self::open_form( 'hvacb_plans_enable' );
			echo '<p><button class="button button-primary">' . esc_html( sprintf( /* translators: %s: plural plan word */ __( 'Turn on %s', 'hvacb' ), strtolower( $label ) ) ) . '</button></p></form>';
		}
		echo '</div></div>';
	}

	private static function notice(): void {
		$k   = sanitize_key( $_GET['note'] ?? '' );
		$map = array(
			'saved'        => array( 'success', __( 'Saved.', 'hvacb' ) ),
			'toggled'      => array( 'success', __( 'Updated.', 'hvacb' ) ),
			'duplicated'   => array( 'success', __( 'Copied. The copy is switched off until you switch it on.', 'hvacb' ) ),
			'enabled'      => array( 'success', __( 'Turned on. Add your first plan below.', 'hvacb' ) ),
			'deleted'      => array( 'success', __( 'Deleted.', 'hvacb' ) ),
			'switched_off' => array( 'warning', __( 'Customers already hold this, so it was switched off instead of deleted. What they hold is unchanged.', 'hvacb' ) ),
			'example'      => array( 'success', __( 'Starter plans were created and are switched off. Edit each one, choose what sells it, and switch it on when ready.', 'hvacb' ) ),
			'example_none' => array( 'info', __( 'The starter plans already exist.', 'hvacb' ) ),
			'name_needed'  => array( 'error', __( 'Give the plan a name.', 'hvacb' ) ),
			'done'         => array( 'success', __( 'Done. The change is in the history.', 'hvacb' ) ),
		);
		if ( 'error' === $k ) {
			$msg = (string) get_transient( 'hvacb_plan_err_' . get_current_user_id() );
			delete_transient( 'hvacb_plan_err_' . get_current_user_id() );
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $msg ?: __( 'That did not work.', 'hvacb' ) ) );
		} elseif ( isset( $map[ $k ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $map[ $k ][0] ), esc_html( $map[ $k ][1] ) );
		}
	}

	private static function open_form( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( self::NONCE );
	}

	/** A one-button form for a row action: no duplicate element ids, one nonce. */
	private static function mini_form( string $action, int $plan_id, array $extra = array() ): string {
		$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '"><input type="hidden" name="plan_id" value="' . (int) $plan_id . '">';
		foreach ( $extra as $k => $v ) {
			$out .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $out;
	}

	private static function products(): array {
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'fluent-products', 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$out[ (int) $p->ID ] = get_the_title( $p );
		}
		return $out;
	}

	private static function categories(): array {
		$terms = get_terms( array( 'taxonomy' => PlanService::TAXONOMY, 'hide_empty' => false ) );
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $t ) {
			$out[ (int) $t->term_id ] = $t->name;
		}
		return $out;
	}

	/** Two short lines for the list: how visits are used, and when they fall due. */
	private static function visits_summary( array $v ): array {
		$mode = (string) ( $v['mode'] ?? 'on_demand' );
		if ( 'on_demand' === $mode ) {
			return array( __( 'Whenever the customer books', 'hvacb' ), '' );
		}
		$type = (string) ( $v['type'] ?? 'every' );
		if ( 'offsets' === $type ) {
			$when = __( 'At months', 'hvacb' ) . ' ' . implode( ', ', array_map( 'intval', (array) ( $v['offsets'] ?? array() ) ) );
		} elseif ( 'spread' === $type ) {
			$when = __( 'Spread evenly', 'hvacb' );
		} else {
			$n    = max( 1, (int) ( $v['every_months'] ?? 1 ) );
			/* translators: %d: number of months */
			$when = sprintf( _n( 'Every %d month', 'Every %d months', $n, 'hvacb' ), $n );
		}
		$how = 'suggest' === $mode ? __( 'times suggested', 'hvacb' ) : __( 'reminders', 'hvacb' );
		return array( __( 'On a schedule', 'hvacb' ), $when . ' · ' . $how );
	}

	private static function tab_plans(): void {
		$word   = TerminologyRegistry::singular( 'plan' );
		$all    = PlanStore::all();
		$base   = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$status = sanitize_key( $_GET['status'] ?? '' );
		$plans  = array_values( array_filter( $all, static function ( $p ) use ( $search, $status ) {
			if ( '' !== $search && false === stripos( $p['name'], $search ) ) {
				return false;
			}
			if ( 'on' === $status && empty( $p['active'] ) ) {
				return false;
			}
			return ! ( 'off' === $status && ! empty( $p['active'] ) );
		} ) );

		if ( ! $all ) {
			echo '<div class="hvacb-card hvacb-empty-card"><h2>' . esc_html( sprintf( /* translators: %s: plural plan word */ __( 'No %s yet', 'hvacb' ), strtolower( TerminologyRegistry::plural( 'plan' ) ) ) ) . '</h2><p>' . esc_html__( 'Start with plans written for your kind of business. They are created switched off, so nothing reaches customers until you choose.', 'hvacb' ) . '</p><div class="hvacb-head-actions">';
			self::open_form( 'hvacb_plan_example' );
			echo '<button class="button button-primary">' . esc_html__( 'Add starter plans for my business', 'hvacb' ) . '</button></form>';
			echo '<a class="button" href="' . esc_url( add_query_arg( 'new', 1, $base ) ) . '">' . esc_html( sprintf( /* translators: %s: plan word */ __( 'Add %s', 'hvacb' ), strtolower( $word ) ) ) . '</a></div></div>';
			self::emails_card();
			return;
		}

		$titles  = self::products();
		$catalog = array();
		try {
			$catalog = \HVACB\Catalogue\BookableCatalogue::by_id();
		} catch ( \Throwable $e ) {
			$catalog = array();
		}
		$dec     = Currency::decimals();
		$holding = 0;
		$on_n    = 0;
		foreach ( $all as $p ) {
			$holding += (int) PlanStore::holders( $p['id'] );
			$on_n    += empty( $p['active'] ) ? 0 : 1;
		}

		echo '<div class="hvacb-toolbar"><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<label class="screen-reader-text" for="hvacb-plan-search">' . esc_html__( 'Search plans', 'hvacb' ) . '</label><input id="hvacb-plan-search" type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search plans', 'hvacb' ) . '">';
		echo '<label class="screen-reader-text" for="hvacb-plan-status">' . esc_html__( 'Filter by status', 'hvacb' ) . '</label><select id="hvacb-plan-status" name="status"><option value="">' . esc_html__( 'All statuses', 'hvacb' ) . '</option><option value="on"' . selected( $status, 'on', false ) . '>' . esc_html__( 'On', 'hvacb' ) . '</option><option value="off"' . selected( $status, 'off', false ) . '>' . esc_html__( 'Off', 'hvacb' ) . '</option></select>';
		echo '<button class="button">' . esc_html__( 'Filter', 'hvacb' ) . '</button></form>';
		/* translators: 1: number of plans, 2: number switched on, 3: customers holding */
		echo '<div class="hvacb-count">' . esc_html( sprintf( __( '%1$d plans · %2$d on · %3$d held by customers', 'hvacb' ), count( $all ), $on_n, $holding ) ) . '</div></div>';

		echo '<div class="hvacb-table-wrap"><table class="wp-list-table widefat"><thead><tr><th scope="col">' . esc_html__( 'Plan', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Status', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Gives', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Visits', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Valid for', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Bought as', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Held by', 'hvacb' ) . '</th></tr></thead><tbody>';
		if ( ! $plans ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No plan matches that search.', 'hvacb' ) . '</td></tr>';
		}
		foreach ( $plans as $p ) {
			$edit    = add_query_arg( 'plan', $p['id'], $base );
			$grant   = PlanStore::scope( $p['id'], 'grant' );
			$names   = array();
			$prices  = array();
			foreach ( $grant as $r ) {
				$names[] = $titles[ (int) $r['ref_id'] ] ?? '#' . (int) $r['ref_id'];
				if ( isset( $catalog[ (int) $r['ref_id'] ]['price'] ) ) {
					$prices[] = (int) $catalog[ (int) $r['ref_id'] ]['price'];
				}
			}
			$unit    = '' !== $p['unit_label'] ? $p['unit_label'] : TerminologyRegistry::label( 'plan_unit', $p['quantity'] );
			$holders = (int) PlanStore::holders( $p['id'] );
			$on      = ! empty( $p['active'] );
			list( $mode, $cadence ) = self::visits_summary( $p['visits'] );
			$valid   = \HVACB\Plans\PlanGrants::validity_label( $p ) ?: __( 'No end date', 'hvacb' );
			$clock   = 'on_first_use' === $p['start_mode'] ? __( 'from the first booking', 'hvacb' ) : __( 'from purchase', 'hvacb' );

			echo '<tr><td><a class="hvacb-plan-name" href="' . esc_url( $edit ) . '">' . esc_html( $p['name'] ) . '</a><div class="hvacb-row-actions"><a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'hvacb' ) . '</a><span aria-hidden="true">·</span>';
			echo self::mini_form( 'hvacb_plan_toggle', (int) $p['id'], array( 'to' => $on ? 'off' : 'on' ) ) . '<button class="hvacb-link-btn">' . esc_html( $on ? __( 'Switch off', 'hvacb' ) : __( 'Switch on', 'hvacb' ) ) . '</button></form><span aria-hidden="true">·</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- mini_form escapes its own output
			echo self::mini_form( 'hvacb_plan_duplicate', (int) $p['id'] ) . '<button class="hvacb-link-btn">' . esc_html__( 'Duplicate', 'hvacb' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $holders > 0 ) {
				echo '<span aria-hidden="true">·</span><span title="' . esc_attr__( 'Switch it off to stop new sales. Delete is possible once nobody holds it.', 'hvacb' ) . '">' . esc_html__( 'Delete unavailable while held', 'hvacb' ) . '</span>';
			} else {
				echo '<span aria-hidden="true">·</span>' . self::mini_form( 'hvacb_plan_delete', (int) $p['id'] ) . '<button class="hvacb-link-btn is-danger" data-confirm="' . esc_attr__( 'Delete this plan?', 'hvacb' ) . '">' . esc_html__( 'Delete', 'hvacb' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</div></td>';
			echo '<td><div class="hvacb-status-cell">' . self::mini_form( 'hvacb_plan_toggle', (int) $p['id'], array( 'to' => $on ? 'off' : 'on' ) ) . '<button class="hvacb-switch" role="switch" aria-checked="' . ( $on ? 'true' : 'false' ) . '" aria-label="' . esc_attr( $p['name'] . ': ' . ( $on ? __( 'on', 'hvacb' ) : __( 'off', 'hvacb' ) ) ) . '"></button></form><span class="hvacb-badge ' . ( $on ? 'hvacb-badge--success' : 'hvacb-badge--muted' ) . '">' . esc_html( $on ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ) ) . '</span></div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( $p['quantity'] . ' ' . $unit ) . '</td>';
			echo '<td><strong>' . esc_html( $mode ) . '</strong>' . ( '' !== $cadence ? '<span class="hvacb-subline">' . esc_html( $cadence ) . '</span>' : '' ) . '</td>';
			echo '<td><strong>' . esc_html( $valid ) . '</strong><span class="hvacb-subline">' . esc_html( $clock ) . '</span></td>';
			echo '<td>' . ( $names ? '<strong>' . esc_html( implode( ', ', $names ) ) . '</strong>' : '<span class="hvacb-subline">' . esc_html__( 'Given by hand only', 'hvacb' ) . '</span>' );
			if ( $prices ) {
				$from = min( $prices );
				echo '<span class="hvacb-subline">' . esc_html( ( count( array_unique( $prices ) ) > 1 ? __( 'From', 'hvacb' ) . ' ' : '' ) . Currency::symbol() . number_format_i18n( $from / ( 10 ** $dec ), $dec ) ) . ' · ' . esc_html__( 'price set on the service', 'hvacb' ) . '</span>';
			}
			echo '</td>';
			echo '<td>' . ( $holders > 0 ? '<a href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'customers' ), admin_url( 'admin.php' ) ) ) . '"><strong>' . esc_html( sprintf( /* translators: %d: number of customers */ _n( '%d customer', '%d customers', $holders, 'hvacb' ), $holders ) ) . '</strong></a>' : '<span class="hvacb-subline">' . esc_html__( 'None yet', 'hvacb' ) . '</span>' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<div class="hvacb-table-foot">' . esc_html( sprintf( /* translators: %d: number of plans shown */ _n( '%d plan', '%d plans', count( $plans ), 'hvacb' ), count( $plans ) ) ) . '</div></div>';
		self::emails_card();
	}

	/** Owner switches for the four customer emails. */
	private static function emails_card(): void {
		if ( ! current_user_can( 'hvacb_manage_settings' ) ) {
			return;
		}
		// Source-specific business rules stay under Plans. Owner message
		// choices and wording now have one home: Notifications.
		$url = add_query_arg( array( 'page' => NotificationsPage::PAGE ), admin_url( 'admin.php' ) );
		echo '<section class="hvacb-card hvacb-notify-card" aria-labelledby="hvacb-pn"><div><h2 id="hvacb-pn">' . esc_html__( 'Plan notifications', 'hvacb' ) . '</h2><p>' . esc_html__( 'Configure plan emails, visit notices and their wording together with other customer and team notifications. Plan expiry rules remain on each plan.', 'hvacb' ) . '</p></div><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Open notification settings', 'hvacb' ) . '</a></section>';
	}

	// ---------------------------------------------------------------- editor helpers

	/** Open a form row. $for labels one control; $group names a group of controls instead. */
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

	/** Chips for what is chosen, one search box, one list. Still plain checkboxes without the script. */
	private static function picker( string $name, array $options, array $selected, string $find, string $empty ): void {
		echo '<div class="hvacb-picker" data-picker data-empty="' . esc_attr( $empty ) . '"><div class="hvacb-chips" data-chips aria-live="polite"></div>';
		if ( ! $options ) {
			echo '<p class="hvacb-picker-none">' . esc_html__( 'Nothing to choose from yet.', 'hvacb' ) . '</p></div>';
			return;
		}
		echo '<input type="search" class="hvacb-wide" data-find placeholder="' . esc_attr( $find ) . '" aria-label="' . esc_attr( $find ) . '" autocomplete="off"><div class="hvacb-picker-list">';
		foreach ( $options as $id => $label ) {
			echo '<label class="hvacb-opt"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . (int) $id . '" data-label="' . esc_attr( $label ) . '"' . checked( in_array( (int) $id, $selected, true ), true, false ) . '> <span>' . esc_html( $label ) . '</span></label>';
		}
		echo '</div><p class="hvacb-picker-none" data-none hidden>' . esc_html__( 'No service matches that.', 'hvacb' ) . '</p></div>';
	}

	private static function builder( array $p ): void {
		$id        = (int) $p['id'];
		$word      = strtolower( TerminologyRegistry::singular( 'plan' ) );
		$unit_word = TerminologyRegistry::plural( 'plan_unit' );
		$use       = $id ? PlanStore::scope( $id, 'use' ) : array();
		$grant     = $id ? PlanStore::scope( $id, 'grant' ) : array();
		$ids       = static function ( array $rows, $type ) { return array_map( 'intval', array_column( array_filter( $rows, static function ( $r ) use ( $type ) { return $r['ref_type'] === $type; } ), 'ref_id' ) ); };
		$dec       = Currency::decimals();
		$cap       = $p['max_cover_minor'] ? number_format( $p['max_cover_minor'] / ( 10 ** $dec ), $dec, '.', '' ) : '';
		$use_all   = $id ? (bool) $ids( $use, 'all' ) : true;
		$holders   = $id ? PlanStore::holders( $id ) : 0;
		$products  = self::products();
		$cats      = self::categories();
		$v         = $p['visits'];
		$form_id   = 'hvacb-plan-form';
		$base      = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		$num       = static function ( $k, $min, $max, $label ) use ( $v ) { return '<input type="number" min="' . (int) $min . '" max="' . (int) $max . '" name="visits[' . esc_attr( $k ) . ']" value="' . (int) $v[ $k ] . '" aria-label="' . esc_attr( $label ) . '">'; };

		if ( $holders ) {
			echo '<div class="hvacb-callout" role="status"><p>' . esc_html( sprintf( /* translators: %d: number of customers */ _n( '%d customer already holds this plan. Changes apply only to what is bought or given from now on.', '%d customers already hold this plan. Changes apply only to what is bought or given from now on.', $holders, 'hvacb' ), $holders ) ) . '</p><a href="' . esc_url( add_query_arg( 'tab', 'customers', $base ) ) . '">' . esc_html__( 'See who holds it', 'hvacb' ) . '</a></div>';
		}
		if ( $id ) {
			$cautions = PlanRules::cautions( $p, (bool) $use, (bool) $grant );
			$msgs     = array(
				'no_use_scope'  => __( 'Choose what it can be used on, or customers cannot spend it.', 'hvacb' ),
				'no_grant'      => __( 'Nothing sells this yet. You can still give it by hand.', 'hvacb' ),
				'long_validity' => __( 'That is a very long validity. Is that intended?', 'hvacb' ),
			);
			foreach ( $cautions as $c ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $msgs[ $c ] ) . '</p></div>';
			}
		}

		echo '<div class="hvacb-plan-layout"><div class="hvacb-plan-main">';
		echo '<form id="' . esc_attr( $form_id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_plan_save">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="plan_id" value="' . $id . '">';

		// 1. What do they get?
		echo '<section id="get" class="hvacb-card hvacb-card--rows" aria-labelledby="h-get"><h2 id="h-get">' . esc_html__( 'What do they get?', 'hvacb' ) . '</h2>';
		self::row( __( 'Name', 'hvacb' ), 'pl-name' );
		echo '<input id="pl-name" class="hvacb-wide" name="name" value="' . esc_attr( $p['name'] ) . '" maxlength="80" required><p class="hvacb-help">' . esc_html__( 'Shown to customers on the storefront and in their account.', 'hvacb' ) . '</p>';
		self::row_end();
		// Storefront card: the photo and the "Most Popular" badge shown on the home page.
		wp_enqueue_media();
		$look  = \HVACB\Plans\PlanGrants::display( $id );
		$thumb = $look['image_id'] ? (string) wp_get_attachment_image_url( $look['image_id'], 'medium' ) : '';
		self::row( __( 'Storefront card', 'hvacb' ), '', '', 'g-card' );
		echo '<div class="hvacb-planphoto" data-planphoto style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">';
		echo '<input type="hidden" name="plan_image_id" value="' . (int) $look['image_id'] . '" data-planphoto-id>';
		echo '<span data-planphoto-view style="width:96px;height:96px;border-radius:14px;border:1px solid #dcdcde;background:#f6f7f7 center/cover no-repeat' . ( $thumb ? ' url(' . esc_url( $thumb ) . ')' : '' ) . ';display:inline-block"></span>';
		echo '<span><button type="button" class="button" data-planphoto-pick>' . esc_html__( 'Choose photo', 'hvacb' ) . '</button> <button type="button" class="button-link" data-planphoto-clear' . ( $thumb ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'hvacb' ) . '</button></span>';
		echo '</div><p class="hvacb-help">' . esc_html__( 'The photo shown on this plan\'s card on your storefront. Use a landscape or square picture.', 'hvacb' ) . '</p>';
		echo '<label class="hvacb-check"><input type="checkbox" name="plan_popular" value="1"' . checked( $look['popular'], true, false ) . '> ' . esc_html__( 'Show a "Most Popular" badge on this plan', 'hvacb' ) . '</label>';
		echo '<script>document.addEventListener("DOMContentLoaded",function(){var box=document.querySelector("[data-planphoto]");if(!box||!window.wp||!wp.media)return;var id=box.querySelector("[data-planphoto-id]"),view=box.querySelector("[data-planphoto-view]"),clr=box.querySelector("[data-planphoto-clear]"),frame;box.querySelector("[data-planphoto-pick]").addEventListener("click",function(){if(!frame){frame=wp.media({title:' . wp_json_encode( __( 'Plan photo', 'hvacb' ) ) . ',library:{type:"image"},multiple:false});frame.on("select",function(){var a=frame.state().get("selection").first().toJSON(),u=(a.sizes&&a.sizes.medium?a.sizes.medium.url:a.url);id.value=a.id;view.style.backgroundImage="url("+u+")";clr.hidden=false;});}frame.open();});clr.addEventListener("click",function(){id.value="0";view.style.backgroundImage="none";clr.hidden=true;});});</script>';
		self::row_end();
		self::row( $unit_word, 'pl-q' );
		echo '<div class="hvacb-inline"><input id="pl-q" type="number" min="1" max="999" name="quantity" value="' . (int) $p['quantity'] . '"><label for="pl-unit">' . esc_html__( 'called', 'hvacb' ) . '</label><input id="pl-unit" type="text" name="unit_label" value="' . esc_attr( $p['unit_label'] ) . '" maxlength="30" placeholder="' . esc_attr( $unit_word ) . '"></div><p class="hvacb-help">' . esc_html__( 'The word is optional. Leave it empty to use the standard one.', 'hvacb' ) . '</p>';
		self::row_end();
		self::row( __( 'Bought as', 'hvacb' ), '', '', 'g-bought' );
		echo '<p class="hvacb-help" style="margin:0 0 10px">' . esc_html( sprintf( /* translators: %s: plan word */ __( 'Buying any of these services gives the customer this %s. They must be bookable.', 'hvacb' ), $word ) ) . '</p>';
		self::picker( 'grant_services', $products, $ids( $grant, 'service' ), __( 'Find a service', 'hvacb' ), __( 'No service chosen yet', 'hvacb' ) );
		echo '<p id="hvacb-no-grant" class="hvacb-field-err" hidden>' . esc_html__( 'Nothing sells this yet. You can still give it by hand.', 'hvacb' ) . '</p>';
		echo '<label class="hvacb-check" style="display:flex;margin-top:14px"><input type="checkbox" name="plan_hide_service" value="1"' . checked( $look['hide_service'], true, false ) . '> ' . esc_html( sprintf( /* translators: %s: the word for services */ __( 'Don\'t show this product in the %s list', 'hvacb' ), TerminologyRegistry::plural( 'service' ) ) ) . '</label>';
		self::row_end();
		self::row( __( 'Recurring subscription benefits', 'hvacb' ), 'pl-sub' );
		echo '<select id="pl-sub" class="hvacb-wide" name="subscription_benefits"><option value="initial_only"' . selected( $p['subscription_benefits'] ?? 'initial_only', 'initial_only', false ) . '>' . esc_html__( 'Give visits only after the first paid purchase (default)', 'hvacb' ) . '</option><option value="each_paid_cycle"' . selected( $p['subscription_benefits'] ?? 'initial_only', 'each_paid_cycle', false ) . '>' . esc_html__( 'Give new visits after every confirmed paid billing cycle', 'hvacb' ) . '</option></select>';
		echo '<p class="hvacb-help">' . esc_html__( 'Only applies when a linked product is a recurring subscription. A subscription purchase uses the same HVACB checkout. Trials, pending invoices and failed renewals never create visits. Grants expire no later than the paid-through date; refunds with already-used visits need staff review.', 'hvacb' ) . '</p>';
		self::row_end();
		echo '</section>';

		// 2. When can it be used?
		echo '<section id="when" class="hvacb-card hvacb-card--rows" aria-labelledby="h-when"><h2 id="h-when">' . esc_html__( 'When can it be used?', 'hvacb' ) . '</h2>';
		self::row( __( 'Valid for', 'hvacb' ), 'pl-vn' );
		echo '<div class="hvacb-inline"><span data-when="validity_mode!=none"><input id="pl-vn" type="number" min="1" name="validity_value" value="' . (int) $p['validity_value'] . '"></span><label class="screen-reader-text" for="pl-vm">' . esc_html__( 'Unit', 'hvacb' ) . '</label><select id="pl-vm" name="validity_mode"><option value="months"' . selected( $p['validity_mode'], 'months', false ) . '>' . esc_html__( 'months', 'hvacb' ) . '</option><option value="days"' . selected( $p['validity_mode'], 'days', false ) . '>' . esc_html__( 'days', 'hvacb' ) . '</option><option value="none"' . selected( $p['validity_mode'], 'none', false ) . '>' . esc_html__( 'no end date', 'hvacb' ) . '</option></select></div><p class="hvacb-help" id="hvacb-ends"></p>';
		self::row_end();
		self::row( __( 'Clock starts', 'hvacb' ), 'pl-st' );
		echo '<select id="pl-st" name="start_mode"><option value="on_grant"' . selected( $p['start_mode'], 'on_grant', false ) . '>' . esc_html__( 'when it is bought or given', 'hvacb' ) . '</option><option value="on_first_use"' . selected( $p['start_mode'], 'on_first_use', false ) . '>' . esc_html__( 'at the first booking', 'hvacb' ) . '</option></select>';
		self::row_end();
		echo '</section>';

		// 3. How is it used?
		echo '<section id="how" class="hvacb-card hvacb-card--rows" aria-labelledby="h-how"><h2 id="h-how">' . esc_html__( 'How is it used?', 'hvacb' ) . '</h2>';
		self::row( __( 'Can be used on', 'hvacb' ), '', '', 'g-use' );
		echo '<div class="hvacb-seg"><label><input type="radio" name="use_scope" value="all"' . checked( $use_all, true, false ) . '><span>' . esc_html__( 'Everything we offer', 'hvacb' ) . '</span></label><label><input type="radio" name="use_scope" value="chosen"' . checked( $use_all, false, false ) . '><span>' . esc_html__( 'Chosen categories and services', 'hvacb' ) . '</span></label></div>';
		echo '<p class="hvacb-help">' . esc_html__( 'Services priced as an estimate are never covered.', 'hvacb' ) . '</p>';
		echo '<div data-when="use_scope=chosen" style="margin-top:16px">';
		if ( $cats ) {
			echo '<div style="font-weight:600;margin-bottom:8px">' . esc_html__( 'Categories', 'hvacb' ) . '</div><div class="hvacb-chiplist">';
			$sel = $ids( $use, 'category' );
			foreach ( $cats as $cid => $cname ) {
				echo '<label class="hvacb-tchip"><input type="checkbox" name="use_categories[]" value="' . (int) $cid . '"' . checked( in_array( (int) $cid, $sel, true ), true, false ) . '><span>' . esc_html( $cname ) . '</span></label>';
			}
			echo '</div>';
		}
		echo '<div style="font-weight:600;margin:16px 0 8px">' . esc_html__( 'Or single services', 'hvacb' ) . '</div>';
		self::picker( 'use_services', $products, $ids( $use, 'service' ), __( 'Find a service', 'hvacb' ), __( 'No single service chosen', 'hvacb' ) );
		echo '</div>';
		self::row_end();
		self::row( __( 'Each use covers', 'hvacb' ), 'pl-cm' );
		echo '<div class="hvacb-inline"><select id="pl-cm" name="cover_mode"><option value="full"' . selected( $p['cover_mode'], 'full', false ) . '>' . esc_html__( 'the full price', 'hvacb' ) . '</option><option value="percent"' . selected( $p['cover_mode'], 'percent', false ) . '>' . esc_html__( 'a percentage of the price', 'hvacb' ) . '</option></select><span class="hvacb-inline" data-when="cover_mode=percent"><input type="number" min="1" max="100" name="cover_value" value="' . (int) $p['cover_value'] . '" aria-label="' . esc_attr__( 'Percentage', 'hvacb' ) . '"> %</span></div>';
		self::row_end();
		self::row( __( 'At most, per use', 'hvacb' ), 'pl-cap' );
		echo '<div class="hvacb-inline"><strong>' . esc_html( Currency::symbol() ) . '</strong><input id="pl-cap" type="text" style="width:140px" name="max_cover" value="' . esc_attr( $cap ) . '" inputmode="decimal" placeholder="' . esc_attr__( 'No limit', 'hvacb' ) . '"></div><p class="hvacb-help">' . esc_html__( 'Leave empty for no limit.', 'hvacb' ) . '</p>';
		self::row_end();
		if ( $unit_type = \HVACB\Profiles\ProfileSettings::type() ) {
			$scope = \HVACB\Profiles\ProfileSettings::plan_scope_for( (int) ( $p['id'] ?? 0 ) );
			self::row( __( 'Visits go to', 'hvacb' ), '', '', 'g-unit' );
			/* translators: %s: AC, vehicle or pet (plural) */
			echo '<div class="hvacb-seg"><label><input type="radio" name="unit_scope" value="shared"' . checked( $scope, 'shared', false ) . '><span>' . esc_html( sprintf( __( 'Any of the customer\'s %s', 'hvacb' ), $unit_type['plural'] ) ) . '</span></label>';
			/* translators: %s: AC, vehicle or pet */
			echo '<label><input type="radio" name="unit_scope" value="unit"' . checked( $scope, 'unit', false ) . '><span>' . esc_html( sprintf( __( 'One %s only', 'hvacb' ), $unit_type['noun'] ) ) . '</span></label></div>';
			echo '<p class="hvacb-help">' . esc_html__( 'One only: visits stay with the first one they are used on. Applies to customers booking for themselves; your team can still apply the plan to any of them.', 'hvacb' ) . '</p>';
			self::row_end();
		}
		echo '</section>';

		\HVACB\Admin\PlansRedeemCard::render( $p );

		// 4. When does it end?
		echo '<section id="end" class="hvacb-card hvacb-card--rows" aria-labelledby="h-end"><h2 id="h-end">' . esc_html__( 'When does it end?', 'hvacb' ) . '</h2>';
		self::row( __( 'Unused balance', 'hvacb' ), 'pl-un' );
		echo '<div class="hvacb-inline"><select id="pl-un" name="unused_policy"><option value="expire"' . selected( $p['unused_policy'], 'expire', false ) . '>' . esc_html__( 'expires with the plan', 'hvacb' ) . '</option><option value="rollover"' . selected( $p['unused_policy'], 'rollover', false ) . '>' . esc_html__( 'carries over to a renewal', 'hvacb' ) . '</option></select><span class="hvacb-inline" data-when="unused_policy=rollover"><label for="pl-rc">' . esc_html__( 'up to', 'hvacb' ) . '</label><input id="pl-rc" type="number" min="0" max="999" name="rollover_cap" value="' . (int) $p['rollover_cap'] . '"></span></div>';
		self::row_end();
		self::row( __( 'Cancelled bookings', 'hvacb' ), '', '', 'g-cancel' );
		echo '<label class="hvacb-inline"><input type="checkbox" name="late_cancel_return" value="1"' . checked( ! empty( $p['late_cancel_return'] ), true, false ) . '> <strong>' . esc_html__( 'Always give the unit back', 'hvacb' ) . '</strong></label>';
		echo '<div class="hvacb-inline" data-when="late_cancel_return=0" style="margin-top:12px"><label for="pl-lh">' . esc_html__( 'Otherwise, give it back only when cancelled at least', 'hvacb' ) . '</label><input id="pl-lh" type="number" min="0" max="720" name="late_cancel_hours" value="' . (int) $p['late_cancel_hours'] . '"><span>' . esc_html__( 'hours before the visit.', 'hvacb' ) . '</span></div>';
		self::row_end();
		self::row( __( 'Renewal reminder', 'hvacb' ), 'pl-n' );
		echo '<div class="hvacb-inline"><input id="pl-n" type="number" min="0" max="365" name="renewal_notice_days" value="' . (int) $p['renewal_notice_days'] . '"><span>' . esc_html__( 'days before it ends', 'hvacb' ) . '</span></div><p class="hvacb-help">' . esc_html__( 'Use 0 for no reminder.', 'hvacb' ) . '</p>';
		self::row_end();
		echo '</section>';

		// 5. Scheduled visits
		echo '<section id="visits" class="hvacb-card hvacb-card--rows" aria-labelledby="h-visits"><h2 id="h-visits">' . esc_html__( 'Scheduled visits', 'hvacb' ) . '</h2>';
		self::row( __( 'How are visits used?', 'hvacb' ), '', '', 'g-mode' );
		$modes = array(
			'on_demand' => array( __( 'Whenever the customer books', 'hvacb' ), __( 'Visits are spent as the customer books. No schedule and no reminders.', 'hvacb' ) ),
			'reminders' => array( __( 'On a schedule, with reminders', 'hvacb' ), __( 'The customer is told when a visit is due and books it. Nothing is booked for them, and the balance never changes by itself.', 'hvacb' ) ),
			'suggest'   => array( __( 'On a schedule: we suggest times and the customer confirms with one tap', 'hvacb' ), __( 'When a visit falls due we offer times; nothing is booked until the customer taps one.', 'hvacb' ) ),
		);
		echo '<div class="hvacb-cards">';
		foreach ( $modes as $mk => $mt ) {
			echo '<label class="hvacb-radio-card"><input type="radio" name="visits[mode]" value="' . esc_attr( $mk ) . '"' . checked( $v['mode'], $mk, false ) . '><span><strong>' . esc_html( $mt[0] ) . '</strong><small>' . esc_html( $mt[1] ) . '</small></span></label>';
		}
		echo '</div>';
		self::row_end();

		self::row( __( 'Visits fall due', 'hvacb' ), 'pl-vt', 'visits[mode]!=on_demand' );
		echo '<select id="pl-vt" name="visits[type]"><option value="every"' . selected( $v['type'], 'every', false ) . '>' . esc_html__( 'every N months', 'hvacb' ) . '</option><option value="offsets"' . selected( $v['type'], 'offsets', false ) . '>' . esc_html__( 'at set months after the start', 'hvacb' ) . '</option><option value="spread"' . selected( $v['type'], 'spread', false ) . '>' . esc_html__( 'spread evenly over the validity', 'hvacb' ) . '</option></select>';
		echo '<div class="hvacb-inline" style="margin-top:12px">';
		echo '<span class="hvacb-inline" data-when="visits[type]=every"><label for="pl-em">' . esc_html__( 'Every', 'hvacb' ) . '</label><input id="pl-em" type="number" min="1" max="60" name="visits[every_months]" value="' . (int) $v['every_months'] . '"><span>' . esc_html__( 'months', 'hvacb' ) . '</span></span>';
		echo '<span class="hvacb-inline" data-when="visits[type]=offsets"><label for="pl-of">' . esc_html__( 'At months', 'hvacb' ) . '</label><input id="pl-of" type="text" style="width:200px" name="visits[offsets]" value="' . esc_attr( implode( ', ', $v['offsets'] ) ) . '"><span class="hvacb-help" style="margin:0">' . esc_html__( 'separated by commas', 'hvacb' ) . '</span></span>';
		echo '<span class="hvacb-inline"><label for="pl-vc">' . esc_html__( 'Number of visits', 'hvacb' ) . '</label><input id="pl-vc" type="number" min="0" max="999" name="visits[count]" value="' . (int) $v['count'] . '"><span class="hvacb-help" style="margin:0">' . esc_html__( '0 = all of them', 'hvacb' ) . '</span></span></div>';
		echo '<p id="hvacb-count-warn" class="hvacb-field-err" hidden>' . esc_html__( 'That is more than the plan gives. Only as many visits as the plan gives are scheduled.', 'hvacb' ) . '</p>';
		self::row_end();

		self::row( __( 'Reminders and follow-up', 'hvacb' ), '', 'visits[mode]!=on_demand', 'g-remind' );
		echo '<div style="display:grid;gap:12px">';
		echo '<div class="hvacb-inline"><label for="pl-ld">' . esc_html__( 'Remind the customer', 'hvacb' ) . '</label>' . str_replace( '<input ', '<input id="pl-ld" ', $num( 'lead_days', 0, 90, __( 'Days before it is due', 'hvacb' ) ) ) . '<span>' . esc_html__( 'days before it is due, then every', 'hvacb' ) . '</span>' . $num( 'repeat_days', 1, 60, __( 'Repeat every N days', 'hvacb' ) ) . '<span>' . esc_html__( 'days, up to', 'hvacb' ) . '</span>' . $num( 'repeat_max', 0, 10, __( 'Number of repeat reminders', 'hvacb' ) ) . '<span>' . esc_html__( 'more times', 'hvacb' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $num escapes its own output
		echo '<div class="hvacb-inline" data-when="visits[mode]=suggest"><span>' . esc_html__( 'Suggested times', 'hvacb' ) . '</span>' . $num( 'suggest_count', 1, 5, __( 'Times in each message', 'hvacb' ) ) . '<span>' . esc_html__( 'times in each message, held for', 'hvacb' ) . '</span>' . $num( 'hold_hours', 1, 168, __( 'Hours held', 'hvacb' ) ) . '<span>' . esc_html__( 'hours. Nothing is booked until the customer taps one. If no time can be found, the normal reminder is sent instead.', 'hvacb' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="hvacb-inline"><label for="pl-wd">' . esc_html__( 'Time to book', 'hvacb' ) . '</label>' . str_replace( '<input ', '<input id="pl-wd" ', $num( 'window_days', 1, 180, __( 'Days to book', 'hvacb' ) ) ) . '<span>' . esc_html__( 'days after the due date. After that it counts as overdue.', 'hvacb' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="hvacb-inline"><label for="pl-fd">' . esc_html__( 'Tell our team', 'hvacb' ) . '</label>' . str_replace( '<input ', '<input id="pl-fd" ', $num( 'followup_days', 0, 90, __( 'Days until the team is told', 'hvacb' ) ) ) . '<span>' . esc_html__( 'days after it is due and still not booked (0 = never)', 'hvacb' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div>';
		self::row_end();

		echo '<div id="hvacb-preview" class="hvacb-row hvacb-preview" data-when="visits[mode]!=on_demand"><div class="hvacb-lab">' . esc_html__( 'Preview', 'hvacb' ) . '<span class="hvacb-help" style="display:block;font-weight:400">' . esc_html__( 'If bought today', 'hvacb' ) . '</span></div><div class="hvacb-ctl" id="hvacb-preview-list" aria-live="polite"></div></div>';
		echo '</section>';

		// The rail owns Save, but a bar on phones keeps it in reach.
		echo '<div class="hvacb-savebar"><button class="button button-primary">' . esc_html__( 'Save changes', 'hvacb' ) . '</button></div>';
		echo '</form></div>';

		// ---- side rail (outside the form; its controls name the form) ----
		$on = ! empty( $p['active'] );
		echo '<aside class="hvacb-plan-rail" aria-label="' . esc_attr__( 'Plan actions', 'hvacb' ) . '">';
		echo '<div class="hvacb-card hvacb-rail-card"><h2>' . esc_html__( 'Publish', 'hvacb' ) . '</h2><div class="hvacb-rail-body">';
		echo '<div class="hvacb-rail-state"><span>' . esc_html__( 'Sold and given', 'hvacb' ) . '</span><span class="hvacb-inline"><span id="hvacb-status-text">' . esc_html( $on ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ) ) . '</span><button type="button" id="hvacb-status-switch" class="hvacb-switch" role="switch" aria-checked="' . ( $on ? 'true' : 'false' ) . '" aria-label="' . esc_attr__( 'Plan is on', 'hvacb' ) . '"></button></span></div>';
		echo '<input type="checkbox" id="hvacb-active" name="active" value="1" form="' . esc_attr( $form_id ) . '" hidden' . checked( $on, true, false ) . '>';
		echo '<div id="hvacb-status-help" class="hvacb-help" style="margin:0">' . esc_html( $on ? __( 'Customers can buy this and staff can give it.', 'hvacb' ) : __( 'Nobody can buy it. Customers who already hold it keep it.', 'hvacb' ) ) . '</div>';
		echo '<button type="submit" form="' . esc_attr( $form_id ) . '" class="button button-primary">' . esc_html__( 'Save changes', 'hvacb' ) . '</button>';
		echo '<div id="hvacb-dirty" class="hvacb-dirty" role="status">' . esc_html__( 'All changes saved.', 'hvacb' ) . '</div></div></div>';

		echo '<div class="hvacb-card hvacb-rail-card"><h2>' . esc_html__( 'Customers see', 'hvacb' ) . '</h2><dl class="hvacb-summary">';
		echo '<div><dt>' . esc_html( ucfirst( $word ) ) . '</dt><dd id="hvacb-sum-name"><strong>' . esc_html( $p['name'] ) . '</strong></dd></div>';
		echo '<div><dt>' . esc_html__( 'Gives', 'hvacb' ) . '</dt><dd id="hvacb-sum-gives"></dd></div>';
		echo '<div><dt>' . esc_html__( 'Bought as', 'hvacb' ) . '</dt><dd id="hvacb-sum-bought"></dd></div>';
		echo '<div><dt>' . esc_html__( 'Used on', 'hvacb' ) . '</dt><dd id="hvacb-sum-used"></dd></div>';
		echo '<div><dt>' . esc_html__( 'Visits', 'hvacb' ) . '</dt><dd id="hvacb-sum-visits"></dd></div>';
		echo '<div><dt>' . esc_html__( 'Limits', 'hvacb' ) . '</dt><dd id="hvacb-sum-limits"></dd></div>';
		if ( $id ) {
			echo '<div><dt>' . esc_html__( 'Held by', 'hvacb' ) . '</dt><dd>' . ( $holders ? '<a href="' . esc_url( add_query_arg( 'tab', 'customers', $base ) ) . '">' . esc_html( sprintf( /* translators: %d: number of customers */ _n( '%d customer', '%d customers', $holders, 'hvacb' ), $holders ) ) . '</a>' : esc_html__( 'None yet', 'hvacb' ) ) . '</dd></div>';
		}
		echo '</dl></div>';

		echo '<div class="hvacb-card hvacb-rail-card"><h2>' . esc_html__( 'On this page', 'hvacb' ) . '</h2><nav class="hvacb-jump" aria-label="' . esc_attr__( 'On this page', 'hvacb' ) . '"><a href="#get">' . esc_html__( 'What do they get?', 'hvacb' ) . '</a><a href="#when">' . esc_html__( 'When can it be used?', 'hvacb' ) . '</a><a href="#how">' . esc_html__( 'How is it used?', 'hvacb' ) . '</a><a href="#limits">' . esc_html__( 'Limits and quiet times', 'hvacb' ) . '</a><a href="#end">' . esc_html__( 'When does it end?', 'hvacb' ) . '</a><a href="#visits">' . esc_html__( 'Scheduled visits', 'hvacb' ) . '</a></nav></div>';

		if ( $id ) {
			echo '<div class="hvacb-card hvacb-rail-card hvacb-danger-card"><h2>' . esc_html__( 'Delete', 'hvacb' ) . '</h2><div class="hvacb-rail-body">';
			if ( $holders ) {
				echo '<p class="hvacb-help" style="margin:0">' . esc_html( sprintf( /* translators: %d: number of customers */ _n( '%d customer holds this plan, so it cannot be deleted. Switch it off to stop new sales. Delete becomes available when nobody holds it.', '%d customers hold this plan, so it cannot be deleted. Switch it off to stop new sales. Delete becomes available when nobody holds it.', $holders, 'hvacb' ), $holders ) ) . '</p><button type="button" class="button" disabled aria-disabled="true">' . esc_html__( 'Delete plan', 'hvacb' ) . '</button>';
			} else {
				echo '<p class="hvacb-help" style="margin:0">' . esc_html__( 'Nobody holds this plan, so it can be deleted for good.', 'hvacb' ) . '</p>';
				echo self::mini_form( 'hvacb_plan_delete', $id ) . '<button class="button" style="color:#a12a2a;border-color:#a12a2a" data-confirm="' . esc_attr__( 'Delete this plan for good?', 'hvacb' ) . '">' . esc_html__( 'Delete plan', 'hvacb' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</div></div>';
		}
		echo '</aside></div>';
	}
}
