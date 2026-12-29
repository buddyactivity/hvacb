<?php
namespace HVACB\Analytics;

use HVACB\Admin\DashboardData;

defined( 'ABSPATH' ) || exit;

/** The page frame of the Owner Dashboard: sticky date controls, section navigation, and the section shells the script fills. */
final class DashboardView {
	const ICONS = array(
		'overview' => '<path d="M3 12l9-8 9 8M5 10v10h14V10"/>',
		'bookings' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
		'payments' => '<rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 11h20"/>',
		'rewards'  => '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>',
		'insights' => '<path d="M9 18h6M10 21h4M12 3a6 6 0 00-4 10.5c.7.7 1 1.5 1 2.5h6c0-1 .3-1.8 1-2.5A6 6 0 0012 3z"/>',
	);

	private static function sections(): array {
		return array(
			'overview' => array( __( 'Business Overview', 'hvacb' ), __( 'How the business is doing', 'hvacb' ), '#2563EB', __( 'Overview', 'hvacb' ) ),
			'bookings' => array( __( 'Bookings & Service Performance', 'hvacb' ), __( 'What was booked, done and lost', 'hvacb' ), '#4F8FA8', __( 'Bookings', 'hvacb' ) ),
			'payments' => array( __( 'Orders & Payments', 'hvacb' ), __( 'Money in, money still due', 'hvacb' ), '#059669', __( 'Orders', 'hvacb' ) ),
			'rewards'  => array( __( 'Rewards & Customer Loyalty', 'hvacb' ), __( 'Revenue the rewards bring back', 'hvacb' ), '#7C3AED', __( 'Rewards', 'hvacb' ) ),
			'insights' => array( __( 'Business Insights & Opportunities', 'hvacb' ), __( 'Where to look next', 'hvacb' ), '#64748B', __( 'Insights', 'hvacb' ) ),
		);
	}

	private static function page_exists( string $slug ): bool {
		global $submenu;
		foreach ( (array) ( $submenu['hvacb'] ?? array() ) as $item ) {
			if ( isset( $item[2] ) && $slug === $item[2] ) { return true; }
		}
		return false;
	}

	private static function chev(): string {
		return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>';
	}

