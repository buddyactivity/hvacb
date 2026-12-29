<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** What the Dashboard shows, worked out from plain counts. Pure. */
final class DashboardRules {
	/**
	 * The number cards, most urgent first. A card with nothing to do is calm, one with work to do is highlighted.
	 *
	 * @param array $f today, requests, unpaid, next7, attention, visits_due, plans_ending, has_plans (bool), is_staff (bool)
	 * @return array<int,array{key:string,label:string,value:int,tone:string,hint:string}>
	 */
	public static function cards( array $f ): array {
		$n = static function ( $k ) use ( $f ) { return max( 0, (int) ( $f[ $k ] ?? 0 ) ); };
		$cards = array(
			array( 'key' => 'requests', 'label' => 'Waiting for your approval', 'value' => $n( 'requests' ), 'tone' => $n( 'requests' ) ? 'warn' : 'calm', 'hint' => $n( 'requests' ) ? 'Customers are waiting for a yes.' : 'Nothing waiting.' ),
			array( 'key' => 'today', 'label' => 'Today', 'value' => $n( 'today' ), 'tone' => 'info', 'hint' => $n( 'today' ) ? 'Appointments today.' : 'No appointments today.' ),
			array( 'key' => 'next7', 'label' => 'Next 7 days', 'value' => $n( 'next7' ), 'tone' => 'info', 'hint' => 'Confirmed or waiting, after today.' ),
		);
		if ( empty( $f['is_staff'] ) ) {
			$cards[] = array( 'key' => 'unpaid', 'label' => 'Not fully paid', 'value' => $n( 'unpaid' ), 'tone' => $n( 'unpaid' ) ? 'warn' : 'calm', 'hint' => 'Confirmed bookings with money still due.' );
			$cards[] = array( 'key' => 'attention', 'label' => 'Needs a person to look', 'value' => $n( 'attention' ), 'tone' => $n( 'attention' ) ? 'bad' : 'calm', 'hint' => $n( 'attention' ) ? 'An order could not be created or needs a decision.' : 'All orders are fine.' );
			if ( ! empty( $f['has_plans'] ) ) {
				$cards[] = array( 'key' => 'visits_due', 'label' => 'Plan visits due', 'value' => $n( 'visits_due' ), 'tone' => $n( 'visits_due' ) ? 'warn' : 'calm', 'hint' => 'Customers who should book a visit.' );
				$cards[] = array( 'key' => 'plans_ending', 'label' => 'Plans ending in 30 days', 'value' => $n( 'plans_ending' ), 'tone' => $n( 'plans_ending' ) ? 'info' : 'calm', 'hint' => 'A good time to offer a renewal.' );
			}
		}
		return $cards;
	}

	/**
	 * Set-up steps for the owner. A step the business does not use is left out.
	 *
	 * @param array $f profile (bool), contact (bool), service (bool), team (bool), hours (bool), store (bool), plans_on, plans (bool), loyalty_on
	 * @return array{steps:array<int,array{key:string,label:string,done:bool}>,done:int,total:int,percent:int}
	 */
	public static function checklist( array $f ): array {
		$steps = array(
			array( 'key' => 'profile', 'label' => 'Add your business name and type', 'done' => ! empty( $f['profile'] ) ),
			array( 'key' => 'contact', 'label' => 'Add a phone number and email customers can reach', 'done' => ! empty( $f['contact'] ) ),
			array( 'key' => 'service', 'label' => 'Switch on at least one service for booking', 'done' => ! empty( $f['service'] ) ),
		);
		if ( ! empty( $f['appointments_on'] ) ) {
			$steps[] = array( 'key' => 'team', 'label' => 'Add a team member', 'done' => ! empty( $f['team'] ) );
			$steps[] = array( 'key' => 'hours', 'label' => 'Set working hours so customers can pick a time', 'done' => ! empty( $f['hours'] ) );
		}
		$steps[] = array( 'key' => 'store', 'label' => 'Set the store name and country in Store settings', 'done' => ! empty( $f['store'] ) );
		if ( ! empty( $f['plans_on'] ) ) {
			$steps[] = array( 'key' => 'plans', 'label' => 'Create a service plan', 'done' => ! empty( $f['plans'] ) );
		}
		$done  = count( array_filter( array_column( $steps, 'done' ) ) );
		$total = count( $steps );
		return array( 'steps' => $steps, 'done' => $done, 'total' => $total, 'percent' => $total ? (int) round( 100 * $done / $total ) : 100 );
	}
}
