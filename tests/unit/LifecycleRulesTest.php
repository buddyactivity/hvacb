<?php
/**
 * Booking state machine: every legal transition, and the illegal ones it must refuse.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Booking\LifecycleRules;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Booking\LifecycleRules' );

/** A live, approved, not-yet-started immediate booking. */
function hvacb_booking( array $over = array() ): array {
	return $over + array(
		'status'              => 'success',
		'confirmation_status' => 'confirmed',
		'fulfilment_status'   => 'not_started',
		'booking_mode'        => 'immediate',
		'is_test'             => 0,
		'is_enquiry'          => 0,
	);
}

function hvacb_ctx( array $over = array() ): array {
	return $over + array(
		'now'       => '2026-11-22 09:00:00',
		'today'     => '2026-11-22',
		'local_now' => '2026-11-22 14:30',
	);
}

test( 'confirm moves a requested booking to confirmed and stamps confirmed_at', function () {
	$r = LifecycleRules::apply( hvacb_booking( array( 'confirmation_status' => 'requested' ) ), 'confirm', hvacb_ctx() );
	assert_true( $r['ok'] );
	assert_same( 'confirmed', $r['changes']['confirmation_status'] );
	assert_same( '2026-11-22 09:00:00', $r['changes']['confirmed_at'] );
} );

test( 'confirm is refused when the booking is already confirmed', function () {
	$r = LifecycleRules::apply( hvacb_booking(), 'confirm', hvacb_ctx() );
	assert_false( $r['ok'] );
	assert_same( 'invalid_lifecycle', $r['error'] );
} );

test( 'begin starts work on a confirmed booking', function () {
	$r = LifecycleRules::apply( hvacb_booking(), 'begin', hvacb_ctx() );
	assert_true( $r['ok'] );
	assert_same( 'in_progress', $r['changes']['fulfilment_status'] );
} );

test( 'begin is refused while the booking still awaits approval', function () {
	$r = LifecycleRules::apply( hvacb_booking( array( 'confirmation_status' => 'requested' ) ), 'begin', hvacb_ctx() );
	assert_false( $r['ok'] );
	assert_same( 'invalid_lifecycle', $r['error'] );
} );

test( 'an open enquiry cannot begin or complete: repair needs authorization first', function () {
	$enquiry = hvacb_booking( array( 'is_enquiry' => 1 ) );
	assert_same( 'enquiry_open', LifecycleRules::apply( $enquiry, 'begin', hvacb_ctx() )['error'] );
	assert_same( 'enquiry_open', LifecycleRules::apply( $enquiry, 'complete', hvacb_ctx() )['error'] );
} );

test( 'complete dates an immediate job today when no date is supplied', function () {
	$r = LifecycleRules::apply( hvacb_booking(), 'complete', hvacb_ctx() );
	assert_true( $r['ok'] );
	assert_same( 'completed', $r['changes']['fulfilment_status'] );
	assert_same( '2026-11-22', $r['changes']['performed_on'] );
} );

test( 'complete may run straight from not_started, skipping in_progress', function () {
	assert_true( LifecycleRules::apply( hvacb_booking(), 'complete', hvacb_ctx() )['ok'] );
	assert_true( LifecycleRules::apply( hvacb_booking( array( 'fulfilment_status' => 'in_progress' ) ), 'complete', hvacb_ctx() )['ok'] );
} );

