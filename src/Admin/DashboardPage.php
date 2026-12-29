<?php
namespace HVACB\Admin;

use HVACB\Admin\Bookings\Scope;
use HVACB\Catalogue\BookableCatalogue;
use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** HVACB > Dashboard: how the business is doing, what needs the owner, and where more revenue can come from. */
final class DashboardPage {
	const PAGE = 'hvacb-dashboard';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 10 );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Dashboard', 'hvacb' ), __( 'Dashboard', 'hvacb' ), 'hvacb_manage_bookings', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/** Counts for the cards. A team member's counts cover only their own bookings. */
	public static function facts(): array {
		global $wpdb;
		$p     = $wpdb->prefix . 'hvacb_';
		$scope = Scope::staff_id();
		$mine  = $scope ? $wpdb->prepare( ' AND staff_id = %d', $scope ) : '';
		$today = current_time( 'Y-m-d' );
		$in7   = gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) );
		$live  = " status = 'success' AND confirmation_status <> 'declined' AND cancelled_at IS NULL AND is_test = 0 AND is_enquiry = 0";
		$count = static function ( string $where ) use ( $wpdb, $p, $mine ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}bookings WHERE {$where}{$mine}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		};
		$plans_on = BusinessConfiguration::enabled( 'plans' );
		return array(
			'requests'     => $count( $live . " AND confirmation_status = 'requested'" ),
			'today'        => $count( $live . $wpdb->prepare( ' AND appointment_date = %s', $today ) ),
			'next7'        => $count( $live . $wpdb->prepare( ' AND appointment_date > %s AND appointment_date <= %s', $today, $in7 ) ),
			'unpaid'       => $count( $live . " AND confirmation_status = 'confirmed' AND payment_state IN ('unpaid','partial') AND total_minor > paid_minor" ),
			'attention'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}order_links WHERE state = 'needs_attention'" ), // phpcs:ignore WordPress.DB.PreparedSQL
			'visits_due'   => $plans_on ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}entitlement_visits WHERE status IN ('due','missed') OR (status = 'upcoming' AND due_on <= %s)", $today ) ) : 0, // phpcs:ignore WordPress.DB.PreparedSQL
			'plans_ending' => $plans_on ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}entitlements WHERE status = 'active' AND expires_on IS NOT NULL AND expires_on BETWEEN %s AND %s", $today, gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) ) ) ) : 0, // phpcs:ignore WordPress.DB.PreparedSQL
			'has_plans'    => $plans_on,
			'is_staff'     => (bool) $scope,
		);
	}

	/** What is already set up, for the checklist. */
	public static function setup_facts(): array {
		global $wpdb;
		$p     = $wpdb->prefix . 'hvacb_';
		$b     = BusinessContext::get();
		$store = get_option( 'fluent_cart_store_settings', array() );
		$store = is_array( $store ) ? $store : array();
		$bookable = 0;
		try { $bookable = count( BookableCatalogue::bookable() ); } catch ( \Throwable $e ) { $bookable = 0; }
		return array(
			'profile'         => '' !== trim( $b->getName() ),
			'contact'         => '' !== trim( $b->getPhone() ) && '' !== trim( $b->getEmail() ),
			'service'         => $bookable > 0,
			'appointments_on' => BusinessConfiguration::enabled( 'appointments' ),
			'team'            => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}staff WHERE status = 'active'" ) > 0, // phpcs:ignore WordPress.DB.PreparedSQL
			'hours'           => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}staff_schedule" ) > 0, // phpcs:ignore WordPress.DB.PreparedSQL
			'store'           => '' !== trim( (string) ( $store['store_name'] ?? '' ) ) && '' !== trim( (string) ( $store['store_country'] ?? $store['country'] ?? '' ) ),
			'plans_on'        => BusinessConfiguration::enabled( 'plans' ),
			'plans'           => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}plans WHERE active = 1" ) > 0, // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	private static function link_for( string $key ): string {
		$map = array(
			'requests' => add_query_arg( array( 'page' => 'hvacb', 'confirmation' => 'requested' ), admin_url( 'admin.php' ) ),
			'today' => admin_url( 'admin.php?page=hvacb' ), 'next7' => admin_url( 'admin.php?page=hvacb' ), 'unpaid' => admin_url( 'admin.php?page=hvacb' ),
			'attention' => admin_url( 'admin.php?page=hvacb-notifications' ), 'visits_due' => admin_url( 'admin.php?page=hvacb-plans' ), 'plans_ending' => admin_url( 'admin.php?page=hvacb-plans' ),
			'profile' => admin_url( 'admin.php?page=hvacb-business' ), 'contact' => admin_url( 'admin.php?page=hvacb-business' ),
			'service' => admin_url( 'admin.php?page=hvacb-catalogue' ), 'team' => admin_url( 'admin.php?page=hvacb-team' ), 'hours' => admin_url( 'admin.php?page=hvacb-team' ),
			'store' => admin_url( 'admin.php?page=fluent-cart#/settings/store-settings' ), 'plans' => admin_url( 'admin.php?page=hvacb-plans' ),
			'marketing' => admin_url( 'admin.php?page=hvacb-marketing' ), 'reputation' => admin_url( 'admin.php?page=hvacb-reputation' ), 'rewards' => admin_url( 'admin.php?page=hvacb-rewards-settings' ),
		);
		return $map[ $key ] ?? admin_url( 'admin.php?page=hvacb' );
	}

	/** The look of this page only. Uses the shared design tokens, so it matches the other screens. */
	private static function css(): string {
		return '<style>'
			. '.hvd .hvd-top{display:flex;flex-wrap:wrap;gap:12px 16px;align-items:flex-end;justify-content:space-between;margin:0 0 18px}'
			. '.hvd .hvd-top p{margin:4px 0 0;color:var(--ui-muted)}'
			. '.hvd .hvd-win{display:flex;gap:12px;align-items:center;margin:0 0 16px;padding:12px 16px;border:1px solid var(--ui-good-line);border-radius:12px;background:var(--ui-good-bg);color:var(--ui-good);font-size:14px}'
			. '.hvd .hvd-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin:0 0 6px}'
			. '.hvd .hvd-kpi{background:#fff;border:1px solid var(--ui-line);border-radius:12px;box-shadow:var(--ui-shadow);padding:16px 18px}'
			. '.hvd .hvd-kpi b{display:block;margin-top:4px;font-size:28px;line-height:1.15;font-weight:650;letter-spacing:-.02em;color:var(--ui-ink)}'
			. '.hvd .hvd-kpi span.l{font-size:13px;color:var(--ui-muted)}'
			. '.hvd .hvd-kpi em{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:6px;font-style:normal;font-size:12.5px;color:var(--ui-muted)}'
			. '.hvd .hvd-chip{display:inline-block;padding:1px 8px;border-radius:999px;font-weight:600;font-size:12px;background:#F1F5F9;color:#475569}'
			. '.hvd .hvd-chip.up{background:var(--ui-good-bg);color:var(--ui-good)}.hvd .hvd-chip.down{background:var(--ui-bad-bg);color:var(--ui-bad)}'
			. '.hvd .hvd-note{margin:6px 0 18px;font-size:12.5px;color:var(--ui-muted)}'
			. '.hvd .hvd-grid{display:grid;gap:16px;margin:0 0 16px;align-items:start}'
			. '.hvd .hvd-g2{grid-template-columns:repeat(auto-fit,minmax(min(100%,420px),1fr))}'
			. '.hvd .hvd-g3{grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr))}'
			. '.hvd .hvd-g4{grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr))}'
			. '.hvd .hvacb-card{margin:0}'
			. '.hvd .hvacb-card h2{margin:0 0 4px!important;padding:0!important;border:0!important;text-transform:none!important;letter-spacing:-.005em!important;font-size:16px!important;color:var(--ui-ink)!important}'
			. '.hvd .hvd-sub{margin:0 0 12px;font-size:13px;color:var(--ui-muted)}'
			. '.hvd ul.hvd-list{list-style:none;margin:0;padding:0}'
			. '.hvd ul.hvd-list>li{display:flex;flex-wrap:wrap;gap:10px 14px;align-items:center;padding:13px 0;border-top:1px solid var(--ui-line)}'
			. '.hvd ul.hvd-list>li:first-child{border-top:0}'
			. '.hvd .hvd-num{flex:none;min-width:44px;height:44px;padding:0 6px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-weight:650;font-size:17px;background:var(--ui-warn-bg);color:var(--ui-warn)}'
			. '.hvd .hvd-num.bad{background:var(--ui-bad-bg);color:var(--ui-bad)}'
			. '.hvd .hvd-main{flex:1 1 200px;min-width:0}.hvd .hvd-main b{color:var(--ui-ink);font-weight:600}.hvd .hvd-main small{display:block;margin-top:2px;color:var(--ui-muted);font-size:13px;line-height:1.45}'
			. '.hvd .hvd-date{flex:none;width:56px;text-align:center;background:var(--ui-soft);border:1px solid var(--ui-line);border-radius:10px;padding:6px 0}'
			. '.hvd .hvd-date i{display:block;font-style:normal;font-size:11px;font-weight:600;text-transform:uppercase;color:var(--ui-muted)}.hvd .hvd-date b{font-size:18px;color:var(--ui-ink)}'
			. '.hvd .hvd-bars{display:flex;align-items:flex-end;gap:3px;height:150px;border-bottom:1px solid var(--ui-line-strong)}'
			. '.hvd .hvd-bars span{flex:1 1 0;min-width:0;border-radius:3px 3px 0 0;background:var(--ui-ink)}.hvd .hvd-bars span.z{background:var(--ui-line)}.hvd .hvd-bars span.best{background:#B45309}'
			. '.hvd .hvd-axis{display:flex;justify-content:space-between;margin-top:6px;font-size:12px;color:var(--ui-muted)}'
			. '.hvd .hvd-bar{margin:0 0 13px}.hvd .hvd-bar:last-child{margin:0}'
			. '.hvd .hvd-bar div.t{display:flex;justify-content:space-between;gap:10px;font-size:13.5px;margin-bottom:5px}.hvd .hvd-bar div.t b{color:var(--ui-ink);font-weight:600;white-space:nowrap}'
			. '.hvd .hvd-track{height:8px;border-radius:999px;background:#EEF1F5;overflow:hidden}.hvd .hvd-track i{display:block;height:100%;border-radius:999px;background:var(--ui-ink)}'
			. '.hvd .hvd-track i.good{background:#15803D}.hvd .hvd-track i.near{background:#B45309}.hvd .hvd-track i.low{background:#94A3B8}'
			. '.hvd .hvd-back{display:grid;grid-template-columns:minmax(220px,1fr) 2fr;gap:16px;align-items:stretch}'
			. '.hvd .hvd-hero{background:var(--ui-good-bg);border:1px solid var(--ui-good-line);border-radius:12px;padding:18px 20px;color:var(--ui-good)}'
			. '.hvd .hvd-hero b{display:block;font-size:34px;line-height:1.15;font-weight:650;letter-spacing:-.02em;margin:6px 0}'
			. '.hvd .hvd-hero span{font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase}.hvd .hvd-hero p{margin:0;font-size:13.5px;color:var(--ui-good)}'
			. '.hvd .hvd-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}'
			. '.hvd .hvd-tile{background:var(--ui-soft);border:1px solid var(--ui-line);border-radius:12px;padding:14px 16px}.hvd .hvd-tile b{display:block;font-size:22px;font-weight:650;color:var(--ui-ink)}.hvd .hvd-tile span{display:block;margin-top:4px;font-size:13px;font-weight:600;color:var(--ui-ink)}.hvd .hvd-tile small{display:block;margin-top:2px;font-size:12px;color:var(--ui-muted)}'
			. '.hvd .hvd-callout{margin:14px 0 0;padding:11px 14px;border:1px solid var(--ui-warn-line);border-radius:10px;background:var(--ui-warn-bg);color:var(--ui-warn);font-size:13px;line-height:1.5}'
			. '.hvd .hvd-pill{display:inline-block;padding:1px 9px;border-radius:999px;font-size:11.5px;font-weight:600;background:#F1F5F9;color:#475569;border:1px solid var(--ui-line)}.hvd .hvd-pill.on{background:var(--ui-good-bg);border-color:var(--ui-good-line);color:var(--ui-good)}.hvd .hvd-pill.bad{background:var(--ui-bad-bg);border-color:var(--ui-bad-line);color:var(--ui-bad)}.hvd .hvd-pill.warn{background:var(--ui-warn-bg);border-color:var(--ui-warn-line);color:var(--ui-warn)}'
			. '.hvd .hvd-donut{flex:none;width:92px;height:92px;border-radius:50%;display:flex;align-items:center;justify-content:center}.hvd .hvd-donut b{width:66px;height:66px;border-radius:50%;background:#fff;display:flex;align-items:center;justify-content:center;font-size:19px;color:var(--ui-ink)}'
			. '.hvd .hvd-avatar{flex:none;width:40px;height:40px;border-radius:50%;background:var(--ui-ink);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:600;font-size:14px}'
			. '.hvd .hvd-split{display:flex;height:10px;border-radius:999px;overflow:hidden;background:#EEF1F5;margin:0 0 14px}'
			. '.hvd dl.hvd-dl{display:grid;grid-template-columns:1fr auto;gap:8px 12px;margin:0}.hvd dl.hvd-dl dt{color:var(--ui-muted)}.hvd dl.hvd-dl dd{margin:0;font-weight:650;color:var(--ui-ink)}'
			. '@media (max-width:782px){.hvd .hvd-back{grid-template-columns:1fr}}'
			. '</style>';
	}

	private static function pill( string $text, string $tone = '' ): string {
		return '<span class="hvd-pill ' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	private static function bar( string $label, string $right, int $pct, string $tone = '' ): string {
		return '<div class="hvd-bar"><div class="t"><span>' . esc_html( $label ) . '</span><b>' . esc_html( $right ) . '</b></div><div class="hvd-track"><i class="' . esc_attr( $tone ) . '" style="width:' . max( 0, min( 100, $pct ) ) . '%"></i></div></div>';
	}

	private static function card_open( string $title, string $sub = '', string $label = '' ): string {
		return '<section class="hvacb-card"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '><h2>' . esc_html( $title ) . '</h2>' . ( '' !== $sub ? '<p class="hvd-sub">' . esc_html( $sub ) . '</p>' : '' );
	}

	public static function render(): void {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$staff    = (int) Scope::staff_id();
		$name     = trim( BusinessContext::get()->getName() );
		$user     = wp_get_current_user();
		$first    = trim( (string) strtok( (string) $user->display_name, ' ' ) );
		$greeting = DashboardInsights::greeting( (int) current_time( 'G' ) ) . ( '' !== $first ? ', ' . $first : '' );

		echo self::css() . '<div class="wrap hvacb-admin hvd">';
		ob_start();
		echo '<div class="hvd-top"><div><h1>' . esc_html( $greeting ) . '</h1><p>' . esc_html( '' !== $name ? sprintf( /* translators: 1 business name 2 date */ __( 'Here is how %1$s is doing · %2$s', 'hvacb' ), $name, wp_date( 'l j F' ) ) : wp_date( 'l j F' ) ) . '</p></div>';
		echo '<div class="hvacb-actions"><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=hvacb' ) ) . '">' . esc_html( $staff ? __( 'My bookings', 'hvacb' ) : __( 'All bookings', 'hvacb' ) ) . '</a></div></div>';

		$hd = (string) ob_get_clean();

		if ( $staff ) {
			echo $hd; // phpcs:ignore WordPress.Security.EscapeOutput -- built above from escaped parts
			self::checklist();
			self::staff_view( $staff );
			echo '</div>';
			return;
		}
		if ( ! DashboardData::has_bookings() ) {
			echo $hd; // phpcs:ignore WordPress.Security.EscapeOutput -- built above from escaped parts
			self::checklist();
			echo '<section class="hvacb-card"><h2>' . esc_html__( 'Your numbers will appear here', 'hvacb' ) . '</h2><p class="hvd-sub">' . esc_html__( 'As soon as the first booking comes in, you will see what was booked, what was paid, who needs a reply, and where more revenue can come from.', 'hvacb' ) . '</p></section></div>';
			return;
		}

		$cur = DashboardData::currency();
		$m   = static function ( $minor ) use ( $cur ) { return DashboardInsights::money( (int) $minor, $cur ); };
		$g   = DashboardData::growth();
		$sub = '' !== $name ? sprintf( /* translators: 1 business name 2 date */ __( 'Here is how %1$s is doing - %2$s', 'hvacb' ), $name, wp_date( 'l j F' ) ) : wp_date( 'l j F' );

		// Overview, Bookings and Payments are drawn from the date-range figures (see src/Analytics). Rewards and Insights keep the earlier cards until their own phase.
		\HVACB\Analytics\DashboardView::top( $greeting, $sub );
		self::checklist();
		
		\HVACB\Analytics\DashboardView::open( 'overview', true );
		\HVACB\Analytics\DashboardView::open( 'bookings', true );
		\HVACB\Analytics\DashboardView::open( 'payments', true );
		\HVACB\Analytics\DashboardView::open( 'rewards', true );
		\HVACB\Analytics\DashboardView::open( 'insights', true );
		\HVACB\Analytics\DashboardView::bottom();
		echo '</div>';
	}

	private static function checklist(): void {
		if ( ! current_user_can( 'hvacb_manage_business_profile' ) ) { return; }
		$list = DashboardRules::checklist( self::setup_facts() );
		if ( $list['done'] >= $list['total'] ) { return; }
		echo '<div class="hvacb-card" style="margin-bottom:16px"><div class="hvui-row"><h2>' . esc_html__( 'Finish setting up', 'hvacb' ) . '</h2><span class="hvacb-badge">' . esc_html( sprintf( /* translators: 1 done 2 total */ __( '%1$d of %2$d done', 'hvacb' ), $list['done'], $list['total'] ) ) . '</span></div>';
		echo '<div class="hvui-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $list['percent'] . '"><span style="width:' . (int) $list['percent'] . '%"></span></div><ul class="hvui-checklist">';
		foreach ( $list['steps'] as $s ) {
			echo '<li class="' . ( $s['done'] ? 'is-done' : '' ) . '"><span class="hvui-check" aria-hidden="true"></span>' . ( $s['done'] ? '<span>' . esc_html( $s['label'] ) . '</span>' : '<a href="' . esc_url( self::link_for( $s['key'] ) ) . '">' . esc_html( $s['label'] ) . '</a>' ) . '</li>';
		}
		echo '</ul></div>';
	}

	/** A team member sees only their own numbers and visits. */
	private static function staff_view( int $staff ): void {
		$tones = array( 'warn' => ' is-attention', 'bad' => ' is-problem' );
		echo '<div class="hvui-tiles">';
		foreach ( DashboardRules::cards( self::facts() ) as $c ) {
			$tone = (int) $c['value'] > 0 ? ( $tones[ $c['tone'] ] ?? '' ) : '';
			printf(
				'<a class="hvui-stat%2$s" href="%1$s"><div class="hvui-stat__label">%3$s</div><div class="hvui-stat__value">%4$d</div><div class="hvui-stat__note">%5$s</div></a>',
				esc_url( self::link_for( $c['key'] ) ), esc_attr( $tone ), esc_html( $c['label'] ), (int) $c['value'], esc_html( $c['hint'] )
			);
		}
		echo '</div>';
		$cur = DashboardData::currency();
		self::upcoming_card( $staff, static function ( $minor ) use ( $cur ) { return DashboardInsights::money( (int) $minor, $cur ); } );
	}

	private static function good_news( array $mo ): void {
		$now = $mo['this']['n']; $before = $mo['prev']['n'];
		if ( $before > 0 && $now > $before ) {
			echo '<div class="hvd-win"><strong>' . esc_html( sprintf( /* translators: 1 month */ __( 'More bookings than last month.', 'hvacb' ) ) ) . '</strong> ' . esc_html( sprintf( /* translators: 1 bookings this month 2 last month 3 month name */ __( '%1$d bookings so far in %3$s, against %2$d in %4$s.', 'hvacb' ), $now, $before, $mo['this_label'], $mo['prev_label'] ) ) . '</div>';
		}
	}

	private static function kpis( array $mo, array $g, callable $m ): void {
		$chg = static function ( $a, $b ) {
			$c = DashboardInsights::change( (float) $a, (float) $b );
			return '' === $c['text'] ? '' : '<span class="hvd-chip ' . esc_attr( 'none' === $c['tone'] ? '' : $c['tone'] ) . '">' . esc_html( $c['text'] ) . '</span>';
		};
		$vs    = ' ' . sprintf( /* translators: month name */ __( 'vs %s', 'hvacb' ), $mo['prev_label'] );
		$rate  = $g['customers'] > 0 ? (int) round( $g['repeaters'] / $g['customers'] * 100 ) : 0;
		$cards = array(
			array( __( 'Booked value', 'hvacb' ), $m( $mo['this']['booked'] ), $chg( $mo['this']['booked'], $mo['prev']['booked'] ), $m( $mo['prev']['booked'] ) . $vs ),
			array( __( 'Money collected', 'hvacb' ), $m( $mo['this']['paid'] ), $chg( $mo['this']['paid'], $mo['prev']['paid'] ), $m( $mo['prev']['paid'] ) . $vs ),
			array( __( 'Bookings', 'hvacb' ), (string) $mo['this']['n'], $chg( $mo['this']['n'], $mo['prev']['n'] ), $mo['prev']['n'] . $vs ),
			array( __( 'Repeat customers', 'hvacb' ), $rate . '%', '<span class="hvd-chip">' . esc_html( sprintf( /* translators: 1 repeaters 2 customers */ __( '%1$d of %2$d', 'hvacb' ), $g['repeaters'], $g['customers'] ) ) . '</span>', __( 'booked more than once', 'hvacb' ) ),
		);
		echo '<section class="hvd-kpis" aria-label="' . esc_attr__( 'Key numbers', 'hvacb' ) . '">';
		foreach ( $cards as $c ) {
			echo '<div class="hvd-kpi"><span class="l">' . esc_html( $c[0] ) . '</span><b>' . esc_html( $c[1] ) . '</b><em>' . $c[2] . '<span>' . esc_html( $c[3] ) . '</span></em></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- chip is built from escaped parts
		}
		echo '</section><p class="hvd-note">' . esc_html( sprintf( /* translators: 1 this month 2 last month */ __( '%1$s so far, compared with all of %2$s. Refunded, cancelled and test bookings are left out.', 'hvacb' ), $mo['this_label'], $mo['prev_label'] ) ) . '</p>';
	}

	private static function attention_card( array $a, callable $m ): void {
		$items = array();
		if ( $a['requests'] > 0 ) {
			$old     = $a['oldest_days'];
			$items[] = array( $a['requests'], __( 'Booking requests waiting for your reply', 'hvacb' ), $old >= 1 ? sprintf( /* translators: days */ _n( 'The oldest has waited %d day.', 'The oldest has waited %d days.', $old, 'hvacb' ), $old ) . ' ' . __( 'Customers book elsewhere if they hear nothing.', 'hvacb' ) : __( 'New requests. A quick reply wins the job.', 'hvacb' ), $old >= 2 ? 'bad' : 'warn', $old >= 2 ? __( 'Urgent', 'hvacb' ) : __( 'New', 'hvacb' ), __( 'Reply now', 'hvacb' ), self::link_for( 'requests' ) );
		}
		if ( $a['orders_stuck'] > 0 ) {
			$items[] = array( $a['orders_stuck'], __( 'Orders that need a person', 'hvacb' ), __( 'A payment or order did not finish by itself.', 'hvacb' ), 'bad', __( 'Urgent', 'hvacb' ), __( 'Look at them', 'hvacb' ), self::link_for( 'attention' ) );
		}
		if ( $a['to_collect_n'] > 0 ) {
			$items[] = array( $a['to_collect_n'], __( 'Confirmed bookings with money still to collect', 'hvacb' ), sprintf( /* translators: amount */ __( '%s in total. Send a reminder or record a payment.', 'hvacb' ), $m( $a['owed_minor'] ) ), 'warn', __( 'This week', 'hvacb' ), __( 'Collect', 'hvacb' ), self::link_for( 'unpaid' ) );
		}
		echo self::card_open( __( 'Needs your attention', 'hvacb' ), '', __( 'Needs your attention', 'hvacb' ) );
		if ( ! $items ) {
			echo '<p class="hvd-sub">' . esc_html__( 'Nothing needs you right now. New requests and payments to chase will show up here.', 'hvacb' ) . '</p>';
		} else {
			echo '<ul class="hvd-list">';
			foreach ( $items as $i ) {
				echo '<li><span class="hvd-num ' . ( 'bad' === $i[3] ? 'bad' : '' ) . '">' . (int) $i[0] . '</span><div class="hvd-main"><b>' . esc_html( $i[1] ) . '</b> ' . self::pill( $i[4], $i[3] ) . '<small>' . esc_html( $i[2] ) . '</small></div><a class="button" href="' . esc_url( $i[6] ) . '">' . esc_html( $i[5] ) . '</a></li>';
			}
			echo '</ul>';
		}
		echo '</section>';
	}

	private static function upcoming_card( int $staff, callable $m ): void {
		$rows = DashboardData::upcoming( $staff );
		echo self::card_open( __( 'Coming up this week', 'hvacb' ), '', __( 'Coming up this week', 'hvacb' ) );
		if ( ! $rows ) {
			echo '<p class="hvd-sub">' . esc_html__( 'No visits booked for the next 7 days.', 'hvacb' ) . '</p></section>';
			return;
		}
		echo '<ul class="hvd-list">';
		foreach ( $rows as $r ) {
			$ts      = strtotime( (string) $r['d'] );
			$service = trim( (string) preg_replace( '/\s+[\x{2014}-]\s+Covered by your plan.*$/u', '', (string) $r['service'] ) );
			if ( (int) $r['items'] > 1 ) { $service .= ' ' . sprintf( /* translators: number more */ __( '+ %d more', 'hvacb' ), (int) $r['items'] - 1 ); }
			$time    = $r['t'] ? wp_date( 'g:i A', strtotime( (string) $r['t'] ) ) : '';
			$amount  = (int) $r['entitlement_id'] > 0 ? __( 'Plan', 'hvacb' ) : ( $staff ? '' : $m( $r['total'] ) );
			echo '<li><div class="hvd-date"><i>' . esc_html( wp_date( 'D', $ts ) ) . '</i><b>' . esc_html( wp_date( 'j', $ts ) ) . '</b></div><div class="hvd-main"><b>' . esc_html( $service ) . '</b><small>' . esc_html( trim( $time . ' · ' . $r['customer'] . ( $r['staff'] ? ' · ' . sprintf( /* translators: team member */ __( 'with %s', 'hvacb' ), $r['staff'] ) : '' ), ' ·' ) ) . '</small></div><div style="text-align:right"><b>' . esc_html( $amount ) . '</b><br>' . self::pill( 'confirmed' === $r['st'] ? __( 'Confirmed', 'hvacb' ) : __( 'Requested', 'hvacb' ), 'confirmed' === $r['st'] ? 'on' : 'warn' ) . '</div></li>';
		}
		echo '</ul></section>';
	}

	private static function chart_card( callable $m ): void {
		$days = DashboardData::daily( 30 );
		$max  = max( 1, max( array_column( $days, 'v' ) ) );
		$best = null; $busy = null; $last = '';
		foreach ( $days as $d ) {
			if ( null === $best || $d['v'] > $best['v'] ) { $best = $d; }
			if ( null === $busy || $d['n'] > $busy['n'] ) { $busy = $d; }
			if ( $d['n'] > 0 ) { $last = $d['date']; }
		}
		echo self::card_open( __( 'Booked value, last 30 days', 'hvacb' ), __( 'The value of the bookings made each day. A taller bar is a bigger day.', 'hvacb' ), __( 'Bookings over time', 'hvacb' ) );
		if ( '' !== $last && $last < current_time( 'Y-m-d' ) ) {
			$gap = (int) floor( ( strtotime( current_time( 'Y-m-d' ) ) - strtotime( $last ) ) / DAY_IN_SECONDS );
			if ( $gap >= 3 ) { echo '<div class="hvd-callout" style="margin:0 0 12px">' . esc_html( sprintf( /* translators: date */ __( 'No new bookings since %s.', 'hvacb' ), wp_date( 'j M', strtotime( $last ) ) ) ) . '</div>'; }
		}
		echo '<div class="hvd-bars" role="img" aria-label="' . esc_attr__( 'Booked value for each of the last 30 days', 'hvacb' ) . '">';
		foreach ( $days as $d ) {
			$h   = $d['v'] > 0 ? max( 4, (int) round( $d['v'] / $max * 148 ) ) : 2;
			$cls = $d['v'] <= 0 ? 'z' : ( $d['v'] === $best['v'] ? 'best' : '' );
			echo '<span class="' . esc_attr( $cls ) . '" style="height:' . (int) $h . 'px" title="' . esc_attr( wp_date( 'j M', strtotime( $d['date'] ) ) . ': ' . $d['n'] . ' bookings, ' . $m( $d['v'] ) ) . '"></span>';
		}
		echo '</div><div class="hvd-axis"><span>' . esc_html( wp_date( 'j M', strtotime( $days[0]['date'] ) ) ) . '</span><span>' . esc_html( wp_date( 'j M', strtotime( $days[15]['date'] ) ) ) . '</span><span>' . esc_html( wp_date( 'j M', strtotime( $days[29]['date'] ) ) ) . '</span></div>';
		if ( $best['v'] > 0 ) {
			echo '<p class="hvd-note" style="margin:12px 0 0">' . esc_html( sprintf( /* translators: 1 date 2 amount 3 date 4 count */ __( 'Best day: %1$s, %2$s. Busiest day: %3$s, %4$d bookings.', 'hvacb' ), wp_date( 'j M', strtotime( $best['date'] ) ), $m( $best['v'] ), wp_date( 'j M', strtotime( $busy['date'] ) ), $busy['n'] ) ) . '</p>';
		}
		echo '</section>';
	}

	private static function pipeline_card(): void {
		$pl    = DashboardData::pipeline();
		$stages = array(
			array( __( 'Requested, waiting for you', 'hvacb' ), $pl['requested'], 'near' ),
			array( __( 'Confirmed, not started', 'hvacb' ), $pl['confirmed'], '' ),
			array( __( 'In progress', 'hvacb' ), $pl['in_progress'], '' ),
			array( __( 'Completed', 'hvacb' ), $pl['completed'], '' ),
			array( __( 'Completed and paid in full', 'hvacb' ), $pl['paid'], 'good' ),
		);
		$max = max( 1, max( array_column( $stages, 1 ) ) );
		echo self::card_open( __( 'Where your bookings are', 'hvacb' ), __( 'From first request to paid job.', 'hvacb' ), __( 'Booking pipeline', 'hvacb' ) );
		foreach ( $stages as $s ) { echo self::bar( $s[0], (string) $s[1], (int) round( $s[1] / $max * 100 ), $s[2] ); } // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in bar()
		echo '</section>';
	}

	private static function back_card( array $g, callable $m ): void {
		$plan   = $g['plans'];
		$total  = $g['repeat_v'] + $plan['v'];
		echo self::card_open( __( 'Revenue your system brings back', 'hvacb' ), __( 'Beyond the first order. A first order is not counted: those customers already wanted to buy from you.', 'hvacb' ), __( 'Revenue beyond first orders', 'hvacb' ) );
		if ( $total <= 0 && ! $g['referred'] ) {
			echo '<p class="hvd-sub" style="margin:0">' . esc_html__( 'Repeat bookings, service plans and referrals will be counted here as customers come back.', 'hvacb' ) . '</p></section>';
			return;
		}
		echo '<div class="hvd-back"><div class="hvd-hero"><span>' . esc_html__( 'Extra revenue', 'hvacb' ) . '</span><b>' . esc_html( $m( $total ) ) . '</b><p>' . esc_html__( 'Money from customers who came back, and from plans they bought.', 'hvacb' ) . '</p></div><div class="hvd-tiles">';
		$tile = static function ( string $v, string $t, string $n ) { echo '<div class="hvd-tile"><b>' . esc_html( $v ) . '</b><span>' . esc_html( $t ) . '</span><small>' . esc_html( $n ) . '</small></div>'; };
		$tile( $m( $g['repeat_v'] ), __( 'from customers coming back', 'hvacb' ), sprintf( /* translators: 1 bookings 2 customers */ _n( '%1$d repeat booking from %2$d customer.', '%1$d repeat bookings from %2$d customers.', $g['repeat_n'], 'hvacb' ), $g['repeat_n'], $g['repeat_c'] ) );
		if ( $g['plans_on'] ) {
			$tile( $m( $plan['v'] ), __( 'from service plans sold', 'hvacb' ), sprintf( /* translators: customers */ _n( '%d customer paid in advance.', '%d customers paid in advance.', $plan['n'], 'hvacb' ), $plan['n'] ) );
			$tile( (string) $plan['visits'], __( 'visits booked under plans', 'hvacb' ), __( 'These customers are tied in and will come back.', 'hvacb' ) );
		}
		if ( $g['referred'] > 0 ) { $tile( (string) $g['referred'], __( 'customers referred by friends', 'hvacb' ), __( 'People who came through a friend\'s code.', 'hvacb' ) ); }
		echo '</div></div></section>';
	}

	private static function order_card( array $g, string $cur ): void {
		$tiers = DashboardData::booster_levels();
		$lv    = DashboardInsights::order_levels( $g['values'], $tiers, $cur );
		if ( ! $lv['rows'] ) { return; }
		$m = static function ( $minor ) use ( $cur ) { return DashboardInsights::money( (int) $minor, $cur ); };
		echo self::card_open( __( 'Make each order bigger', 'hvacb' ), sprintf( /* translators: amount */ __( 'Your Order Booster starts rewarding customers at %s. This is where your bookings land.', 'hvacb' ), $m( $lv['first'] ) ), __( 'Make each order bigger', 'hvacb' ) );
		foreach ( $lv['rows'] as $r ) {
			echo self::bar( $r['label'], sprintf( _n( '%d booking', '%d bookings', $r['count'], 'hvacb' ), $r['count'] ), $r['w'], 'reward' === $r['tone'] ? 'good' : $r['tone'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in bar()
		}
		if ( $lv['near_count'] > 0 ) {
			$gap = max( 0, $lv['first'] - $lv['near_avg'] );
			echo '<div class="hvd-callout"><strong>' . esc_html( sprintf( _n( '%d booking finished just under your first reward.', '%d bookings finished just under your first reward.', $lv['near_count'], 'hvacb' ), $lv['near_count'] ) ) . '</strong> ' . esc_html( sprintf( /* translators: amount */ __( 'Showing customers "add %s more and unlock your reward" at checkout could move them up.', 'hvacb' ), $m( $gap ) ) ) . '</div>';
		}
		echo '</section>';
	}

	private static function insights_card( array $g, string $cur ): void {
		$list = DashboardInsights::insights( array(
			'services' => $g['services'], 'pairs' => $g['pairs'], 'single_n' => $g['mix']['single_n'], 'single_avg' => $g['mix']['single_avg'], 'multi_n' => $g['mix']['multi_n'], 'multi_avg' => $g['mix']['multi_avg'], 'weekdays' => $g['weekdays'], 'total' => $g['weekday_n'],
		), $cur );
		echo self::card_open( __( 'Worked out for you', 'hvacb' ), __( 'Things you would never have to add up yourself.', 'hvacb' ), __( 'Insights', 'hvacb' ) );
		if ( ! $list ) {
			echo '<p class="hvd-sub" style="margin:0">' . esc_html__( 'Insights appear here once there are enough bookings to say something useful.', 'hvacb' ) . '</p>';
		} else {
			echo '<ul class="hvd-list">';
			foreach ( $list as $i ) { echo '<li><div class="hvd-main"><b>' . esc_html( $i['title'] ) . '</b><small>' . esc_html( $i['note'] ) . '</small></div></li>'; }
			echo '</ul>';
		}
		echo '</section>';
	}

	private static function programs_card( array $g ): void {
		$on   = DashboardData::programs();
		$rows = array(
			array( __( 'Friend referrals', 'hvacb' ), $on['referrals'], __( 'Customers earn points for every friend they bring.', 'hvacb' ), 'marketing' ),
			array( __( 'We miss you offer', 'hvacb' ), $on['winback'], __( 'A reward to bring back customers who have gone quiet.', 'hvacb' ), 'marketing' ),
			array( __( 'Customer reviews', 'hvacb' ), $on['reviews'], sprintf( /* translators: number of completed jobs */ _n( 'Ask for a review after the job. %d job completed so far.', 'Ask for a review after the job. %d jobs completed so far.', $g['completed'], 'hvacb' ), $g['completed'] ), 'reputation' ),
		);
		echo self::card_open( __( 'Ways to earn more', 'hvacb' ), __( 'Already built for you. Each one brings customers back or makes orders bigger.', 'hvacb' ), __( 'Ways to earn more', 'hvacb' ) );
		echo '<ul class="hvd-list">';
		foreach ( $rows as $r ) {
			echo '<li><div class="hvd-main"><b>' . esc_html( $r[0] ) . '</b> ' . self::pill( $r[1] ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ), $r[1] ? 'on' : '' ) . '<small>' . esc_html( $r[2] ) . '</small></div><a class="button" href="' . esc_url( self::link_for( $r[3] ) ) . '">' . esc_html( $r[1] ? __( 'Manage', 'hvacb' ) : __( 'Turn on', 'hvacb' ) ) . '</a></li>';
		}
		echo '</ul></section>';
	}

	private static function money_card( array $mo, array $att, callable $m ): void {
		$booked = max( 1, $mo['this']['booked'] );
		$paid   = min( 100, (int) round( $mo['this']['paid'] / $booked * 100 ) );
		$owed   = min( 100 - $paid, (int) round( $att['owed_minor'] / $booked * 100 ) );
		echo self::card_open( sprintf( /* translators: month */ __( 'Money in %s', 'hvacb' ), $mo['this_label'] ), __( 'What was booked, what came in, what is still owed.', 'hvacb' ), __( 'Money', 'hvacb' ) );
		echo '<div class="hvd-split"><span style="width:' . (int) $paid . '%;background:#15803D"></span><span style="width:' . (int) $owed . '%;background:#F2A33A"></span></div>';
		echo '<dl class="hvd-dl"><dt>' . esc_html__( 'Booked', 'hvacb' ) . '</dt><dd>' . esc_html( $m( $mo['this']['booked'] ) ) . '</dd><dt>' . esc_html__( 'Collected', 'hvacb' ) . '</dt><dd>' . esc_html( $m( $mo['this']['paid'] ) ) . '</dd><dt>' . esc_html__( 'To collect (confirmed bookings)', 'hvacb' ) . '</dt><dd>' . esc_html( $m( $att['owed_minor'] ) ) . '</dd></dl>';
		echo '</section>';
	}

	private static function services_card( array $g ): void {
		$list = array_slice( $g['services'], 0, 5 );
		if ( ! $list ) { return; }
		$cur = DashboardData::currency();
		$max = max( 1, max( array_column( $list, 'count' ) ) );
		echo self::card_open( __( 'Your best services', 'hvacb' ), __( 'Most booked, with the money each brought in.', 'hvacb' ), __( 'Top services', 'hvacb' ) );
		foreach ( $list as $s ) { echo self::bar( $s['name'], sprintf( /* translators: 1 bookings 2 amount */ __( '%1$d bookings · %2$s', 'hvacb' ), $s['count'], DashboardInsights::money( $s['revenue_minor'], $cur ) ), (int) round( $s['count'] / $max * 100 ) ); } // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in bar()
		echo '</section>';
	}

	private static function team_card( array $g ): void {
		if ( ! $g['team'] ) { return; }
		$max = max( 1, max( array_map( 'intval', array_column( $g['team'], 'next7' ) ) ) );
		echo self::card_open( __( 'Your team', 'hvacb' ), __( 'Who has what coming up in the next 7 days.', 'hvacb' ), __( 'Team', 'hvacb' ) );
		echo '<ul class="hvd-list">';
		foreach ( $g['team'] as $t ) {
			$words = preg_split( '/\s+/', trim( (string) $t['name'] ) );
			$init  = strtoupper( mb_substr( (string) ( $words[0] ?? '' ), 0, 1 ) . mb_substr( (string) ( $words[1] ?? '' ), 0, 1 ) );
			echo '<li><span class="hvd-avatar">' . esc_html( $init ) . '</span><div class="hvd-main"><b>' . esc_html( $t['name'] ) . '</b><small>' . esc_html( sprintf( /* translators: 1 visits this week 2 jobs so far */ __( '%1$d this week · %2$d bookings so far', 'hvacb' ), (int) $t['next7'], (int) $t['jobs'] ) ) . '</small><div class="hvd-track" style="margin-top:6px"><i style="width:' . (int) round( (int) $t['next7'] / $max * 100 ) . '%"></i></div></div></li>';
		}
		echo '</ul><a href="' . esc_url( self::link_for( 'team' ) ) . '">' . esc_html__( 'Manage team', 'hvacb' ) . '</a></section>';
	}

	private static function customers_card( array $g ): void {
		if ( $g['customers'] < 1 ) { return; }
		$pct = (int) round( $g['repeaters'] / $g['customers'] * 100 );
		echo self::card_open( __( 'Your customers', 'hvacb' ), __( 'Are people coming back?', 'hvacb' ), __( 'Customers', 'hvacb' ) );
		echo '<div style="display:flex;gap:18px;align-items:center"><div class="hvd-donut" style="background:conic-gradient(var(--ui-ink) ' . (int) ( $pct * 3.6 ) . 'deg,#E3E8F1 0)"><b>' . (int) $pct . '%</b></div><div><strong>' . esc_html( sprintf( /* translators: 1 repeat customers 2 customers */ __( '%1$d of %2$d', 'hvacb' ), $g['repeaters'], $g['customers'] ) ) . '</strong> ' . esc_html__( 'customers have booked more than once.', 'hvacb' ) . '<br><span class="hvd-sub">' . esc_html__( 'Plans and rewards help this number grow.', 'hvacb' ) . '</span></div></div>';
		echo '</section>';
	}
}
