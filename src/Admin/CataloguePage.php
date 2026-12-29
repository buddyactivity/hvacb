<?php
namespace HVACB\Admin;

use HVACB\Catalogue\BookingConfig;
use HVACB\Catalogue\Bundles;
use HVACB\Catalogue\Merchandising;
use HVACB\Catalogue\MerchandisingStore;
use HVACB\Marketing\ServiceCycles;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Booking catalogue. One table of the FluentCart products: which can be booked, how long they
 * take, which options are estimates, when the service is due again and which Home sections show them. It lives on its own screen
 * instead of inside FluentCart's product editor, so FluentCart updates and its sticky header are never
 * affected. FluentCart stays the only place for name, price, stock and category; they are shown here
 * read-only so a decision can be made without switching screens.
 *
 * The page works without JavaScript (one plain form). catalogue-admin.js adds search, filters, live
 * row state and an unsaved-changes guard on top.
 *
 * Column order (7 Dec 2026 redesign): Product, Price, Bookable, Duration, Ask for the customer's unit,
 * Remind again after, Shown in. The posted field names are unchanged, so the save handler is the same.
 */
final class CataloguePage {
	const PAGE   = 'hvacb-catalogue';
	const CAP    = 'hvacb_manage_services';
	const NONCE  = 'hvacb_catalogue_save';
	const ACTION = 'hvacb_catalogue_save';
	const LIMIT  = 500;

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Booking catalogue', 'hvacb' ), __( 'Booking catalogue', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Screen-only assets. The shared list patterns come from admin.css, which every HVACB screen loads. */
	public static function assets( $hook ): void {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		$css = HVACB_PATH . 'assets/css/catalogue-admin.css';
		$js  = HVACB_PATH . 'assets/js/catalogue-admin.js';
		wp_enqueue_style( 'hvacb-catalogue-admin', \HVACB\Support\Assets::url( 'assets/css/catalogue-admin.css' ), array( 'hvacb-admin' ), file_exists( $css ) ? (string) filemtime( $css ) : HVACB_VERSION );
		wp_enqueue_script( 'hvacb-catalogue-admin', \HVACB\Support\Assets::url( 'assets/js/catalogue-admin.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : HVACB_VERSION, true );
	}

	/** FluentCart stores other_info as an array or as JSON, depending on how the model casts it. */
	private static function info( $raw ): array {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$d = json_decode( (string) $raw, true );
		return is_array( $d ) ? $d : array();
	}

	/** product id => [ {id, title, price, subscription, bundle, interval, fee, children} ] for every product, in one query. */
	private static function variants( array $ids ): array {
		$out = array();
		if ( ! $ids || ! class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			return $out;
		}
		foreach ( \FluentCart\App\Models\ProductVariation::query()->whereIn( 'post_id', $ids )->where( 'item_status', 'active' )->orderBy( 'id' )->get() as $v ) {
			$oi = self::info( $v->other_info );
			$out[ (int) $v->post_id ][] = array(
				'id'           => (int) $v->id,
				'title'        => (string) $v->variation_title,
				'price'        => (int) $v->item_price,
				'subscription' => 'subscription' === (string) $v->payment_type,
				'bundle'       => Bundles::flagged( $v->other_info ),
				'interval'     => sanitize_key( (string) ( $oi['repeat_interval'] ?? '' ) ),
				'fee'          => 'yes' === ( $oi['manage_setup_fee'] ?? '' ) ? max( 0, (int) ( $oi['signup_fee'] ?? 0 ) ) : 0,
				'children'     => array_values( array_filter( array_map( 'absint', (array) ( $oi['bundle_child_ids'] ?? array() ) ) ) ),
			);
		}
		return $out;
	}

	/** Words for a plan's repeat interval, in plain English. */
	private static function interval_label( string $interval ): string {
		switch ( $interval ) {
			case 'daily':
				return __( 'every day', 'hvacb' );
			case 'weekly':
				return __( 'every week', 'hvacb' );
			case 'monthly':
				return __( 'every month', 'hvacb' );
			case 'quarterly':
				return __( 'every 3 months', 'hvacb' );
			case 'half_yearly':
				return __( 'every 6 months', 'hvacb' );
			case 'yearly':
				return __( 'every year', 'hvacb' );
		}
		return __( 'repeats', 'hvacb' );
	}

	/** variation id => "Product (option)" for the items inside combos, in one query. */
	private static function child_names( array $variant_ids ): array {
		$out = array();
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $variant_ids ) ) ) );
		if ( ! $ids || ! class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			return $out;
		}
		foreach ( \FluentCart\App\Models\ProductVariation::query()->whereIn( 'id', $ids )->get() as $v ) {
			$product = (string) get_the_title( (int) $v->post_id );
			$option  = (string) $v->variation_title;
			$out[ (int) $v->id ] = ( '' !== $option && $option !== $product ) ? $product . ' (' . $option . ')' : $product;
		}
		return $out;
	}

	/** product id => [ slug => name ] from FluentCart's category taxonomy, in one query. */
	private static function categories( array $ids ): array {
		$out = array();
		if ( ! $ids ) {
			return $out;
		}
		$terms = wp_get_object_terms( $ids, 'product-categories', array( 'fields' => 'all_with_object_id' ) );
		if ( is_wp_error( $terms ) ) {
			return $out;
		}
		foreach ( $terms as $t ) {
			$out[ (int) $t->object_id ][ $t->slug ] = wp_specialchars_decode( $t->name ); // stored HTML-escaped by FluentCart
		}
		return $out;
	}

	private static function products(): array {
		return get_posts( array( 'post_type' => 'fluent-products', 'post_status' => array( 'publish', 'draft' ), 'numberposts' => self::LIMIT, 'orderby' => 'title', 'order' => 'ASC' ) );
	}

	public static function handle(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$in     = wp_unslash( $_POST );
		$ids    = array_filter( array_map( 'absint', (array) ( $in['ids'] ?? array() ) ) );
		$vars   = self::variants( $ids );
		$state  = MerchandisingStore::get();
		\HVACB\Profiles\ProfileAdmin::save_catalogue_rows( (array) ( $in['u'] ?? array() ), $ids );
		$bad    = 0;
		$done   = 0;
		$cycles = array();
		foreach ( $ids as $pid ) {
			if ( 'fluent-products' !== get_post_type( $pid ) ) {
				continue;
			}
			$vids = array_column( $vars[ $pid ] ?? array(), 'id' );
			$row  = (array) ( $in['p'][ $pid ] ?? array() );
			$est  = array();
			foreach ( (array) ( $row['mode'] ?? array() ) as $vid => $mode ) {
				if ( 'estimate' === $mode ) {
					$est[] = (int) $vid;
				}
			}
			try {
				BookingConfig::save( $pid, BookingConfig::sanitize( array(
					'enabled'             => $row['enabled'] ?? 0,
					'duration'            => $row['duration'] ?? 60,
					'estimate_variations' => $est,
				), $vids ) );
			} catch ( \InvalidArgumentException $e ) {
				++$bad;
				continue;
			}
			// Only services that showed the choice send it, so a service without one keeps whatever it had.
			if ( isset( $row['return_days'] ) ) {
				$cycles[ $pid ] = absint( $row['return_days'] );
			}
			$state = Merchandising::place_product( $state, $pid, array_map( 'sanitize_key', array_keys( array_filter( (array) ( $row['sections'] ?? array() ) ) ) ) );
			++$done;
		}
		MerchandisingStore::save( $state );
		if ( $cycles ) {
			ServiceCycles::save( $cycles );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'note' => $bad ? 'partial' : 'saved', 'n' => $done, 'skipped' => $bad ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** One tab in the filter row. */
	private static function view_button( string $key, string $label, int $count, bool $pressed = false, bool $alert = false ): string {
		return '<button type="button" data-view="' . esc_attr( $key ) . '" aria-pressed="' . ( $pressed ? 'true' : 'false' ) . '"' . ( $alert ? ' class="is-alert"' : '' ) . '>' . esc_html( $label ) . ' <span class="count" data-count="' . esc_attr( $key ) . '">' . (int) $count . '</span></button>';
	}

	/** A column heading: the colour sits on the heading itself, so each column keeps its own soft tone. */
	private static function th( string $class, string $tone, string $label ): string {
		return '<th class="' . esc_attr( $class ) . '" scope="col"><span class="hvacb-hd hvacb-hd--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span></th>';
	}

	/** The Price cell: each option once, with its own Estimate box. Plans and combos are shown as they are sold. */
	private static function price_cell( array $r, array $names ): void {
		$pid    = $r['pid'];
		$cfg    = $r['cfg'];
		$title  = get_the_title( $r['p'] ) ?: __( '(no title)', 'hvacb' );
		$vs     = $r['vs'];
		$labels = count( $vs ) > 1;
		echo '<td class="hvacb-cat-config hvacb-cat-price">';
		if ( ! $vs ) {
			echo '<span class="hvacb-subline">' . esc_html__( 'No active options', 'hvacb' ) . '</span></td>';
			return;
		}
		echo '<div class="hvacb-pg' . ( $labels ? '' : ' is-single' ) . '">';
		$notes = array();
		foreach ( $vs as $v ) {
			$label = '' !== $v['title'] ? $v['title'] : __( 'Default option', 'hvacb' );
			echo '<div class="hvacb-pg-row">';
			if ( $labels ) {
				echo '<span class="hvacb-pg-name">' . esc_html( $label ) . '</span>';
			}
			echo '<span class="hvacb-pn">' . esc_html( Currency::show( $v['price'] ) ) . '</span>';
			if ( $v['subscription'] ) {
				echo '<span class="hvacb-pg-note">' . esc_html( self::interval_label( $v['interval'] ) ) . '</span>';
				if ( $v['fee'] > 0 ) {
					/* translators: %s: one-time joining fee, with currency */
					$notes[] = sprintf( __( '+ %s joining fee, charged once', 'hvacb' ), Currency::show( $v['fee'] ) );
				}
			} elseif ( $v['bundle'] ) {
				echo '<span class="hvacb-pg-note">' . esc_html__( 'Combo', 'hvacb' ) . '</span>';
				$inside = array();
				foreach ( $v['children'] as $cid ) {
					if ( isset( $names[ $cid ] ) ) {
						$inside[] = $names[ $cid ];
					}
				}
				if ( $inside ) {
					/* translators: %s: names of the items inside a combo */
					$notes[] = sprintf( __( 'Includes: %s', 'hvacb' ), implode( ', ', $inside ) );
				}
			} else {
				$is_est = 'estimate' === BookingConfig::pricing_mode( $cfg, $v['id'] );
				$name   = 'p[' . $pid . '][mode][' . (int) $v['id'] . ']';
				// A hidden "fixed" first, then the box: an unticked box posts nothing, a ticked one overrides it.
				echo '<label class="hvacb-es"><input type="hidden" name="' . esc_attr( $name ) . '" value="fixed"><input type="checkbox" data-role="estimate" name="' . esc_attr( $name ) . '" value="estimate"' . checked( $is_est, true, false ) . '><span>' . esc_html__( 'Estimate', 'hvacb' ) . '</span><span class="screen-reader-text"> ' . esc_html( $labels ? $title . ', ' . $label : $title ) . '</span></label>';
			}
			echo '</div>';
		}
		echo '</div>';
		foreach ( array_unique( $notes ) as $note ) {
			echo '<div class="hvacb-subline hvacb-pg-extra">' . esc_html( $note ) . '</div>';
		}
		echo '</td>';
	}

	/**
	 * The "Ask for the customer's AC" cell: whether to ask, and the answers this service already gives.
	 * Posted as u[product][...] with the catalogue's own form, exactly as before.
	 */
	private static function unit_cell( array $type, array $ps, int $pid, array $variants ): void {
		$s    = (array) ( $ps['services'][ $pid ] ?? array() );
		$n    = 'u[' . $pid . ']';
		$asks = array( 'optional' => __( 'Ask (optional)', 'hvacb' ), 'required' => __( 'Ask (must answer)', 'hvacb' ), 'none' => __( 'Don\'t ask', 'hvacb' ) );
		echo '<label><span class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: unit name */ __( 'Ask for the customer\'s %s', 'hvacb' ), $type['noun'] ) ) . '</span><select name="' . esc_attr( $n . '[ask]' ) . '">';
		foreach ( $asks as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['ask'] ?? 'optional', $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		$has = false;
		ob_start();
		foreach ( $type['fields'] as $key => $f ) {
			if ( 'product' === ( $f['map'] ?? '' ) && 'date' !== $f['type'] ) {
				$has = true;
				\HVACB\Profiles\ProfileAdmin::input( $n . '[values][' . $key . ']', $f, (string) ( $s['values'][ $key ] ?? '' ) );
			}
		}
		$several = count( $variants ) > 1;
		foreach ( $variants as $v ) {
			$vid = (int) $v['id'];
			foreach ( $type['fields'] as $key => $f ) {
				if ( 'variant' === ( $f['map'] ?? '' ) && 'date' !== $f['type'] ) {
					$has = true;
					echo '<div class="hvacb-unit-map">';
					if ( $several ) { // one option only: its name is the product's name, so it is not repeated
						echo '<span>' . esc_html( '' !== (string) ( $v['title'] ?? '' ) ? $v['title'] : __( 'Default option', 'hvacb' ) ) . '</span>';
					}
					\HVACB\Profiles\ProfileAdmin::input( $n . '[variants][' . $vid . '][' . $key . ']', $f, (string) ( $s['variants'][ $vid ][ $key ] ?? '' ) );
					echo '</div>';
				}
			}
		}
		$inner = (string) ob_get_clean();
		if ( $has ) {
			echo '<details class="hvacb-unit-tells"><summary>' . esc_html__( 'Fill in answers', 'hvacb' ) . '</summary><div class="hvacb-unit-card"><p>' . esc_html__( 'We skip these questions when booking, because this service already tells us the answer.', 'hvacb' ) . '</p>' . $inner . '</div></details>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		}
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$products = self::products();
		$ids      = wp_list_pluck( $products, 'ID' );
		$vars     = self::variants( $ids );
		$cats     = self::categories( $ids );
		$state    = MerchandisingStore::get();
		$total    = (int) ( wp_count_posts( 'fluent-products' )->publish ?? 0 ) + (int) ( wp_count_posts( 'fluent-products' )->draft ?? 0 );
		$child_ids = array();
		foreach ( $vars as $list ) {
			foreach ( $list as $v ) {
				$child_ids = array_merge( $child_ids, $v['children'] );
			}
		}
		$names = self::child_names( $child_ids );

		echo '<div class="wrap hvacb-admin hvacb-cat"><div class="hvacb-cat-top"><div><h1>' . esc_html__( 'Services and prices', 'hvacb' ) . '</h1>';
		echo '<p class="hvacb-sub">' . esc_html__( 'Choose what customers can book, how long each job takes, and where it shows on your website. Names, prices and stock are changed in Products.', 'hvacb' ) . '</p></div>';
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/products' ) ) . '">' . esc_html__( 'Add or change products', 'hvacb' ) . '</a></div><hr class="wp-header-end">';

		$note = sanitize_key( $_GET['note'] ?? '' );
		$n    = absint( $_GET['n'] ?? 0 );
		$skip = absint( $_GET['skipped'] ?? 0 );
		if ( 'saved' === $note ) {
			/* translators: %d: number of products saved */
			echo '<div class="notice notice-success is-dismissible inline"><p>' . esc_html( sprintf( _n( 'Saved. %d product updated.', 'Saved. %d products updated.', max( 1, $n ), 'hvacb' ), max( 1, $n ) ) ) . '</p></div>';
		} elseif ( 'partial' === $note ) {
			/* translators: 1: products saved, 2: products skipped */
			echo '<div class="notice notice-warning is-dismissible inline"><p>' . esc_html( sprintf( __( 'Saved %1$d. %2$d could not be saved because an option no longer matches its product. Reload and try again.', 'hvacb' ), $n, max( 1, $skip ) ) ) . '</p></div>';
		}
		if ( $total > self::LIMIT ) {
			/* translators: %d: product limit shown on this screen */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Showing the first %d products. Archive products you no longer sell in Products to bring the rest into view.', 'hvacb' ), self::LIMIT ) ) . '</p></div>';
		}
		if ( ! $products ) {
			echo '<div class="hvacb-card hvacb-empty-card"><p>' . esc_html__( 'No products yet. Add your first service in Products, then come back here.', 'hvacb' ) . '</p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/products' ) ) . '">' . esc_html__( 'Open products', 'hvacb' ) . '</a></div></div>';
			return;
		}

		// Build every row's facts once, so the tabs, the filters and the table agree.
		$rows   = array();
		$counts = array( 'all' => 0, 'on' => 0, 'off' => 0, 'estimate' => 0, 'attention' => 0, 'draft' => 0 );
		$catmap = array();
		foreach ( $products as $p ) {
			$pid     = (int) $p->ID;
			$cfg     = BookingConfig::get( $pid );
			$vs      = $vars[ $pid ] ?? array();
			$on      = ! empty( $cfg['enabled'] );
			$draft   = 'publish' !== $p->post_status;
			$buyable = 0;
			$bundles = 0;
			$est     = false;
			foreach ( $vs as $v ) {
				if ( ! $v['subscription'] ) {
					++$buyable;
				}
				if ( $v['bundle'] ) {
					++$bundles;
				}
				if ( ! $v['subscription'] && ! $v['bundle'] && 'estimate' === BookingConfig::pricing_mode( $cfg, $v['id'] ) ) {
					$est = true;
				}
			}
			// Recurring-only products are sold as plans with no appointment. That is normal, not a problem.
			$plan   = $vs && ! $buyable;
			$kind   = $plan ? 'plan' : ( $vs && $bundles === count( $vs ) ? 'combo' : 'service' );
			$issues = array();
			if ( ! $vs ) {
				$issues[] = __( 'No active options, so there is nothing to book. Add one in Products.', 'hvacb' );
			}
			if ( $draft ) {
				$issues[] = __( 'Still a draft, so customers cannot see it. Publish it in Products.', 'hvacb' );
			}
			$pcats = $cats[ $pid ] ?? array();
			foreach ( $pcats as $slug => $name ) {
				$catmap[ $slug ] = $name;
			}
			$rows[] = compact( 'p', 'pid', 'cfg', 'vs', 'on', 'draft', 'est', 'issues', 'pcats', 'buyable', 'plan', 'kind' );
			++$counts['all'];
			$counts[ $on ? 'on' : 'off' ]++;
			if ( $est ) {
				++$counts['estimate'];
			}
			if ( $on && $issues ) {
				++$counts['attention'];
			}
			if ( $draft ) {
				++$counts['draft'];
			}
		}
		asort( $catmap );

		// Toolbar and filters. Hidden until the script is running, because they do nothing without it.
		echo '<div class="hvacb-toolbar" id="hvacb-cat-toolbar" hidden><div class="hvacb-toolbar-fields hvacb-cat-toolbar-fields">';
		echo '<label class="screen-reader-text" for="hvacb-cat-search">' . esc_html__( 'Search products', 'hvacb' ) . '</label><input type="search" id="hvacb-cat-search" placeholder="' . esc_attr__( 'Search by name or size', 'hvacb' ) . '" autocomplete="off">';
		if ( $catmap ) {
			echo '<label class="screen-reader-text" for="hvacb-cat-category">' . esc_html__( 'Filter by category', 'hvacb' ) . '</label><select id="hvacb-cat-category"><option value="">' . esc_html__( 'All categories', 'hvacb' ) . '</option>';
			foreach ( $catmap as $slug => $name ) {
				echo '<option value="' . esc_attr( $slug ) . '">' . esc_html( $name ) . '</option>';
			}
			echo '</select>';
		}
		echo '<label class="screen-reader-text" for="hvacb-cat-kind">' . esc_html__( 'Filter by kind', 'hvacb' ) . '</label><select id="hvacb-cat-kind"><option value="">' . esc_html__( 'All kinds', 'hvacb' ) . '</option><option value="service">' . esc_html__( 'Single services', 'hvacb' ) . '</option><option value="combo">' . esc_html__( 'Combos', 'hvacb' ) . '</option><option value="plan">' . esc_html__( 'Yearly plans', 'hvacb' ) . '</option></select>';
		echo '</div><span class="hvacb-count" id="hvacb-cat-count" role="status" data-template="' . esc_attr__( 'Showing %1$d of %2$d', 'hvacb' ) . '"></span></div>';
		echo '<div class="hvacb-views" id="hvacb-cat-views" role="group" aria-label="' . esc_attr__( 'Filter products', 'hvacb' ) . '" hidden>';
		echo self::view_button( 'all', __( 'All', 'hvacb' ), $counts['all'], true );
		echo self::view_button( 'on', __( 'Bookable', 'hvacb' ), $counts['on'] );
		echo self::view_button( 'off', __( 'Not bookable', 'hvacb' ), $counts['off'] );
		echo self::view_button( 'estimate', __( 'Estimate pricing', 'hvacb' ), $counts['estimate'] );
		echo self::view_button( 'attention', __( 'Needs attention', 'hvacb' ), $counts['attention'], false, true );
		if ( $counts['draft'] ) {
			echo self::view_button( 'draft', __( 'Drafts', 'hvacb' ), $counts['draft'] );
		}
		echo '</div>';

		echo '<form method="post" id="hvacb-cat-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<div class="hvacb-table-wrap"><table class="wp-list-table widefat hvacb-cat-table"><thead><tr>';
		$unit_type = \HVACB\Profiles\ProfileSettings::type();
		$unit_set  = \HVACB\Profiles\ProfileSettings::get();
		echo self::th( 'col-product', 'sell', __( 'Product', 'hvacb' ) );
		echo self::th( 'col-options', 'sell', __( 'Price', 'hvacb' ) );
		echo self::th( 'col-bookable', 'book', __( 'Bookable', 'hvacb' ) );
		echo self::th( 'col-duration', 'book', __( 'Duration', 'hvacb' ) );
		if ( $unit_type ) {
			/* translators: %s: AC, vehicle, pet or property */
			echo self::th( 'col-unit', 'book', sprintf( __( 'Ask for the customer\'s %s', 'hvacb' ), $unit_type['noun'] ) );
		}
		echo self::th( 'col-return', 'after', __( 'Remind again after', 'hvacb' ) );
		echo self::th( 'col-sections', 'site', __( 'Shown in', 'hvacb' ) );
		echo '</tr></thead><tbody>';

		$none_label = __( 'Not shown on Home', 'hvacb' );
		foreach ( $rows as $r ) {
			$pid   = $r['pid'];
			$p     = $r['p'];
			$cfg   = $r['cfg'];
			$title = get_the_title( $p ) ?: __( '(no title)', 'hvacb' );
			$mine  = Merchandising::placements( $state, $pid );
			$hay   = strtolower( $title . ' ' . implode( ' ', $r['pcats'] ) . ' ' . implode( ' ', wp_list_pluck( $r['vs'], 'title' ) ) );
			$slugs = $r['pcats'] ? ' ' . implode( ' ', array_keys( $r['pcats'] ) ) . ' ' : '';
			echo '<tr class="hvacb-cat-row' . ( $r['on'] ? ' is-on' : '' ) . '" data-name="' . esc_attr( $hay ) . '" data-cats="' . esc_attr( $slugs ) . '" data-kind="' . esc_attr( $r['kind'] ) . '" data-on="' . ( $r['on'] ? '1' : '0' ) . '" data-issue="' . ( $r['issues'] ? '1' : '0' ) . '" data-draft="' . ( $r['draft'] ? '1' : '0' ) . '">';

			// 1. Product
			echo '<td><input type="hidden" name="ids[]" value="' . $pid . '"><a class="hvacb-cat-title" href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/products/' . $pid ) ) . '">' . esc_html( $title ) . '</a>';
			echo '<div class="hvacb-cat-meta">';
			foreach ( $r['pcats'] as $name ) {
				echo '<span class="hvacb-subline">' . esc_html( $name ) . '</span>';
			}
			if ( $r['draft'] ) {
				echo '<span class="hvacb-badge hvacb-badge--muted">' . esc_html__( 'Draft', 'hvacb' ) . '</span>';
			}
			if ( 'plan' === $r['kind'] ) {
				echo '<span class="hvacb-chip hvacb-chip--plan">' . esc_html__( 'Yearly plan', 'hvacb' ) . '</span>';
			} elseif ( 'combo' === $r['kind'] ) {
				echo '<span class="hvacb-chip hvacb-chip--combo">' . esc_html__( 'Combo', 'hvacb' ) . '</span>';
			}
			echo '</div>';
			foreach ( $r['issues'] as $msg ) {
				echo '<span class="hvacb-subline is-warn hvacb-cat-warn">' . esc_html( $msg ) . '</span>';
			}
			echo '</td>';

			// 2. Price
			self::price_cell( $r, $names );

			// 3. Bookable. A plan has no visit to book, so it shows a quiet note and keeps its saved value.
			echo '<td>';
			if ( 'plan' === $r['kind'] ) {
				echo '<input type="hidden" name="p[' . $pid . '][enabled]" value="' . ( $r['on'] ? '1' : '0' ) . '"><span class="hvacb-chip hvacb-chip--plan">' . esc_html__( 'Sold as a plan', 'hvacb' ) . '</span><span class="hvacb-subline hvacb-plan-note">' . esc_html__( 'Bought online. There is no visit to book.', 'hvacb' ) . '</span>';
			} else {
				echo '<label class="hvacb-bk"><input type="checkbox" role="switch" data-role="enabled" name="p[' . $pid . '][enabled]" value="1"' . checked( $r['on'], true, false ) . '><i aria-hidden="true"></i><span class="t-on">' . esc_html__( 'Yes', 'hvacb' ) . '</span><span class="t-off">' . esc_html__( 'No', 'hvacb' ) . '</span><span class="screen-reader-text"> ' . esc_html( sprintf( /* translators: %s: product name */ __( 'Bookable: %s', 'hvacb' ), $title ) ) . '</span></label>';
			}
			echo '</td>';

			// 4. Duration
			echo '<td>';
			if ( 'plan' === $r['kind'] ) {
				echo '<input type="hidden" name="p[' . $pid . '][duration]" value="' . (int) $cfg['duration'] . '"><span class="hvacb-subline">&ndash;</span>';
			} else {
				echo '<label class="hvacb-cat-duration hvacb-cat-config"><span class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: product name */ __( 'Duration in minutes for %s', 'hvacb' ), $title ) ) . '</span><input type="number" min="' . (int) BookingConfig::MIN_MINUTES . '" max="' . (int) BookingConfig::MAX_MINUTES . '" name="p[' . $pid . '][duration]" value="' . (int) $cfg['duration'] . '"> <span>' . esc_html__( 'min', 'hvacb' ) . '</span></label>';
			}
			echo '</td>';

			// 5. Ask for the customer's AC / vehicle / pet
			if ( $unit_type ) {
				echo '<td class="hvacb-cat-config hvacb-cat-unit">';
				self::unit_cell( $unit_type, $unit_set, $pid, $r['vs'] );
				echo '</td>';
			}

			// 6. Remind again after. Not tied to "Bookable": a service can be completed and come due again however it was booked.
			echo '<td class="hvacb-cat-return">';
			if ( $r['buyable'] ) {
				$cur = ServiceCycles::days( $pid );
				echo '<label><span class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: product name */ __( 'Remind customers again after, for %s', 'hvacb' ), $title ) ) . '</span><select name="p[' . $pid . '][return_days]">';
				foreach ( ServiceCycles::choices( $cur ) as $days => $label ) {
					echo '<option value="' . (int) $days . '"' . selected( $cur, (int) $days, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select></label>';
			} else {
				echo '<span class="hvacb-subline">' . esc_html( $r['plan'] ? __( 'Not needed for plans', 'hvacb' ) : __( 'Not applicable', 'hvacb' ) ) . '</span>';
			}
			echo '</td>';

			// 7. Shown in
			$picked = array();
			foreach ( $state['sections'] as $key => $s ) {
				if ( in_array( $key, $mine, true ) ) {
					$picked[] = (string) $s['name'];
				}
			}
			echo '<td><details class="hvacb-multi" data-empty="' . esc_attr( $none_label ) . '"><summary><span class="hvacb-multi-text' . ( $picked ? '' : ' is-empty' ) . '">' . esc_html( $picked ? implode( ', ', $picked ) : $none_label ) . '</span></summary><div class="hvacb-multi-list">';
			foreach ( $state['sections'] as $key => $s ) {
				echo '<label><input type="checkbox" data-label="' . esc_attr( (string) $s['name'] ) . '" name="p[' . $pid . '][sections][' . esc_attr( $key ) . ']" value="1"' . checked( in_array( $key, $mine, true ), true, false ) . '> ' . esc_html( $s['name'] ) . '</label>';
			}
			echo '</div></details></td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<div class="hvacb-empty-card hvacb-card" id="hvacb-cat-none" hidden><p>' . esc_html__( 'No products match these filters.', 'hvacb' ) . '</p></div>';

		echo '<div class="hvacb-helpcards">';
		echo '<div class="hvacb-helpcard hvacb-helpcard--est"><strong>' . esc_html__( 'Estimate', 'hvacb' ) . '</strong><p>' . esc_html__( 'Estimate means the customer asks for a quote instead of paying a fixed price. You confirm the final price once you know the job. Each option has its own Estimate box.', 'hvacb' ) . '</p></div>';
		echo '<div class="hvacb-helpcard hvacb-helpcard--rem"><strong>' . esc_html__( 'Remind again after', 'hvacb' ) . '</strong><p>' . esc_html__( 'How long after a finished visit the customer is due again. Leave it on No reminder for one-time work such as installations. Nothing is sent until you turn reminders on.', 'hvacb' ) . '</p></div>';
		echo '<div class="hvacb-helpcard hvacb-helpcard--combo"><strong>' . esc_html__( 'Combos', 'hvacb' ) . '</strong><p>' . esc_html__( 'Every combo that customers can book appears under Combos on your website automatically.', 'hvacb' ) . '</p></div>';
		echo '</div>';

		echo '<div class="hvacb-stickybar"><span class="hvacb-dirty" id="hvacb-cat-dirty" role="status" data-clean="' . esc_attr__( 'Everything is saved', 'hvacb' ) . '" data-dirty="' . esc_attr__( 'You have changes that are not saved yet', 'hvacb' ) . '">' . esc_html__( 'Everything is saved', 'hvacb' ) . '</span><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'hvacb' ) . '</button></div>';
		echo '</form></div>';
	}
}
