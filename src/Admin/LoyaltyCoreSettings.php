<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Rewards & Loyalty > Core Settings, in plain words.
 *
 * Two things matter day to day (what customers earn, and whether they can spend it), so those sit in the open.
 * Everything else is under one collapsed "More options". The form posts to LoyaltyUnifiedPage::handle()
 * (action "program"), which validates and saves; this class only draws it. Field names are that handler's.
 */
final class LoyaltyCoreSettings {

	private static function notice(): void {
		$k = sanitize_key( (string) ( $_GET['notice'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$map = array(
			'program_saved'            => array( 'success', 'Settings saved.' ),
			'point_value_confirmation' => array( 'warning', 'To change what a point is worth, tick the confirmation box under it. Nothing was saved.' ),
			'invalid'                  => array( 'warning', 'Please check the numbers and try again. Nothing was saved.' ),
		);
		if ( isset( $map[ $k ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $map[ $k ][0] ) . ' inline"><p>' . esc_html( $map[ $k ][1] ) . '</p></div>';
		}
	}

	private static function services( string $name, array $selected ): void {
		echo '<select name="' . esc_attr( $name ) . '[]" multiple size="4" style="min-width:260px;max-width:100%">';
		foreach ( RewardCatalogueEditor::services() as $id => $row ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( in_array( (int) $id, $selected, true ), true, false ) . '>' . esc_html( (string) $row['label'] ) . '</option>';
		}
		echo '</select>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'hvacb_manage_rewards' ) ) { return;
		}
		$c    = RewardsService::configuration();
		$sym  = Currency::symbol();
		$mode = 'fixed' === $c['earning_mode'] ? 'fixed' : ( (float) $c['earning_percentage'] > 0 ? 'percentage' : 'off' );
		$rate = (float) $c['earning_percentage'] > 0 ? (float) $c['earning_percentage'] : 1.0;
		$on   = ! empty( $c['enabled'] );
		$open = isset( $_GET['loyalty_advanced'] ) ? ' open' : ''; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<style>
			.hvacb-core{max-width:860px}
			.hvacb-core .hc-card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:18px 22px;margin:0 0 16px}
			.hvacb-core .hc-card h3{margin:0 0 4px;font-size:16px}
			.hvacb-core .hc-lead{margin:0 0 14px;color:#50575e}
			.hvacb-core .hc-row{margin:12px 0}
			.hvacb-core .hc-help{display:block;margin:4px 0 0 24px;color:#646970;font-size:13px}
			.hvacb-core .hc-example{margin:12px 0 0;padding:10px 12px;background:#f0f6fc;border-radius:8px;border-left:4px solid #2271b1}
			.hvacb-core .hc-note{margin:12px 0 0;padding:10px 12px;background:#fcf9e8;border-radius:8px;border-left:4px solid #dba617}
			.hvacb-core .hc-status{display:flex;gap:16px;align-items:center;justify-content:space-between;flex-wrap:wrap}
			.hvacb-core .hc-pill{display:inline-block;padding:3px 10px;border-radius:99px;font-weight:600;font-size:12px}
			.hvacb-core .hc-on{background:#e7f6ec;color:#116329}.hvacb-core .hc-off{background:#f0f0f1;color:#50575e}
			.hvacb-core details.hc-more{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 22px;margin:0 0 16px}
			.hvacb-core details.hc-more>summary{cursor:pointer;font-weight:600;font-size:15px}
			.hvacb-core .hc-grid label{display:block;font-weight:600;margin-bottom:4px}
		</style>
		<div class="hvacb-core">
			<?php self::notice(); ?>

			<div class="hc-card hc-status">
				<div>
					<h3>Rewards are <span class="hc-pill <?php echo $on ? 'hc-on' : 'hc-off'; ?>"><?php echo $on ? 'ON' : 'OFF'; ?></span></h3>
					<p class="hc-lead" style="margin:6px 0 0"><?php echo $on
						? 'Customers can earn and use rewards. This is the master switch for points, rewards and the growth programs.'
						: 'Nothing is awarded while this is off. Customers keep the points and vouchers they already have.'; ?></p>
				</div>
				<form method="post">
					<?php wp_nonce_field( LoyaltyUnifiedPage::NONCE, 'unified_nonce' ); ?>
					<input type="hidden" name="unified_action" value="program_toggle">
					<?php if ( ! $on ) : ?><input type="hidden" name="program_enabled" value="1"><?php endif; ?>
					<button class="button<?php echo $on ? '' : ' button-primary'; ?>" type="submit"<?php if ( $on ) { echo ' onclick="return confirm(\'Turn off all rewards? New points, vouchers, referral and win-back rewards stop. Existing balances are kept.\');"';} ?>><?php echo $on ? 'Turn off rewards' : 'Turn on rewards'; ?></button>
				</form>
			</div>

			<form id="hvacb-loyalty-points-form" method="post">
				<?php wp_nonce_field( LoyaltyUnifiedPage::NONCE, 'unified_nonce' ); ?>
				<input type="hidden" name="unified_action" value="program">

				<div class="hc-card">
					<h3>Points customers earn on a booking</h3>
					<p class="hc-lead">Pick how a regular booking turns into points. Extra rewards (like a bonus on the 5th visit) are set up separately under My Rewards.</p>
					<div class="hc-row"><label><input type="radio" name="points_mode" value="off" <?php checked( $mode, 'off' ); ?>> No points for regular bookings</label></div>
					<div class="hc-row"><label><input type="radio" name="points_mode" value="percentage" <?php checked( $mode, 'percentage' ); ?>> Points based on what the customer pays:</label>
						<input type="number" name="earning_percentage" min="0.1" max="100" step="0.1" class="small-text" value="<?php echo esc_attr( (string) $rate ); ?>"> points for every 100 <?php echo esc_html( $sym ); ?> paid
						<span class="hc-help">Tax is not counted. Only money actually paid counts, so a booking covered by a plan or a voucher earns less.</span>
					</div>
					<div class="hc-row"><label><input type="radio" name="points_mode" value="fixed" <?php checked( $mode, 'fixed' ); ?>> The same number of points for every booking:</label>
						<input type="number" name="fixed_points" min="1" max="100000" class="small-text" value="<?php echo esc_attr( (string) (int) $c['booking_points'] ); ?>"> points
					</div>
					<div class="hc-example" id="hc-earn-example" aria-live="polite"></div>
					<div class="hc-note">A booking that includes a <strong>plan service</strong> (a service that gives the customer a Service Plan) earns no points, because the plan is already their reward. Bonus rewards and visit rewards still apply. You can change this under More options.</div>
				</div>

				<div class="hc-card">
					<h3>Spending points</h3>
					<p class="hc-lead">Let customers use their points as money off their next booking.</p>
					<div class="hc-row"><label><input type="checkbox" name="allow_spending" value="1" <?php checked( ! empty( $c['balance_redeem_enabled'] ) ); ?>> Customers can pay part of a booking with points</label></div>
					<div class="hc-row"><label>1 point is worth <?php echo esc_html( $sym ); ?>
						<input type="number" name="point_value" min="0.01" step="0.01" class="small-text" value="<?php echo esc_attr( (string) (float) $c['redeem_point_value'] ); ?>"></label>
						<span class="hc-help">If you change this, existing points are worth more or less from now on. Vouchers already issued keep their value.</span>
						<label class="hc-help"><input type="checkbox" name="confirm_point_value" value="1"> I changed the value above and I understand what that means (only needed when you change it).</label>
					</div>
					<div class="hc-row"><label>Points can pay for at most
						<input type="number" name="spend_cap" min="1" max="100" class="small-text" value="<?php echo esc_attr( (string) (int) $c['redeem_percentage'] ); ?>"> % of a booking</label></div>
					<p class="description">For safety, customers confirm their email with a one-time code before they can use points.</p>
				</div>

				<?php $mix = 'combine' === ( $c['reward_mix'] ?? 'one' ) ? 'combine' : 'one'; ?>
				<div class="hc-card">
					<h3>Points and vouchers on one booking</h3>
					<p class="hc-lead">Choose what a customer can use together on a single booking. This covers online bookings and bookings your team makes for a customer.</p>
					<div class="hc-row"><label><input type="radio" name="reward_mix" value="one" <?php checked( $mix, 'one' ); ?>> One reward only (recommended)</label>
						<span class="hc-help">The customer uses either their points or one voucher, not both. A voucher can be a fixed amount, a percentage or a free service.</span>
					</div>
					<div class="hc-row"><label><input type="radio" name="reward_mix" value="combine" <?php checked( $mix, 'combine' ); ?>> Points and a voucher together</label>
						<span class="hc-help">The customer can use a voucher and also pay part of what is left with points.</span>
					</div>
					<p class="description">Service plans are separate and follow their own rules.</p>
				</div>

				<details class="hc-more" id="hvacb-loyalty-points"<?php echo $open; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
					<summary>More options (timing, expiry, limits, vouchers)</summary>
					<div class="hc-grid">
						<div class="hc-row"><label for="hc-trigger">When are points given?</label>
							<select id="hc-trigger" name="earn_trigger">
								<option value="completed_and_paid" <?php selected( $c['earn_trigger'], 'completed_and_paid' ); ?>>After the service is completed and paid (recommended)</option>
								<option value="paid" <?php selected( $c['earn_trigger'], 'paid' ); ?>>As soon as the booking is paid</option>
							</select></div>
						<div class="hc-row"><label><input type="checkbox" name="plan_purchase_points" value="1" <?php checked( ! empty( $c['plan_purchase_points'] ) ); ?>> Also give points on bookings that include a plan service</label>
							<span class="hc-help">Usually leave this off: the plan is the reward, so customers do not also get points.</span></div>
						<div class="hc-row"><label>Points expire after
							<input type="number" min="0" max="3650" name="points_expiry_days" class="small-text" value="<?php echo esc_attr( (string) (int) $c['points_expiry_days'] ); ?>"> days without any activity</label>
							<span class="hc-help">0 means points never expire. Earning or spending resets the clock.</span></div>
						<div class="hc-row"><label>Warn customers
							<input type="number" min="0" max="90" name="expiry_warning_days" class="small-text" value="<?php echo esc_attr( (string) (int) $c['expiry_warning_days'] ); ?>"> days before points or a voucher expire</label>
							<span class="hc-help">0 means no warning email.</span></div>
						<hr>
						<div class="hc-row"><label for="hc-channel">Where can points be spent?</label>
							<select id="hc-channel" name="redeem_channel">
								<option value="online" <?php selected( $c['redeem_channel'], 'online' ); ?>>Online booking only</option>
								<option value="at_business" <?php selected( $c['redeem_channel'], 'at_business' ); ?>>Only when our team books for the customer</option>
								<option value="both" <?php selected( $c['redeem_channel'], 'both' ); ?>>Both</option>
							</select></div>
						<div class="hc-row"><label>A customer needs points worth at least <?php echo esc_html( $sym ); ?>
							<input type="number" name="redeem_min_balance" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( (string) (float) $c['redeem_min_balance'] ); ?>"> before spending any</label></div>
						<div class="hc-row"><label>Points can be used on bookings of <?php echo esc_html( $sym ); ?>
							<input type="number" name="redeem_min_booking_amount" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( (string) (float) $c['redeem_min_booking_amount'] ); ?>"> or more</label></div>
						<div class="hc-row"><label>Most that points can take off one booking: <?php echo esc_html( $sym ); ?>
							<input type="number" name="redeem_max_discount" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( (string) (float) $c['redeem_max_discount'] ); ?>"></label>
							<span class="hc-help">0 means no extra limit (the percentage above still applies).</span></div>
						<hr>
						<div class="hc-row"><label for="hc-stack">Vouchers a customer can use on one booking</label>
							<select id="hc-stack" name="voucher_stack_policy">
								<option value="single" <?php selected( $c['voucher_stack_policy'], 'single' ); ?>>One voucher (recommended)</option>
								<option value="legacy" <?php selected( $c['voucher_stack_policy'], 'legacy' ); ?>>Several vouchers</option>
							</select>
							<span class="hc-help" style="margin-left:0">With "One reward only" chosen above, this is always one voucher. Customers can still <em>earn</em> as many vouchers as your rewards give them. This only limits how many they can <em>use</em> on a single booking.</span></div>
						<hr>
						<div class="hc-row"><strong>Only some services (optional)</strong>
							<span class="hc-help" style="margin-left:0">Leave both lists empty for all services. Hold Ctrl / Command to pick several.</span></div>
						<div class="hc-row"><label>Points are earned only on</label><?php self::services( 'earning_variations', (array) $c['earning_variations'] ); ?></div>
						<div class="hc-row"><label>Points can be spent only on</label><?php self::services( 'redemption_variations', (array) $c['redemption_variations'] ); ?></div>
					</div>
				</details>

				<p><button type="submit" class="button button-primary button-large">Save settings</button></p>
			</form>
		</div>
		<script>
		(function () {
			var f = document.getElementById('hvacb-loyalty-points-form'), box = document.getElementById('hc-earn-example');
			if (!f || !box) return;
			var sym = <?php echo wp_json_encode( $sym ); ?>, amount = 2000;
			function num(n) { return Number(n || 0); }
			function money(v) { return sym + v.toLocaleString(undefined, { maximumFractionDigits: 2 }); }
			function draw() {
				var mode = (f.querySelector('input[name="points_mode"]:checked') || {}).value, pts = 0;
				var pv = num(f.elements.point_value.value);
				if (mode === 'percentage') { pts = Math.floor(Math.floor(amount / 100) * Math.round(num(f.elements.earning_percentage.value) * 10) / 10); }
				else if (mode === 'fixed') { pts = Math.floor(num(f.elements.fixed_points.value)); }
				box.textContent = pts > 0
					? 'Example: a ' + money(amount) + ' booking earns ' + pts + ' points' + (pv > 0 ? ', worth ' + money(pts * pv) + ' when spent.' : '.')
					: 'Example: regular bookings earn no points.';
			}
			f.addEventListener('input', draw); f.addEventListener('change', draw); draw();
		})();
		</script>
		<?php
	}
}
