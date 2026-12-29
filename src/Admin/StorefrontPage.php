<?php
namespace HVACB\Admin;

use HVACB\Catalogue\Merchandising;
use HVACB\Catalogue\MerchandisingStore;
use HVACB\Storefront\HoursRules;
use HVACB\Storefront\Palettes;
use HVACB\Storefront\Settings;
use HVACB\Storefront\SettingsRules;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Storefront. Four tabs: Look (palette, colours, preset), Sections (what appears on Home and in
 * what order), Business (hours, contact details, About us, client logos) and Links (pages, the HVACB link,
 * low-stock note). Every form posts to admin-post.php, is checked with one nonce, and is cleaned by the
 * pure SettingsRules / Merchandising classes before it is stored.
 */
final class StorefrontPage {
	const PAGE   = 'hvacb-storefront';
	const CAP    = 'hvacb_manage_settings';
	const NONCE  = 'hvacb_storefront_save';
	const ACTION = 'hvacb_storefront_save';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_hvacb_storefront_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Storefront', 'hvacb' ), __( 'Storefront', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function tabs(): array {
		return array(
			'look'     => __( 'Look', 'hvacb' ),
			'sections' => __( 'Sections', 'hvacb' ),
			'business' => __( 'Business', 'hvacb' ),
			'links'    => __( 'Links', 'hvacb' ),
		);
	}

	public static function assets( $hook ): void {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_media();
		$js = HVACB_PATH . 'assets/js/storefront-admin.js';
		wp_enqueue_script( 'hvacb-storefront-admin', \HVACB\Support\Assets::url( 'assets/js/storefront-admin.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : HVACB_VERSION, true );
		wp_localize_script( 'hvacb-storefront-admin', 'hvacbSF', array(
			'remove'   => __( 'Remove', 'hvacb' ),
			'up'       => __( 'Move up', 'hvacb' ),
			'down'     => __( 'Move down', 'hvacb' ),
			'pickLogo' => __( 'Choose client logos', 'hvacb' ),
			'useLogo'  => __( 'Add logos', 'hvacb' ),
			'maxLogos' => SettingsRules::MAX_LOGOS,
			'clientName' => __( 'Client name', 'hvacb' ),
		) );
	}

	// ---------------------------------------------------------------- saving

	public static function handle(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$part = sanitize_key( $_POST['part'] ?? '' );
		$tab  = 'look';
		$note = 'saved';
		$in   = wp_unslash( $_POST );

		switch ( $part ) {
			case 'palette':
				Settings::save( array( 'palette' => (string) ( $in['palette'] ?? '' ) ) );
				break;
			case 'colors':
				Settings::save( array( 'colors' => (array) ( $in['colors'] ?? array() ) ) );
				break;
			case 'reset_colors':
				Settings::reset_colors();
				break;
			case 'import':
				$note = self::import( (string) ( $in['preset'] ?? '' ) ) ? 'imported' : 'bad_preset';
				break;
			case 'toggles':
				$tab = 'sections';
				$t   = array();
				foreach ( SettingsRules::SECTIONS as $k ) {
					$t[ $k ] = empty( $in['sections'][ $k ] ) ? 0 : 1;
				}
				Settings::save( array( 'sections' => $t ) );
				break;
			case 'merch':
				$tab = 'sections';
				MerchandisingStore::save( self::posted_merch( (array) ( $in['merch'] ?? array() ) ) );
				break;
			case 'add_section':
				$tab    = 'sections';
				$result = Merchandising::add_custom( MerchandisingStore::get(), (string) ( $in['new_name'] ?? '' ) );
				if ( $result ) {
					MerchandisingStore::save( $result[0] );
				} else {
					$note = 'section_refused';
				}
				break;
			case 'remove_section':
				$tab = 'sections';
				MerchandisingStore::save( Merchandising::remove_custom( MerchandisingStore::get(), sanitize_key( $in['key'] ?? '' ) ) );
				break;
			case 'business':
				$tab = 'business';
				Settings::save( array(
					'hours'        => (array) ( $in['hours'] ?? array() ),
					'profile'      => (array) ( $in['profile'] ?? array() ),
					'client_logos' => array_values( (array) ( $in['logos'] ?? array() ) ),
				) );
				break;
			case 'links':
				$tab = 'links';
				Settings::save( array(
					'page_ids'       => array_map( 'absint', (array) ( $in['page_ids'] ?? array() ) ),
					'platform_show'  => empty( $in['platform_show'] ) ? 0 : 1,
					'platform_url'   => (string) ( $in['platform_url'] ?? '' ),
					'platform_label' => (string) ( $in['platform_label'] ?? '' ),
					'low_stock'      => (string) ( $in['low_stock'] ?? '' ),
				) );
				break;
			default:
				wp_die( esc_html__( 'Unknown action.', 'hvacb' ), 400 );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tab' => $tab, 'note' => $note ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Posted section rows into a state; Merchandising::sanitize does the real cleaning. */
	private static function posted_merch( array $post ): array {
		$sections = array();
		foreach ( (array) ( $post['sections'] ?? array() ) as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$sections[ $key ] = array(
				'name'   => (string) ( $row['name'] ?? '' ),
				'active' => empty( $row['active'] ) ? 0 : 1,
				'ids'    => array_values( (array) ( $row['ids'] ?? array() ) ),
			);
		}
		return array( 'sections' => $sections, 'hero' => (int) ( $post['hero'] ?? 0 ) );
	}

	/** The look and the section switches, as a file the owner can keep or load on another site. */
	public static function export(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$all = Settings::all();
		$out = array( 'hvacb_storefront_preset' => 1, 'palette' => $all['palette'], 'colors' => Settings::colors(), 'sections' => $all['sections'] );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="hvacb-storefront-preset.json"' );
		echo wp_json_encode( $out, JSON_PRETTY_PRINT );
		exit;
	}

	private static function import( string $json ): bool {
		$d = json_decode( $json, true );
		if ( ! is_array( $d ) || empty( $d['hvacb_storefront_preset'] ) ) {
			return false;
		}
		Settings::save( array(
			'palette'  => (string) ( $d['palette'] ?? '' ),
			'colors'   => (array) ( $d['colors'] ?? array() ),
			'sections' => (array) ( $d['sections'] ?? array() ),
		) );
		return true;
	}

	// ------------------------------------------------------------- rendering

	private static function form_open( string $part ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="part" value="' . esc_attr( $part ) . '">';
		wp_nonce_field( self::NONCE );
	}

	private static function notice(): void {
		$map = array(
			'saved'           => array( 'success', __( 'Saved.', 'hvacb' ) ),
			'imported'        => array( 'success', __( 'Preset loaded.', 'hvacb' ) ),
			'bad_preset'      => array( 'error', __( 'That is not an HVACB storefront preset file.', 'hvacb' ) ),
			'section_refused' => array( 'error', __( 'Give the section a name. You can have up to 20 of your own sections.', 'hvacb' ) ),
		);
		$k = sanitize_key( $_GET['note'] ?? '' );
		if ( isset( $map[ $k ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $map[ $k ][0] ), esc_html( $map[ $k ][1] ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tabs = self::tabs();
		$tab  = sanitize_key( $_GET['tab'] ?? 'look' );
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'look';
		echo '<div class="wrap hvacb-admin hvacb-sf"><div class="hvacb-page-head"><h1>' . esc_html__( 'Storefront', 'hvacb' ) . '</h1>';
		$home = Settings::page_url( 'home' );
		if ( $home ) {
			echo '<a class="button" href="' . esc_url( $home ) . '" target="_blank" rel="noopener">' . esc_html__( 'View storefront', 'hvacb' ) . '</a>';
		}
		echo '</div><p class="hvacb-sub">' . esc_html__( 'Your public Home, About us, Rewards and Contact pages. Prices, stock and categories always come from your store settings.', 'hvacb' ) . '</p>';
		echo '<nav class="hvacb-views">';
		foreach ( $tabs as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => $k ), admin_url( 'admin.php' ) ) ), $k === $tab ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		self::notice();
		// $tab is already whitelisted against tabs() above, so this dispatch is not
		// reachable with arbitrary input. The guard is for the maintenance mistake:
		// adding a key to tabs() without its tab_* method would otherwise be a fatal
		// error on a live admin screen rather than a visibly empty tab.
		$method = 'tab_' . $tab;
		if ( method_exists( __CLASS__, $method ) ) {
			call_user_func( array( __CLASS__, $method ) );
		} else {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This storefront tab is unavailable.', 'hvacb' ) . '</p></div>';
		}
		echo '</div>';
	}

	private static function tab_look(): void {
		$all     = Settings::all();
		$current = $all['palette'];
		$colors  = Settings::colors();

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Colour palette', 'hvacb' ) . '</h2>';
		self::form_open( 'palette' );
		echo '<div class="hvacb-palettes">';
		foreach ( Palettes::all() as $key => $p ) {
			echo '<label class="hvacb-palette' . ( $key === $current ? ' is-on' : '' ) . '"><input type="radio" name="palette" value="' . esc_attr( $key ) . '"' . checked( $key, $current, false ) . '>';
			echo '<span class="hvacb-swatches">';
			foreach ( array( 'sidebar', 'accent', 'canvas' ) as $r ) {
				echo '<i style="background:' . esc_attr( $p['colors'][ $r ] ) . '"></i>';
			}
			echo '</span><b>' . esc_html( $p['name'] ) . '</b></label>';
		}
		echo '</div><p class="description">' . esc_html__( 'Choosing a different palette replaces any fine-tuned colours below.', 'hvacb' ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Use this palette', 'hvacb' ) . '</button></p></form></div>';

		$labels = array(
			'accent'   => __( 'Buttons and prices', 'hvacb' ),
			'sidebar'  => __( 'Menu and banners', 'hvacb' ),
			'canvas'   => __( 'Page background', 'hvacb' ),
			'surface'  => __( 'Cards', 'hvacb' ),
			'text'     => __( 'Text', 'hvacb' ),
			'muted'    => __( 'Secondary text', 'hvacb' ),
			'success'  => __( 'Saving and open-now green', 'hvacb' ),
			'tabbar'   => __( 'Mobile bottom bar', 'hvacb' ),
			'skya'     => __( 'Plan name bar: gradient start', 'hvacb' ),
			'skyb'     => __( 'Plan name bar: gradient end', 'hvacb' ),
			'plantext' => __( 'Plan details text', 'hvacb' ),
			'planicon' => __( 'Plan details icons', 'hvacb' ),
			'bundle'   => __( 'Items inside a combo', 'hvacb' ),
			'glass'    => __( 'Rewards slider colour (home page banner)', 'hvacb' ),
		);
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Fine-tune colours', 'hvacb' ) . '</h2>';
		self::form_open( 'colors' );
		echo '<div class="hvacb-colors">';
		foreach ( Palettes::roles() as $r ) {
			echo '<label><span>' . esc_html( $labels[ $r ] ?? $r ) . '</span><input type="color" name="colors[' . esc_attr( $r ) . ']" value="' . esc_attr( strtolower( $colors[ $r ] ) ) . '"></label>';
		}
		echo '</div><p><button class="button button-primary">' . esc_html__( 'Save colours', 'hvacb' ) . '</button> ';
		echo '<button class="button" name="part" value="reset_colors" formnovalidate>' . esc_html__( 'Back to palette colours', 'hvacb' ) . '</button></p></form></div>';

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Preset', 'hvacb' ) . '</h2><p class="description">' . esc_html__( 'Keep your palette and section switches as a file, or load one from another site.', 'hvacb' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=hvacb_storefront_export' ), self::NONCE ) ) . '">' . esc_html__( 'Download preset', 'hvacb' ) . '</a></p>';
		self::form_open( 'import' );
		echo '<p><textarea name="preset" rows="4" class="large-text code" placeholder="' . esc_attr__( 'Paste the contents of a preset file here', 'hvacb' ) . '"></textarea></p>';
		echo '<p><button class="button">' . esc_html__( 'Load preset', 'hvacb' ) . '</button></p></form></div>';
	}

	private static function product_titles(): array {
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'fluent-products', 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC', 'suppress_filters' => true ) ) as $p ) {
			$out[ (int) $p->ID ] = get_the_title( $p );
		}
		return $out;
	}

	private static function tab_sections(): void {
		$all    = Settings::all();
		$names  = array(
			'rewards'  => __( 'Rewards banner', 'hvacb' ),
			'offers'   => __( "Today's Special", 'hvacb' ),
			'featured' => __( 'Featured products', 'hvacb' ),
			'combos'   => __( 'Combos (your bundles, listed automatically)', 'hvacb' ),
			'plans'    => __( 'Service plans', 'hvacb' ),
			'services' => __( 'All services by category', 'hvacb' ),
		);
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Show on Home', 'hvacb' ) . '</h2>';
		self::form_open( 'toggles' );
		foreach ( SettingsRules::SECTIONS as $k ) {
			echo '<p><input type="hidden" name="sections[' . esc_attr( $k ) . ']" value="0"><label><input type="checkbox" name="sections[' . esc_attr( $k ) . ']" value="1"' . checked( ! empty( $all['sections'][ $k ] ), true, false ) . '> ' . esc_html( $names[ $k ] ) . '</label></p>';
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';

		$state    = MerchandisingStore::get();
		$products = self::product_titles();
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Products in each section', 'hvacb' ) . '</h2><p class="description">' . esc_html__( 'Add products and put them in the order customers should see them. In Featured, choose which one is the large Best Seller.', 'hvacb' ) . '</p>';
		self::form_open( 'merch' );
		foreach ( $state['sections'] as $key => $s ) {
			$custom = 'custom' === $s['type'];
			echo '<div class="hvacb-sec" data-key="' . esc_attr( $key ) . '"><div class="hvacb-sec-head">';
			echo '<input type="hidden" name="merch[sections][' . esc_attr( $key ) . '][active]" value="0"><label class="hvacb-sec-on"><input type="checkbox" name="merch[sections][' . esc_attr( $key ) . '][active]" value="1"' . checked( ! empty( $s['active'] ), true, false ) . '> ' . esc_html__( 'Show', 'hvacb' ) . '</label>';
			echo '<input type="text" class="regular-text" maxlength="' . (int) Merchandising::MAX_NAME . '" name="merch[sections][' . esc_attr( $key ) . '][name]" value="' . esc_attr( $s['name'] ) . '" aria-label="' . esc_attr__( 'Section name', 'hvacb' ) . '">';
			if ( $custom ) {
				echo '<button class="button-link-delete" name="part" value="remove_section" formnovalidate onclick="this.form.querySelector(\'[name=key]\').value=\'' . esc_attr( $key ) . '\'">' . esc_html__( 'Delete section', 'hvacb' ) . '</button>';
			}
			echo '</div><ul class="hvacb-ids">';
			foreach ( $s['ids'] as $id ) {
				if ( ! isset( $products[ $id ] ) ) {
					continue;
				}
				self::id_row( $key, $id, $products[ $id ], 'featured' === $key, (int) $state['hero'] === (int) $id );
			}
			echo '</ul><div class="hvacb-add"><select aria-label="' . esc_attr__( 'Product to add', 'hvacb' ) . '"><option value="">' . esc_html__( 'Add a product…', 'hvacb' ) . '</option>';
			foreach ( $products as $id => $title ) {
				echo '<option value="' . (int) $id . '">' . esc_html( $title ) . '</option>';
			}
			echo '</select><button type="button" class="button hvacb-add-btn">' . esc_html__( 'Add', 'hvacb' ) . '</button></div></div>';
		}
		echo '<input type="hidden" name="key" value=""><p><button class="button button-primary">' . esc_html__( 'Save sections', 'hvacb' ) . '</button></p></form></div>';

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Add your own section', 'hvacb' ) . '</h2>';
		self::form_open( 'add_section' );
		echo '<p><input type="text" class="regular-text" name="new_name" maxlength="' . (int) Merchandising::MAX_NAME . '" placeholder="' . esc_attr__( 'For example: Festive offers', 'hvacb' ) . '"> <button class="button">' . esc_html__( 'Add section', 'hvacb' ) . '</button></p></form></div>';
	}

	private static function id_row( string $key, int $id, string $title, bool $hero_pick, bool $is_hero ): void {
		echo '<li data-id="' . (int) $id . '"><span class="hvacb-id-name">' . esc_html( $title ) . '</span>';
		echo '<input type="hidden" name="merch[sections][' . esc_attr( $key ) . '][ids][]" value="' . (int) $id . '">';
		if ( $hero_pick ) {
			echo '<label class="hvacb-hero"><input type="radio" name="merch[hero]" value="' . (int) $id . '"' . checked( $is_hero, true, false ) . '> ' . esc_html__( 'Best Seller', 'hvacb' ) . '</label>';
		}
		echo '<span class="hvacb-id-tools"><button type="button" class="button-link hvacb-up" aria-label="' . esc_attr__( 'Move up', 'hvacb' ) . '">↑</button><button type="button" class="button-link hvacb-down" aria-label="' . esc_attr__( 'Move down', 'hvacb' ) . '">↓</button><button type="button" class="button-link-delete hvacb-del" aria-label="' . esc_attr__( 'Remove', 'hvacb' ) . '">×</button></span></li>';
	}

	private static function tab_business(): void {
		$all = Settings::all();
		$p   = $all['profile'];
		self::form_open( 'business' );

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Contact details', 'hvacb' ) . '</h2><p class="description">' . sprintf(
			/* translators: %s: link to the Business profile screen */
			esc_html__( 'Your business name, address, phone, WhatsApp, email, areas and map link are kept in one place: %s. The storefront shows what you save there.', 'hvacb' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=hvacb-business' ) ) . '">' . esc_html__( 'Business profile', 'hvacb' ) . '</a>'
		) . '</p></div>';

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'About us page', 'hvacb' ) . '</h2><p><textarea name="profile[about]" rows="6" maxlength="1500" class="large-text" placeholder="' . esc_attr__( 'Tell customers who you are, how long you have been in business and what makes you different.', 'hvacb' ) . '">' . esc_textarea( $p['about'] ) . '</textarea></p>';
		echo '<h3>' . esc_html__( 'Clients we have worked with', 'hvacb' ) . '</h3><p class="description">' . esc_html__( 'Logos appear on the About us page (up to 24).', 'hvacb' ) . '</p><ul class="hvacb-logos" id="hvacb-logos">';
		foreach ( $all['client_logos'] as $i => $l ) {
			self::logo_row( $i, (int) $l['id'], (string) $l['name'] );
		}
		echo '</ul><p><button type="button" class="button" id="hvacb-add-logos">' . esc_html__( 'Add logos', 'hvacb' ) . '</button></p></div>';

		$h = $all['hours'];
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Opening hours', 'hvacb' ) . '</h2><p><label><input type="checkbox" name="hours[enabled]" value="1"' . checked( ! empty( $h['enabled'] ), true, false ) . '> ' . esc_html__( 'Show opening hours and "Open now" on the storefront', 'hvacb' ) . '</label></p>';
		echo '<table class="hvacb-hours"><tbody>';
		foreach ( HoursRules::DAYS as $d => $label ) {
			$row = $h['days'][ $d ];
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="time" name="hours[days][' . esc_attr( $d ) . '][open]" value="' . esc_attr( $row['open'] ) . '"> – <input type="time" name="hours[days][' . esc_attr( $d ) . '][close]" value="' . esc_attr( $row['close'] ) . '"></td><td><label><input type="checkbox" name="hours[days][' . esc_attr( $d ) . '][closed]" value="1"' . checked( ! empty( $row['closed'] ), true, false ) . '> ' . esc_html__( 'Closed', 'hvacb' ) . '</label></td></tr>';
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Times use your site time zone (Settings > General). A closing time earlier than the opening time means the business closes after midnight.', 'hvacb' ) . '</p></div>';

		echo '<p><button class="button button-primary">' . esc_html__( 'Save business details', 'hvacb' ) . '</button></p></form>';
	}

	private static function logo_row( $i, int $id, string $name ): void {
		$img = wp_get_attachment_image( $id, array( 64, 64 ), false, array( 'alt' => '' ) );
		echo '<li><span class="hvacb-logo-img">' . ( $img ? $img : '' ) . '</span>';
		echo '<input type="hidden" name="logos[' . esc_attr( (string) $i ) . '][id]" value="' . $id . '">';
		echo '<input type="text" name="logos[' . esc_attr( (string) $i ) . '][name]" value="' . esc_attr( $name ) . '" maxlength="60" placeholder="' . esc_attr__( 'Client name', 'hvacb' ) . '">';
		echo '<button type="button" class="button-link-delete hvacb-del">×</button></li>';
	}

	private static function tab_links(): void {
		$all = Settings::all();
		self::form_open( 'links' );

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Storefront pages', 'hvacb' ) . '</h2><p class="description">' . esc_html__( 'Create a normal WordPress page for each, put the shortcode shown in it, then choose it here. The menu then links to it.', 'hvacb' ) . '</p><table class="form-table" role="presentation">';
		$pages = array( 'home' => __( 'Home', 'hvacb' ), 'about' => __( 'About us', 'hvacb' ), 'rewards' => __( 'Rewards', 'hvacb' ), 'plans' => \HVACB\Core\TerminologyRegistry::plural( 'plan' ), 'contact' => __( 'Contact', 'hvacb' ) );
		foreach ( $pages as $k => $label ) {
			echo '<tr><th scope="row"><label for="pg-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td>';
			wp_dropdown_pages( array( 'name' => 'page_ids[' . $k . ']', 'id' => 'pg-' . $k, 'selected' => (int) $all['page_ids'][ $k ], 'show_option_none' => __( '— Not set —', 'hvacb' ), 'option_none_value' => 0 ) );
			echo ' <code>[hvacb_storefront view="' . esc_html( $k ) . '"]</code></td></tr>';
		}
		echo '</table></div>';

		$code = Settings::referral_code();
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Get This for Your Business', 'hvacb' ) . '</h2>';
		echo '<p><label><input type="checkbox" name="platform_show" value="1"' . checked( ! empty( $all['platform_show'] ), true, false ) . '> ' . esc_html__( 'Show this link in the More menu', 'hvacb' ) . '</label></p>';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="pl-label">' . esc_html__( 'Link text', 'hvacb' ) . '</label></th><td><input id="pl-label" class="regular-text" name="platform_label" maxlength="60" value="' . esc_attr( $all['platform_label'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="pl-url">' . esc_html__( 'Link address', 'hvacb' ) . '</label></th><td><input id="pl-url" class="regular-text" type="url" name="platform_url" value="' . esc_attr( $all['platform_url'] ) . '" placeholder="' . esc_attr( \HVACB\Storefront\PlatformLink::DEFAULT_URL ) . '"><p class="description">' . esc_html__( 'Leave empty to use the HVACB page.', 'hvacb' ) . '</p></td></tr></table>';
		echo '<p class="description">' . sprintf( /* translators: %s referral code */ esc_html__( 'Every visit through this link carries your referral code, %s, so you can be credited for businesses you introduce.', 'hvacb' ), '<code>' . esc_html( $code ) . '</code>' ) . '</p></div>';

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Low-stock note', 'hvacb' ) . '</h2><p><label>' . esc_html__( 'Show "Only N left" when stock is at or below', 'hvacb' ) . ' <input type="number" min="0" max="999" name="low_stock" value="' . (int) $all['low_stock'] . '" class="small-text"></label> <span class="description">' . esc_html__( '0 turns it off.', 'hvacb' ) . '</span></p></div>';

		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form>';
	}
}