	/** Controls, navigation, notices, attention tiles. Call once, first. */
	public static function top( string $greeting, string $sub ): void {
		$first = Metrics::first_date();
		$cfg   = array(
			'rest'      => esc_url_raw( rest_url( HVACB_REST_NAMESPACE . '/dashboard' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'today'     => current_time( 'Y-m-d' ),
			'dataStart' => $first,
			'currency'  => DashboardData::currency(),
			'links'     => array(
				'requests' => add_query_arg( array( 'page' => 'hvacb', 'confirmation' => 'requested' ), admin_url( 'admin.php' ) ),
				'bookings' => admin_url( 'admin.php?page=hvacb' ),
				'unpaid'   => admin_url( 'admin.php?page=hvacb' ),
				'payments' => self::page_exists( 'hvacb-payments' ) ? admin_url( 'admin.php?page=hvacb-payments' ) : admin_url( 'admin.php?page=hvacb' ),
				'services' => admin_url( 'admin.php?page=hvacb-catalogue' ),
				'team'     => admin_url( 'admin.php?page=hvacb-team' ),
				'plans'    => admin_url( 'admin.php?page=hvacb-plans' ),
				'rewards'    => admin_url( 'admin.php?page=hvacb-rewards-settings' ),
				'marketing'  => admin_url( 'admin.php?page=hvacb-marketing' ),
				'reputation' => admin_url( 'admin.php?page=hvacb-reputation' ),
			),
		);
		$ver = defined( 'HVACB_VERSION' ) ? HVACB_VERSION : '1';
		echo '<link rel="stylesheet" href="' . esc_url( HVACB_URL . 'assets/css/hvacb-dashboard.css?ver=' . rawurlencode( $ver . '.' . (int) @filemtime( dirname( __DIR__, 2 ) . '/assets/css/hvacb-dashboard.css' ) ) ) . '">';
		echo '<div class="hvx" id="hvx">';
		echo '<header class="top"><div class="bar"><div class="brand"><b>' . esc_html__( 'Dashboard', 'hvacb' ) . '</b><span>' . esc_html__( 'One page for the whole business', 'hvacb' ) . '</span></div><div class="ctl">';
		echo '<div class="pop"><button type="button" class="btn" data-pop="hvx-pdate" aria-expanded="false" aria-haspopup="true"><span id="hvx-ctl">&hellip;</span>' . self::chev() . '</button><div class="panel" id="hvx-pdate" hidden></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static markup
		echo '<div class="pop"><button type="button" class="btn" data-pop="hvx-pcmp" aria-expanded="false" aria-haspopup="true"><span id="hvx-cmp">&hellip;</span>' . self::chev() . '</button><div class="panel" id="hvx-pcmp" hidden></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static markup
		echo '<button type="button" class="btn" data-act="collapse">' . esc_html__( 'Collapse or expand all', 'hvacb' ) . '</button></div></div>';
		echo '<nav class="nav" id="hvx-nav" aria-label="' . esc_attr__( 'Dashboard sections', 'hvacb' ) . '">';
		foreach ( self::sections() as $k => $s ) {
			echo '<a href="#sec-' . esc_attr( $k ) . '" data-nav="' . esc_attr( $k ) . '" style="--navc:' . esc_attr( $s[2] ) . '"><i></i>' . esc_html( $s[3] ) . '</a>';
		}
		echo '</nav></header>';
		echo '<div class="hello2"><div><h1 style="font-size:26px;color:#0F172A;font-weight:650;letter-spacing:-.02em">' . esc_html( $greeting ) . '</h1><p>' . esc_html( $sub ) . '</p></div></div>';
		echo '<div id="hvx-notes" role="status" aria-live="polite" style="display:flex;flex-direction:column;gap:8px;margin:0 0 14px"></div><div id="hvx-attn" style="margin:0 0 22px"></div>';
		echo '<script>window.HVACB_DASH=' . wp_json_encode( $cfg ) . ';</script>';
		echo '<div class="wrap2">';
	}

	/** A section opened for the script to fill (script-drawn) or for server-drawn content (call close() after). */
	public static function open( string $key, bool $scripted ): void {
		$s = self::sections()[ $key ];
		echo '<section class="sec" id="sec-' . esc_attr( $key ) . '" data-s="' . esc_attr( $key ) . '" aria-labelledby="h-' . esc_attr( $key ) . '"><div class="sec-head"><span class="ico"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . self::ICONS[ $key ] . '</svg></span><div class="grow"><h2 id="h-' . esc_attr( $key ) . '">' . esc_html( $s[0] ) . '</h2><div class="sub">' . esc_html( $s[1] ) . '</div></div><button type="button" class="tog" data-tog="' . esc_attr( $key ) . '" aria-expanded="true">' . esc_html__( 'Hide', 'hvacb' ) . ' ' . self::chev() . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static markup
		echo '<div class="sec-body"' . ( $scripted ? ' id="hvx-b-' . esc_attr( $key ) . '"' : '' ) . '>';
		if ( $scripted ) { echo '</div></section>'; }
	}

	public static function close(): void {
		echo '</div></section>';
	}

	/** Closes the page and loads the scripts. Call last. */
	public static function bottom(): void {
		$ver = defined( 'HVACB_VERSION' ) ? HVACB_VERSION : '1';
		echo '</div><div class="toast" id="hvx-toast" hidden role="status"></div></div>';
		echo '<script src="' . esc_url( HVACB_URL . 'assets/js/hvacb-dash-charts.js?ver=' . rawurlencode( $ver . '.' . (int) @filemtime( dirname( __DIR__, 2 ) . '/assets/js/hvacb-dash-charts.js' ) ) ) . '"></script><script src="' . esc_url( HVACB_URL . 'assets/js/hvacb-dashboard.js?ver=' . rawurlencode( $ver . '.' . (int) @filemtime( dirname( __DIR__, 2 ) . '/assets/js/hvacb-dashboard.js' ) ) ) . '"></script>';
	}
}
