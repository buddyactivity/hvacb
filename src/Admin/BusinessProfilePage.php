<?php
namespace HVACB\Admin;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;
use HVACB\Core\BusinessProfileRules;
use HVACB\Storefront\Settings;

defined( 'ABSPATH' ) || exit;

/** HVACB > Business profile: the type of business and the details every page and email uses. */
final class BusinessProfilePage {
	const PAGE  = 'hvacb-business';
	const CAP   = 'hvacb_manage_business_profile'; // owner tier only, like terminology and team logins
	const NONCE = 'hvacb_business';
	const LOGO_OPTION = 'hvacb_business_logo_id'; // the one business logo (a media-library image), passed on to the store and the customer records
	const CAP_CONTACT = 'hvacb_manage_settings'; // managers keep the everyday contact details; the owner keeps identity and address

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 11 ); // right under All Bookings
		add_action( 'admin_post_hvacb_business_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_hvacb_business_resync', array( __CLASS__, 'resync' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Business profile', 'hvacb' ), __( 'Business profile', 'hvacb' ), self::CAP_CONTACT, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function back( array $args ): void {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP_CONTACT ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		global $wpdb;
		$owner = current_user_can( self::CAP );
		$in    = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $owner ) {
			// A manager changes the everyday contact details only; identity and address stay as they are.
			$cur = BusinessContext::get();
			$in  = array_merge( $in, array(
				'business_type' => $cur->type(), 'name' => $cur->getName(), 'address_line1' => $cur->getAddress(), 'address_line2' => $cur->getAddressLine2(),
				'address_area' => $cur->getArea(), 'city' => $cur->getCity(), 'state' => $cur->getState(), 'postal_code' => $cur->getPostalCode(),
				'country' => $cur->getCountry(), 'service_locations' => BusinessConfiguration::service_locations(),
			) );
		}
		$res = BusinessProfileRules::clean( $in, BusinessConfiguration::industries() );
		if ( $res['errors'] ) {
			self::back( array( 'error' => rawurlencode( implode( ' ', $res['errors'] ) ) ) );
		}
		// Instagram profile link: shown on the storefront "Follow on Instagram" card. Empty hides the card.
		$instagram = isset( $_POST['instagram_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['instagram_url'] ) ) ) ) : '';
		update_option( \HVACB\Storefront\Brand::INSTAGRAM_OPTION, $instagram, false );
		$v     = $res['values'];
		$locations = $v['service_locations'];
		unset( $v['service_locations'] );
		// The public contact details are kept once, here, and passed on to the storefront.
		Settings::save( array( 'profile' => array_merge(
			array( 'phone' => $v['phone'], 'email' => $v['email'] ),
			array_intersect_key( (array) ( $in['profile'] ?? array() ), array_flip( array( 'whatsapp', 'area', 'map_url' ) ) )
		) ) );
		if ( ! $owner ) {
			$mine = BusinessContext::business_id();
			if ( $mine ) {
				$wpdb->update( $wpdb->prefix . 'hvacb_businesses', array_intersect_key( $v, array_flip( array( 'email', 'phone', 'website', 'google_business_profile_url' ) ) ) + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $mine ) );
			}
			BusinessContext::set_business_id( BusinessContext::business_id() );
			self::push_to_crm( $v, false );
			self::back( array( 'saved' => 1 ) );
		}
		$table = $wpdb->prefix . 'hvacb_businesses';
		$now   = current_time( 'mysql', true );
		$id    = BusinessContext::business_id();
		if ( $id && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $id ) ) ) {
			$wpdb->update( $table, $v + array( 'updated_at' => $now ), array( 'id' => $id ) );
		} else {
			$slug = sanitize_title( $v['name'] ) ?: 'business';
			$wpdb->insert( $table, $v + array( 'slug' => $slug . '-' . wp_rand( 100, 999 ), 'status' => 'active', 'owner_user_id' => get_current_user_id(), 'timezone' => wp_timezone_string(), 'currency' => self::store_currency(), 'created_at' => $now, 'updated_at' => $now ) );
			BusinessContext::set_business_id( (int) $wpdb->insert_id );
		}
		BusinessContext::set_type( $v['business_type'] );
		$cfg  = BusinessConfiguration::get();
		$caps = $cfg['capabilities'];
		$caps['service_locations'] = $locations; // the owner's choice always wins over the industry's starting value
		// A new industry takes its starting words (terminology = array() means "use the defaults"); feature switches stay.
		$terms = $cfg['industry'] !== $v['business_type'] ? array() : $cfg['terminology'];
		BusinessConfiguration::save( array( 'industry' => $v['business_type'], 'capabilities' => $caps, 'terminology' => $terms ) );
		BusinessContext::set_business_id( BusinessContext::business_id() ); // clears the cached copy
		update_option( self::LOGO_OPTION, isset( $_POST['logo_id'] ) ? absint( $_POST['logo_id'] ) : 0, false ); // phpcs:ignore WordPress.Security.NonceVerification -- nonce checked above
		self::push_to_store( $v );
		self::push_to_crm( $v, true );
		self::back( array( 'saved' => 1 ) );
	}

	/** The store's own record of the business (FluentCart store settings) follows this profile, so the storefront, invoices and emails say the same thing. Only filled values are passed on. */
	private static function push_to_store( array $v ): void {
		$s = get_option( 'fluent_cart_store_settings', array() );
		if ( ! is_array( $s ) ) {
			return;
		}
		$map = array(
			'store_name' => $v['name'], 'company_name' => $v['name'], 'store_address1' => $v['address_line1'], 'store_address2' => $v['address_line2'],
			'store_city' => $v['city'], 'store_postcode' => $v['postal_code'], 'store_country' => $v['country'],
		);
		foreach ( $map as $k => $val ) {
			if ( '' !== (string) $val ) {
				$s[ $k ] = (string) $val;
			}
		}
		$logo = self::logo_url();
		if ( '' !== $logo ) {
			// FluentCart's own Store Logo field keeps id, url and title; a bare address leaves its picker with a broken image.
			$lid = (int) get_option( self::LOGO_OPTION, 0 );
			$s['store_logo'] = array( 'id' => (string) $lid, 'url' => $logo, 'title' => (string) get_the_title( $lid ) );
		}
		update_option( 'fluent_cart_store_settings', $s );
	}

	/** The currency set in the store (FluentCart store settings), as three capital letters; '' when the store has none. The business record only follows it, nothing is assumed here. */
	private static function store_currency(): string {
		$s = get_option( 'fluent_cart_store_settings', array() );
		$c = is_array( $s ) ? (string) ( $s['currency'] ?? '' ) : '';
		return 1 === preg_match( '/^[A-Za-z]{3}$/', $c ) ? strtoupper( $c ) : '';
	}

	/** The chosen business logo as an address; '' when none is chosen. */
	private static function logo_url(): string {
		$id = (int) get_option( self::LOGO_OPTION, 0 );
		$u  = $id ? wp_get_attachment_image_url( $id, 'full' ) : '';
		return $u ? (string) $u : '';
	}

	/** What the customer records should hold. Contact details always; identity (name, address, logo) only when the owner saved. */
	private static function crm_values( array $v, bool $identity ): array {
		$out = array(
			'email'         => (string) $v['email'],
			'website'       => (string) $v['website'],
			'mobile_number' => '' !== (string) $v['phone'] ? (string) \HVACB\Support\PhoneNormalizer::normalize( (string) $v['phone'] ) : '',
		);
		if ( $identity ) {
			$country = (string) $v['country'];
			$cname   = ( '' !== $country && class_exists( '\\Locale' ) ) ? (string) \Locale::getDisplayRegion( '-' . $country, 'en' ) : '';
			$out    += array(
				'name' => (string) $v['name'], 'street' => (string) $v['address_line1'], 'city' => (string) $v['city'], 'state' => (string) $v['state'],
				'postal_code' => (string) $v['postal_code'], 'country' => $cname !== $country ? $cname : '', 'logo_url' => self::logo_url(),
			);
		}
		return $out;
	}

	/** The customer records keep their own copy of the business details; keep it the same. Only filled values are passed on, and the section is only edited if it already exists. */
	private static function push_to_crm( array $v, bool $identity ): void {
		global $wpdb;
		$t = $wpdb->prefix . 'bit_crm_settings';
		if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$raw = $wpdb->get_var( "SELECT setting_value FROM {$t} WHERE setting_key = 'business_settings' LIMIT 1" ); // phpcs:ignore WordPress.DB
		$s   = null === $raw ? null : json_decode( (string) $raw, true );
		if ( ! is_array( $s ) ) {
			return;
		}
		foreach ( self::crm_values( $v, $identity ) as $k => $val ) {
			if ( '' !== $val ) {
				$s[ $k ] = $val;
			}
		}
		$wpdb->update( $t, array( 'setting_value' => wp_json_encode( $s ), 'updated_by' => get_current_user_id(), 'updated_at' => current_time( 'mysql' ) ), array( 'setting_key' => 'business_settings' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Plain labels of the details that no longer match this page, in the store settings or the customer records. */
	private static function drift(): array {
		global $wpdb;
		$b     = BusinessContext::get();
		$same  = static function ( $a, $c ): bool {
			return '' === trim( (string) $a ) || 0 === strcasecmp( trim( (string) $a ), trim( (string) $c ) );
		};
		$site  = static function ( $x ): string {
			return strtolower( trim( (string) preg_replace( '#^https?://(www\.)?#i', '', trim( (string) $x ) ), " /" ) );
		};
		$tel   = static function ( $mine, $theirs ): bool {
			$m = preg_replace( '/\D+/', '', (string) $mine );
			$t = preg_replace( '/\D+/', '', (string) $theirs );
			return strlen( $m ) < 7 || ( '' !== $t && substr( $t, -strlen( $m ) ) === $m );
		};
		$logo  = self::logo_url();
		$out   = array();
		$store = (array) get_option( 'fluent_cart_store_settings', array() );
		$sl    = $store['store_logo'] ?? '';
		$sl    = is_array( $sl ) ? (string) ( $sl['url'] ?? '' ) : (string) $sl;
		if ( ! $same( $b->getName(), $store['store_name'] ?? '' ) ) { $out['Business name'] = 1; }
		if ( ! $same( $b->getAddress(), $store['store_address1'] ?? '' ) || ! $same( $b->getCity(), $store['store_city'] ?? '' ) || ! $same( $b->getPostalCode(), $store['store_postcode'] ?? '' ) ) { $out['Address'] = 1; }
		if ( '' !== $logo && $logo !== $sl ) { $out['Logo'] = 1; }
		$t = $wpdb->prefix . 'bit_crm_settings';
		$raw = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ? $wpdb->get_var( "SELECT setting_value FROM {$t} WHERE setting_key = 'business_settings' LIMIT 1" ) : null; // phpcs:ignore WordPress.DB
		$c   = null === $raw ? null : json_decode( (string) $raw, true );
		if ( is_array( $c ) ) {
			if ( ! $same( $b->getName(), $c['name'] ?? '' ) ) { $out['Business name'] = 1; }
			if ( ! $same( $b->getEmail(), $c['email'] ?? '' ) ) { $out['Email'] = 1; }
			if ( ! $tel( $b->getPhone(), $c['mobile_number'] ?? '' ) ) { $out['Phone'] = 1; }
			if ( '' !== trim( (string) $b->getWebsite() ) && $site( $b->getWebsite() ) !== $site( $c['website'] ?? '' ) ) { $out['Website'] = 1; }
			if ( ! $same( $b->getAddress(), $c['street'] ?? '' ) || ! $same( $b->getCity(), $c['city'] ?? '' ) || ! $same( $b->getPostalCode(), $c['postal_code'] ?? '' ) ) { $out['Address'] = 1; }
			if ( '' !== $logo && $logo !== (string) ( $c['logo_url'] ?? '' ) ) { $out['Logo'] = 1; }
		}
		return array_keys( $out );
	}

	private static function drift_notice( bool $owner ): void {
		if ( ! $owner ) {
			return;
		}
		if ( isset( $_GET['synced'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Your store settings and customer records now match this page.', 'hvacb' ) . '</p></div>';
		}
		$d = self::drift();
		if ( ! $d ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Some details are different in your store settings or customer records:', 'hvacb' ) . '</strong> ' . esc_html( implode( ', ', $d ) ) . '.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_business_resync">';
		wp_nonce_field( self::NONCE );
		echo '<p><button class="button">' . esc_html__( 'Update them to match this page', 'hvacb' ) . '</button></p></form></div>';
	}

	/** Owner: make the store settings and the customer records say what this page says. */
	public static function resync(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$b = BusinessContext::get();
		$v = array(
			'name' => $b->getName(), 'email' => $b->getEmail(), 'phone' => $b->getPhone(), 'website' => $b->getWebsite(),
			'address_line1' => $b->getAddress(), 'address_line2' => $b->getAddressLine2(), 'city' => $b->getCity(), 'state' => $b->getState(),
			'postal_code' => $b->getPostalCode(), 'country' => $b->getCountry(),
		);
		self::push_to_store( $v );
		self::push_to_crm( $v, true );
		self::back( array( 'synced' => 1 ) );
	}

	private static function logo_row(): void {
		$id  = (int) get_option( self::LOGO_OPTION, 0 );
		$img = $id ? wp_get_attachment_image( $id, 'medium', false, array( 'style' => 'max-height:72px;width:auto' ) ) : '';
		echo '<tr><th scope="row">' . esc_html__( 'Logo', 'hvacb' ) . '</th><td><div id="hb-logo-prev">' . $img . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<input type="hidden" name="logo_id" id="hb-logo-id" value="' . (int) $id . '"><p><button type="button" class="button" id="hb-logo-pick">' . esc_html__( 'Choose logo', 'hvacb' ) . '</button> <button type="button" class="button-link" id="hb-logo-clear">' . esc_html__( 'Remove', 'hvacb' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Used on invoices and in your customer records. Saving passes it on.', 'hvacb' ) . '</p>';
		echo '<script>window.addEventListener("load",function(){var b=document.getElementById("hb-logo-pick"),r=document.getElementById("hb-logo-clear"),i=document.getElementById("hb-logo-id"),p=document.getElementById("hb-logo-prev"),f;if(!b||!window.wp||!wp.media)return;b.addEventListener("click",function(e){e.preventDefault();if(!f){f=wp.media({title:"Choose your logo",button:{text:"Use this logo"},multiple:false,library:{type:"image"}});f.on("select",function(){var a=f.state().get("selection").first().toJSON();i.value=a.id;var u=a.sizes&&a.sizes.medium?a.sizes.medium.url:a.url;p.innerHTML="<img alt=\"\" style=\"max-height:72px;width:auto\" src=\""+u+"\">";});}f.open();});r.addEventListener("click",function(e){e.preventDefault();i.value=0;p.innerHTML="";});});</script></td></tr>';
	}

	private static function field( string $name, string $label, string $value, string $type = 'text', string $hint = '', bool $ro = false ): void {
		printf( '<tr><th scope="row"><label for="hb-%1$s">%2$s</label></th><td><input class="regular-text" id="hb-%1$s" name="%1$s" type="%3$s" value="%4$s"%6$s>%5$s</td></tr>', esc_attr( $name ), esc_html( $label ), esc_attr( $type ), esc_attr( $value ), $hint ? '<p class="description">' . esc_html( $hint ) . '</p>' : '', $ro ? ' readonly' : '' );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP_CONTACT ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$owner = current_user_can( self::CAP );
		$b     = BusinessContext::get();
		$sp    = (array) Settings::get( 'profile', array() );
		if ( $owner ) {
			wp_enqueue_media();
		}
		$type = $b->type();
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Business profile', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'The kind of business you run and your contact details. Wording, email text, campaign names and where visits happen all follow the type you pick.', 'hvacb' ) . '</p>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( ! empty( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( rawurldecode( (string) $_GET['error'] ) ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		self::drift_notice( $owner );
		echo '<div class="hvacb-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_business_save">';
		wp_nonce_field( self::NONCE );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="hb-type">' . esc_html__( 'Type of business', 'hvacb' ) . '</label></th><td><select id="hb-type" name="business_type"' . ( $owner ? '' : ' disabled' ) . '>';
		foreach ( BusinessConfiguration::industries() as $k => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $type, $k, false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Changing this resets the wording to that industry\'s starting words. Your feature switches and the choice below stay as they are.', 'hvacb' ) . '</p></td></tr>';
		$loc = BusinessConfiguration::service_locations();
		echo '<tr><th scope="row">' . esc_html__( 'Where do you do the work?', 'hvacb' ) . '</th><td><fieldset class="hvacb-checks">';
		foreach ( array( 'business' => __( 'At my business', 'hvacb' ), 'customer' => __( 'At the customer\'s address', 'hvacb' ) ) as $k => $label ) {
			printf( '<label><input type="checkbox" name="service_locations[]" value="%s"%s%s> %s</label>', esc_attr( $k ), checked( in_array( $k, $loc, true ), true, false ), $owner ? '' : ' disabled', esc_html( $label ) );
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Tick one or both. With both ticked, the customer chooses when booking. The customer\'s address is asked for only when they pick it.', 'hvacb' ) . '</p></td></tr>';
		self::field( 'name', __( 'Business name', 'hvacb' ), $b->getName(), 'text', $owner ? __( 'Also used as the store name, so the storefront, invoices and emails match.', 'hvacb' ) : __( 'Only the business owner can change this.', 'hvacb' ), ! $owner );
		if ( $owner ) {
			self::logo_row();
		}
		self::field( 'email', __( 'Email', 'hvacb' ), $b->getEmail(), 'email' );
		self::field( 'phone', __( 'Phone', 'hvacb' ), $b->getPhone(), 'text', __( 'Shown in emails and on the Contact page.', 'hvacb' ) );
		self::field( 'website', __( 'Website', 'hvacb' ), $b->getWebsite(), 'text' );
		self::field( 'google_business_profile_url', __( 'Google review link', 'hvacb' ), $b->getGoogleBusinessProfileUrl(), 'text', __( 'Used in review-request emails and the "Rate us on Google" card on your storefront.', 'hvacb' ) );
		self::field( 'instagram_url', __( 'Instagram link', 'hvacb' ), (string) get_option( \HVACB\Storefront\Brand::INSTAGRAM_OPTION, '' ), 'text', __( 'Your Instagram profile, for example https://instagram.com/yourbusiness. Shown as the "Follow on Instagram" card on your storefront. Leave empty to hide it.', 'hvacb' ) );
		self::field( 'profile[whatsapp]', __( 'WhatsApp number', 'hvacb' ), (string) ( $sp['whatsapp'] ?? '' ), 'text', __( 'Digits with country code, for example 919876543210. Used for the WhatsApp buttons.', 'hvacb' ) );
		self::field( 'profile[area]', __( 'Areas you serve', 'hvacb' ), (string) ( $sp['area'] ?? '' ), 'text', __( 'Shown on your storefront, for example: Mumbai, Thane, Navi Mumbai.', 'hvacb' ) );
		self::field( 'profile[map_url]', __( 'Map link', 'hvacb' ), (string) ( $sp['map_url'] ?? '' ), 'text', __( 'The Google Maps share link for your location. Used for the Directions button.', 'hvacb' ) );
		self::field( 'address_line1', __( 'Address line 1', 'hvacb' ), $b->getAddress(), 'text', '', ! $owner );
		self::field( 'address_line2', __( 'Address line 2', 'hvacb' ), $b->getAddressLine2(), 'text', '', ! $owner );
		self::field( 'address_area', __( 'Area', 'hvacb' ), $b->getArea(), 'text', '', ! $owner );
		self::field( 'city', __( 'City', 'hvacb' ), $b->getCity(), 'text', '', ! $owner );
		self::field( 'state', __( 'State', 'hvacb' ), $b->getState(), 'text', '', ! $owner );
		self::field( 'postal_code', __( 'Postcode', 'hvacb' ), $b->getPostalCode(), 'text', '', ! $owner );
		self::field( 'country', __( 'Country code', 'hvacb' ), $b->getCountry(), 'text', __( 'Two letters, for example IN, GB, US.', 'hvacb' ), ! $owner );
		echo '</tbody></table><p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';
		echo '<p class="description">' . esc_html__( 'Your logo and brand colour are set in Storefront. Opening hours, About us and client logos are in Storefront > Business. Currency comes from your store settings.', 'hvacb' ) . '</p></div>';
	}
}
