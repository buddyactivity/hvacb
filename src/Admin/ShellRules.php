<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * The shape of the admin menu: a few sections in the business's own words, each with tabs.
 * Each section is one sidebar entry that opens to show its tabs. A tab is one of our own screens (its page slug) or a page of an installed plugin shown under our name
 * (a key starting "x-", described in external()). Pure: it is handed the tabs the current user can open
 * and returns what to show.
 */
final class ShellRules {
	/** section key => label, then its tabs in order (tab key => tab label). Section names are kept short so each fits on one line in the sidebar. */
	public static function sections(): array {
		return array(
			'today' => array( 'label' => 'Today', 'icon' => 'dashicons-calendar-alt', 'tabs' => array(
				'hvacb-dashboard' => 'Dashboard', 'hvacb' => 'Bookings', 'hvacb-inbox' => 'Inbox', 'hvacb-my-hours' => 'My hours' ) ),
			'people' => array( 'label' => 'Customers', 'icon' => 'dashicons-groups', 'tabs' => array(
				'x-customers' => 'Customers', 'hvacb-reputation' => 'Reputation' ) ),
			'money' => array( 'label' => 'Sales & money', 'icon' => 'dashicons-money-alt', 'tabs' => array(
				'x-orders' => 'Orders', 'x-subscriptions' => 'Subscriptions', 'hvacb-payments-to-check' => 'Payments to check' ) ),
			'products' => array( 'label' => 'Catalogue', 'icon' => 'dashicons-products', 'tabs' => array(
				'hvacb-catalogue' => 'Services', 'hvacb-plans' => 'Plans', 'x-products' => 'Products and stock' ) ),
			'grow' => array( 'label' => 'Marketing', 'icon' => 'dashicons-megaphone', 'tabs' => array(
				'hvacb-marketing' => 'Marketing', 'x-email-designer' => 'Email designer', 'hvacb-rewards-settings' => 'Rewards' ) ),
			'team' => array( 'label' => 'Team & access', 'icon' => 'dashicons-admin-users', 'tabs' => array(
				'hvacb-team' => 'Team', 'hvacb-permissions' => 'Permissions', 'hvacb-activity-log' => 'Activity log' ) ),
			'setup' => array( 'label' => 'Settings', 'icon' => 'dashicons-admin-generic', 'tabs' => array(
				'hvacb-booking-rules' => 'Booking rules', 'hvacb-payments' => 'Booking payments', 'x-payment-methods' => 'Payment methods',
				'hvacb-notifications' => 'Messages & alerts', 'hvacb-storefront' => 'Storefront', 'hvacb-business' => 'Business profile', 'hvacb-terminology' => 'Wording' ) ),
		);
	}

	/**
	 * Pages of installed plugins that appear as our tabs. key => page (the ?page= value), query (extra arguments),
	 * hash (the plugin's own in-page route), cap (who may see the tab; the plugin still applies its own checks).
	 * Routes are those of FluentCart 2.2.0, MailerPress and Bit CRM as installed on the test site.
	 */
	public static function external(): array {
		return array(
			'x-customers'       => array( 'page' => 'bit-crm-sales-marketing-automation', 'query' => '', 'hash' => '#/contacts', 'cap' => 'hvacb_manage_customers' ),
			'x-orders'          => array( 'page' => 'fluent-cart', 'query' => '', 'hash' => '#/orders', 'cap' => 'hvacb_manage_payments' ),
			'x-subscriptions'   => array( 'page' => 'fluent-cart', 'query' => '', 'hash' => '#/subscriptions', 'cap' => 'hvacb_manage_payments' ),
			'x-products'        => array( 'page' => 'fluent-cart', 'query' => '', 'hash' => '#/products', 'cap' => 'hvacb_manage_services' ),
			'x-email-designer'  => array( 'page' => 'mailerpress/campaigns.php', 'query' => 'path=%2Fhome%2Fcampaigns', 'hash' => '', 'cap' => 'hvacb_manage_campaigns' ),
			'x-payment-methods' => array( 'page' => 'fluent-cart', 'query' => '', 'hash' => '#/settings/payments', 'cap' => 'hvacb_manage_business_profile' ),
		);
	}

	/** The address of a tab: our own screens by page slug, plugin pages tagged with the section they were opened from. */
	public static function tab_url( string $key, string $section ): string {
		$ext = self::external();
		if ( ! isset( $ext[ $key ] ) ) { return 'admin.php?page=' . $key;
		}
		$e = $ext[ $key ];
		return 'admin.php?page=' . rawurlencode( $e['page'] ) . ( '' !== $e['query'] ? '&' . $e['query'] : '' ) . '&hvsec=' . $section . $e['hash'];
	}

	/**
	 * What this user sees.
	 *
	 * @param string[] $openable tab keys the user may open
	 * @return array<string,array{label:string,icon:string,landing:string,tabs:array<string,string>}> only sections with at least one openable tab
	 */
	public static function visible( array $openable ): array {
		$out = array();
		foreach ( self::sections() as $key => $sec ) {
			$tabs = array_intersect_key( $sec['tabs'], array_flip( $openable ) );
			if ( ! $tabs ) { continue;
			}
			$out[ $key ] = array( 'label' => $sec['label'], 'icon' => $sec['icon'], 'landing' => (string) array_key_first( $tabs ), 'tabs' => $tabs );
		}
		return $out;
	}

	/** The section one of our screens belongs to, '' when it is not one of ours. */
	public static function section_of( string $slug ): string {
		foreach ( self::sections() as $key => $sec ) {
			if ( isset( $sec['tabs'][ $slug ] ) ) { return $key;
			}
		}
		return '';
	}

	/** The section to show above a plugin page: the one it was opened from, if that section really lists the page. */
	public static function section_for_page( string $page, string $hint ): string {
		$secs = self::sections();
		if ( '' === $hint || ! isset( $secs[ $hint ] ) ) { return '';
		}
		foreach ( self::external() as $key => $e ) {
			if ( $e['page'] === $page && isset( $secs[ $hint ]['tabs'][ $key ] ) ) { return $hint;
			}
		}
		return '';
	}

	/** The tab a plugin page belongs to within a section, '' when none. Used to light up the right sidebar entry. */
	public static function tab_for_page( string $page, string $section ): string {
		$secs = self::sections();
		if ( ! isset( $secs[ $section ] ) ) { return '';
		}
		foreach ( self::external() as $key => $e ) {
			if ( $e['page'] === $page && isset( $secs[ $section ]['tabs'][ $key ] ) ) { return $key;
			}
		}
		return '';
	}

	/** The business view (our menu, our look) applies to everyone on the team, including administrators, unless an administrator chose the technical view. */
	public static function business_view( bool $is_team, bool $is_admin, bool $technical ): bool {
		return $is_team && ! ( $is_admin && $technical );
	}
}
