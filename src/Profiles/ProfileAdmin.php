<?php
namespace HVACB\Profiles;

use HVACB\Catalogue\BookableCatalogue;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** Settings for service profiles and a small search, reached from the Booking catalogue. No new menu item. */
final class ProfileAdmin {
	const PAGE  = 'hvacb-profiles';
	const CAP   = 'hvacb_manage_services';
	const NONCE = 'hvacb_profiles_save';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_' . self::NONCE, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_hvacb_unit_fix', array( __CLASS__, 'fix' ) );
		add_action( 'admin_notices', array( __CLASS__, 'link' ) );
	}

	public static function menu(): void {
		add_submenu_page( '', __( 'Service profiles', 'hvacb' ), __( 'Service profiles', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	public static function link(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type = ProfileTypes::for_industry( BusinessContext::type() );
		if ( 'hvacb-catalogue' === $page && $type && current_user_can( self::CAP ) ) {
			/* translators: %s: ACs, Vehicles or Pets */
			echo '<div class="notice notice-info"><p><a href="' . esc_url( self::url() ) . '">' . esc_html( sprintf( __( 'Customer %s: settings and search', 'hvacb' ), $type['plural'] ) ) . '</a></p></div>';
		}
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$type = ProfileTypes::for_industry( BusinessContext::type() );
		echo '<div class="wrap"><h1>' . esc_html__( 'Service profiles', 'hvacb' ) . '</h1>';
		if ( ! $type ) {
			echo '<p>' . esc_html__( 'Your industry does not use service profiles.', 'hvacb' ) . '</p></div>';
			return;
		}
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['fixed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$ok = '1' === sanitize_text_field( wp_unslash( $_GET['fixed'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-' . ( $ok ? 'success' : 'error' ) . '"><p>' . esc_html( $ok ? __( 'Done. Nothing was deleted.', 'hvacb' ) : __( 'That could not be done. Check that the units are active, belong to one customer, and the email is valid.', 'hvacb' ) ) . '</p></div>';
		}
		/* translators: 1: Booking rules link, 2: Booking catalogue link */
		echo '<p class="description">' . wp_kses_post( sprintf( __( 'Turn this on or off, and set date reminders, in %1$s. Which services ask for one is set in the %2$s.', 'hvacb' ), '<a href="' . esc_url( admin_url( 'admin.php?page=hvacb-booking-rules' ) ) . '">' . esc_html__( 'Booking rules', 'hvacb' ) . '</a>', '<a href="' . esc_url( admin_url( 'admin.php?page=hvacb-catalogue' ) ) . '">' . esc_html__( 'Booking catalogue', 'hvacb' ) . '</a>' ) ) . '</p>';
		self::dates();
		self::search( $type );
		echo '</div>';
	}

	/** A call list: no email needs to be on for this. */
	private static function dates(): void {
		$rows = UnitDates::coming( 60 );
		echo '<h2>' . esc_html__( 'Dates coming up (next 60 days)', 'hvacb' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing yet. Add dates on a booking page under "Correct it".', 'hvacb' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( array_slice( $rows, 0, 100 ) as $r ) {
			echo '<tr><td>' . esc_html( mysql2date( get_option( 'date_format' ), $r['date'] ) ) . '</td><td>' . esc_html( $r['label'] ) . '</td><td><strong>' . esc_html( $r['name'] ) . '</strong></td><td>' . esc_html( $r['email'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function input( string $name, array $field, string $value ): void {
		if ( 'choice' === $field['type'] ) {
			echo '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $field['label'] ) . '"><option value="">' . esc_html( $field['label'] ) . ': -</option>';
			foreach ( $field['options'] as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $value, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			return;
		}
		if ( 'date' === $field['type'] ) {
			return; // dates belong to one unit, never to a service
		}
		echo '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $field['label'] ) . '" aria-label="' . esc_attr( $field['label'] ) . '">';
	}

	private static function search( array $type ): void {
		$term = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		/* translators: %s: ACs, Vehicles or Pets */
		echo '<h2>' . esc_html( sprintf( __( 'Search %s', 'hvacb' ), $type['plural'] ) ) . '</h2><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<input type="search" name="s" value="' . esc_attr( $term ) . '" placeholder="' . esc_attr__( 'Email, name or detail', 'hvacb' ) . '"> <button class="button">' . esc_html__( 'Search', 'hvacb' ) . '</button></form>';
		if ( '' === $term ) {
			return;
		}
		$rows = ProfileStore::search( $term, 50, (string) $type['key'] );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing found.', 'hvacb' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $p ) {
			$flat = ProfileRules::flat( $p['values'] );
			echo '<tr><td><strong>' . esc_html( ProfileRules::name( $type, (string) $p['label'], $flat ) ) . '</strong></td><td>' . esc_html( (string) $p['owner_email'] ) . '</td><td>' . esc_html( ProfileRules::summary( $type, $flat ) ) . '</td><td>' . esc_html( (string) $p['status'] ) . '</td><td>';
			UnitHistory::render( (int) $p['id'] );
			echo '</td><td>';
			self::fix_forms( $type, $p, $term );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Staff-only corrections on one row: merge into another unit of the same customer, or give it to another customer. */
	private static function fix_forms( array $type, array $p, string $term ): void {
		if ( 'active' !== (string) $p['status'] ) {
			return;
		}
		$others = array_filter( ProfileStore::owned( (string) $p['owner_email'], (string) $type['key'] ), static function ( $o ) use ( $p ) { return (int) $o['id'] !== (int) $p['id']; } );
		$head   = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 6px"><input type="hidden" name="action" value="hvacb_unit_fix"><input type="hidden" name="unit" value="' . (int) $p['id'] . '"><input type="hidden" name="s" value="' . esc_attr( $term ) . '">' . wp_nonce_field( 'hvacb_unit_fix_' . (int) $p['id'], '_wpnonce', true, false );
		if ( $others ) {
			echo $head . '<label>' . esc_html__( 'Same as', 'hvacb' ) . ' <select name="into">'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
			foreach ( $others as $o ) {
				echo '<option value="' . (int) $o['id'] . '">' . esc_html( ProfileRules::name( $type, (string) $o['label'], ProfileRules::flat( $o['values'] ) ) ) . '</option>';
			}
			echo '</select></label> <button class="button" name="do" value="merge" onclick="return confirm(\'' . esc_js( __( 'Combine these two? Visits move to the one you chose. Nothing is deleted.', 'hvacb' ) ) . '\')">' . esc_html__( 'Merge', 'hvacb' ) . '</button></form>';
		}
		echo $head . '<input type="email" name="email" placeholder="' . esc_attr__( 'New owner email', 'hvacb' ) . '"> <button class="button" name="do" value="move" onclick="return confirm(\'' . esc_js( __( 'Give this to another customer? It leaves this customer\'s account.', 'hvacb' ) ) . '\')">' . esc_html__( 'Move', 'hvacb' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
	}

	public static function fix(): void {
		$unit = absint( $_POST['unit'] ?? 0 );
		check_admin_referer( 'hvacb_unit_fix_' . $unit );
		if ( ! current_user_can( self::CAP ) || \HVACB\Admin\Bookings\Scope::is_team_member() ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$ok = false;
		if ( 'merge' === $do ) {
			$ok = UnitMove::merge( absint( $_POST['into'] ?? 0 ), $unit ); // the one chosen stays, this row is folded into it
		} elseif ( 'move' === $do ) {
			$ok = UnitMove::move( $unit, sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) );
		}
		wp_safe_redirect( add_query_arg( array( 'fixed' => $ok ? 1 : 0, 's' => rawurlencode( sanitize_text_field( wp_unslash( $_POST['s'] ?? '' ) ) ) ), self::url() ) );
		exit;
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		ProfileSettings::update( array(
			'enabled' => ! empty( $_POST['enabled'] ) ? 1 : 0,
			'remind' => ! empty( $_POST['remind'] ) ? 1 : 0, 'lead_days' => max( 1, min( 90, absint( $_POST['lead_days'] ?? 14 ) ) ),
		) );
		wp_safe_redirect( add_query_arg( 'saved', 1, self::url() ) );
		exit;
	}

	/**
	 * The Booking catalogue's "Customer unit" cell for one product: whether to ask, and what the
	 * service already tells us. Posted as u[product][...] with the catalogue's own form.
	 *
	 * @param array $type    the profile type
	 * @param array $ps      ProfileSettings::get()
	 * @param array $variants each: id, title
	 */
	public static function catalogue_cell( array $type, array $ps, int $pid, array $variants ): void {
		$s    = (array) ( $ps['services'][ $pid ] ?? array() );
		$n    = 'u[' . $pid . ']';
		$asks = array( 'optional' => __( 'Ask, optional', 'hvacb' ), 'required' => __( 'Ask, required', 'hvacb' ), 'none' => __( 'Do not ask', 'hvacb' ) );
		echo '<label><span class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: unit name */ __( 'Ask for a %s', 'hvacb' ), $type['noun'] ) ) . '</span><select name="' . esc_attr( $n . '[ask]' ) . '">';
		foreach ( $asks as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['ask'] ?? 'optional', $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		$has = false;
		ob_start();
		foreach ( $type['fields'] as $key => $f ) {
			if ( 'product' === ( $f['map'] ?? '' ) && 'date' !== $f['type'] ) {
				$has = true;
				self::input( $n . '[values][' . $key . ']', $f, (string) ( $s['values'][ $key ] ?? '' ) );
			}
		}
		foreach ( $variants as $v ) {
			$vid = (int) $v['id'];
			foreach ( $type['fields'] as $key => $f ) {
				if ( 'variant' === ( $f['map'] ?? '' ) && 'date' !== $f['type'] ) {
					$has = true;
					echo '<div class="hvacb-unit-map"><span>' . esc_html( (string) ( '' !== (string) ( $v['title'] ?? '' ) ? $v['title'] : __( 'Default option', 'hvacb' ) ) ) . '</span>';
					self::input( $n . '[variants][' . $vid . '][' . $key . ']', $f, (string) ( $s['variants'][ $vid ][ $key ] ?? '' ) );
					echo '</div>';
				}
			}
		}
		$inner = (string) ob_get_clean();
		if ( $has ) {
			echo '<details class="hvacb-unit-tells"><summary>' . esc_html__( 'What it tells us', 'hvacb' ) . '</summary>' . $inner . '</details>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		}
	}

	/** Save the u[product][...] rows the catalogue posted. Services not posted keep what they had. */
	public static function save_catalogue_rows( array $rows, array $product_ids ): void {
		$type = ProfileTypes::for_industry( BusinessContext::type() );
		if ( ! $type || ! $rows ) { return; }
		$services = (array) ProfileSettings::get()['services'];
		foreach ( $product_ids as $pid ) {
			if ( ! isset( $rows[ $pid ] ) ) { continue; }
			$row = (array) $rows[ $pid ];
			$ask = sanitize_key( $row['ask'] ?? 'optional' );
			$one = array( 'ask' => in_array( $ask, ProfileSettings::ASK, true ) ? $ask : 'optional', 'values' => ProfileRules::clean( $type, (array) ( $row['values'] ?? array() ) ), 'variants' => array() );
			foreach ( (array) ( $row['variants'] ?? array() ) as $vid => $values ) {
				$one['variants'][ (int) $vid ] = ProfileRules::clean( $type, (array) $values );
			}
			$services[ (int) $pid ] = $one;
		}
		ProfileSettings::update( array( 'services' => $services ) );
	}
}
