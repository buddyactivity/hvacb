<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Smart Notification Engine F0 — controlled, versioned event contracts.
 *
 * This registry describes what *could* be notified; it never delivers a
 * message. Integration hooks must publish only after an authoritative write.
 * Additional modules can add types in a reviewed release.
 */
final class EventRegistry {
	const VERSION = 1;

	public static function contracts(): array {
		return array(
			'quote.sent' => array( 'source' => 'hvacb_booking', 'priority' => 'routine', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'quote.approved' => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'quote.declined' => array( 'source' => 'hvacb_booking', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'quote.changes_requested' => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'quote.ordered' => array( 'source' => 'hvacb_booking', 'priority' => 'routine', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'booking.requested'   => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'booking.confirmed'   => array( 'source' => 'hvacb_booking', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer', 'staff' ) ),
			'booking.rescheduled' => array( 'source' => 'hvacb_booking', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer', 'staff' ) ),
			'booking.cancelled'   => array( 'source' => 'hvacb_booking', 'priority' => 'urgent', 'topic' => 'booking', 'audience' => array( 'customer', 'staff', 'team' ) ),
			'service.completed'   => array( 'source' => 'hvacb_booking', 'priority' => 'routine', 'topic' => 'booking', 'audience' => array( 'customer' ) ),
			'payment.settled'     => array( 'source' => 'fluentcart', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer' ) ),
			'payment.refunded'    => array( 'source' => 'fluentcart', 'priority' => 'urgent', 'topic' => 'booking', 'audience' => array( 'customer', 'team' ) ),
			'payment.failed'      => array( 'source' => 'fluentcart', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'customer', 'team' ) ),
			'payment.review_due'  => array( 'source' => 'hvacb_payment', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			'cash.confirm_due'    => array( 'source' => 'hvacb_payment', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'staff', 'team' ) ),
			'service.start_due'   => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'staff', 'team' ) ),
			'service.complete_due' => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'staff', 'team' ) ),
			'staff.assigned'      => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'staff' ) ),
			'booking.needs_assignment' => array( 'source' => 'hvacb_booking', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'team' ) ),
			// Shared queue: a confirmed booking nobody has yet. 'queue' means every active team member who could take it
			// (RecipientAccess resolves them); 'team' keeps owners and managers in the loop. Important, not urgent, so a
			// person's quiet hours and mute choices still apply.
			'booking.in_queue'    => array( 'source' => 'hvacb_booking', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'team', 'queue' ) ),
			'loyalty.points_posted' => array( 'source' => 'mycred', 'priority' => 'routine', 'topic' => 'rewards', 'audience' => array( 'customer' ) ),
			'loyalty.points_spent' => array( 'source' => 'mycred', 'priority' => 'routine', 'topic' => 'rewards', 'audience' => array( 'customer' ) ),
			'loyalty.points_returned' => array( 'source' => 'mycred', 'priority' => 'important', 'topic' => 'rewards', 'audience' => array( 'customer' ) ),
			'loyalty.points_reversed' => array( 'source' => 'mycred', 'priority' => 'important', 'topic' => 'rewards', 'audience' => array( 'customer' ) ),
			'reward.unlocked'     => array( 'source' => 'hvacb_rewards', 'priority' => 'important', 'topic' => 'reward', 'audience' => array( 'customer' ) ),
			'reward.rejected'     => array( 'source' => 'hvacb_rewards', 'priority' => 'important', 'topic' => 'reward', 'audience' => array( 'customer' ) ),
			'reward.redeemed'     => array( 'source' => 'hvacb_rewards', 'priority' => 'important', 'topic' => 'reward', 'audience' => array( 'customer' ) ),
			'referral.qualified' => array( 'source' => 'hvacb_referral', 'priority' => 'important', 'topic' => 'referral', 'audience' => array( 'customer' ) ),
			'plan.activated'      => array( 'source' => 'hvacb_plans', 'priority' => 'important', 'topic' => 'plan', 'audience' => array( 'customer' ) ),
			'plan.renewed'        => array( 'source' => 'hvacb_plans', 'priority' => 'important', 'topic' => 'plan', 'audience' => array( 'customer' ) ),
			'plan.extended'       => array( 'source' => 'hvacb_plans', 'priority' => 'important', 'topic' => 'plan', 'audience' => array( 'customer' ) ),
			'plan.withdrawn'      => array( 'source' => 'hvacb_plans', 'priority' => 'important', 'topic' => 'plan', 'audience' => array( 'customer' ) ),
			'plan.expiring'       => array( 'source' => 'hvacb_plans', 'priority' => 'routine', 'topic' => 'plan', 'audience' => array( 'customer' ) ),
			'plan.expired'        => array( 'source' => 'hvacb_plans', 'priority' => 'important', 'topic' => 'plan', 'audience' => array( 'customer' ) ),
			'visit.due'           => array( 'source' => 'hvacb_plans', 'priority' => 'important', 'topic' => 'visit', 'audience' => array( 'customer', 'staff' ) ),
			// Subscription changes share the original verified booking conversation.
			// Event data is native FluentCart state, never a second billing ledger.
			'subscription.activated' => array( 'source' => 'fluentcart', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer' ) ),
			'subscription.renewed' => array( 'source' => 'fluentcart', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer' ) ),
			'subscription.invoice_due' => array( 'source' => 'fluentcart', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'customer', 'team' ) ),
			'subscription.canceled' => array( 'source' => 'fluentcart', 'priority' => 'urgent', 'topic' => 'booking', 'audience' => array( 'customer', 'team' ) ),
			'subscription.paused' => array( 'source' => 'fluentcart', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer' ) ),
			'subscription.resumed' => array( 'source' => 'fluentcart', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer' ) ),
			'subscription.failed' => array( 'source' => 'fluentcart', 'priority' => 'action', 'topic' => 'subscription', 'audience' => array( 'customer', 'team' ) ),
			'crm.follow_up'       => array( 'source' => 'bitcrm', 'priority' => 'action', 'topic' => 'deal', 'audience' => array( 'team' ) ),
			'case.opened'         => array( 'source' => 'hvacb_booking', 'priority' => 'action', 'topic' => 'booking', 'audience' => array( 'staff', 'team' ) ),
			'case.resolved'       => array( 'source' => 'hvacb_booking', 'priority' => 'important', 'topic' => 'booking', 'audience' => array( 'customer', 'team' ) ),
			'security.device_changed' => array( 'source' => 'hvacb_identity', 'priority' => 'urgent', 'topic' => 'security', 'audience' => array( 'customer' ) ),
			'marketing.offer'     => array( 'source' => 'mailerpress', 'priority' => 'optional', 'topic' => 'offers', 'audience' => array( 'customer' ) ),
		);
	}

	public static function contract( string $type ): ?array {
		$all = self::contracts();
		return $all[ $type ] ?? null;
	}

	public static function title( string $type, string $recipient_type ): string {
		$titles = array(
			'quote.sent' => 'Quotation sent to customer',
				'quote.approved' => 'Customer approved quotation',
				'quote.declined' => 'Customer declined quotation',
				'quote.changes_requested' => 'Customer requested quote changes',
				'quote.ordered' => 'Approved quotation order created',
				'booking.requested'   => 'Booking needs attention',
			'case.opened' => 'Customer issue needs attention',
			'service.start_due' => 'Has the job started?',
			'service.complete_due' => 'Is the job finished?',
			'cash.confirm_due' => 'Payment to collect',
			'payment.review_due' => 'Payment to check',
			'staff.assigned' => 'New job assigned to you',
			'booking.needs_assignment' => 'Booking needs a team member',
			'booking.in_queue' => 'Booking waiting to be taken',
			'case.resolved' => 'Service issue resolved',
			'booking.confirmed'   => 'Booking confirmed',
			'booking.rescheduled' => 'Booking rescheduled',
			'booking.cancelled'   => 'Booking cancelled',
			'service.completed'   => 'Service completed',
			'payment.settled'     => 'Payment received',
			'payment.refunded'    => 'Payment refunded',
			'payment.failed'      => 'Payment needs attention',
			'loyalty.points_posted' => 'Your points were updated',
			'loyalty.points_reversed' => 'Your points were adjusted',
			'loyalty.points_spent' => 'Points used for a reward request',
			'loyalty.points_returned' => 'Points returned to your account',
			'reward.unlocked' => 'A reward is available',
			'reward.redeemed' => 'Reward used',
			'referral.qualified' => 'Your referral has qualified',
			'reward.rejected' => 'Reward request not approved',
			'plan.activated' => 'Your service plan is active',
			'plan.renewed' => 'New visits added for your paid subscription',
			'plan.expiring' => 'Your plan is ending soon',
			'plan.extended' => 'Your plan was extended',
			'plan.withdrawn' => 'Your plan was cancelled',
			'plan.expired' => 'Your service plan has expired',
			'visit.due' => 'Your next plan visit is due',
			'subscription.activated' => 'Your subscription is active',
			'subscription.renewed' => 'Subscription payment confirmed',
			'subscription.invoice_due' => 'Subscription renewal payment due',
			'subscription.canceled' => 'Subscription canceled',
			'subscription.paused' => 'Subscription paused',
			'subscription.resumed' => 'Subscription resumed',
		);
		return $titles[ $type ] ?? ( 'customer' === $recipient_type ? 'Your account has an update' : 'An item needs attention' );
	}

	/** Registry and this publisher are informational only. No push/email in F1. */
	public static function delivery_stage(): string {
		return 'in_app_only';
	}
}
