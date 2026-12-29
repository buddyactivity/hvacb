<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Loyalty\CampaignStore;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's reward campaigns: what starts one, what it gives, how it is delivered (at once, or as a scratch card)
 * and its limits. Shown under the rewards settings. Every prize is decided in advance: no chance and no empty card.
 */
final class CampaignEditor {
	const NONCE = 'hvacb_campaigns';

	private static function allowed(): bool {
		return current_user_can( 'hvacb_manage_rewards' ) || current_user_can( 'manage_options' );
	}

	/** Called from admin_init by RewardCatalogueEditor::handle(). */
	public static function handle(): void {
		if ( empty( $_POST['hvacb_campaigns_nonce'] ) || ! self::allowed() ) { return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hvacb_campaigns_nonce'] ) ), self::NONCE ) ) { return;
		}
		$in   = wp_unslash( $_POST );
		$list = array();
		foreach ( (array) ( $in['campaigns'] ?? array() ) as $row ) {
			if ( is_array( $row ) && empty( $row['remove'] ) ) { $list[] = $row;
			}
		}
		$do = sanitize_key( (string) ( $in['do'] ?? 'save' ) );
		if ( 'example' === $do ) {
			$ex = CampaignStore::examples();
			$k  = sanitize_key( (string) ( $in['example'] ?? '' ) );
			if ( isset( $ex[ $k ] ) ) { $list[] = $ex[ $k ]['c'];
			}
		} elseif ( 'blank' === $do ) {
			$list[] = array( 'name' => 'New campaign', 'prizes' => array() );
		}
		CampaignStore::save( $list );
		wp_safe_redirect( add_query_arg( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'settings', 'campaigns' => 'saved' ), admin_url( 'admin.php' ) ) . '#hvacb-campaigns' );
		exit;
	}


	/** One prize editor. Only the first prize is shown in basic setup. */
	private static function prize_row( string $n, array $prize, array $rewards, int $number = 1 ): void {
		$type = 'reward' === ( $prize['type'] ?? '' ) ? 'reward' : 'points';
		$current_id = (string) ( $prize['reward'] ?? '' );
		$available = false;
		foreach ( $rewards as $r ) {
			if ( (string) $r['id'] === $current_id ) { $available = true;
			}
		}
		?>
		<div class="hvacb-campaign-prize" data-hvacb-prize style="padding:8px 0">
			<?php if ( $number > 1 ) : ?><strong><?php echo esc_html( 'Prize ' . $number ); ?></strong><?php endif; ?>
			<p style="margin:5px 0 8px">
				<select aria-label="<?php echo esc_attr( 'Prize ' . $number . ' type' ); ?>" name="<?php echo esc_attr( $n ); ?>[type]" data-hvacb-prize-type>
					<option value="reward" <?php selected( $type, 'reward' ); ?>>A reward from my catalogue</option>
					<option value="points" <?php selected( $type, 'points' ); ?>>Bonus points</option>
				</select>
			</p>
			<div data-hvacb-reward-wrap>
				<label>Choose reward
				<select name="<?php echo esc_attr( $n ); ?>[reward]" data-hvacb-reward>
					<option value="">Select a reward</option>
					<?php if ( '' !== $current_id && ! $available ) : ?>
						<option value="<?php echo esc_attr( $current_id ); ?>" selected>Unavailable reward (choose another)</option>
					<?php endif; ?>
					<?php foreach ( $rewards as $r ) : ?>
						<option value="<?php echo esc_attr( $r['id'] ); ?>" <?php selected( $current_id, (string) $r['id'] ); ?>><?php echo esc_html( $r['label'] ); ?></option>
					<?php endforeach; ?>
				</select></label>
				<?php if ( ! $rewards ) : ?><p class="description">Create a reward in the Rewards section first.</p><?php endif; ?>
			</div>
			<div data-hvacb-points-wrap>
				<label>How many points?
				<input type="number" min="1" max="1000000" class="small-text" name="<?php echo esc_attr( $n ); ?>[points]" data-hvacb-points value="<?php echo esc_attr( (int) ( $prize['points'] ?? 0 ) ?: '' ); ?>"></label>
				<p class="description">Customers need a way to spend points for this to be useful.</p>
			</div>
		</div>
		<?php
	}

	private static function campaign_box( int $i, array $c, array $rewards ): void {
		$n        = 'campaigns[' . $i . ']';
		$problem  = CampaignStore::problem( $c );
		$step     = 0 === Currency::display_decimals() ? '1' : '0.01';
		$prizes   = (array) $c['prizes'];
		$primary  = $prizes ? $prizes[0] : array( 'type' => 'reward', 'reward' => '', 'points' => 0 );
		$extra    = array_slice( $prizes, 1 );
		$max      = CampaignStore::MAX_PRIZES;
		$active   = ! empty( $c['active'] );
		$delivery = 'instant' === $c['delivery'] ? 'instant' : 'card';
		$trigger  = $c['trigger'];
		?>
		<article class="hvacb-campaign" data-hvacb-campaign style="border:1px solid #c3c4c7;border-radius:10px;padding:18px;margin:0 0 16px;background:#fff;max-width:960px">
			<input type="hidden" name="<?php echo esc_attr( $n ); ?>[id]" value="<?php echo esc_attr( $c['id'] ); ?>">
			<div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between">
				<div>
					<label style="display:block;font-weight:600;margin-bottom:5px">Campaign name</label>
					<input type="text" class="regular-text" name="<?php echo esc_attr( $n ); ?>[name]" value="<?php echo esc_attr( $c['name'] ); ?>" aria-label="Campaign name" required>
				</div>
				<label style="font-weight:600"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[active]" value="1" <?php checked( $active ); ?>> Campaign enabled</label>
			</div>
			<p class="description" style="margin:9px 0 12px"><?php echo $active ? 'This campaign is currently enabled.' : 'Draft — customers will not receive cards until you enable and save it.'; ?></p>
			<?php if ( '' !== $problem ) : ?>
				<div class="notice notice-warning inline" style="margin:8px 0"><p><?php echo esc_html( $problem ); ?> Fix the prize before enabling this campaign.</p></div>
			<?php endif; ?>
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:16px;margin-top:12px">
				<section>
					<label style="display:block;font-weight:600;margin-bottom:8px">1. When should a customer get it?</label>
					<select name="<?php echo esc_attr( $n ); ?>[trigger]" data-hvacb-trigger style="max-width:100%">
						<?php foreach ( CampaignStore::TRIGGERS as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $trigger, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">For special visit numbers or recurring cards, use Advanced options.</p>
				</section>
				<section>
					<label style="display:block;font-weight:600;margin-bottom:8px">2. What will they win?</label>
					<?php self::prize_row( $n . '[prizes][0]', $primary, $rewards, 1 ); ?>
					<p class="description">Every card has a guaranteed prize chosen when it is issued.</p>
				</section>
				<section>
					<label style="display:block;font-weight:600;margin-bottom:8px">3. How long can they open it?</label>
					<label><input type="number" name="<?php echo esc_attr( $n ); ?>[card_days]" min="1" max="365" class="small-text" value="<?php echo esc_attr( (int) $c['card_days'] ); ?>" data-hvacb-days> days</label>
					<p class="description">The reveal period begins when a card is issued. An unclaimed card expires automatically.</p>
				</section>
			</div>

			<div style="padding:13px 15px;margin:12px 0;background:#f6f7f7;border-radius:7px" aria-live="polite">
				<strong>What the customer experiences</strong>
				<p data-hvacb-preview style="margin:5px 0 0">A guaranteed reward is issued when this campaign's conditions are met.</p>
			</div>

			<details class="hvacb-campaign-advanced" style="margin-top:13px;padding:10px 12px;border:1px solid #dcdcde;border-radius:7px">
				<summary style="cursor:pointer;font-weight:600">Advanced options — frequency, limits, scheduling and extra prizes<?php echo count( $prizes ) > 1 ? esc_html( ' (' . count( $prizes ) . ' prizes)' ) : ''; ?></summary>
				<p class="description">These settings are optional. Existing campaign settings are retained unless you change them.</p>

				<div style="margin:15px 0">
					<h4 style="margin:0 0 8px">Visit frequency</h4>
					<p><label>Starting at visit
						<input type="number" min="1" max="1000" class="small-text" name="<?php echo esc_attr( $n ); ?>[from_visit]" value="<?php echo esc_attr( (int) $c['from_visit'] ); ?>" data-hvacb-visit-start></label>
						&nbsp;<label>Repeat every
						<input type="number" min="0" max="1000" class="small-text" name="<?php echo esc_attr( $n ); ?>[every]" value="<?php echo esc_attr( (int) $c['every'] ); ?>" data-hvacb-visit-every> visits</label>
					</p>
					<p class="description">0 means only the selected visit. For every visit, start at 1 and repeat every 1. These settings apply to completed-and-paid visit campaigns only.</p>
				</div>

				<div style="margin:15px 0">
					<h4 style="margin:0 0 8px">Frequency and spending limits</h4>
					<p><label>At most
						<input type="number" min="0" class="small-text" name="<?php echo esc_attr( $n ); ?>[max_per_customer]" value="<?php echo esc_attr( (int) $c['max_per_customer'] ); ?>" data-hvacb-customer-cap> cards per customer</label>
						&nbsp;<label>At least
						<input type="number" min="0" max="365" class="small-text" name="<?php echo esc_attr( $n ); ?>[min_gap_days]" value="<?php echo esc_attr( (int) $c['min_gap_days'] ); ?>"> days between cards</label>
					</p>
					<p><label>Customer must pay at least <?php echo esc_html( Currency::symbol() ); ?>
						<input type="number" min="0" step="<?php echo esc_attr( $step ); ?>" class="small-text" name="<?php echo esc_attr( $n ); ?>[min_amount]" value="<?php echo esc_attr( (string) $c['min_amount'] ); ?>" data-hvacb-min-amount></label>
						&nbsp;<label>Campaign maximum
						<input type="number" min="0" class="small-text" name="<?php echo esc_attr( $n ); ?>[total_cap]" value="<?php echo esc_attr( (int) $c['total_cap'] ); ?>"> cards total</label></p>
					<p class="description">0 means no limit. Set a budget cap before making an offer widely available.</p>
				</div>

				<div style="margin:15px 0">
					<h4 style="margin:0 0 8px">Scheduling and delivery</h4>
					<p><label>Start date <input type="date" name="<?php echo esc_attr( $n ); ?>[starts]" value="<?php echo esc_attr( $c['starts'] ); ?>"></label>
						&nbsp;<label>End date <input type="date" name="<?php echo esc_attr( $n ); ?>[ends]" value="<?php echo esc_attr( $c['ends'] ); ?>"></label></p>
					<p><label>Delivery <select name="<?php echo esc_attr( $n ); ?>[delivery]" data-hvacb-delivery>
						<option value="card" <?php selected( $delivery, 'card' ); ?>>As a scratch card</option>
						<option value="instant" <?php selected( $delivery, 'instant' ); ?>>Give reward immediately (no scratching)</option>
					</select></label></p>
				</div>

				<div style="margin:15px 0">
					<h4 style="margin:0 0 8px">Extra prizes (optional)</h4>
					<p class="description">A fixed sequence, not a random draw. Each customer's next award uses the next prize, and the last prize repeats. The first prize is configured above.</p>
					<?php
					if ( count( $prizes ) < $max ) { $extra[] = array();
					}
					foreach ( $extra as $j => $prize ) {
						self::prize_row( $n . '[prizes][' . ( $j + 1 ) . ']', $prize, $rewards, $j + 2 );
					}
					?>
					<p class="description">To remove an extra prize, clear its reward selection or points amount. Up to <?php echo (int) $max; ?> prizes in total.</p>
				</div>

				<p style="border-top:1px solid #dcdcde;padding-top:12px">
					<label style="color:#b32d2e"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[remove]" value="1"> Delete this campaign when saving</label>
				</p>
			</details>
		</article>
		<?php
	}

	public static function render(): void {
		if ( ! self::allowed() ) { return;
		}
		$list    = CampaignStore::all();
		$rewards = RewardsService::rewards();
		$saved   = isset( $_GET['campaigns'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['campaigns'] ) );
		?>
		<h2 class="hvacb-h2" id="hvacb-campaigns">Scratch-card campaigns</h2>
		<?php if ( $saved ) : ?><div class="notice notice-success is-dismissible"><p>Campaign settings saved.</p></div><?php endif; ?>
		<p class="description hvacb-narrow">Set up a card in three steps: decide when to send it, choose the guaranteed prize, and set its expiry. You can change frequency, budget limits or prize sequences in Advanced options. New campaigns are off until you enable them.</p>
		<?php if ( ! RewardsService::balance_redeem_enabled() ) : ?>
			<p class="description hvacb-narrow">Your program does not currently let customers spend points as a booking discount. For scratch cards, choosing a discount reward from your catalogue may be more useful than bonus points.</p>
		<?php endif; ?>
		<form method="post" id="hvacb-campaign-editor">
			<?php wp_nonce_field( self::NONCE, 'hvacb_campaigns_nonce' ); ?>
			<?php foreach ( $list as $i => $campaign ) { self::campaign_box( $i, $campaign, $rewards );} ?>
			<?php if ( ! $list ) : ?><p><em>No scratch-card campaigns yet. Add a draft to get started.</em></p><?php endif; ?>
			<p style="display:flex;gap:9px;flex-wrap:wrap">
				<button type="submit" name="do" value="save" class="button button-primary">Save campaigns</button>
				<button type="submit" name="do" value="blank" class="button">Add new draft</button>
			</p>
			<details style="max-width:900px;margin-top:13px">
				<summary style="cursor:pointer">More ready-made examples (optional)</summary>
				<p><label>Template
				<select name="example">
					<?php foreach ( CampaignStore::examples() as $key => $example ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $example['label'] ); ?></option>
					<?php endforeach; ?>
				</select></label>
				<button type="submit" name="do" value="example" class="button">Add this example as a draft</button></p>
				<p class="description">Example prizes and limits can be adjusted before enabling. No prize is awarded by adding an example.</p>
			</details>
		</form>
		<script>
		(function () {
			'use strict';
			var root = document.getElementById('hvacb-campaign-editor');
			if (!root) return;
			function summary(panel) {
				var trigger = panel.querySelector('[data-hvacb-trigger]');
				var days = panel.querySelector('[data-hvacb-days]');
				var delivery = panel.querySelector('[data-hvacb-delivery]');
				var type = panel.querySelector('[data-hvacb-prize-type]');
				var points = panel.querySelector('[data-hvacb-points]');
				var reward = panel.querySelector('[data-hvacb-reward]');
				var start = panel.querySelector('[data-hvacb-visit-start]');
				var every = panel.querySelector('[data-hvacb-visit-every]');
				var customerCap = panel.querySelector('[data-hvacb-customer-cap]');
				var minAmount = panel.querySelector('[data-hvacb-min-amount]');
				var source = trigger ? trigger.value : 'visit';
				var n = start ? Number(start.value) || 1 : 1;
				var repeat = every ? Number(every.value) || 0 : 0;
				var when = source === 'feedback' ? 'after submitting feedback' :
					source === 'welcome' ? 'after account creation' :
					repeat === 1 && n === 1 ? 'after each qualifying completed and paid visit' :
					repeat > 0 ? 'at visit ' + n + ', then every ' + repeat + ' visits' :
					'after qualifying visit ' + n;
				var prize = type && type.value === 'points' ? (points && points.value ? points.value + ' bonus points' : 'bonus points') :
					(reward && reward.selectedIndex > 0 ? reward.options[reward.selectedIndex].text : 'a selected reward');
				var asCard = !delivery || delivery.value !== 'instant';
				var daysText = days && days.value ? days.value : '30';
				var message = asCard ?
					'Customer receives a scratch card ' + when + '. It contains ' + prize +
					', and can be opened within ' + daysText + ' days of issue.' :
					'Customer receives ' + prize + ' immediately ' + when + ' (no scratching).';
				if (customerCap && Number(customerCap.value) > 0) {
					message += ' Limit: ' + customerCap.value + ' per customer.';
				}
				if (source === 'visit' && minAmount && Number(minAmount.value) > 0) {
					message += ' Minimum qualifying payment: ' + minAmount.value + '.';
				}
				var preview = panel.querySelector('[data-hvacb-preview]');
				if (preview) preview.textContent = message;
			}
			function update(panel) {
				panel.querySelectorAll('[data-hvacb-prize]').forEach(function (prize) {
					var selector = prize.querySelector('[data-hvacb-prize-type]');
					var points = prize.querySelector('[data-hvacb-points-wrap]');
					var reward = prize.querySelector('[data-hvacb-reward-wrap]');
					if (!selector) return;
					if (points) points.hidden = selector.value !== 'points';
					if (reward) reward.hidden = selector.value !== 'reward';
				});
				summary(panel);
			}
			root.querySelectorAll('[data-hvacb-campaign]').forEach(function (panel) {
				update(panel);
				panel.addEventListener('change', function () { update(panel); });
				panel.addEventListener('input', function () { summary(panel); });
			});
		})();
		</script>
		<?php
	}
}
