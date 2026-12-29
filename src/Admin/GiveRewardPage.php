<?php
/**
 * Give a Reward: the form, review step and gift history shown on a customer's loyalty ledger.
 *
 * Every write posts to an admin-post handler here, which checks the request method, the nonce and the
 * issue permission, then hands the work to Loyalty\RewardGrantService, which checks everything again.
 * Nothing on this screen changes a balance or a voucher directly.
 *
 * @package HVACB
 */

namespace HVACB\Admin;

use HVACB\Core\BusinessContext;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\RewardGrantPolicy;
use HVACB\Loyalty\RewardGrantService;
use HVACB\Loyalty\RewardGrantSettings;
use HVACB\Loyalty\Services;
use HVACB\Loyalty\StatementService;
use HVACB\Notifications\RewardGiftMail;
use HVACB\Support\Assets;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class GiveRewardPage {

	const DRAFT_TTL = 1800;

	public static function register(): void {
		add_action( 'admin_post_hvacb_give_reward_review', array( __CLASS__, 'handle_review' ) );
		add_action( 'admin_post_hvacb_give_reward_confirm', array( __CLASS__, 'handle_confirm' ) );
		add_action( 'admin_post_hvacb_give_reward_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_hvacb_give_reward_withdraw', array( __CLASS__, 'handle_withdraw' ) );
		add_action( 'admin_post_hvacb_withdraw_voucher', array( __CLASS__, 'handle_withdraw_voucher' ) );
		add_action( 'admin_post_hvacb_give_reward_recheck', array( __CLASS__, 'handle_recheck' ) );
		add_action( 'admin_post_hvacb_give_reward_mail', array( __CLASS__, 'handle_mail' ) );
		add_action( 'admin_post_hvacb_gift_settings', array( __CLASS__, 'handle_settings' ) );
	}

	/* ------------------------------------------------------------ words */

	private static function reasons(): array {
		return array(
			'appreciation'     => __( 'Appreciation', 'hvacb' ),
			'service_recovery' => __( 'Service recovery', 'hvacb' ),
			'vip'              => __( 'VIP recognition', 'hvacb' ),
			'occasion'         => __( 'Occasion', 'hvacb' ),
			'other'            => __( 'Other', 'hvacb' ),
			'correction'       => __( 'Correction', 'hvacb' ),
			'duplicate'        => __( 'Points added twice', 'hvacb' ),
			'misuse'           => __( 'Misuse of the programme', 'hvacb' ),
		);
	}

	private static function state_label( string $state ): array {
		$map = array(
			'allocated'    => array( __( 'Waiting to be delivered', 'hvacb' ), 'warning' ),
			'issuing'      => array( __( 'Being delivered', 'hvacb' ), 'info' ),
			'issued'       => array( __( 'Given', 'hvacb' ), 'success' ),
			'cancelled'    => array( __( 'Cancelled', 'hvacb' ), 'info' ),
			'withdrawn'    => array( __( 'Withdrawn', 'hvacb' ), 'info' ),
			'needs_review' => array( __( 'Needs your attention', 'hvacb' ), 'danger' ),
			'reserved'     => array( __( 'Held until the customer has an account', 'hvacb' ), 'info' ),
		);
		return $map[ $state ] ?? array( $state, 'info' );
	}

	private static function error_text( string $code ): string {
		$map = array(
			'disabled'              => __( 'Gifts are switched off.', 'hvacb' ),
			'forbidden'             => __( 'You are not allowed to give rewards.', 'hvacb' ),
			'customer_not_found'    => __( 'That customer was not found, or is not one you can see.', 'hvacb' ),
			'no_email'              => __( 'This customer has no email address on record, so a gift cannot be given.', 'hvacb' ),
			'no_account'            => __( 'This customer does not have a verified account yet, and has no usable email to hold a gift for.', 'hvacb' ),
			'insufficient_balance'  => __( 'The customer has fewer points than that. Choose a smaller amount.', 'hvacb' ),
			'identity_mismatch'     => __( 'The account for this email belongs to a different customer record, so the gift was not given.', 'hvacb' ),
			'excluded_account'      => __( 'That account belongs to your team, so it cannot receive rewards.', 'hvacb' ),
			'points_unavailable'    => __( 'Points are not available right now, so a points gift cannot be given.', 'hvacb' ),
			'key_conflict'          => __( 'This confirmation was already used for a different gift. Start again.', 'hvacb' ),
			'db_error'              => __( 'The gift could not be saved. Nothing was given.', 'hvacb' ),
			'invalid'               => __( 'Please check the gift details.', 'hvacb' ),
			'changed'               => __( 'The gift terms changed since you reviewed them. Please review again.', 'hvacb' ),
			'expired'               => __( 'That review expired. Please start again.', 'hvacb' ),
			'points_invalid'        => __( 'Enter the number of points as a whole number.', 'hvacb' ),
			'points_range'          => __( 'Points must be between 1 and 100,000.', 'hvacb' ),
			'amount_invalid'        => __( 'Enter a valid amount.', 'hvacb' ),
			'amount_range'          => __( 'The amount is outside the allowed range.', 'hvacb' ),
			'percent_range'         => __( 'The percentage must be above 0 and at most 100.', 'hvacb' ),
			'cap_required'          => __( 'A percentage gift needs a maximum discount.', 'hvacb' ),
			'validity_range'        => __( 'Validity must be between 1 and 3650 days.', 'hvacb' ),
			'kind_invalid'          => __( 'Choose what to give.', 'hvacb' ),
			'reward_not_found'      => __( 'That reward is not available any more.', 'hvacb' ),
			'reward_type_unsupported' => __( 'That kind of reward cannot be given as a gift yet.', 'hvacb' ),
			'reason_required'       => __( 'Choose a reason. It is for your records and is not shown to the customer.', 'hvacb' ),
			'over_manager_limit'    => __( 'That is more than you are allowed to give. Ask the owner, or choose a smaller gift.', 'hvacb' ),
			'daily_limit'           => __( 'You have reached the number of gifts you can give today.', 'hvacb' ),
			'owner_only_kind'       => __( 'Only the owner can give a free service.', 'hvacb' ),
			'verified_required'     => __( 'A free service can only be given to a customer who already has a verified account.', 'hvacb' ),
			'service_unavailable'   => __( 'That service is not available any more, so it cannot be given.', 'hvacb' ),
			'reveal_range'          => __( 'A scratch card must open by itself within 1 to 365 days.', 'hvacb' ),
			'reason_note_required'  => __( 'Please write a short note explaining the reason.', 'hvacb' ),
			'message_too_long'      => __( 'The message to the customer is too long (280 characters at most).', 'hvacb' ),
			'no_customer'           => __( 'No customer was chosen.', 'hvacb' ),
			'booking_mismatch'      => __( 'That booking is not one of this customer\'s bookings that you can see, so it was not linked.', 'hvacb' ),
		);
		return $map[ $code ] ?? __( 'The gift could not be given.', 'hvacb' );
	}

	/** What the customer receives, in words. */
	private static function gift_text( string $kind, array $snapshot ): string {
		if ( RewardGrantPolicy::KIND_POINTS === $kind ) {
			$n = (int) ( $snapshot['draft']['points'] ?? 0 );
			/* translators: %s: number of points */
			return sprintf( _n( '%s point', '%s points', $n, 'hvacb' ), number_format_i18n( $n ) );
		}
		if ( RewardGrantPolicy::KIND_ADJUST === $kind ) {
			$n = (int) ( $snapshot['draft']['points'] ?? 0 );
			/* translators: %s: number of points */
			return sprintf( _n( 'Take back %s point', 'Take back %s points', $n, 'hvacb' ), number_format_i18n( $n ) );
		}
		return (string) ( $snapshot['label'] ?? '' );
	}

	private static function url( int $contact_id, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'history', 'customer' => $contact_id ), $args ), admin_url( 'admin.php' ) );
	}

	/* ------------------------------------------------------------ guards */

	private static function guard( string $nonce_action ): void {
		if ( 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) || ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce_action );
	}

	private static function guard_issue(): void {
		$uid = get_current_user_id();
		if ( ! RewardGrantService::can_issue( $uid ) && ! RewardGrantService::can_adjust( $uid ) ) { // the service re-checks the exact kind
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
	}

	private static function posted_input(): array {
		$keys = array( 'kind', 'points', 'amount', 'percent', 'max_discount', 'valid_days', 'reward_id', 'reason_code', 'reason_note', 'origin_booking_id', 'notify', 'delivery', 'reveal_days' );
		$in   = array();
		foreach ( $keys as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		}
		$in['public_message'] = isset( $_POST['public_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['public_message'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return $in;
	}

	/* ------------------------------------------------------------ handlers */

	public static function handle_review(): void {
		$contact = isset( $_POST['contact'] ) ? absint( $_POST['contact'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_gift_' . $contact );
		self::guard_issue();
		$actor = get_current_user_id();
		$input = self::posted_input();
		$prep  = Services::grants()->prepare( $actor, $contact, $input );
		if ( ! $prep['ok'] ) {
			set_transient( 'hvacb_gift_err_' . $actor, array( 'contact' => $contact, 'code' => $prep['code'], 'errors' => $prep['errors'], 'input' => $input ), 300 );
			wp_safe_redirect( self::url( $contact, array( 'gift' => 'error' ) ) );
			exit;
		}
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( 'hvacb_gd_' . $token, array( 'uid' => $actor, 'contact' => $contact, 'input' => $input, 'fp' => $prep['fingerprint'], 'grant' => 0 ), self::DRAFT_TTL );
		wp_safe_redirect( self::url( $contact, array( 'gift_review' => $token ) ) );
		exit;
	}

	public static function handle_confirm(): void {
		$token = isset( $_POST['token'] ) ? preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_gift_confirm_' . $token );
		self::guard_issue();
		$actor = get_current_user_id();
		$draft = '' !== $token ? get_transient( 'hvacb_gd_' . $token ) : false;
		if ( ! is_array( $draft ) || (int) $draft['uid'] !== $actor ) {
			$contact = isset( $_POST['contact'] ) ? absint( $_POST['contact'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			set_transient( 'hvacb_gift_err_' . $actor, array( 'contact' => $contact, 'code' => 'expired', 'errors' => array(), 'input' => array() ), 300 );
			wp_safe_redirect( self::url( $contact, array( 'gift' => 'error' ) ) );
			exit;
		}
		$contact = (int) $draft['contact'];
		if ( (int) $draft['grant'] > 0 ) { // double click or refresh: the same gift
			wp_safe_redirect( self::url( $contact, array( 'gift_done' => (int) $draft['grant'] ) ) );
			exit;
		}
		$svc  = Services::grants();
		$prep = $svc->prepare( $actor, $contact, (array) $draft['input'] );
		if ( $prep['ok'] && ! hash_equals( (string) $draft['fp'], (string) $prep['fingerprint'] ) ) {
			$prep = array( 'ok' => false, 'code' => 'changed', 'errors' => array() );
		}
		if ( ! $prep['ok'] ) {
			set_transient( 'hvacb_gift_err_' . $actor, array( 'contact' => $contact, 'code' => $prep['code'], 'errors' => $prep['errors'], 'input' => (array) $draft['input'] ), 300 );
			wp_safe_redirect( self::url( $contact, array( 'gift' => 'error' ) ) );
			exit;
		}
		$res = $svc->confirm( $actor, $contact, (array) $draft['input'], $token );
		if ( ! $res['ok'] ) {
			set_transient( 'hvacb_gift_err_' . $actor, array( 'contact' => $contact, 'code' => $res['code'], 'errors' => $res['errors'], 'input' => (array) $draft['input'] ), 300 );
			wp_safe_redirect( self::url( $contact, array( 'gift' => 'error' ) ) );
			exit;
		}
		$draft['grant'] = (int) $res['grant']['id'];
		set_transient( 'hvacb_gd_' . $token, $draft, self::DRAFT_TTL );
		wp_safe_redirect( self::url( $contact, array( 'gift_done' => (int) $res['grant']['id'] ) ) );
		exit;
	}

	public static function handle_cancel(): void {
		$id = isset( $_POST['grant'] ) ? absint( $_POST['grant'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_gift_cancel_' . $id );
		self::guard_issue();
		$svc    = Services::grants();
		$grant  = $svc->repository()->find( $id );
		$contact = $grant ? (int) $grant['contact_id'] : 0;
		$reason = isset( $_POST['cancel_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['cancel_reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$res    = $svc->cancel( $id, get_current_user_id(), $reason );
		wp_safe_redirect( self::url( $contact, array( 'gift_cancel' => $res['ok'] ? 'ok' : $res['code'] ) ) );
		exit;
	}

	public static function handle_withdraw(): void {
		$id = isset( $_POST['grant'] ) ? absint( $_POST['grant'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_gift_withdraw_' . $id );
		if ( ! RewardGrantService::is_owner_tier( get_current_user_id() ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$svc     = Services::grants();
		$grant   = $svc->repository()->find( $id );
		$contact = $grant ? (int) $grant['contact_id'] : 0;
		$reason  = isset( $_POST['withdraw_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['withdraw_reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$res     = $svc->withdraw( $id, get_current_user_id(), $reason );
		wp_safe_redirect( self::url( $contact, array( 'gift_withdraw' => $res['ok'] ? 'ok' : $res['code'] ) ) );
		exit;
	}

	/** Withdraw any unused voucher the customer holds (not only a gift). The contact comes from the stored voucher, never from the form. */
	public static function handle_withdraw_voucher(): void {
		$id = isset( $_POST['redemption'] ) ? absint( $_POST['redemption'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_withdraw_voucher_' . $id );
		if ( ! RewardGrantService::is_owner_tier( get_current_user_id() ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$row     = ( new \HVACB\Growth\RedemptionStore() )->find( $id );
		$contact = $row ? (int) $row['customer_id'] : 0;
		$reason  = isset( $_POST['withdraw_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['withdraw_reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$res     = Services::grants()->withdraw_voucher( $id, get_current_user_id(), $reason );
		wp_safe_redirect( self::url( $contact, array( 'gift_withdraw' => $res['ok'] ? 'ok' : $res['code'] ) ) );
		exit;
	}

	public static function handle_recheck(): void {
		$id = isset( $_POST['grant'] ) ? absint( $_POST['grant'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_gift_recheck_' . $id );
		self::guard_issue();
		$svc     = Services::grants();
		$grant   = $svc->repository()->find( $id );
		$contact = $grant ? (int) $grant['contact_id'] : 0;
		if ( $grant && 'reserved' === $grant['state'] ) {
			$svc->bind( $id );
		} elseif ( $grant ) {
			$svc->reconcile( $id, true );
		}
		wp_safe_redirect( self::url( $contact, array( 'gift_recheck' => 1 ) ) );
		exit;
	}

	public static function handle_mail(): void {
		$id = isset( $_POST['grant'] ) ? absint( $_POST['grant'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard()
		self::guard( 'hvacb_gift_mail_' . $id );
		self::guard_issue();
		$grant   = Services::grants()->repository()->find( $id );
		$contact = $grant ? (int) $grant['contact_id'] : 0;
		$result  = $grant && (int) $grant['business_id'] === (int) BusinessContext::business_id() ? RewardGiftMail::send( $id, true ) : 'skipped';
		wp_safe_redirect( self::url( $contact, array( 'gift_mail' => $result ) ) );
		exit;
	}

	/** A money field typed in the shop's currency, read as minor units. A bad value keeps the old one. */
	private static function minor_from_post( string $key, int $keep ): int {
		$raw = isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		try {
			return '' === $raw ? $keep : \HVACB\Commerce\Money::to_minor( $raw, Currency::decimals() );
		} catch ( \InvalidArgumentException $e ) {
			return $keep;
		}
	}

	public static function handle_settings(): void {
		self::guard( 'hvacb_gift_settings' );
		if ( ! current_user_can( 'hvacb_manage_team' ) ) { // owner tier only: a manager cannot raise their own limits
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$was = RewardGrantSettings::get();
		$new = RewardGrantSettings::save( array(
			'enabled'    => isset( $_POST['gift_enabled'] ), // phpcs:ignore WordPress.Security.NonceVerification
			'valid_days' => isset( $_POST['gift_valid_days'] ) ? absint( $_POST['gift_valid_days'] ) : 90, // phpcs:ignore WordPress.Security.NonceVerification
			'manager_max_points'      => isset( $_POST['gift_mgr_points'] ) ? absint( $_POST['gift_mgr_points'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'manager_max_value_minor' => self::minor_from_post( 'gift_mgr_value', (int) $was['manager_max_value_minor'] ),
			'manager_daily'           => isset( $_POST['gift_mgr_daily'] ) ? absint( $_POST['gift_mgr_daily'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'reveal_days' => isset( $_POST['gift_reveal_days'] ) ? absint( $_POST['gift_reveal_days'] ) : 30, // phpcs:ignore WordPress.Security.NonceVerification
			// Only the owner can change this switch; anyone else saving the form leaves it as it was.
			'adjust_enabled' => current_user_can( 'hvacb_adjust_points' ) ? isset( $_POST['gift_adjust_enabled'] ) : $was['adjust_enabled'], // phpcs:ignore WordPress.Security.NonceVerification
		) );
		if ( $new['enabled'] && ! $was['enabled'] ) {
			RewardGrantService::schedule_retry( 60 ); // gifts that waited while switched off are delivered now
		}
		$contact = isset( $_POST['contact'] ) ? absint( $_POST['contact'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( $contact ? self::url( $contact, array( 'gift_settings' => 1 ) ) : add_query_arg( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'history', 'gift_settings' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------ screens */

	/** The Give a reward card on one customer's ledger. */
	public static function render_card( int $contact_id ): void {
		if ( ! RewardGrantService::can_issue( get_current_user_id() ) ) {
			return;
		}
		self::assets( true );
		echo '<section class="hvacb-gift" aria-labelledby="hvacb-gift-h">';
		echo '<h3 id="hvacb-gift-h" class="hvacb-lg-h3">' . esc_html__( 'Give a reward', 'hvacb' ) . '</h3>';
		self::render_notices( $contact_id );

		if ( ! RewardGrantService::enabled() ) {
			echo '<p>' . esc_html__( 'Gifts are switched off. Gifts that were already confirmed wait and are delivered when you switch them back on.', 'hvacb' ) . '</p>';
			self::render_held_vouchers( $contact_id );
			self::render_settings( $contact_id );
			echo '</section>';
			return;
		}

		$token = isset( $_GET['gift_review'] ) ? preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_GET['gift_review'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$draft = '' !== $token ? get_transient( 'hvacb_gd_' . $token ) : false;
		if ( is_array( $draft ) && (int) $draft['uid'] === get_current_user_id() && (int) $draft['contact'] === $contact_id ) {
			self::render_review( $contact_id, $token, $draft );
		} else {
			self::render_form( $contact_id );
		}
		self::render_adjust( $contact_id );
		self::render_customer_gifts( $contact_id );
		self::render_held_vouchers( $contact_id );
		self::render_settings( $contact_id );
		echo '</section>';
	}

	/** Vouchers the customer holds and has not used, from any rule, each with an owner-only Withdraw. Bounded to ten. */
	private static function render_held_vouchers( int $contact_id ): void {
		if ( ! RewardGrantService::is_owner_tier( get_current_user_id() ) ) {
			return;
		}
		$rows = array_slice( ( new \HVACB\Growth\RedemptionStore() )->held_by_contact( $contact_id ), 0, 10 );
		$rows = array_values( array_filter( $rows, static function ( $r ) {
			return '' === RewardGrantPolicy::voucher_withdraw_block( $r );
		} ) );
		if ( ! $rows ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Rewards this customer can still use', 'hvacb' ) . '</h4><ul class="hvacb-gift-list">';
		foreach ( $rows as $r ) {
			$id   = (int) $r['id'];
			$data = json_decode( (string) $r['data'], true );
			$exp  = is_array( $data ) ? (string) ( $data['expires_at'] ?? '' ) : '';
			echo '<li><div><strong>' . esc_html( (string) $r['reward_label'] ) . '</strong>';
			if ( '' !== $exp && false !== strtotime( $exp . ' UTC' ) ) {
				echo '<br><small>' . esc_html( sprintf( /* translators: %s: date */ __( 'Use by %s', 'hvacb' ), wp_date( get_option( 'date_format' ), (int) strtotime( $exp . ' UTC' ) ) ) ) . '</small>';
			}
			echo '</div><div class="hvacb-gift-actions"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Withdraw this reward? The customer will no longer be able to use it.', 'hvacb' ) ) ) . ');">';
			wp_nonce_field( 'hvacb_withdraw_voucher_' . $id );
			echo '<input type="hidden" name="action" value="hvacb_withdraw_voucher"><input type="hidden" name="redemption" value="' . $id . '">';
			echo '<input type="text" name="withdraw_reason" placeholder="' . esc_attr__( 'Why withdraw?', 'hvacb' ) . '" maxlength="500" required> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Withdraw reward', 'hvacb' ) . '</button></form></div></li>';
		}
		echo '</ul>';
	}

	private static function assets( bool $script ): void {
		wp_enqueue_style( 'hvacb-gift', Assets::url( 'assets/css/hvacb-gift.css' ), array(), Assets::version( 'assets/css/hvacb-gift.css' ) );
		if ( $script ) {
			wp_enqueue_script( 'hvacb-gift', Assets::url( 'assets/js/hvacb-gift.js' ), array(), Assets::version( 'assets/js/hvacb-gift.js' ), true );
		}
	}

	private static function render_notices( int $contact_id ): void {
		$get = static function ( string $k ): string {
			return isset( $_GET[ $k ] ) ? sanitize_key( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		};
		if ( 'error' === $get( 'gift' ) ) {
			$err = get_transient( 'hvacb_gift_err_' . get_current_user_id() );
			if ( is_array( $err ) ) {
				$lines = array_merge( 'invalid' === $err['code'] ? array() : array( (string) $err['code'] ), (array) $err['errors'] );
				echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'The gift was not given.', 'hvacb' ) . '</strong></p><ul class="hvacb-gift-errs">';
				foreach ( $lines as $code ) {
					echo '<li>' . esc_html( self::error_text( (string) $code ) ) . '</li>';
				}
				echo '</ul></div>';
			}
		}
		$done = isset( $_GET['gift_done'] ) ? absint( $_GET['gift_done'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $done ) {
			$g = Services::grants()->repository()->find( $done );
			if ( $g && (int) $g['contact_id'] === $contact_id ) {
				$snap = json_decode( (string) $g['snapshot'], true );
				$text = self::gift_text( (string) $g['kind'], is_array( $snap ) ? $snap : array() );
				$map  = array(
					'issued'       => array( 'success', __( 'Given: %s is now in the customer\'s account.', 'hvacb' ) ),
					'allocated'    => array( 'warning', __( 'Saved: %s is waiting to be delivered. It will be added automatically; nothing is lost.', 'hvacb' ) ),
					'issuing'      => array( 'warning', __( 'Saved: %s is being delivered.', 'hvacb' ) ),
					'needs_review' => array( 'error', __( '%s could not be confirmed. It is not repeated automatically. Check the gift below.', 'hvacb' ) ),
					'cancelled'    => array( 'info', __( '%s was cancelled.', 'hvacb' ) ),
					'reserved'     => array( 'info', __( 'Held: %s will be given as soon as the customer verifies their account. You can cancel it until then.', 'hvacb' ) ),
				);
				$m = $map[ $g['state'] ] ?? $map['allocated'];
				echo '<div class="notice notice-' . esc_attr( $m[0] ) . ' inline"><p>' . esc_html( sprintf( $m[1], $text ) ) . '</p></div>';
			}
		}
		$cancel = $get( 'gift_cancel' );
		if ( 'ok' === $cancel ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The gift was cancelled. Nothing was given.', 'hvacb' ) . '</p></div>';
		} elseif ( '' !== $cancel ) {
			$why = 'reason_required' === $cancel ? __( 'Please write why you are cancelling.', 'hvacb' ) : __( 'That gift can no longer be cancelled here.', 'hvacb' );
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $why ) . '</p></div>';
		}
		$withdraw = $get( 'gift_withdraw' );
		if ( 'ok' === $withdraw ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The reward was withdrawn. The customer can no longer use it.', 'hvacb' ) . '</p></div>';
		} elseif ( '' !== $withdraw ) {
			$whys = array(
				'reason_required' => __( 'Please write why you are withdrawing it.', 'hvacb' ),
				'in_use'          => __( 'The customer has already put this reward on a booking or used it, so it cannot be withdrawn.', 'hvacb' ),
				'paid_with_points' => __( 'The customer bought this reward with their points. Reject it from the reward requests instead, so their points are returned.', 'hvacb' ),
				'scratch_prize'   => __( 'This reward came from a scratch card, so it cannot be withdrawn here.', 'hvacb' ),
				'busy'            => __( 'This customer\'s account is busy. Nothing was changed. Please try again.', 'hvacb' ),
				'forbidden'       => __( 'Only the owner can withdraw a reward.', 'hvacb' ),
			);
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $whys[ $withdraw ] ?? __( 'That reward cannot be withdrawn.', 'hvacb' ) ) . '</p></div>';
		}
		$mail = $get( 'gift_mail' );
		if ( 'sent' === $mail ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The email was handed to your mail system. That does not confirm it reached the inbox.', 'hvacb' ) . '</p></div>';
		} elseif ( 'failed' === $mail ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The email could not be sent. The gift itself is not affected.', 'hvacb' ) . '</p></div>';
		} elseif ( '' !== $mail ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The email was not sent.', 'hvacb' ) . '</p></div>';
		}
		if ( '' !== $get( 'gift_recheck' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The gift was checked against the customer\'s records.', 'hvacb' ) . '</p></div>';
		}
		if ( '' !== $get( 'gift_settings' ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Gift settings saved.', 'hvacb' ) . '</p></div>';
		}
	}

	private static function render_form( int $contact_id ): void {
		$old = array();
		$err = get_transient( 'hvacb_gift_err_' . get_current_user_id() );
		if ( is_array( $err ) && (int) $err['contact'] === $contact_id && isset( $_GET['gift'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$old = (array) $err['input'];
		}
		if ( ! $old && isset( $_GET['gift_reason'] ) && in_array( sanitize_key( wp_unslash( $_GET['gift_reason'] ) ), RewardGrantPolicy::reason_codes(), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$old = array( 'reason_code' => sanitize_key( wp_unslash( $_GET['gift_reason'] ) ) ); // a link from a case pre-selects the reason
		}
		$v        = static function ( string $k, string $d = '' ) use ( $old ): string {
			return isset( $old[ $k ] ) ? (string) $old[ $k ] : $d;
		};
		$defaults = RewardGrantSettings::get();
		$kind     = $v( 'kind', 'points' );
		$catalog  = array();
		$types = RewardGrantService::is_owner_tier( get_current_user_id() ) ? array( 'fixed_discount', 'percentage_discount', 'free_addon' ) : array( 'fixed_discount', 'percentage_discount' );
		foreach ( RewardsService::rewards() as $r ) {
			if ( in_array( (string) $r['type'], $types, true ) && ! empty( $r['active'] ) ) {
				$catalog[] = $r;
			}
		}
		$cur = Currency::symbol();

		$origin = isset( $_GET['gift_booking'] ) ? absint( $_GET['gift_booking'] ) : absint( $old['origin_booking_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		echo '<details class="hvacb-gift-box"' . ( $old || $origin ? ' open' : '' ) . '><summary class="button button-primary">' . esc_html__( 'Give a reward', 'hvacb' ) . '</summary>';
		echo '<form method="post" class="hvacb-gift-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'hvacb_gift_' . $contact_id );
		echo '<input type="hidden" name="action" value="hvacb_give_reward_review"><input type="hidden" name="contact" value="' . (int) $contact_id . '">';
		if ( $origin > 0 ) {
			echo '<input type="hidden" name="origin_booking_id" value="' . (int) $origin . '"><p class="description">' . esc_html( sprintf( /* translators: %d: booking number */ __( 'Linked to booking #%d for your records.', 'hvacb' ), $origin ) ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'A gift is free for the customer. It does not charge them or use any of their points.', 'hvacb' ) . '</p>';
		$left = Services::grants()->daily_left( get_current_user_id() );
		if ( null !== $left ) {
			$lim = RewardGrantService::manager_limits();
			echo '<p class="description"><strong>' . esc_html( sprintf( /* translators: 1: gifts left today, 2: points limit, 3: amount limit */ __( 'Your limits: %1$d more gifts today, up to %2$s points or %3$s in value each.', 'hvacb' ), $left, number_format_i18n( $lim['points'] ), Currency::format( $lim['value_minor'] ) ) ) . '</strong></p>';
		}

		echo '<fieldset class="hvacb-gift-kind"><legend>' . esc_html__( 'What are you giving?', 'hvacb' ) . '</legend>';
		$kinds = array(
			'points'  => __( 'Points', 'hvacb' ),
			'fixed'   => __( 'Fixed amount off', 'hvacb' ),
			'percent' => __( 'Percentage off', 'hvacb' ),
		);
		if ( $catalog ) {
			$kinds['catalogue'] = __( 'A reward from my list', 'hvacb' );
		}
		foreach ( $kinds as $k => $l ) {
			echo '<label><input type="radio" name="kind" value="' . esc_attr( $k ) . '"' . checked( $kind, $k, false ) . '> ' . esc_html( $l ) . '</label> ';
		}
		echo '</fieldset>';

		echo '<div class="hvacb-gift-fields">';
		echo '<p data-gift-kind="points"><label>' . esc_html__( 'Points to give', 'hvacb' ) . ' <input type="number" name="points" min="1" max="100000" step="1" inputmode="numeric" value="' . esc_attr( $v( 'points' ) ) . '"></label> ';
		foreach ( array( 50, 100, 250, 500 ) as $q ) {
			echo '<button type="button" class="button button-small" data-gift-quick="' . (int) $q . '">' . esc_html( number_format_i18n( $q ) ) . '</button> ';
		}
		echo '</p>';
		echo '<p data-gift-kind="fixed"><label>' . esc_html( sprintf( /* translators: %s currency symbol */ __( 'Amount off (%s)', 'hvacb' ), trim( $cur ) ) ) . ' <input type="text" name="amount" inputmode="decimal" value="' . esc_attr( $v( 'amount' ) ) . '"></label></p>';
		echo '<p data-gift-kind="percent"><label>' . esc_html__( 'Percent off', 'hvacb' ) . ' <input type="text" name="percent" inputmode="decimal" value="' . esc_attr( $v( 'percent' ) ) . '"></label> ';
		echo '<label>' . esc_html( sprintf( /* translators: %s currency symbol */ __( 'Up to (%s)', 'hvacb' ), trim( $cur ) ) ) . ' <input type="text" name="max_discount" inputmode="decimal" value="' . esc_attr( $v( 'max_discount' ) ) . '"></label></p>';
		echo '<p data-gift-kind="fixed percent"><label>' . esc_html__( 'Valid for (days)', 'hvacb' ) . ' <input type="number" name="valid_days" min="1" max="3650" step="1" placeholder="' . esc_attr( (string) $defaults['valid_days'] ) . '" value="' . esc_attr( $v( 'valid_days' ) ) . '"></label> <span class="description">' . esc_html__( 'Counted from the day the gift is given.', 'hvacb' ) . '</span></p>';
		if ( $catalog ) {
			echo '<p data-gift-kind="catalogue"><label>' . esc_html__( 'Reward', 'hvacb' ) . ' <select name="reward_id">';
			foreach ( $catalog as $r ) {
				echo '<option value="' . esc_attr( (string) $r['id'] ) . '"' . selected( $v( 'reward_id' ), (string) $r['id'], false ) . '>' . esc_html( (string) $r['label'] ) . '</option>';
			}
			echo '</select></label></p>';
		}
		echo '</div>';

		$deliv = $v( 'delivery' );
		echo '<fieldset class="hvacb-gift-delivery"><legend>' . esc_html__( 'How does it arrive?', 'hvacb' ) . '</legend>';
		echo '<label><input type="radio" name="delivery" value="immediate"' . checked( 'scratch' === $deliv, false, false ) . '> ' . esc_html__( 'Straight into their account', 'hvacb' ) . '</label> ';
		echo '<label><input type="radio" name="delivery" value="scratch"' . checked( 'scratch' === $deliv, true, false ) . '> ' . esc_html__( 'As a scratch card (a surprise)', 'hvacb' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'A scratch card hides what it holds until it is opened. If the customer does not open it, it opens by itself at the deadline and the gift is added then.', 'hvacb' ) . '</p>';
		echo '<p><label>' . esc_html__( 'Opens by itself after (days)', 'hvacb' ) . ' <input type="number" name="reveal_days" min="1" max="365" step="1" placeholder="' . esc_attr( (string) $defaults['reveal_days'] ) . '" value="' . esc_attr( $v( 'reveal_days' ) ) . '"></label> <span class="description">' . esc_html__( 'Only used for scratch cards.', 'hvacb' ) . '</span></p></fieldset>';
		echo '<fieldset class="hvacb-gift-reason"><legend>' . esc_html__( 'Why? (for your records, not shown to the customer)', 'hvacb' ) . '</legend>';
		foreach ( self::reasons() as $k => $l ) {
			if ( ! in_array( $k, RewardGrantPolicy::reason_codes(), true ) ) {
				continue;
			}
			echo '<label><input type="radio" name="reason_code" value="' . esc_attr( $k ) . '"' . checked( $v( 'reason_code' ), $k, false ) . '> ' . esc_html( $l ) . '</label> ';
		}
		echo '<p><label>' . esc_html__( 'Note (required for Other)', 'hvacb' ) . '<br><input type="text" class="large-text" name="reason_note" maxlength="500" value="' . esc_attr( $v( 'reason_note' ) ) . '"></label></p></fieldset>';
		echo '<p><label>' . esc_html__( 'Message to the customer (optional)', 'hvacb' ) . '<br><textarea name="public_message" rows="2" maxlength="280" class="large-text">' . esc_textarea( $v( 'public_message' ) ) . '</textarea></label></p>';
		$notify = $old ? ! empty( $old['notify'] ) : true;
		echo '<p><label><input type="checkbox" name="notify" value="1"' . checked( $notify, true, false ) . '> ' . esc_html__( 'Email the customer about this gift', 'hvacb' ) . '</label></p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Review gift', 'hvacb' ) . '</button></p>';
		echo '</form></details>';
	}

	/** Taking points back: a separate, owner-only form, shown only when the owner has switched it on. */
	private static function render_adjust( int $contact_id ): void {
		if ( ! RewardGrantService::can_adjust( get_current_user_id() ) ) {
			return;
		}
		echo '<details class="hvacb-gift-box hvacb-adjust-box"><summary class="button">' . esc_html__( 'Adjust points', 'hvacb' ) . '</summary>';
		echo '<form method="post" class="hvacb-gift-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'hvacb_gift_' . $contact_id );
		echo '<input type="hidden" name="action" value="hvacb_give_reward_review"><input type="hidden" name="contact" value="' . (int) $contact_id . '"><input type="hidden" name="kind" value="adjust">';
		echo '<p class="description">' . esc_html__( 'Takes points off this customer\'s balance, for example to fix a mistake. It cannot take more than they have. They see it as "Adjustment by the business". To reward someone, use Give a reward instead.', 'hvacb' ) . '</p>';
		echo '<p><label>' . esc_html__( 'Points to take back', 'hvacb' ) . ' <input type="number" name="points" min="1" max="100000" step="1" inputmode="numeric" required></label></p>';
		echo '<fieldset class="hvacb-gift-reason"><legend>' . esc_html__( 'Why? (required, for your records)', 'hvacb' ) . '</legend>';
		$labels = self::reasons();
		foreach ( RewardGrantPolicy::adjust_reason_codes() as $k ) {
			echo '<label><input type="radio" name="reason_code" value="' . esc_attr( $k ) . '" required> ' . esc_html( $labels[ $k ] ?? $k ) . '</label> ';
		}
		echo '<p><label>' . esc_html__( 'Note', 'hvacb' ) . '<br><input type="text" class="large-text" name="reason_note" maxlength="500" required></label></p></fieldset>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Review adjustment', 'hvacb' ) . '</button></p></form></details>';
	}

	private static function render_review( int $contact_id, string $token, array $draft ): void {
		$prep = Services::grants()->prepare( get_current_user_id(), $contact_id, (array) $draft['input'] );
		if ( ! $prep['ok'] ) {
			echo '<p>' . esc_html( self::error_text( (string) $prep['code'] ) ) . '</p>';
			self::render_form( $contact_id );
			return;
		}
		$d    = $prep['draft'];
		$snap = array( 'draft' => $d, 'label' => $prep['label'] );
		$what = self::gift_text( (string) $d['kind'], $snap );
		$reasons = self::reasons();

		echo '<div class="hvacb-gift-review"><h4>' . esc_html__( 'Review before giving', 'hvacb' ) . '</h4><table class="widefat striped"><tbody>';
		echo '<tr><th>' . esc_html__( 'Customer', 'hvacb' ) . '</th><td>' . esc_html( (string) $prep['recipient']['name'] ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Gift', 'hvacb' ) . '</th><td><strong>' . esc_html( $what ) . '</strong></td></tr>';
		if ( ! in_array( $d['kind'], array( RewardGrantPolicy::KIND_POINTS, RewardGrantPolicy::KIND_ADJUST ), true ) ) {
			echo '<tr><th>' . esc_html__( 'Valid for', 'hvacb' ) . '</th><td>' . esc_html( $d['valid_days'] > 0 ? sprintf( /* translators: %d days */ _n( '%d day from when it is given', '%d days from when it is given', (int) $d['valid_days'], 'hvacb' ), (int) $d['valid_days'] ) . ( RewardGrantPolicy::DELIVERY_SCRATCH === $d['delivery'] ? ' ' . __( '(counted from the day the card opens)', 'hvacb' ) : '' ) : __( 'No expiry date', 'hvacb' ) ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Applies to', 'hvacb' ) . '</th><td>' . esc_html( $d['eligible_variations'] || $d['excluded_variations'] ? __( 'As set on the reward in your list', 'hvacb' ) : __( 'Any service', 'hvacb' ) ) . '</td></tr>';
		} elseif ( RewardGrantPolicy::KIND_POINTS === $d['kind'] ) {
			echo '<tr><th>' . esc_html__( 'Expiry', 'hvacb' ) . '</th><td>' . esc_html__( 'Follows your normal points expiry', 'hvacb' ) . '</td></tr>';
		}
		if ( ! empty( $prep['recipient']['reserved'] ) ) {
			echo '<tr><th>' . esc_html__( 'Account', 'hvacb' ) . '</th><td>' . esc_html__( 'No verified account yet. The gift is held and given when they verify the email address on file. It is held for up to 180 days.', 'hvacb' ) . '</td></tr>';
		}
		if ( RewardGrantPolicy::DELIVERY_SCRATCH === $d['delivery'] ) {
			echo '<tr><th>' . esc_html__( 'Delivery', 'hvacb' ) . '</th><td>' . esc_html( sprintf( /* translators: %d: days */ _n( 'Scratch card. It opens by itself after %d day if the customer has not opened it. The gift is added when it opens.', 'Scratch card. It opens by itself after %d days if the customer has not opened it. The gift is added when it opens.', (int) $d['reveal_days'], 'hvacb' ), (int) $d['reveal_days'] ) ) . '</td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Reason', 'hvacb' ) . '</th><td>' . esc_html( ( $reasons[ $d['reason_code'] ] ?? '' ) . ( '' !== $d['reason_note'] ? ': ' . $d['reason_note'] : '' ) ) . '</td></tr>';
		if ( '' !== $d['public_message'] ) {
			echo '<tr><th>' . esc_html__( 'Message to customer', 'hvacb' ) . '</th><td>' . esc_html( $d['public_message'] ) . '</td></tr>';
		}
		if ( (int) $d['origin_booking_id'] > 0 ) {
			echo '<tr><th>' . esc_html__( 'Linked booking', 'hvacb' ) . '</th><td>#' . (int) $d['origin_booking_id'] . '</td></tr>';
		}
		if ( RewardGrantPolicy::KIND_ADJUST !== $d['kind'] ) {
		echo '<tr><th>' . esc_html__( 'Email', 'hvacb' ) . '</th><td>' . esc_html( ! empty( $d['notify'] ) ? __( 'The customer will be emailed', 'hvacb' ) : __( 'No email. The gift appears in their account.', 'hvacb' ) ) . '</td></tr>';
		}
		$note = RewardGrantPolicy::KIND_ADJUST === $d['kind']
			? __( 'These points are removed from the customer\'s balance and shown to them as "Adjustment by the business". Vouchers they already have are not affected. This cannot be undone here.', 'hvacb' )
			: __( 'The customer is not charged and none of their points are used. A gift cannot be undone once it has been given.', 'hvacb' );
		echo '</tbody></table><p class="description">' . esc_html( $note ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hvacb-gift-confirm">';
		wp_nonce_field( 'hvacb_gift_confirm_' . $token );
		echo '<input type="hidden" name="action" value="hvacb_give_reward_confirm"><input type="hidden" name="token" value="' . esc_attr( $token ) . '"><input type="hidden" name="contact" value="' . (int) $contact_id . '">';
		echo '<button type="submit" class="button button-primary">' . esc_html( RewardGrantPolicy::KIND_ADJUST === $d['kind'] ? __( 'Confirm and take back', 'hvacb' ) : __( 'Confirm and give', 'hvacb' ) ) . '</button> ';
		echo '<a class="button" href="' . esc_url( self::url( $contact_id ) ) . '">' . esc_html__( 'Start again', 'hvacb' ) . '</a></form></div>';
	}

	/** This customer's recent gifts, with the actions that apply to each. */
	private static function render_customer_gifts( int $contact_id ): void {
		$rows = Services::grants()->repository()->for_contact( $contact_id, 5 );
		if ( ! $rows ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Gifts given to this customer', 'hvacb' ) . '</h4><ul class="hvacb-gift-list">';
		foreach ( $rows as $g ) {
			self::render_gift_row( $g, $contact_id );
		}
		echo '</ul>';
	}

	private static function render_gift_row( array $g, int $contact_id ): void {
		$snap  = json_decode( (string) $g['snapshot'], true );
		$snap  = is_array( $snap ) ? $snap : array();
		list( $label, $tone ) = self::state_label( (string) $g['state'] );
		$id    = (int) $g['id'];
		$reasons = self::reasons();
		echo '<li><div><strong>' . esc_html( self::gift_text( (string) $g['kind'], $snap ) ) . '</strong> <span class="hvacb-badge hvacb-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
		echo '<br><small>' . esc_html( mysql2date( get_option( 'date_format' ), (string) $g['created_at'] ) ) . ' · ' . esc_html( $reasons[ $g['reason_code'] ] ?? '' );
		if ( (int) $g['origin_booking_id'] > 0 ) {
			echo ' · <a href="' . esc_url( \HVACB\Admin\Bookings\Scope::detail_url( (int) $g['origin_booking_id'] ) ) . '">' . esc_html( sprintf( /* translators: %d: booking number */ __( 'Booking #%d', 'hvacb' ), (int) $g['origin_booking_id'] ) ) . '</a>';
		}
		echo '</small>';
		if ( 'scratch' === (string) $g['delivery'] && 'issued' === $g['state'] ) {
			echo '<br><small>' . esc_html( self::scratch_label( $g ) ) . '</small>';
		}
		if ( RewardGrantPolicy::KIND_ADJUST !== $g['kind'] && ( 'issued' === $g['state'] || 'pending' === $g['notify_state'] ) ) {
			echo '<br><small>' . esc_html( self::mail_label( $g ) ) . '</small>';
		}
		if ( '' !== (string) $g['reason_note'] ) {
			echo '<br><small>' . esc_html( (string) $g['reason_note'] ) . '</small>';
		}
		if ( in_array( (string) $g['state'], array( 'allocated', 'needs_review', 'reserved' ), true ) && '' !== (string) $g['last_error'] ) {
			echo '<br><small>' . esc_html__( 'Last problem:', 'hvacb' ) . ' ' . esc_html( (string) $g['last_error'] ) . '</small>';
		}
		echo '</div><div class="hvacb-gift-actions">';
		if ( RewardGrantPolicy::is_cancellable( (string) $g['state'] ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'hvacb_gift_cancel_' . $id );
			echo '<input type="hidden" name="action" value="hvacb_give_reward_cancel"><input type="hidden" name="grant" value="' . $id . '">';
			echo '<input type="text" name="cancel_reason" placeholder="' . esc_attr__( 'Why cancel?', 'hvacb' ) . '" maxlength="500" required> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Cancel gift', 'hvacb' ) . '</button></form>';
		}
		if ( RewardGrantPolicy::is_withdrawable( $g ) && RewardGrantService::is_owner_tier( get_current_user_id() ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Withdraw this reward? The customer will no longer be able to use it.', 'hvacb' ) ) ) . ');">';
			wp_nonce_field( 'hvacb_gift_withdraw_' . $id );
			echo '<input type="hidden" name="action" value="hvacb_give_reward_withdraw"><input type="hidden" name="grant" value="' . $id . '">';
			echo '<input type="text" name="withdraw_reason" placeholder="' . esc_attr__( 'Why withdraw?', 'hvacb' ) . '" maxlength="500" required> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Withdraw reward', 'hvacb' ) . '</button></form>';
		}
		if ( 'issued' === $g['state'] && RewardGrantPolicy::KIND_ADJUST !== $g['kind'] && ( ! in_array( (string) $g['notify_state'], array( 'pending', 'sending' ), true ) || RewardGiftMail::is_unsure( $g ) ) ) {
			$resend = in_array( (string) $g['notify_state'], array( 'sent', 'failed', 'sending' ), true );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'hvacb_gift_mail_' . $id );
			echo '<input type="hidden" name="action" value="hvacb_give_reward_mail"><input type="hidden" name="grant" value="' . $id . '">';
			echo '<button type="submit" class="button">' . esc_html( $resend ? __( 'Send the email again', 'hvacb' ) : __( 'Email the customer', 'hvacb' ) ) . '</button></form>';
		}
		if ( in_array( (string) $g['state'], array( 'needs_review', 'reserved' ), true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'hvacb_gift_recheck_' . $id );
			echo '<input type="hidden" name="action" value="hvacb_give_reward_recheck"><input type="hidden" name="grant" value="' . $id . '">';
			echo '<button type="submit" class="button">' . esc_html__( 'Check again', 'hvacb' ) . '</button></form>';
		}
		echo '</div></li>';
	}

	/** Where a scratch-card gift is: waiting to be scratched, or already opened. */
	private static function scratch_label( array $g ): string {
		$card = \HVACB\Loyalty\ScratchService::manual_card( (string) $g['grant_key'] );
		if ( ! $card ) {
			return __( 'Scratch card: not found', 'hvacb' );
		}
		if ( 'revealed' === $card['status'] ) {
			return __( 'Scratch card: opened and given', 'hvacb' );
		}
		if ( in_array( $card['status'], array( 'issued', 'revealing' ), true ) ) {
			return sprintf( /* translators: %s: date */ __( 'Scratch card: not opened yet. It opens by itself on %s.', 'hvacb' ), wp_date( get_option( 'date_format' ), (int) strtotime( (string) $card['expires_at'] . ' UTC' ) ) );
		}
		return __( 'Scratch card: closed. Check it in the customer\'s rewards.', 'hvacb' );
	}

	/** What the owner is told about the email. "Sent" means the mail system accepted it. */
	private static function mail_label( array $g ): string {
		if ( RewardGiftMail::is_unsure( $g ) ) {
			return __( 'Email: not confirmed (you can send it again)', 'hvacb' );
		}
		$map = array(
			'not_requested' => __( 'Email: not sent', 'hvacb' ),
			'pending'       => __( 'Email: waiting to be sent', 'hvacb' ),
			'sending'       => __( 'Email: sending', 'hvacb' ),
			'sent'          => __( 'Email: handed to your mail system', 'hvacb' ),
			'failed'        => __( 'Email: could not be sent', 'hvacb' ),
		);
		return $map[ (string) $g['notify_state'] ] ?? '';
	}

	private static function render_settings( int $contact_id ): void {
		if ( ! current_user_can( 'hvacb_manage_team' ) ) {
			return;
		}
		$s = RewardGrantSettings::get();
		echo '<details class="hvacb-gift-settings"><summary>' . esc_html__( 'Gift settings', 'hvacb' ) . '</summary>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'hvacb_gift_settings' );
		echo '<input type="hidden" name="action" value="hvacb_gift_settings"><input type="hidden" name="contact" value="' . (int) $contact_id . '">';
		echo '<p><label><input type="checkbox" name="gift_enabled" value="1"' . checked( $s['enabled'], true, false ) . '> ' . esc_html__( 'Allow giving rewards', 'hvacb' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Default validity for voucher gifts (days)', 'hvacb' ) . ' <input type="number" name="gift_valid_days" min="1" max="3650" value="' . (int) $s['valid_days'] . '"></label></p>';
		echo '<fieldset><legend>' . esc_html__( 'What a Manager can give (when you have allowed it under Permissions)', 'hvacb' ) . '</legend>';
		echo '<p><label>' . esc_html__( 'Most points in one gift', 'hvacb' ) . ' <input type="number" name="gift_mgr_points" min="0" max="100000" value="' . (int) $s['manager_max_points'] . '"></label> ';
		echo '<label>' . esc_html__( 'Most value in one voucher', 'hvacb' ) . ' <input type="text" name="gift_mgr_value" inputmode="decimal" value="' . esc_attr( \HVACB\Commerce\Money::to_decimal( (int) $s['manager_max_value_minor'], Currency::decimals() ) ) . '"></label> ';
		echo '<label>' . esc_html__( 'Gifts per day', 'hvacb' ) . ' <input type="number" name="gift_mgr_daily" min="0" max="100" value="' . (int) $s['manager_daily'] . '"></label></p>';
		echo '<p class="description">' . esc_html__( 'Set a number to 0 to stop a Manager giving that kind of gift. A Manager can never give a free service or use Adjust points.', 'hvacb' ) . '</p></fieldset>';
		echo '<p><label>' . esc_html__( 'Default time before an unopened scratch card opens by itself (days)', 'hvacb' ) . ' <input type="number" name="gift_reveal_days" min="1" max="365" value="' . (int) $s['reveal_days'] . '"></label></p>';
		if ( current_user_can( 'hvacb_adjust_points' ) ) {
			echo '<p><label><input type="checkbox" name="gift_adjust_enabled" value="1"' . checked( $s['adjust_enabled'], true, false ) . '> ' . esc_html__( 'Allow taking points back (Adjust points)', 'hvacb' ) . '</label><br><span class="description">' . esc_html__( 'Off by default. Only the owner can use it, always with a written reason.', 'hvacb' ) . '</span></p>';
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></details>';
	}

	/** Recent gifts for the whole business, shown on the ledger's start page. */
	public static function render_recent(): void {
		if ( ! current_user_can( 'hvacb_manage_rewards' ) || StatementService::limited_to_own() ) {
			return; // a person limited to their own customers does not see the whole business's gifts
		}
		$rows = Services::grants()->repository()->recent( (int) BusinessContext::business_id(), 15 );
		if ( ! $rows ) {
			return;
		}
		self::assets( false );
		$names = self::names( array_map( static function ( $g ) {
			return (int) $g['contact_id'];
		}, $rows ) );
		$can   = RewardGrantService::can_issue( get_current_user_id() );
		echo '<section class="hvacb-gift-recent"><h3 class="hvacb-lg-h3">' . esc_html__( 'Recent gifts', 'hvacb' ) . '</h3><ul class="hvacb-gift-list">';
		foreach ( $rows as $g ) {
			$snap = json_decode( (string) $g['snapshot'], true );
			list( $label, $tone ) = self::state_label( (string) $g['state'] );
			$cid  = (int) $g['contact_id'];
			echo '<li><div><strong>' . esc_html( self::gift_text( (string) $g['kind'], is_array( $snap ) ? $snap : array() ) ) . '</strong> · <a href="' . esc_url( self::url( $cid ) ) . '">' . esc_html( $names[ $cid ] ?? __( 'Customer', 'hvacb' ) ) . '</a> <span class="hvacb-badge hvacb-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
			echo '<br><small>' . esc_html( mysql2date( get_option( 'date_format' ), (string) $g['created_at'] ) ) . ( $can ? ' · ' . esc_html( self::reasons()[ $g['reason_code'] ] ?? '' ) : '' ) . '</small></div></li>';
		}
		echo '</ul><p><a href="' . esc_url( add_query_arg( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'history', 'gifts' => 1 ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'See all gifts', 'hvacb' ) . ' &rarr;</a></p></section>';
	}

	/** Every gift, filterable, with a results line for the month. */
	public static function render_all(): void {
		if ( ! current_user_can( 'hvacb_manage_rewards' ) || StatementService::limited_to_own() ) {
			return;
		}
		self::assets( false );
		$repo = Services::grants()->repository();
		$biz  = (int) BusinessContext::business_id();
		$f    = array();
		foreach ( array( 'state', 'reason', 'kind' ) as $k ) {
			$f[ $k ] = isset( $_GET[ $k ] ) ? sanitize_key( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		}
		$per   = 20;
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$res   = $repo->page( $biz, $f, $per, ( $paged - 1 ) * $per );
		$since = gmdate( 'Y-m-01 00:00:00', (int) current_time( 'timestamp', true ) );
		$st    = $repo->stats( $biz, $since );
		$base  = array( 'page' => RewardsHubPage::PAGE, 'tab' => 'history', 'gifts' => 1 );

		echo '<section class="hvacb-gift-recent"><h3 class="hvacb-lg-h3">' . esc_html__( 'All gifts', 'hvacb' ) . '</h3>';
		$bits = array( sprintf( /* translators: %s: number of gifts */ _n( '%s gift given this month', '%s gifts given this month', $st['given'], 'hvacb' ), number_format_i18n( $st['given'] ) ) );
		if ( $st['points'] > 0 ) {
			$bits[] = sprintf( /* translators: %s: number of points */ _n( '%s point', '%s points', $st['points'], 'hvacb' ), number_format_i18n( $st['points'] ) );
		}
		if ( $st['fixed_minor'] > 0 ) {
			$bits[] = sprintf( /* translators: %s: amount */ __( '%s in fixed vouchers', 'hvacb' ), Currency::format( $st['fixed_minor'] ) );
		}
		if ( $st['vouchers'] > 0 ) {
			$bits[] = sprintf( /* translators: 1: used, 2: given */ __( '%1$d of %2$d vouchers used', 'hvacb' ), $st['vouchers_used'], $st['vouchers'] );
		}
		echo '<p class="hvacb-gift-results">' . esc_html( implode( ' · ', $bits ) ) . '</p>';
		echo '<form method="get" class="hvacb-gift-filters"><input type="hidden" name="page" value="' . esc_attr( RewardsHubPage::PAGE ) . '"><input type="hidden" name="tab" value="history"><input type="hidden" name="gifts" value="1">';
		echo '<select name="state" aria-label="' . esc_attr__( 'Status', 'hvacb' ) . '"><option value="">' . esc_html__( 'Any status', 'hvacb' ) . '</option>';
		foreach ( array( 'allocated', 'issuing', 'issued', 'cancelled', 'withdrawn', 'needs_review' ) as $sv ) {
			echo '<option value="' . esc_attr( $sv ) . '"' . selected( $f['state'], $sv, false ) . '>' . esc_html( self::state_label( $sv )[0] ) . '</option>';
		}
		echo '</select><select name="reason" aria-label="' . esc_attr__( 'Reason', 'hvacb' ) . '"><option value="">' . esc_html__( 'Any reason', 'hvacb' ) . '</option>';
		foreach ( self::reasons() as $rv => $rl ) {
			echo '<option value="' . esc_attr( $rv ) . '"' . selected( $f['reason'], $rv, false ) . '>' . esc_html( $rl ) . '</option>';
		}
		echo '</select> <button class="button" type="submit">' . esc_html__( 'Filter', 'hvacb' ) . '</button></form>';

		$names = self::names( array_map( static function ( $g ) {
			return (int) $g['contact_id'];
		}, $res['rows'] ) );
		echo '<ul class="hvacb-gift-list">';
		foreach ( $res['rows'] as $g ) {
			$snap = json_decode( (string) $g['snapshot'], true );
			list( $label, $tone ) = self::state_label( (string) $g['state'] );
			$cid = (int) $g['contact_id'];
			echo '<li><div><strong>' . esc_html( self::gift_text( (string) $g['kind'], is_array( $snap ) ? $snap : array() ) ) . '</strong> · <a href="' . esc_url( self::url( $cid ) ) . '">' . esc_html( $names[ $cid ] ?? __( 'Customer', 'hvacb' ) ) . '</a> <span class="hvacb-badge hvacb-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
			echo '<br><small>' . esc_html( mysql2date( get_option( 'date_format' ), (string) $g['created_at'] ) ) . ' · ' . esc_html( self::reasons()[ $g['reason_code'] ] ?? '' ) . ' · ' . esc_html( self::mail_label( $g ) ) . '</small></div></li>';
		}
		echo '</ul>';
		if ( ! $res['rows'] ) {
			echo '<p>' . esc_html__( 'No gifts match.', 'hvacb' ) . '</p>';
		}
		$pages = (int) ceil( $res['total'] / $per );
		if ( $pages > 1 ) {
			echo '<p>';
			for ( $i = 1; $i <= $pages; $i++ ) {
				echo '<a class="button' . ( $i === $paged ? ' button-primary' : '' ) . '" href="' . esc_url( add_query_arg( array_merge( $base, array_filter( $f ), array( 'paged' => $i ) ), admin_url( 'admin.php' ) ) ) . '">' . (int) $i . '</a> ';
			}
			echo '</p>';
		}
		echo '</section>';
	}

	/** @return array<int,string> contact id => display name */
	private static function names( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT id, first_name, last_name, email FROM {$wpdb->prefix}bit_crm_contacts WHERE id IN ({$marks})",
			$ids
		), ARRAY_A );
		$out = array();
		foreach ( $rows as $r ) {
			$n = trim( (string) $r['first_name'] . ' ' . (string) $r['last_name'] );
			$out[ (int) $r['id'] ] = '' !== $n ? $n : (string) $r['email'];
		}
		return $out;
	}
}
