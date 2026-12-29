<?php
namespace HVACB\Admin;

use HVACB\Core\TerminologyRegistry;

defined( 'ABSPATH' ) || exit;

/** HVACB > Wording: the owner renames what the business calls things (customer, booking, plan...). */
final class TerminologyPage {
	const PAGE  = 'hvacb-terminology';
	const CAP   = 'hvacb_manage_terminology';
	const NONCE = 'hvacb_terminology';
	const TABS  = array( 'booking' => 'Booking', 'catalog' => 'Catalogue', 'crm' => 'Customer tags', 'mailerpress' => 'Marketing tags', 'other' => 'Loyalty and plans' );

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 12 );
		add_action( 'admin_post_hvacb_terminology_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_hvacb_terminology_reset', array( __CLASS__, 'reset' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Wording', 'hvacb' ), __( 'Wording', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function guard(): string {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$tab = sanitize_key( $_POST['tab'] ?? 'booking' );
		return isset( self::TABS[ $tab ] ) ? $tab : 'booking';
	}

	private static function back( string $tab, array $args ): void {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save(): void {
		$tab   = self::guard();
		$posted = isset( $_POST['terms'] ) && is_array( $_POST['terms'] ) ? wp_unslash( $_POST['terms'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// Only the terms on this tab are changed; a ticked tag box that is missing means "off".
		$input = array();
		foreach ( TerminologyRegistry::groups_for_tab( $tab ) as $group ) {
			foreach ( $group['terms'] as $key => $meta ) {
				$input[ $key ] = isset( $posted[ $key ] ) && is_array( $posted[ $key ] ) ? $posted[ $key ] : array();
			}
		}
		TerminologyRegistry::save( $input );
		self::back( $tab, array( 'saved' => 1 ) );
	}

	public static function reset(): void {
		$tab = self::guard();
		TerminologyRegistry::reset_tab( $tab );
		self::back( $tab, array( 'reset' => 1 ) );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$tab = sanitize_key( $_GET['tab'] ?? 'booking' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( self::TABS[ $tab ] ) ) { $tab = 'booking';
		}
		$defaults = TerminologyRegistry::defaults();
		$current  = TerminologyRegistry::resolved();
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Wording', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'Rename what your business calls things. Leave a box empty to use the starting word for your type of business.', 'hvacb' ) . '</p>';
		if ( isset( $_GET['saved'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}		if ( isset( $_GET['reset'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Back to the starting words.', 'hvacb' ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}		echo '<h2 class="nav-tab-wrapper">';
		foreach ( self::TABS as $k => $label ) {
			printf( '<a class="nav-tab%s" href="%s">%s</a>', $k === $tab ? ' nav-tab-active' : '', esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => $k ), admin_url( 'admin.php' ) ) ), esc_html( $label ) );
		}
		echo '</h2>';
		$groups = TerminologyRegistry::groups_for_tab( $tab );
		echo '<div class="hvacb-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( self::NONCE );
		if ( ! $groups ) { echo '<p>' . esc_html__( 'Nothing to rename on this tab.', 'hvacb' ) . '</p>';
		}
		foreach ( $groups as $group ) {
			echo '<h2>' . esc_html( $group['label'] ) . '</h2><p class="description">' . esc_html( $group['intro'] ?? '' ) . '</p><table class="form-table" role="presentation"><tbody>';
			foreach ( $group['terms'] as $key => $meta ) {
				$type = $meta['type'] ?? 'noun';
				$d    = $defaults[ $key ] ?? array();
				$c    = $current[ $key ] ?? array();
				echo '<tr><th scope="row">' . esc_html( $meta['label'] ) . '<p class="description" style="font-weight:normal">' . esc_html( $meta['where_used'] ?? '' ) . '</p></th><td>';
				if ( 'noun' === $type ) {
					printf( '<label>%1$s <input type="text" name="terms[%2$s][singular]" value="%3$s" placeholder="%4$s"></label> <label>%5$s <input type="text" name="terms[%2$s][plural]" value="%6$s" placeholder="%7$s"></label>',
						esc_html__( 'One', 'hvacb' ), esc_attr( $key ), esc_attr( self::own( $key, 'singular', $c, $d ) ), esc_attr( $d['singular'] ?? '' ),
						esc_html__( 'Many', 'hvacb' ), esc_attr( self::own( $key, 'plural', $c, $d ) ), esc_attr( $d['plural'] ?? '' ) );
				} elseif ( 'verb' === $type ) {
					printf( '<input type="text" class="regular-text" name="terms[%1$s][value]" value="%2$s" placeholder="%3$s">', esc_attr( $key ), esc_attr( self::own( $key, 'value', $c, $d ) ), esc_attr( $d['value'] ?? '' ) );
				} else {
					printf( '<label><input type="checkbox" name="terms[%1$s][enabled]" value="1"%2$s> %3$s</label> <input type="text" name="terms[%1$s][value]" value="%4$s" placeholder="%5$s">',
						esc_attr( $key ), checked( ! empty( $c['enabled'] ), true, false ), esc_html__( 'Use this tag', 'hvacb' ), esc_attr( $c['value'] ?? '' ), esc_attr( $d['value'] ?? '' ) );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p><button class="button button-primary" name="action" value="hvacb_terminology_save">' . esc_html__( 'Save', 'hvacb' ) . '</button> ';
		echo '<button class="button" name="action" value="hvacb_terminology_reset" onclick="return confirm(\'' . esc_js( __( 'Go back to the starting words on this tab?', 'hvacb' ) ) . '\')">' . esc_html__( 'Use starting words', 'hvacb' ) . '</button></p></form></div></div>';
	}

	/** The box shows only what the owner typed, so an empty box keeps following the industry default. */
	private static function own( string $key, string $field, array $current, array $default ): string {
		$v = (string) ( $current[ $field ] ?? '' );
		return $v === (string) ( $default[ $field ] ?? '' ) ? '' : $v;
	}
}