test( 'work finished early on a scheduled booking is dated the earlier of appointment and today', function () {
	$early = hvacb_booking( array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-11-30' ) );
	assert_same( '2026-11-22', LifecycleRules::apply( $early, 'complete', hvacb_ctx() )['changes']['performed_on'], 'future appointment clamps to today' );

	$past = hvacb_booking( array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-11-10' ) );
	assert_same( '2026-11-10', LifecycleRules::apply( $past, 'complete', hvacb_ctx() )['changes']['performed_on'], 'past appointment keeps its own date' );
} );

test( 'complete refuses a service date in the future', function () {
	$r = LifecycleRules::apply( hvacb_booking(), 'complete', hvacb_ctx( array( 'performed_on' => '2026-11-23' ) ) );
	assert_false( $r['ok'] );
	assert_same( 'invalid_service_date', $r['error'] );
} );

test( 'complete refuses a malformed or impossible service date', function () {
	foreach ( array( '22-11-2026', '2026-13-01', '2026-02-30', 'yesterday', '' ) as $bad ) {
		$r = LifecycleRules::apply( hvacb_booking(), 'complete', hvacb_ctx( array( 'performed_on' => $bad ) ) );
		if ( '' === $bad ) {
			assert_true( $r['ok'], 'an empty date falls back to today' );
			continue;
		}
		assert_same( 'invalid_service_date', $r['error'], 'rejects ' . $bad );
	}
} );

test( 'no_show needs a scheduled visit whose end time has passed', function () {
	$base = array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-11-22', 'appointment_end_time' => '12:00:00' );
	$r    = LifecycleRules::apply( hvacb_booking( $base ), 'no_show', hvacb_ctx() );
	assert_true( $r['ok'] );
	assert_same( 'no_show', $r['changes']['fulfilment_status'] );
} );

test( 'no_show is refused before the visit window ends', function () {
	$base = array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-11-22', 'appointment_end_time' => '18:00:00' );
	$r    = LifecycleRules::apply( hvacb_booking( $base ), 'no_show', hvacb_ctx() );
	assert_false( $r['ok'] );
	assert_same( 'visit_not_ended', $r['error'] );
} );

test( 'no_show is refused on an immediate booking and when the schedule is incomplete', function () {
	assert_same( 'invalid_lifecycle', LifecycleRules::apply( hvacb_booking(), 'no_show', hvacb_ctx() )['error'] );
	$no_time = hvacb_booking( array( 'booking_mode' => 'scheduled', 'appointment_date' => '2026-11-22' ) );
	assert_same( 'invalid_schedule', LifecycleRules::apply( $no_time, 'no_show', hvacb_ctx() )['error'] );
} );

test( 'reschedule is allowed while scheduled work has not started, whether requested or confirmed', function () {
	foreach ( array( 'requested', 'confirmed' ) as $state ) {
		$b = hvacb_booking( array( 'booking_mode' => 'scheduled', 'confirmation_status' => $state ) );
		assert_true( LifecycleRules::apply( $b, 'reschedule', hvacb_ctx() )['ok'], $state );
	}
} );

test( 'reschedule is refused once work is in progress', function () {
	$b = hvacb_booking( array( 'booking_mode' => 'scheduled', 'fulfilment_status' => 'in_progress' ) );
	assert_false( LifecycleRules::apply( $b, 'reschedule', hvacb_ctx() )['ok'] );
} );

test( 'decline cancels a request and records the refusal', function () {
	$r = LifecycleRules::apply( hvacb_booking( array( 'confirmation_status' => 'requested' ) ), 'decline', hvacb_ctx() );
	assert_true( $r['ok'] );
	assert_same( 'cancelled', $r['changes']['status'] );
	assert_same( 'declined', $r['changes']['confirmation_status'] );
} );

test( 'cancel works from confirmed but never after completion', function () {
	assert_true( LifecycleRules::apply( hvacb_booking(), 'cancel', hvacb_ctx() )['ok'] );
	$done = hvacb_booking( array( 'fulfilment_status' => 'completed' ) );
	assert_same( 'already_completed', LifecycleRules::apply( $done, 'cancel', hvacb_ctx() )['error'], 'a completed job needs a refund, not a cancel' );
} );

test( 'a cancelled booking reports already_cancelled, and refuses everything else', function () {
	$c = hvacb_booking( array( 'status' => 'cancelled' ) );
	assert_same( 'already_cancelled', LifecycleRules::apply( $c, 'cancel', hvacb_ctx() )['error'] );
	assert_same( 'invalid_lifecycle', LifecycleRules::apply( $c, 'begin', hvacb_ctx() )['error'] );
} );

test( 'a test booking is inert: no action applies', function () {
	$t = hvacb_booking( array( 'is_test' => 1 ) );
	foreach ( array( 'confirm', 'begin', 'complete', 'cancel', 'decline' ) as $a ) {
		assert_false( LifecycleRules::apply( $t, $a, hvacb_ctx() )['ok'], $a );
	}
} );

test( 'an unknown action is rejected rather than silently allowed', function () {
	$r = LifecycleRules::apply( hvacb_booking(), 'refund_everything', hvacb_ctx() );
	assert_false( $r['ok'] );
	assert_same( 'unknown_action', $r['error'] );
} );

test( 'available() offers exactly the actions apply() would accept', function () {
	$offered = LifecycleRules::available( hvacb_booking(), hvacb_ctx() );
	assert_same( array( 'begin', 'complete', 'cancel' ), $offered );
} );

test( 'available() offers Decline instead of Cancel while approval is pending', function () {
	$offered = LifecycleRules::available( hvacb_booking( array( 'confirmation_status' => 'requested' ) ), hvacb_ctx() );
	assert_true( in_array( 'decline', $offered, true ) );
	assert_false( in_array( 'cancel', $offered, true ), 'a pending request must not offer a plain cancel' );
} );

test( 'available() offers nothing on a cancelled booking', function () {
	assert_same( array(), LifecycleRules::available( hvacb_booking( array( 'status' => 'cancelled' ) ), hvacb_ctx() ) );
} );
