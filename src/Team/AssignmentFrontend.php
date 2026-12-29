<?php
namespace HVACB\Team;

defined( 'ABSPATH' ) || exit;

/** Gives the booking form the business's own word for a team member. */
final class AssignmentFrontend {

	public static function register(): void {
		add_action( 'wp_footer', array( __CLASS__, 'enqueue' ), 1 );
	}

	public static function enqueue(): void {
		if ( ! wp_script_is( 'hvacb-booking', 'enqueued' ) ) {
			return;
		}
		$file = HVACB_PATH . 'assets/js/assignment-labels.js';
		if ( ! file_exists( $file ) ) {
			return;
		}
		wp_enqueue_script( 'hvacb-assignment-labels', \HVACB\Support\Assets::url( 'assets/js/assignment-labels.js' ), array( 'hvacb-booking' ), (string) filemtime( $file ), true );
		wp_add_inline_script( 'hvacb-assignment-labels', 'window.HVACB_ASSIGN = ' . wp_json_encode( array( 'mode' => Assignment::mode(), 'word' => Assignment::word(), 'wordPlural' => Assignment::word( true ) ) ) . ';', 'before' );
	}
}
