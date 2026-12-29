<?php
/**
 * Owner screen for Loyalty Challenges: a tab in the Loyalty hub. Owner tier only (hvacb_manage_challenges).
 * Every change is a nonce-checked POST; nothing here moves money. Prizes become ordinary reward gifts.
 *
 * @package HVACB
 */

namespace HVACB\Admin;

use HVACB\Challenges\ChallengeConfig;
use HVACB\Challenges\ChallengeEngine;
use HVACB\Challenges\ChallengeSchedule;
use HVACB\Challenges\ChallengeStore;
use HVACB\Challenges\RoundState;
use HVACB\Core\AuditLog;
use HVACB\Support\Assets;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class ChallengesPage {
	public static function register(): void {
		foreach ( array( 'save', 'activate', 'pause', 'switch', 'round', 'delete' ) as $a ) {
			add_action( 'admin_post_hvacb_challenge_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	private static function guard( string $nonce ): void {
		if ( 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) || ! current_user_can( 'hvacb_manage_challenges' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'challenges' ), $args ), admin_url( 'admin.php' ) );
	}

	private static function back( string $notice, array $args = array() ): void {
		wp_safe_redirect( self::url( array_merge( $args, array( 'ch_notice' => $notice ) ) ) );
		exit;
	}

	private static function post( string $k ): string {
		return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	private static function catalogue(): callable {
		return static function ( $id ) {
			foreach ( (array) ( \HVACB\Growth\RewardsService::configuration()['rewards'] ?? array() ) as $r ) {
				if ( (string) ( $r['id'] ?? '' ) === (string) $id && in_array( (string) ( $r['type'] ?? '' ), array( 'fixed_discount', 'percentage_discount', 'free_addon' ), true ) ) {
					return $r;
				}
			}
			return array();
		};
	}

	/* ------------------------------------------------------------ handlers */

	public static function handle_switch(): void {
		self::guard( 'hvacb_challenge_switch' );
		$on = '1' === self::post( 'enabled' );
		update_option( 'hvacb_challenges_enabled', $on ? '1' : '0', false );
		AuditLog::record( 'challenges_switch', $on ? 'Challenges were switched on.' : 'Challenges were switched off.', array(), 'challenges', 0 );
		if ( $on ) {
			ChallengeEngine::schedule_tick( 60 );
		}
		self::back( $on ? 'switched_on' : 'switched_off' );
	}

	public static function handle_save(): void {
		self::guard( 'hvacb_challenge_save' );
		$id    = absint( self::post( 'id' ) );
		$store = new ChallengeStore();
		$old   = $id ? $store->challenge( $id ) : null;
		if ( $id && ( ! $old || ! in_array( $old['status'], array( 'draft', 'paused' ), true ) ) ) {
			self::back( 'not_editable' ); // an active challenge is paused before it is changed
		}
		$tiers = array();
		foreach ( array( 1, 2, 3 ) as $i ) {
			if ( '' === self::post( 't' . $i . '_kind' ) ) {
				continue;
			}
			$tiers[] = array( 'qty' => max( 1, (int) self::post( 't' . $i . '_qty' ) ), 'prize' => array(
				'kind' => self::post( 't' . $i . '_kind' ), 'points' => self::post( 't' . $i . '_points' ), 'amount' => self::post( 't' . $i . '_amount' ),
				'percent' => self::post( 't' . $i . '_percent' ), 'max_discount' => self::post( 't' . $i . '_max' ), 'reward_id' => self::post( 't' . $i . '_reward' ),
			) );
		}
		if ( ! in_array( self::post( 'mode' ), array( 'ranked', 'first_n', 'random' ), true ) ) {
			$tiers = array_slice( $tiers, 0, 1 ); // one prize for everyone who wins
			if ( $tiers ) {
				$tiers[0]['qty'] = 1;
			}
		}
		$in = array(
			'name' => self::post( 'name' ), 'description' => self::post( 'description' ), 'terms' => self::post( 'terms' ), 'recurrence' => self::post( 'recurrence' ),
			'anchor' => self::post( 'anchor' ), 'once_end' => self::post( 'once_end' ), 'timezone' => self::post( 'timezone' ), 'grace_days' => (int) self::post( 'grace_days' ),
			'min_spend' => self::post( 'min_spend' ), 'count_on' => self::post( 'count_on' ), 'mode' => self::post( 'mode' ), 'rank_by' => self::post( 'rank_by' ), 'threshold_count' => (int) self::post( 'threshold_count' ),
			'threshold_spend' => self::post( 'threshold_spend' ), 'max_winners' => (int) self::post( 'max_winners' ), 'budget' => self::post( 'budget' ),
			'budget_points' => (int) self::post( 'budget_points' ), 'tiers' => $tiers, 'show_names' => '1' === self::post( 'show_names' ),
			'results_email' => self::post( 'results_email' ), 'winner_email' => '1' === self::post( 'winner_email' ),
		);
		$n = ChallengeConfig::normalize( $in, Currency::decimals(), Currency::code(), (int) \HVACB\Loyalty\RewardGrantSettings::get()['valid_days'], wp_timezone_string() ?: 'UTC', self::catalogue() );
		if ( ! $n['ok'] ) {
			set_transient( 'hvacb_ch_err_' . get_current_user_id(), array( 'errors' => $n['errors'], 'input' => $in ), 300 );
			self::back( 'invalid', $id ? array( 'edit' => $id ) : array( 'edit' => 'new' ) );
		}
		$cfg = array( 'norm' => $n['config'], 'selection' => $n['selection'], 'cursor' => (int) ( json_decode( (string) ( $old['config'] ?? '' ), true )['cursor'] ?? 0 ) ); // editing never rewinds the round counter
		if ( $id ) {
			$store->save_challenge( $id, $n['config']['name'], $cfg, true );
			AuditLog::record( 'challenge_saved', 'A challenge was edited.', array(), 'challenge', $id );
		} else {
			$id = $store->create_challenge( $n['config']['name'], $cfg, get_current_user_id() );
			AuditLog::record( 'challenge_created', 'A challenge was created as a draft.', array(), 'challenge', $id );
		}
		self::back( 'saved', array( 'edit' => $id ) );
	}

	public static function handle_activate(): void {
		self::guard( 'hvacb_challenge_activate' );
		$id    = absint( self::post( 'id' ) );
		$store = new ChallengeStore();
		$ch    = $store->challenge( $id );
		if ( ! $ch || ! in_array( $ch['status'], array( 'draft', 'paused' ), true ) ) {
			self::back( 'not_editable' );
		}
		if ( '1' !== self::post( 'confirm_terms' ) ) {
			self::back( 'confirm_needed', array( 'edit' => $id ) );
		}
		$cfg = json_decode( (string) $ch['config'], true );
		$n   = (array) ( $cfg['norm'] ?? array() );
		if ( 'qualified' === ( $n['results_email'] ?? 'off' ) && '1' !== self::post( 'confirm_email' ) ) {
			self::back( 'email_confirm_needed', array( 'edit' => $id ) ); // the owner approves the results email per challenge
		}
		if ( ! ChallengeEngine::enabled() ) {
			self::back( 'switch_off' );
		}
		$now    = time();
		$latest = ChallengeSchedule::latest_started( $n['recurrence'], $n['timezone'], $n['anchor'], $now, $n['once_end'], (int) $n['grace_days'] );
		$cursor = max( 0, $latest );
		$first  = ChallengeSchedule::round( $n['recurrence'], $n['timezone'], $n['anchor'], $cursor, $n['once_end'], (int) $n['grace_days'] );
		if ( ! $first || $now >= $first['cutoff_ts'] ) {
			self::back( 'window_over', array( 'edit' => $id ) ); // a one-off challenge whose dates have passed cannot start
		}
		$cfg['cursor'] = max( (int) ( $cfg['cursor'] ?? 0 ), $cursor ); // a resume never recreates rounds that passed while it was paused
		$store->save_challenge( $id, (string) $ch['name'], $cfg, false );
		if ( $store->set_challenge( $id, (string) $ch['status'], 'active', array( 'activated_by' => get_current_user_id(), 'activated_at' => current_time( 'mysql', true ) ) ) ) {
			update_option( 'hvacb_challenges_live', '1', false );
			AuditLog::record( 'challenge_activated', 'A challenge was activated. Orders placed before this moment never count.', array( 'results_email_approved' => 'qualified' === ( $n['results_email'] ?? 'off' ) ), 'challenge', $id );
			ChallengeEngine::schedule_tick( 30 );
		}
		self::back( 'activated' );
	}

	/** Only a draft that never ran can be deleted. Anything that has run is kept for the record. */
	public static function handle_delete(): void {
		self::guard( 'hvacb_challenge_delete' );
		$id    = absint( self::post( 'id' ) );
		$store = new ChallengeStore();
		$ch    = $store->challenge( $id );
		if ( ! $ch || 'draft' !== $ch['status'] || $store->rounds_of( $id, 1 ) ) {
			self::back( 'not_editable' );
		}
		global $wpdb;
		$wpdb->delete( \HVACB\Database\Installer::table( 'challenges' ), array( 'id' => $id, 'status' => 'draft' ) );
		AuditLog::record( 'challenge_deleted', 'A draft challenge was deleted.', array(), 'challenge', $id );
		self::back( 'deleted' );
	}

	public static function handle_pause(): void {
		self::guard( 'hvacb_challenge_pause' );
		$id = absint( self::post( 'id' ) );
		if ( ( new ChallengeStore() )->set_challenge( $id, 'active', 'paused' ) ) {
			AuditLog::record( 'challenge_paused', 'A challenge was paused. Rounds already open still finish.', array(), 'challenge', $id );
		}
		self::back( 'paused' );
	}

	public static function handle_round(): void {
		self::guard( 'hvacb_challenge_round' );
		$id    = absint( self::post( 'round' ) );
		$act   = self::post( 'do' );
		$store = new ChallengeStore();
		$r     = $store->round( $id );
		if ( ! $r ) {
			self::back( 'not_found' );
		}
		$marks = (string) $r['last_error'];
		$ok    = false;
		if ( 'accept_review' === $act && RoundState::NEEDS_REVIEW === $r['state'] && 'orders_need_review' === $marks ) {
			$ok = $store->transition_round( $id, RoundState::NEEDS_REVIEW, RoundState::FINALIZING, array( 'last_error' => 'accepted_review', 'next_attempt_at' => null ) );
		} elseif ( 'approve_budget' === $act && RoundState::NEEDS_REVIEW === $r['state'] && 'over_budget' === $marks ) {
			$ok = $store->transition_round( $id, RoundState::NEEDS_REVIEW, RoundState::FINALIZING, array( 'last_error' => 'budget_approved', 'next_attempt_at' => null ) );
		} elseif ( 'cancel' === $act && RoundState::cancellable( (string) $r['state'] ) ) {
			$ok = $store->transition_round( $id, (string) $r['state'], RoundState::CANCELLED );
		}
		if ( $ok ) {
			AuditLog::record( 'challenge_round_' . $act, 'The owner acted on a challenge round.', array( 'round' => $id ), 'challenge_round', $id );
			ChallengeEngine::schedule_tick( 30 );
		}
		self::back( $ok ? 'round_done' : 'round_blocked' );
	}

	/* ------------------------------------------------------------ screens */

	private const MODES = array(
		'random'      => array( 'Lucky draw', 'One random pick per customer.' ),
		'ranked'      => array( 'Leaderboard', 'Most visits or highest spend wins.' ),
		'first_n'     => array( 'Fastest first', 'The first to qualify win.' ),
		'achievement' => array( 'Hit the target', 'Everyone who reaches it wins.' ),
		'everyone'    => array( 'Everyone wins', 'Every qualifying customer gets the prize.' ),
	);

	private static function say( string $code ): string {
		$map = array(
			'name_required' => 'Give the challenge a name.', 'random_gated' => 'Random draws are not available yet.', 'recurrence_invalid' => 'Choose how often it repeats.',
			'timezone_invalid' => 'Choose a time zone.', 'dates_invalid' => 'Choose a first day and a last day (the last day cannot be before the first).', 'anchor_invalid' => 'Choose a valid start date.',
			'too_many_tiers' => 'A challenge can have up to 5 prizes.', 'no_prize' => 'Add at least one prize.', 'prize_value_invalid' => 'A prize needs a value above zero.',
			'prize_kind_invalid' => 'Choose what kind of prize each prize is.', 'unknown_mode' => 'Choose who wins.', 'min_spend_invalid' => 'The minimum order value is not a valid amount.',
			'threshold_spend_invalid' => 'The target spend is not a valid amount.', 'budget_invalid' => 'The spending limit is not a valid amount.',
			'prize_reward_not_found' => 'The saved reward you chose no longer exists.', 'prize_no_points' => 'Enter how many points the prize is worth.', 'prize_invalid_amount' => 'Enter the voucher amount.',
			'cap_or_budget_required' => 'Set a cap on winners or a spending limit, so the cost is bounded.', 'threshold_required' => 'Set a target number of visits or a target spend.', 'tier_quantity' => 'Each prize needs at least one winner.', 'rank_by' => 'Choose whether to rank customers by visits or spend.', 'one_prize_only' => 'This way of choosing winners has a single prize.',
			'prize_points_invalid' => 'Enter how many points the prize is worth.', 'prize_points_range' => 'The points are outside the allowed range.', 'prize_amount_invalid' => 'Enter a valid voucher amount.',
			'prize_amount_range' => 'The voucher amount is outside the allowed range.', 'prize_percent_range' => 'The percentage must be between 1 and 100.', 'prize_cap_required' => 'A percentage voucher needs a largest discount.',
			'prize_reward_type_unsupported' => 'That saved reward cannot be used as a challenge prize.', 'prize_validity_range' => 'The voucher validity is outside the allowed range.',
		);
		return $map[ $code ] ?? ucfirst( str_replace( '_', ' ', $code ) ) . '.';
	}

	private static function notice(): void {
		$map = array(
			'switched_on' => array( 'success', 'Challenges are on. Nothing is counted until you activate a challenge.' ), 'switched_off' => array( 'info', 'Challenges are off. Open rounds are left as they are.' ),
			'deleted' => array( 'info', 'Draft deleted.' ), 'saved' => array( 'success', 'Saved as a draft. Review the summary on the right, then activate when you are ready.' ),
			'activated' => array( 'success', 'Activated. Only orders placed from now on count.' ), 'paused' => array( 'info', 'Paused. Rounds already open still finish.' ),
			'not_editable' => array( 'warning', 'Pause an active challenge before changing it.' ), 'confirm_needed' => array( 'warning', 'Tick the confirmation before activating.' ),
			'email_confirm_needed' => array( 'warning', 'Tick the box to approve the results email before activating.' ), 'switch_off' => array( 'warning', 'Switch Challenges on first.' ),
			'window_over' => array( 'warning', 'The dates of this challenge have already passed.' ), 'round_done' => array( 'success', 'Done.' ),
			'round_blocked' => array( 'warning', 'That action is not available for this round.' ), 'not_found' => array( 'warning', 'Not found.' ),
		);
		$k = isset( $_GET['ch_notice'] ) ? sanitize_key( wp_unslash( $_GET['ch_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $map[ $k ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $map[ $k ][0] ) . ' inline"><p>' . esc_html__( $map[ $k ][1], 'hvacb' ) . '</p></div>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		}
	}

	private static function form( string $action, array $fields, string $label, string $class = 'button', string $confirm = '' ): void {
		echo '<form method="post" class="hvacb-ch-inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '' ) . '>';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function assets(): void {
		wp_enqueue_style( 'hvacb-challenges', Assets::url( 'assets/css/hvacb-challenges.css' ), array(), Assets::version( 'assets/css/hvacb-challenges.css' ) );
		wp_enqueue_script( 'hvacb-challenges', Assets::url( 'assets/js/hvacb-challenges.js' ), array(), Assets::version( 'assets/js/hvacb-challenges.js' ), true );
	}

	/** One line a person can read: "Monthly from 1 Jan 2027, top 3 by visits". */
	private static function summary( array $n ): string {
		$rec  = (string) ( $n['recurrence'] ?? '' );
		$when = 'once' === $rec ? sprintf( /* translators: 1: first day, 2: last day */ __( 'One-off, %1$s to %2$s', 'hvacb' ), (string) ( $n['anchor'] ?? '' ), (string) ( $n['once_end'] ?? '' ) ) : sprintf( /* translators: 1: how often, 2: start date */ __( '%1$s from %2$s', 'hvacb' ), ucfirst( $rec ), (string) ( $n['anchor'] ?? '' ) );
		$mode = self::MODES[ (string) ( $n['mode'] ?? '' ) ][0] ?? '';
		return trim( $when . ( '' !== $mode ? ' · ' . $mode : '' ) );
	}

	private static function prize_text( array $p ): string {
		$k = (string) ( $p['kind'] ?? '' );
		if ( 'points' === $k ) {
			/* translators: %s: points */
			return sprintf( __( '%s points', 'hvacb' ), number_format_i18n( (int) ( $p['points'] ?? 0 ) ) );
		}
		if ( 'fixed' === $k ) {
			/* translators: %s: amount */
			return sprintf( __( '%s voucher', 'hvacb' ), Currency::symbol() . (string) ( $p['amount'] ?? '' ) );
		}
		if ( 'percent' === $k ) {
			/* translators: %s: percent */
			return sprintf( __( '%s%% voucher', 'hvacb' ), (string) ( $p['percent'] ?? '' ) );
		}
		return __( 'A saved reward', 'hvacb' );
	}

	public static function render(): void {
		if ( ! current_user_can( 'hvacb_manage_challenges' ) ) {
			echo '<p>' . esc_html__( 'Only the business owner can manage Challenges.', 'hvacb' ) . '</p>';
			return;
		}
		self::assets();
		echo '<div class="hvacb-ch">';
		self::notice();
		$on   = ChallengeEngine::enabled();
		$edit = isset( $_GET['edit'] ) ? sanitize_text_field( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $on && '' !== $edit ) {
			self::render_form( 'new' === $edit ? 0 : absint( $edit ) );
			echo '</div>';
			return;
		}
		echo '<div class="hvacb-ch-head"><div><h2>' . esc_html__( 'Challenges', 'hvacb' ) . '</h2><p class="description">' . esc_html__( 'Reward your most active customers. Customers who qualify are told the results, and winners receive their prize automatically.', 'hvacb' ) . '</p></div><div class="hvacb-ch-head__actions">';
		echo '<span class="hvacb-badge ' . ( $on ? 'hvacb-badge--success' : 'hvacb-badge--muted' ) . '">' . ( $on ? esc_html__( 'On', 'hvacb' ) : esc_html__( 'Off', 'hvacb' ) ) . '</span>';
		self::form( 'hvacb_challenge_switch', array( 'enabled' => $on ? '0' : '1' ), $on ? __( 'Switch off', 'hvacb' ) : __( 'Switch on', 'hvacb' ), $on ? 'button' : 'button button-primary' );
		if ( $on ) {
			echo '<a class="button button-primary" href="' . esc_url( self::url( array( 'edit' => 'new' ) ) ) . '">' . esc_html__( 'New challenge', 'hvacb' ) . '</a>';
		}
		echo '</div></div>';
		if ( ! $on ) {
			echo '<div class="hvacb-card hvacb-ch-empty"><h3>' . esc_html__( 'Challenges are switched off', 'hvacb' ) . '</h3><p>' . esc_html__( 'While off, nothing is recorded and no customer sees anything. Switch on, create a draft, check it, then activate it.', 'hvacb' ) . '</p></div></div>';
			return;
		}
		$store = new ChallengeStore();
		$rows  = $store->challenges( array(), 50 );
		if ( ! $rows ) {
			echo '<div class="hvacb-card hvacb-ch-empty"><h3>' . esc_html__( 'Create your first challenge', 'hvacb' ) . '</h3><p>' . esc_html__( 'For example: "Most visits this month wins a $50 voucher". You choose the dates, who can win and the prize. Only orders placed after you activate it count.', 'hvacb' ) . '</p><p><a class="button button-primary" href="' . esc_url( self::url( array( 'edit' => 'new' ) ) ) . '">' . esc_html__( 'New challenge', 'hvacb' ) . '</a></p></div></div>';
			return;
		}
		$badge = array( 'active' => 'success', 'paused' => 'warning', 'draft' => 'muted' );
		foreach ( $rows as $ch ) {
			$cfg = (array) json_decode( (string) $ch['config'], true );
			$n   = (array) ( $cfg['norm'] ?? array() );
			echo '<section class="hvacb-card hvacb-ch-card"><div class="hvacb-ch-card__top"><div><h3>' . esc_html( $ch['name'] ) . '</h3><p class="hvacb-ch-card__meta">' . esc_html( self::summary( $n ) ) . '</p>';
			$prizes = array();
			foreach ( (array) ( $n['tiers'] ?? array() ) as $t ) {
				$prizes[] = ( in_array( (string) ( $n['mode'] ?? '' ), array( 'ranked', 'first_n', 'random' ), true ) ? (int) $t['qty'] . ' × ' : '' ) . self::prize_text( (array) $t['prize'] );
			}
			if ( $prizes ) {
				echo '<p class="hvacb-ch-card__meta">' . esc_html__( 'Prizes:', 'hvacb' ) . ' ' . esc_html( implode( ', ', $prizes ) ) . '</p>';
			}
			echo '</div><div class="hvacb-ch-card__side"><span class="hvacb-badge hvacb-badge--' . esc_attr( $badge[ $ch['status'] ] ?? 'muted' ) . '">' . esc_html( ucfirst( (string) $ch['status'] ) ) . '</span></div></div>';
			echo '<div class="hvacb-ch-actions">';
			if ( in_array( $ch['status'], array( 'draft', 'paused' ), true ) ) {
				echo '<a class="button" href="' . esc_url( self::url( array( 'edit' => (int) $ch['id'] ) ) ) . '">' . esc_html( 'draft' === $ch['status'] ? __( 'Review and activate', 'hvacb' ) : __( 'Edit or resume', 'hvacb' ) ) . '</a>';
				if ( 'draft' === $ch['status'] && ! $store->rounds_of( (int) $ch['id'], 1 ) ) {
					self::form( 'hvacb_challenge_delete', array( 'id' => (int) $ch['id'] ), __( 'Delete', 'hvacb' ), 'button-link-delete', __( 'Delete this draft?', 'hvacb' ) );
				}
			}
			if ( 'active' === $ch['status'] ) {
				self::form( 'hvacb_challenge_pause', array( 'id' => (int) $ch['id'] ), __( 'Pause', 'hvacb' ), 'button', __( 'Pause this challenge? Rounds already open will still finish.', 'hvacb' ) );
			}
			echo '</div>';
			self::render_rounds( $store, (int) $ch['id'] );
			echo '</section>';
		}
		echo '</div>';
	}

	private static function render_rounds( ChallengeStore $store, int $challenge_id ): void {
		$rounds = $store->rounds_of( $challenge_id, 6 );
		if ( ! $rounds ) {
			return;
		}
		$labels = array( 'orders_need_review' => 'Some orders need your decision before winners can be chosen.', 'over_budget' => 'The prizes would cost more than your spending limit.', 'snapshot_changed' => 'The round settings changed unexpectedly.', 'too_large' => 'Too many entries to process automatically.', 'prize_unavailable' => 'A prize is no longer available.', 'missed_round' => 'This round was missed: the challenge was not running while it was open.' );
		$tone   = array( 'finalized' => 'success', 'closed' => 'success', 'open' => 'info', 'grace' => 'info', 'needs_review' => 'warning', 'cancelled' => 'muted' );
		echo '<details class="hvacb-ch-rounds"' . ( $store->rounds_in( array( RoundState::NEEDS_REVIEW ), 1 ) ? ' open' : '' ) . '><summary>' . esc_html__( 'Rounds', 'hvacb' ) . '</summary><div class="hvacb-table-wrap"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Round', 'hvacb' ) . '</th><th>' . esc_html__( 'Status', 'hvacb' ) . '</th><th>' . esc_html__( 'Qualifying orders', 'hvacb' ) . '</th><th>' . esc_html__( 'Winners', 'hvacb' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'hvacb' ) . '</span></th></tr></thead><tbody>';
		foreach ( $rounds as $r ) {
			$why = (string) $r['last_error'];
			$st  = (string) $r['state'];
			echo '<tr><td>' . esc_html( $r['occurrence_key'] ) . '</td><td><span class="hvacb-badge hvacb-badge--' . esc_attr( $tone[ $st ] ?? 'muted' ) . '">' . esc_html( ucfirst( str_replace( '_', ' ', $st ) ) ) . '</span>' . ( RoundState::NEEDS_REVIEW === $st && isset( $labels[ $why ] ) ? '<span class="hvacb-cell-sub">' . esc_html__( $labels[ $why ], 'hvacb' ) . '</span>' : '' ) . '</td>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			echo '<td>' . (int) $store->count_orders( (int) $r['id'], 'qualified' ) . '</td><td>' . (int) $r['winners_n'] . '</td><td class="hvacb-ch-actions">';
			if ( RoundState::NEEDS_REVIEW === $st && 'orders_need_review' === $why ) {
				self::form( 'hvacb_challenge_round', array( 'round' => (int) $r['id'], 'do' => 'accept_review' ), __( 'Continue without those orders', 'hvacb' ), 'button', __( 'Choose winners without the orders that need review?', 'hvacb' ) );
			}
			if ( RoundState::NEEDS_REVIEW === $st && 'over_budget' === $why ) {
				self::form( 'hvacb_challenge_round', array( 'round' => (int) $r['id'], 'do' => 'approve_budget' ), __( 'Approve the cost', 'hvacb' ), 'button', __( 'Approve the extra cost and give the prizes?', 'hvacb' ) );
			}
			if ( RoundState::cancellable( $st ) ) {
				self::form( 'hvacb_challenge_round', array( 'round' => (int) $r['id'], 'do' => 'cancel' ), __( 'Cancel round', 'hvacb' ), 'button-link-delete', __( 'Cancel this round? No prizes will be given for it.', 'hvacb' ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></details>';
	}

	private static function timezones( string $selected ): string {
		$o = '';
		foreach ( \DateTimeZone::listIdentifiers() as $z ) {
			$o .= '<option value="' . esc_attr( $z ) . '"' . selected( $selected, $z, false ) . '>' . esc_html( str_replace( '_', ' ', $z ) ) . '</option>';
		}
		return $o;
	}

	/** A small "?" that explains a field. Works on hover, keyboard focus and tap; the text is also the button's accessible name. */
	private static function tip( string $text ): string {
		return '<span class="hvacb-ch-tip"><button type="button" class="hvacb-ch-tip__btn" aria-label="' . esc_attr( $text ) . '"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span></button><span class="hvacb-ch-tip__bubble" role="tooltip">' . esc_html( $text ) . '</span></span>';
	}

	private static function lbl( string $for, string $text, string $tip = '' ): string {
		return '<span class="hvacb-ch-lbl"><label for="' . esc_attr( $for ) . '">' . esc_html( $text ) . '</label>' . ( '' !== $tip ? self::tip( $tip ) : '' ) . '</span>';
	}

	private static function money( string $id, string $name, string $value, string $sym ): string {
		return '<span class="hvacb-ch-money"><span aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" inputmode="decimal" value="' . esc_attr( $value ) . '"></span>';
	}

	private static function render_form( int $id ): void {
		$store = new ChallengeStore();
		$ch    = $id ? $store->challenge( $id ) : null;
		$cfg   = $ch ? (array) json_decode( (string) $ch['config'], true ) : array();
		$n     = (array) ( $cfg['norm'] ?? array() );
		$err   = get_transient( 'hvacb_ch_err_' . get_current_user_id() );
		$tz    = (string) ( $n['timezone'] ?? wp_timezone_string() );
		$tz    = ChallengeSchedule::timezone( $tz ) ? $tz : 'UTC';
		$sym   = Currency::symbol();
		$mode  = (string) ( $n['mode'] ?? 'random' );
		$dec   = static function ( string $k ) use ( $n ): string {
			return ! empty( $n[ $k ] ) ? \HVACB\Commerce\Money::to_decimal( (int) $n[ $k ], Currency::decimals() ) : '';
		};
		echo '<p class="hvacb-ch-back"><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All challenges', 'hvacb' ) . '</a></p>';
		echo '<h2>' . esc_html( $ch ? __( 'Edit challenge', 'hvacb' ) : __( 'New challenge', 'hvacb' ) ) . '</h2>';
		if ( is_array( $err ) ) {
			delete_transient( 'hvacb_ch_err_' . get_current_user_id() );
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Please fix the following, then save again:', 'hvacb' ) . '</strong></p><ul class="hvacb-ch-errs">';
			foreach ( array_unique( (array) $err['errors'] ) as $e ) {
				echo '<li>' . esc_html( self::say( (string) $e ) ) . '</li>';
			}
			echo '</ul></div>';
		}
		echo '<div class="hvacb-ch-layout"><form method="post" class="hvacb-ch-form" id="hvacb-ch-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mode="' . esc_attr( $mode ) . '">';
		wp_nonce_field( 'hvacb_challenge_save' );
		echo '<input type="hidden" name="action" value="hvacb_challenge_save"><input type="hidden" name="id" value="' . (int) $id . '">';

		$ords = array( 1 => '1st', 2 => '2nd', 3 => '3rd' );
		// 1. Basics
		echo '<section class="hvacb-card"><h3>' . esc_html__( '1. Basics', 'hvacb' ) . '</h3>';
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-name', __( 'Name', 'hvacb' ), __( 'What customers see, for example "Daily Lucky Draw".', 'hvacb' ) ) . '<input type="text" id="ch-name" name="name" maxlength="160" required placeholder="' . esc_attr__( 'Daily Lucky Draw', 'hvacb' ) . '" value="' . esc_attr( (string) ( $n['name'] ?? '' ) ) . '"></div>';
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-desc', __( 'Tagline', 'hvacb' ), __( 'Optional. One line under the name.', 'hvacb' ) ) . '<input type="text" id="ch-desc" name="description" maxlength="500" value="' . esc_attr( (string) ( $n['description'] ?? '' ) ) . '"></div>';
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-terms', __( 'Rules', 'hvacb' ), __( 'Optional. Shown to customers, for example how ties are settled.', 'hvacb' ) ) . '<textarea id="ch-terms" name="terms" rows="3" maxlength="1000">' . esc_textarea( (string) ( $n['terms'] ?? '' ) ) . '</textarea></div></section>';

		// 2. Schedule
		$rec = (string) ( $n['recurrence'] ?? 'daily' );
		echo '<section class="hvacb-card"><h3>' . esc_html__( '2. Schedule', 'hvacb' ) . '</h3><div class="hvacb-ch-grid">';
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-rec', __( 'Repeats', 'hvacb' ), __( 'How often a new round starts. Each round has its own winners.', 'hvacb' ) ) . '<select id="ch-rec" name="recurrence">';
		foreach ( array( 'daily' => __( 'Every day', 'hvacb' ), 'weekly' => __( 'Every week', 'hvacb' ), 'monthly' => __( 'Every month', 'hvacb' ), 'quarterly' => __( 'Every quarter', 'hvacb' ), 'yearly' => __( 'Every year', 'hvacb' ), 'once' => __( 'Just once', 'hvacb' ) ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $rec, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-anchor', __( 'Starts on', 'hvacb' ), __( 'The first day. Rounds run midnight to midnight.', 'hvacb' ) ) . '<input type="date" id="ch-anchor" name="anchor" value="' . esc_attr( (string) ( $n['anchor'] ?? '' ) ) . '"></div>';
		echo '<div class="hvacb-ch-field" data-show-rec="once">' . self::lbl( 'ch-end', __( 'Ends on', 'hvacb' ), __( 'The last day included.', 'hvacb' ) ) . '<input type="date" id="ch-end" name="once_end" value="' . esc_attr( (string) ( $n['once_end'] ?? '' ) ) . '"></div>';
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-tz', __( 'Time zone', 'hvacb' ), __( 'Where "midnight" is measured.', 'hvacb' ) ) . '<select id="ch-tz" name="timezone">' . self::timezones( $tz ) . '</select></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="hvacb-ch-field">' . self::lbl( 'ch-grace', __( 'Grace days', 'hvacb' ), __( 'Extra days after a round ends for payments to finish, before winners are picked. Daily draws: use 0 to announce the same night. 0 to 30.', 'hvacb' ) ) . '<input type="number" id="ch-grace" name="grace_days" min="0" max="30" value="' . (int) ( $n['grace_days'] ?? ( 'daily' === $rec ? 0 : 7 ) ) . '"></div></div></section>';

		// 3. Winners
		echo '<section class="hvacb-card"><h3>' . esc_html__( '3. Who wins', 'hvacb' ) . '</h3>';
		echo '<div class="hvacb-ch-field hvacb-ch-field--narrow">' . self::lbl( 'ch-min', __( 'Minimum order', 'hvacb' ), __( 'Optional. Smaller orders do not enter. Only paid, completed, unrefunded booking orders count.', 'hvacb' ) ) . self::money( 'ch-min', 'min_spend', $dec( 'min_spend_minor' ), $sym ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="hvacb-ch-field hvacb-ch-field--narrow">' . self::lbl( 'ch-on', __( 'Order counts when', 'hvacb' ), __( 'Paid: counts as soon as the order is fully paid (shops, cafés). Completed and paid: also waits for the job to be marked complete (services).', 'hvacb' ) ) . '<select id="ch-on" name="count_on"><option value="paid"' . selected( (string) ( $n['count_on'] ?? 'paid' ), 'paid', false ) . '>' . esc_html__( 'Paid', 'hvacb' ) . '</option><option value="completed"' . selected( (string) ( $n['count_on'] ?? 'paid' ), 'completed', false ) . '>' . esc_html__( 'Completed and paid', 'hvacb' ) . '</option></select></div>';
		echo '<fieldset class="hvacb-ch-modes"><legend>' . esc_html__( 'Pick winners by', 'hvacb' ) . '</legend>';
		foreach ( self::MODES as $k => $m ) {
			echo '<label class="hvacb-ch-mode"><input type="radio" name="mode" value="' . esc_attr( $k ) . '"' . checked( $mode, $k, false ) . '><span><strong>' . esc_html__( $m[0], 'hvacb' ) . '</strong><span class="description">' . esc_html__( $m[1], 'hvacb' ) . '</span></span></label>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		}
		echo '</fieldset><div class="hvacb-ch-grid">';
		echo '<div class="hvacb-ch-field" data-show-mode="ranked">' . self::lbl( 'ch-rank', __( 'Rank by', 'hvacb' ), __( 'Most visits, or highest total spend. Ties go to whoever got there first.', 'hvacb' ) ) . '<select id="ch-rank" name="rank_by"><option value="count"' . selected( (string) ( $n['rank_by'] ?? 'count' ), 'count', false ) . '>' . esc_html__( 'Visits', 'hvacb' ) . '</option><option value="spend"' . selected( (string) ( $n['rank_by'] ?? '' ), 'spend', false ) . '>' . esc_html__( 'Spend', 'hvacb' ) . '</option></select></div>';
		echo '<div class="hvacb-ch-field" data-show-mode="achievement">' . self::lbl( 'ch-tc', __( 'Visits needed', 'hvacb' ), __( 'Orders a customer must have in the round.', 'hvacb' ) ) . '<input type="number" id="ch-tc" name="threshold_count" min="0" value="' . (int) ( $n['threshold_count'] ?? 0 ) . '"></div>';
		echo '<div class="hvacb-ch-field" data-show-mode="achievement">' . self::lbl( 'ch-ts', __( 'Spend needed', 'hvacb' ), __( 'Total a customer must spend in the round.', 'hvacb' ) ) . self::money( 'ch-ts', 'threshold_spend', $dec( 'threshold_spend_minor' ), $sym ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="hvacb-ch-field" data-show-mode="achievement everyone">' . self::lbl( 'ch-mw', __( 'Winner cap', 'hvacb' ), __( 'Most winners per round. 0 means no cap, so set a budget instead.', 'hvacb' ) ) . '<input type="number" id="ch-mw" name="max_winners" min="0" value="' . (int) ( $n['max_winners'] ?? 0 ) . '"></div></div>';
		echo '<details class="hvacb-ch-more"' . ( ! empty( $n['budget_minor'] ) || ! empty( $n['budget_points'] ) ? ' open' : '' ) . '><summary>' . esc_html__( 'Budget cap', 'hvacb' ) . ' <em>(' . esc_html__( 'optional', 'hvacb' ) . ')</em></summary><div class="hvacb-ch-grid"><div class="hvacb-ch-field">' . self::lbl( 'ch-bm', __( 'Most money', 'hvacb' ), __( 'If prizes in a round would cost more, it pauses and asks you first.', 'hvacb' ) ) . self::money( 'ch-bm', 'budget', $dec( 'budget_minor' ), $sym ) . '</div><div class="hvacb-ch-field">' . self::lbl( 'ch-bp', __( 'Most points', 'hvacb' ), __( 'Same limit, counted in points.', 'hvacb' ) ) . '<input type="number" id="ch-bp" name="budget_points" min="0" value="' . (int) ( $n['budget_points'] ?? 0 ) . '"></div></div></details></section>'; // phpcs:ignore WordPress.Security.EscapeOutput

		// 4. Prizes
		$rewards = (array) ( \HVACB\Growth\RewardsService::configuration()['rewards'] ?? array() );
		$shown   = max( 1, count( (array) ( $n['tiers'] ?? array() ) ) );
		echo '<section class="hvacb-card"><h3>' . esc_html__( '4. Prizes', 'hvacb' ) . '</h3>';
		foreach ( array( 1, 2, 3 ) as $i ) {
			$t    = $n['tiers'][ $i - 1 ] ?? array();
			$p    = (array) ( $t['prize'] ?? array() );
			$kind = (string) ( $p['kind'] ?? ( 1 === $i ? 'points' : '' ) );
			$pid  = 'ch-t' . $i;
			echo '<div class="hvacb-ch-prize" data-tier="' . (int) $i . '" data-open="' . ( $i <= $shown ? '1' : '0' ) . '"><h4><span data-show-mode="ranked first_n random">' . esc_html( $ords[ $i ] ) . ' </span>' . esc_html__( 'prize', 'hvacb' ) . '</h4>' . ( $i > 1 ? '<button type="button" class="button-link hvacb-ch-remove" data-remove="' . (int) $i . '">' . esc_html__( 'Remove', 'hvacb' ) . '</button>' : '' ) . '<div class="hvacb-ch-grid">';
			echo '<div class="hvacb-ch-field" data-show-mode="ranked first_n random">' . self::lbl( $pid . '-qty', __( 'Winners', 'hvacb' ), __( 'How many customers get this prize.', 'hvacb' ) ) . '<input type="number" id="' . esc_attr( $pid ) . '-qty" name="t' . (int) $i . '_qty" min="1" value="' . esc_attr( (string) ( $t['qty'] ?? 1 ) ) . '"></div>';
			echo '<div class="hvacb-ch-field">' . self::lbl( $pid . '-kind', __( 'Prize', 'hvacb' ), __( 'Points go straight to the customer. Vouchers are applied at their next booking.', 'hvacb' ) ) . '<select id="' . esc_attr( $pid ) . '-kind" name="t' . (int) $i . '_kind" class="hvacb-ch-kind">' . ( $i > 1 ? '<option value="">' . esc_html__( 'None', 'hvacb' ) . '</option>' : '' );
			foreach ( array( 'points' => __( 'Points', 'hvacb' ), 'fixed' => __( 'Money off', 'hvacb' ), 'percent' => __( '% off', 'hvacb' ), 'catalogue' => __( 'From My Rewards', 'hvacb' ) ) as $k => $l ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $kind, $k, false ) . '>' . esc_html( $l ) . '</option>';
			}
			echo '</select></div>';
			echo '<div class="hvacb-ch-field" data-show-kind="points">' . self::lbl( $pid . '-pts', __( 'Points', 'hvacb' ) ) . '<input type="number" min="1" id="' . esc_attr( $pid ) . '-pts" name="t' . (int) $i . '_points" value="' . esc_attr( (string) ( $p['points'] ?? '' ) ) . '"></div>';
			echo '<div class="hvacb-ch-field" data-show-kind="fixed">' . self::lbl( $pid . '-amt', __( 'Off', 'hvacb' ), __( 'Voucher value.', 'hvacb' ) ) . self::money( $pid . '-amt', 't' . $i . '_amount', (string) ( $p['amount'] ?? '' ), $sym ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<div class="hvacb-ch-field" data-show-kind="percent">' . self::lbl( $pid . '-pct', __( 'Percent off', 'hvacb' ) ) . '<input type="text" inputmode="decimal" id="' . esc_attr( $pid ) . '-pct" name="t' . (int) $i . '_percent" value="' . esc_attr( (string) ( $p['percent'] ?? '' ) ) . '"></div>';
			echo '<div class="hvacb-ch-field" data-show-kind="percent">' . self::lbl( $pid . '-max', __( 'Up to', 'hvacb' ), __( 'The most this voucher can take off.', 'hvacb' ) ) . self::money( $pid . '-max', 't' . $i . '_max', (string) ( $p['max_discount'] ?? '' ), $sym ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<div class="hvacb-ch-field" data-show-kind="catalogue">' . self::lbl( $pid . '-rw', __( 'Reward', 'hvacb' ), __( 'A reward you already set up under My Rewards.', 'hvacb' ) ) . '<select id="' . esc_attr( $pid ) . '-rw" name="t' . (int) $i . '_reward"><option value="">' . esc_html__( 'Choose…', 'hvacb' ) . '</option>';
			foreach ( $rewards as $r ) {
				echo '<option value="' . esc_attr( (string) ( $r['id'] ?? '' ) ) . '"' . selected( (string) ( $p['reward_id'] ?? '' ), (string) ( $r['id'] ?? '' ), false ) . '>' . esc_html( (string) ( $r['label'] ?? '' ) ) . '</option>';
			}
			echo '</select></div></div></div>';
		}
		echo '<p data-show-mode="ranked first_n random"><button type="button" class="button" id="hvacb-ch-add">' . esc_html__( '+ Add a prize', 'hvacb' ) . '</button></p></section>';

		// 5. Announcements
		echo '<section class="hvacb-card"><h3>' . esc_html__( '5. Announcements', 'hvacb' ) . '</h3><fieldset class="hvacb-ch-checks">';
		echo '<label><input type="checkbox" name="show_names" value="1"' . checked( ! array_key_exists( 'show_names', $n ) || ! empty( $n['show_names'] ), true, false ) . '><span><strong>' . esc_html__( 'Show winners', 'hvacb' ) . '</strong><span class="description">' . esc_html__( 'Names are partly hidden, like Pr**a S**. Customers can opt out.', 'hvacb' ) . '</span></span></label>';
		echo '<label class="is-locked"><input type="checkbox" checked disabled><input type="hidden" name="winner_email" value="1"><span><strong>' . esc_html__( 'Email winners', 'hvacb' ) . '</strong><span class="description">' . esc_html__( 'Always on.', 'hvacb' ) . '</span></span></label>';
		echo '<label><input type="checkbox" name="results_email" value="qualified"' . checked( (string) ( $n['results_email'] ?? 'off' ), 'qualified', false ) . '><span><strong>' . esc_html__( 'Tell everyone results are out', 'hvacb' ) . '</strong><span class="description">' . esc_html__( 'One short notice to each entrant. No offers.', 'hvacb' ) . '</span></span></label></fieldset></section>';
		echo '<p class="hvacb-ch-save"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save draft', 'hvacb' ) . '</button> <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'hvacb' ) . '</a></p></form>';

		// Summary and activation
		echo '<aside class="hvacb-ch-aside"><section class="hvacb-card"><h3>' . esc_html__( 'Summary', 'hvacb' ) . '</h3>';
		if ( ! $ch ) {
			echo '<p class="description">' . esc_html__( 'Save the draft to see the first rounds and activate it.', 'hvacb' ) . '</p></section></aside></div>';
			return;
		}
		echo '<p>' . esc_html( self::summary( $n ) ) . '</p>';
		if ( ! empty( $n['recurrence'] ) ) {
			echo '<h4>' . esc_html__( 'First rounds', 'hvacb' ) . '</h4><ul class="hvacb-ch-rounds-list">';
			foreach ( ChallengeSchedule::preview( $n['recurrence'], $n['timezone'], $n['anchor'], 3, $n['once_end'], (int) $n['grace_days'] ) as $r ) {
				echo '<li><strong>' . esc_html( $r['start_local'] ) . '</strong> &rarr; ' . esc_html( $r['end_local'] ) . '<span class="hvacb-cell-sub">' . esc_html( sprintf( /* translators: %d: days */ _n( '+%d grace day', '+%d grace days', (int) $r['grace_days'], 'hvacb' ), (int) $r['grace_days'] ) ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</section>';
		if ( in_array( $ch['status'], array( 'draft', 'paused' ), true ) ) {
			echo '<section class="hvacb-card"><h3>' . esc_html__( 'Activate', 'hvacb' ) . '</h3>';
			if ( array_filter( $store->challenges( array( 'active' ), 20 ), static function ( $o ) use ( $id ) { return (int) $o['id'] !== $id; } ) ) {
				echo '<p class="notice notice-warning inline"><span>' . esc_html__( 'Another challenge is already active. A customer can count toward both, so check they cannot win the same prize twice.', 'hvacb' ) . '</span></p>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'hvacb_challenge_activate' );
			echo '<input type="hidden" name="action" value="hvacb_challenge_activate"><input type="hidden" name="id" value="' . (int) $id . '">';
			echo '<p><label><input type="checkbox" name="confirm_terms" value="1" required> ' . esc_html__( 'Looks right. Count orders from now on.', 'hvacb' ) . '</label></p>';
			if ( 'qualified' === ( $n['results_email'] ?? 'off' ) ) {
				echo '<p><label><input type="checkbox" name="confirm_email" value="1" required> ' . esc_html__( 'I approve the results email to all entrants.', 'hvacb' ) . '</label></p>';
			}
			echo '<p><button class="button button-primary">' . esc_html__( 'Activate challenge', 'hvacb' ) . '</button></p></form></section>';
		}
		echo '</aside></div>';
	}
}
