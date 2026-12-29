<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Loyalty\RewardEligibility;
use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * One small business-owner experience; old options/entitlements stay untouched
 * until the owner explicitly saves. Advanced legacy tools remain accessible.
 */
final class LoyaltyUnifiedPage {
    public const NONCE = 'hvacb_unified_loyalty';

    public static function boot(): void {
        add_action( 'admin_init', array( __CLASS__, 'handle' ) );
    }

    private static function can(): bool {
        return current_user_can( 'hvacb_manage_rewards' );
    }

    private static function go( string $message, string $tab ): void {
        wp_safe_redirect( add_query_arg(
            array( 'page' => RewardsHubPage::PAGE, 'tab' => $tab, 'notice' => $message ),
            admin_url( 'admin.php' )
        ) );
        exit;
    }

    public static function handle(): void {
        if ( ! self::can() || ! isset( $_POST['unified_action'] ) ) { return;
        }
        if ( 'POST' !== (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { return;
        }
        check_admin_referer( self::NONCE, 'unified_nonce' );
        $in = wp_unslash( $_POST );
        $action = sanitize_key( (string) $in['unified_action'] );
        $cfg = RewardsService::configuration();
        if ( 'growth_addons_save' === $action ) {
            $result = GrowthAddonsPage::save( $in );
            self::go( is_wp_error( $result ) ? $result->get_error_code() : $result, 'settings' );
        }
        if ( 'growth_booster_change' === $action ) {
            $result = GrowthBoosterLifecycle::change( $in );
            self::go( is_wp_error( $result ) ? $result->get_error_code() : $result, 'settings' );
        }
        if ( 'program_toggle' === $action ) {
            $cfg['enabled'] = ! empty( $in['program_enabled'] );
            RewardsService::save_configuration( $cfg );
            self::go( 'program_saved', 'settings' );
        }
        if ( 'program' === $action ) {
            $mode = sanitize_key( (string) ( $in['points_mode'] ?? 'off' ) );
            if ( ! in_array( $mode, array( 'off', 'fixed', 'percentage' ), true ) ) { self::go( 'invalid', 'settings' );
            }
            $fixed = absint( $in['fixed_points'] ?? 0 );
            $rate = (float) ( $in['earning_percentage'] ?? 0 );
            if ( ( 'fixed' === $mode && ( $fixed < 1 || $fixed > 100000 ) ) ||
                 ( 'percentage' === $mode && ( $rate <= 0 || $rate > 100 ) ) ) { self::go( 'invalid', 'settings' );
            }
            $cfg['earning_mode'] = 'fixed' === $mode ? 'fixed' : 'percentage';
            $cfg['booking_points'] = 'fixed' === $mode ? $fixed : $cfg['booking_points'];
            $cfg['earning_percentage'] = 'percentage' === $mode ? $rate : 0;
            $cfg['earning_variations'] = RewardEligibility::ids( $in['earning_variations'] ?? array() );
            $cfg['redemption_variations'] = RewardEligibility::ids( $in['redemption_variations'] ?? array() );
            $cfg['balance_redeem_enabled'] = ! empty( $in['allow_spending'] );
            $cfg['redeem_require_otp'] = true; // Cannot disable verification from simple setup.
            $cfg['redeem_percentage'] = max( 1, min( 100, absint( $in['spend_cap'] ?? 25 ) ) );
            $cfg['voucher_stack_policy'] = 'single' === ( $in['voucher_stack_policy'] ?? 'single' ) ? 'single' : 'legacy';
            $cfg['reward_mix'] = 'combine' === ( $in['reward_mix'] ?? 'one' ) ? 'combine' : 'one';
            $cfg['earn_trigger'] = in_array( (string) ( $in['earn_trigger'] ?? '' ), array( 'paid', 'completed_and_paid' ), true )
                ? $in['earn_trigger'] : 'completed_and_paid';
            $cfg['plan_purchase_points'] = ! empty( $in['plan_purchase_points'] );
            $cfg['points_expiry_days'] = max( 0, min( 3650, absint( $in['points_expiry_days'] ?? 0 ) ) );
            $cfg['expiry_warning_days'] = max( 0, min( 90, absint( $in['expiry_warning_days'] ?? 14 ) ) );
            $cfg['redeem_channel'] = in_array( (string) ( $in['redeem_channel'] ?? '' ), array( 'online','at_business','both' ), true )
                ? $in['redeem_channel'] : $cfg['redeem_channel'];
            $cfg['redeem_min_balance'] = max( 0, (float) ( $in['redeem_min_balance'] ?? 0 ) );
            $cfg['redeem_min_booking_amount'] = max( 0, (float) ( $in['redeem_min_booking_amount'] ?? 0 ) );
            $cfg['redeem_max_discount'] = max( 0, (float) ( $in['redeem_max_discount'] ?? 0 ) );
            if ( isset( $in['point_value'] ) && (float) $in['point_value'] > 0 ) {
                // Changing point value is a financial change; require deliberate confirmation.
                $new_value = (float) $in['point_value'];
                if ( $new_value !== (float) $cfg['redeem_point_value'] && empty( $in['confirm_point_value'] ) ) {
                    self::go( 'point_value_confirmation', 'settings' );
                }
                $cfg['redeem_point_value'] = $new_value;
            }
            RewardsService::save_configuration( $cfg );
            self::go( 'program_saved', 'settings' );
        }
        if ( in_array( $action, array( 'toggle_rule', 'edit_offer', 'duplicate_offer', 'delete_offer' ), true ) ) {
            $result = LoyaltyOfferLifecycle::process( $action, $in, $cfg );
            self::go( is_wp_error( $result ) ? $result->get_error_code() : $result, 'offers' );
        }
        if ( 'offer' === $action ) {
            $result = LoyaltyOfferLifecycle::create( $in, $cfg );
            self::go( is_wp_error( $result ) ? $result->get_error_code() : $result, 'offers' );
        }
    }

    private static function notice(): void {
        $k = sanitize_key( (string) ( $_GET['notice'] ?? '' ) );
        $messages = array(
            'program_saved' => 'Program settings saved.',
            'preset_saved' => 'Loyalty program settings saved.',
            'preset_applied' => 'Loyalty program prepared with draft offers. Review Offers, then activate when ready.',
            'growth_saved' => 'Growth booster settings saved. The other booster and both activation states were not changed.',
            'growth_activated' => 'Selected Growth Booster activated. The other booster remains unchanged.',
            'growth_already_active' => 'This Growth Booster is already active. No changes were needed.',
            'growth_transition_failed' => 'The Growth Booster state could not be changed safely. Check the programme and email workflow status.',
            'growth_paused' => 'Selected Growth Booster paused. Previously earned rewards remain recorded.',
            'growth_not_ready' => 'Activation blocked: complete the displayed readiness checks and release QA.',
            'growth_pause_email' => 'Booster earning paused, but the email workflow could not be paused. Check Marketing immediately.',
            'growth_reward' => 'Win-Back reward could not be activated. No new customer reward was enabled.',
            'growth_invalid' => 'Check the Win-Back and referral reward amounts, days and thresholds.',
            'growth_permission' => 'You are not authorized to configure growth programs.',
            'growth_pause_first' => 'Pause the selected booster before modifying its reward terms.',
            'growth_save_failed' => 'Unable to save the native Win-Back draft reward. No growth program has been enabled.',
            'preset_invalid' => 'Choose a valid loyalty program.',
            'preset_average' => 'Enter a valid typical service order value.',
            'preset_custom_invalid' => 'One or more customized preset values are invalid. Return to the preset preview and check each amount, limit and threshold.',
            'preset_service' => 'Select valid services before applying the program.',
            'preset_active' => 'Disable the current loyalty program before applying a new preset.',
            'preset_confirm' => 'Review and confirm the selected program before applying it.',
            'preset_existing' => 'Confirm that your existing offers will remain and new drafts will be added.',
            'preset_existing_active' => 'Disable existing active reward rules in Offers before preparing a different loyalty program.',
            'preset_duplicate' => 'This program already has saved offers. Edit or remove them before applying it again.',
            'preset_busy' => 'Another preset setup is being processed. Please retry.',
            'preset_denied' => 'You are not allowed to configure loyalty programs.',
            'preset_failed' => 'The program could not be saved. The previous configuration was restored.',
            'offer_created' => 'Reward rule created. Review its status below.',
            'offer_updated' => 'Offer saved. Changes to an active rule apply to future qualifying bookings.',
            'offer_duplicated' => 'Offer duplicated as an inactive draft.',
            'offer_deleted' => 'Unused offer and its reward definition deleted.',
            'offer_archived' => 'Offer has issued benefits, so it was retired instead of deleted.',
            'stale_rule' => 'This offer has changed. Reload the page before saving.',
            'missing_rule' => 'This offer is no longer available.',
            'archived_rule' => 'An archived offer cannot be edited or duplicated.',
            'confirm_delete' => 'Please confirm deletion first.',
            'invalid_offer' => 'Please check the reward type, value and qualifying conditions.',
            'invalid_service' => 'Please select valid services.',
            'invalid_amount' => 'The qualifying booking amount must be greater than zero.',
            'invalid_rule' => 'Some reward settings are incomplete or invalid.',
            'cannot_toggle' => 'This offer cannot be enabled.',
            'missing_reward' => 'The reward associated with this offer is missing.',
            'duplicate_first_booking' => 'Another first-booking gift is active.',
            'historical_rule' => 'This offer already issued benefits. Duplicate it instead of changing terms.',
            'rule_limit' => 'The maximum number of offers has been reached.',
            'rule_updated' => 'Rule status updated.',
            'service_required' => 'Choose at least one qualifying service for a service-specific milestone.',
            'point_value_confirmation' => 'Changing the point value requires the confirmation checkbox. Your settings were not changed.',
            'invalid' => 'Please review the information and try again. No rule was activated.',
        );
        if ( isset( $messages[ $k ] ) ) {
            echo '<div class="notice notice-' . ( in_array( $k, array( 'invalid','service_required','point_value_confirmation','stale_rule','missing_rule','archived_rule','confirm_delete','invalid_offer','invalid_service','invalid_amount','invalid_rule','cannot_toggle','missing_reward','rule_limit','duplicate_first_booking','historical_rule','preset_invalid','preset_average','preset_custom_invalid','preset_service','preset_active','preset_confirm','preset_existing','preset_existing_active','preset_duplicate','preset_busy','preset_denied','preset_failed','growth_invalid','growth_permission','growth_pause_first','growth_save_failed','growth_not_ready','growth_pause_email','growth_mailer','growth_mailer_unavailable','growth_mailer_conflict','growth_winback_draft_failed','growth_reward','growth_transition_failed' ), true ) ? 'warning' : 'success' ) . ' inline"><p>' . esc_html( $messages[ $k ] ) . '</p></div>';
        }
    }

    private static function service_select( string $name, array $selected = array(), bool $multiple = true ): void {
        $services = RewardCatalogueEditor::services();
        echo '<select name="' . esc_attr( $name ) . ( $multiple ? '[]' : '' ) . '" ' .
            ( $multiple ? 'multiple size="4"' : '' ) . ' style="min-width:240px;max-width:100%">';
        if ( ! $multiple ) { echo '<option value="">Choose a service</option>';
        }
        foreach ( $services as $id => $row ) {
            echo '<option value="' . esc_attr( (string) $id ) . '"' .
                selected( $multiple ? in_array( (int) $id, $selected, true ) : (string) $id === (string) ( $selected[0] ?? '' ), true, false ) . '>' .
                esc_html( (string) $row['label'] ) . '</option>';
        }
        echo '</select>';
        if ( $multiple ) { echo '<p class="description">Hold Ctrl / Command to select multiple services. Leave empty for all.</p>';
        }
    }


    public static function offers(): void {
        if ( ! self::can() ) { return;
        }
        self::notice();
        $c = RewardsService::configuration();
        $edit_id = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
        $editing = $edit_id ? UnifiedRuleStore::find( $edit_id ) : null;
        if ( $editing && ! empty( $editing['archived'] ) ) { $editing = null;
        }
        $seed = $editing ? LoyaltyOfferLifecycle::editor_values( $editing, $c ) : array();
        $url = add_query_arg( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'offers' ), admin_url( 'admin.php' ) );
        ?>
        <section style="max-width:1070px">
            <h2>Offers and reward rules</h2>
            <p class="description">Create a complete offer in one place. Choose a reward, a qualifying action and eligible products. New offers can be saved as drafts.</p>
            <details id="hvacb-create-unified-offer" <?php if ( $editing ) { echo 'open';} ?> style="border:1px solid #c3c4c7;border-radius:9px;padding:16px 20px;background:#fff;margin:16px 0">
                <summary style="cursor:pointer;font-weight:600;font-size:15px"><?php echo $editing ? 'Edit reward: ' . esc_html( $editing['name'] ) : '+ Create a reward rule'; ?></summary>
                <?php if ( $editing ) : ?><p><a href="<?php echo esc_url( $url ); ?>">Cancel editing and return to offers</a></p><?php endif; ?>
                <form method="post" style="margin-top:16px">
                    <?php wp_nonce_field( self::NONCE, 'unified_nonce' ); ?>
                    <input type="hidden" name="unified_action" value="<?php echo $editing ? 'edit_offer' : 'offer'; ?>">
                    <?php if ( $editing ) : ?>
                        <input type="hidden" name="rule_id" value="<?php echo esc_attr( $editing['id'] ); ?>">
                        <input type="hidden" name="rule_version" value="<?php echo esc_attr( (string) $editing['version'] ); ?>">
                    <?php endif; ?>
                    <p><label><strong>Give this offer a name</strong><br><input type="text" name="title" class="regular-text" required value="<?php echo esc_attr( (string) ( $seed['title'] ?? '' ) ); ?>" placeholder="Thank you for your 3rd AC service"></label></p>
                    <p><label>Short customer-facing explanation<br><input type="text" name="description" class="regular-text" maxlength="250" value="<?php echo esc_attr( (string) ( $seed['description'] ?? '' ) ); ?>" placeholder="How the reward can be used"></label></p>
                    <p><label><strong>What will the customer receive?</strong><br>
                        <select name="kind" data-hvacb-offer-kind>
                            <option value="amount" <?php selected( $seed['kind'] ?? 'amount', 'amount' ); ?>>Fixed amount off</option>
                            <option value="points" <?php selected( $seed['kind'] ?? 'amount', 'points' ); ?>>Bonus points</option>
                            <option value="percentage" <?php selected( $seed['kind'] ?? 'amount', 'percentage' ); ?>>Percentage off</option>
                            <option value="free" <?php selected( $seed['kind'] ?? 'amount', 'free' ); ?>>Free service</option>
                        </select></label></p>
                    <div data-kind="amount" <?php if ( ( $seed['kind'] ?? 'amount' ) !== 'amount' ) { echo 'hidden';} ?>><label>Discount (<?php echo esc_html( Currency::symbol() ); ?>) <input type="number" name="amount" min="0.01" step="0.01" value="<?php echo esc_attr( (string) ( $seed['amount'] ?? 200 ) ); ?>"></label></div>
                    <div data-kind="points" <?php if ( ( $seed['kind'] ?? 'amount' ) !== 'points' ) { echo 'hidden';} ?>><label>Bonus points <input type="number" name="points" min="1" value="<?php echo esc_attr( (string) ( $seed['points'] ?? 50 ) ); ?>"></label></div>
                    <div data-kind="percentage" <?php if ( ( $seed['kind'] ?? 'amount' ) !== 'percentage' ) { echo 'hidden';} ?>><label>Discount <input type="number" name="percent" min="0.1" max="100" step="0.1" value="<?php echo esc_attr( (string) ( $seed['percent'] ?? 10 ) ); ?>"> %</label>
                        &nbsp;<label>Maximum <?php echo esc_html( Currency::symbol() ); ?> <input type="number" min="0" step="0.01" name="max_discount" value="<?php echo esc_attr( (string) ( $seed['max_discount'] ?? 500 ) ); ?>"></label></div>
                    <div data-kind="free" <?php if ( ( $seed['kind'] ?? 'amount' ) !== 'free' ) { echo 'hidden';} ?>><label>Complimentary service
                        <?php self::service_select( 'free_variation', isset( $seed['free_variation'] ) ? array( (int) $seed['free_variation'] ) : array(), false ); ?></label>
                        <p class="description">This complimentary service is earned from the booking rule, not purchased with points.</p>
                    </div>
                    <hr>
                    <p><label><strong>When should they earn it?</strong><br>
                        <select name="trigger" data-hvacb-trigger>
                            <option value="booking" <?php selected( $seed['trigger'] ?? 'booking', 'booking' ); ?>>After a completed and paid booking</option>
                            <option value="spend" <?php selected( $seed['trigger'] ?? 'booking', 'spend' ); ?>>When the booking reaches an amount</option>
                            <option value="visit" <?php selected( $seed['trigger'] ?? 'booking', 'visit' ); ?>>After a number of qualifying visits</option>
                            <option value="service_visits" <?php selected( $seed['trigger'] ?? 'booking', 'service_visits' ); ?>>After repeat bookings of selected services</option>
                            <option value="first_booking" <?php selected( $seed['trigger'] ?? 'booking', 'first_booking' ); ?>>First qualifying booking — free service included in this same order</option>
                        </select></label></p>
                    <p data-hvacb-tier-options hidden><label>Spending tier group (same group awards only the highest qualifying tier)
                        <input type="text" name="tier_group" value="<?php echo esc_attr( (string) ( $seed['tier_group'] ?? '' ) ); ?>" placeholder="hvac-spending-rewards"></label></p>
                    <p><label>Minimum qualifying paid amount (<?php echo esc_html( Currency::symbol() ); ?>)
                        <input type="number" name="min_amount" min="0" step="0.01" value="<?php echo esc_attr( (string) ( $seed['min_amount'] ?? 0 ) ); ?>" class="small-text"></label></p>
                    <div data-hvacb-visit-options hidden>
                        <p><label>Starting visit <input type="number" name="visit" min="1" max="1000" value="<?php echo esc_attr( (string) ( $seed['visit'] ?? 3 ) ); ?>" class="small-text"></label>
                            &nbsp;<label>Repeat every <input type="number" name="every" min="0" max="1000" value="<?php echo esc_attr( (string) ( $seed['every'] ?? 0 ) ); ?>" class="small-text"> visits</label></p>
                        <p class="description">Repeat every 0 = once at the chosen visit. Enter 3 to award on visits 3, 6, 9...</p>
                    </div>
                    <details style="margin:15px 0">
                        <summary style="cursor:pointer">Product and service eligibility (optional)</summary>
                        <p><strong>Services that count toward earning this offer</strong></p>
                        <?php self::service_select( 'include', (array) ( $seed['include'] ?? array() ) ); ?>
                        <p><strong>Exclude these services from earning</strong></p>
                        <?php self::service_select( 'exclude', (array) ( $seed['exclude'] ?? array() ) ); ?>
                        <p data-hvacb-redeem-scope><strong>Allow the resulting voucher on these services</strong></p>
                        <div data-hvacb-redeem-scope><?php self::service_select( 'redeem_include', (array) ( $seed['redeem_include'] ?? array() ) ); ?></div>
                        <p data-hvacb-redeem-scope><strong>Exclude these services from voucher use</strong></p>
                        <div data-hvacb-redeem-scope><?php self::service_select( 'redeem_exclude', (array) ( $seed['redeem_exclude'] ?? array() ) ); ?></div>
                    </details>
                    <details data-hvacb-delivery-options style="margin:15px 0">
                        <summary style="cursor:pointer">Delivery and reveal (optional)</summary>
                        <p><label>Give the earned reward
                            <select name="delivery" data-hvacb-offer-delivery>
                                <option value="automatic" <?php selected( $seed['delivery'] ?? 'automatic', 'automatic' ); ?>>Automatically as a voucher</option>
                                <option value="scratch" <?php selected( $seed['delivery'] ?? 'automatic', 'scratch' ); ?>>Inside one scratch card (same reward, not another prize)</option>
                            </select></label></p>
                        <p data-hvacb-scratch-window><label>Scratch card can be opened within
                            <input name="scratch_days" type="number" min="1" max="365" value="<?php echo esc_attr( (string) ( $seed['scratch_days'] ?? 30 ) ); ?>" class="small-text"> days</label></p>
                        <p class="description">Scratch delivery applies to discount and free-service rewards, not bonus points. First-order gifts are included directly in the order at zero price, not sent as vouchers.</p>
                    </details>
                    <details style="margin:15px 0">
                        <summary style="cursor:pointer">Limits and expiry</summary>
                        <p data-hvacb-issue-limit><label>Issue at most <input type="number" name="max_per_customer" min="0" max="500" class="small-text" value="<?php echo esc_attr( (string) ( $seed['max_per_customer'] ?? 0 ) ); ?>"> per customer (0 = unlimited)</label></p>
                        <p data-hvacb-voucher-expiry><label>Voucher valid for <input type="number" name="valid_days" min="0" max="3650" class="small-text" value="<?php echo esc_attr( (string) ( $seed['valid_days'] ?? 90 ) ); ?>"> days (0 = no expiry)</label></p>
                        <p data-hvacb-fixed-first-limit hidden class="description">First-booking gifts are always limited to one per customer.</p>
                        <p data-hvacb-no-voucher-expiry hidden class="description">This benefit is applied to the same booking, so there is no voucher to expire. For points, use the expiry settings under Program.</p>
                    </details>
                    <p><label><input type="checkbox" name="activate_now" value="1" <?php checked( ! empty( $seed['activate_now'] ) ); ?>> Enable this rule immediately after saving</label></p>
                    <p class="description">Otherwise it stays a draft. A scratch card reveals exactly one entitlement. No additional award is created.</p>
                    <div id="hvacb-offer-preview" style="padding:12px 16px;background:#f5f7f8;border-radius:8px;margin:16px 0" aria-live="polite"></div>
                    <p><button type="submit" class="button button-primary"><?php echo $editing ? 'Save changes' : 'Create reward'; ?></button></p>
                </form>
            </details>
            <script>
            (function () {
                var panel = document.getElementById('hvacb-create-unified-offer');
                if (!panel) return;
                var form = panel.querySelector('form'), kind = form.elements.namedItem('kind'),
                    trigger = form.elements.namedItem('trigger'), preview = document.getElementById('hvacb-offer-preview');
                var seed = <?php echo wp_json_encode( $seed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                var customLimit = !!Object.keys(seed).length;
                var limit = form.elements.namedItem('max_per_customer');
                limit.addEventListener('input', function () { customLimit = true; });
                // Inputs are prefilled on the server; no late JS overwrite of saved values.
                function read(name) { var field = form.elements.namedItem(name); return field ? field.value : ''; }
                function draw() {
                    var k = kind.value, t = trigger.value;
                    if ( !customLimit ) {
                        limit.value = (t === 'booking' || t === 'spend' ||
                            ((t === 'visit' || t === 'service_visits') && Number(read('every')) > 0)) ? '0' : '1';
                    }
                    // Hidden inputs with invalid min/max values still block browser submission.
                    // Disable all inapplicable inputs, not just their visual containers.
                    function show(section, visible) {
                        section.hidden = !visible;
                        section.querySelectorAll('input,select,textarea').forEach(function (input) {
                            input.disabled = !visible;
                        });
                    }
                    panel.querySelectorAll('[data-kind]').forEach(function (el) {
                        show(el, el.getAttribute('data-kind') === k);
                    });
                    show(panel.querySelector('[data-hvacb-visit-options]'), t === 'visit' || t === 'service_visits');
                    show(panel.querySelector('[data-hvacb-tier-options]'), t === 'spend');
                    var delivery = panel.querySelector('[data-hvacb-delivery-options]');
                    show(delivery, k !== 'points' && t !== 'first_booking');
                    var expiry = panel.querySelector('[data-hvacb-voucher-expiry]');
                    var hasVoucher = k !== 'points' && t !== 'first_booking';
                    show(expiry, hasVoucher);
                    panel.querySelector('[data-hvacb-no-voucher-expiry]').hidden = hasVoucher;
                    show(panel.querySelector('[data-hvacb-issue-limit]'), t !== 'first_booking');
                    panel.querySelector('[data-hvacb-fixed-first-limit]').hidden = t !== 'first_booking';
                    show(panel.querySelector('[data-hvacb-scratch-window]'),
                        hasVoucher && read('delivery') === 'scratch');
                    var service = form.elements.namedItem('free_variation');
                    if (service) service.required = k === 'free';
                    var minimum = form.elements.namedItem('min_amount');
                    if (minimum) {
                        minimum.min = (t === 'spend' || t === 'first_booking') ? '0.01' : '0';
                        minimum.required = t === 'spend' || t === 'first_booking';
                    }
                    // Points and in-order gifts are never future voucher redemptions.
                    panel.querySelectorAll('[data-hvacb-redeem-scope]').forEach(function (el) {
                        show(el, hasVoucher);
                    });
                    var benefit = k === 'points' ? read('points') + ' points' :
                        k === 'amount' ? '<?php echo esc_js( Currency::symbol() ); ?>' + read('amount') + ' off' :
                        k === 'percentage' ? read('percent') + '% off (max <?php echo esc_js( Currency::symbol() ); ?>' + read('max_discount') + ')' :
                        (form.elements.namedItem('free_variation').selectedOptions[0] || {}).text || 'free service';
                    var condition = t === 'first_booking'
                        ? 'on the first qualifying booking above <?php echo esc_js( Currency::symbol() ); ?>' + read('min_amount') :
                        t === 'visit' || t === 'service_visits' ? 'after visit ' + read('visit') :
                        t === 'spend' ? 'after eligible spending reaches <?php echo esc_js( Currency::symbol() ); ?>' + read('min_amount') :
                        'after an eligible completed and paid booking';
                    var method = t === 'first_booking' ? 'Added free to the same booking' :
                        k !== 'points' && read('delivery') === 'scratch' ? 'Revealed by scratch card' :
                        'Issued automatically';
                    if (preview) {
                        preview.textContent = 'Customer preview: ' + (read('title') || 'This offer') +
                            ' — ' + benefit + ' ' + condition + '. ' + method + '.';
                    }
                }
                form.addEventListener('change', draw);
                form.addEventListener('input', draw);
                draw();
            })();
            </script>
            <?php
            $list = UnifiedRuleStore::all();
            $visible = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
            if ( ! in_array( $visible, array( 'all', 'active', 'draft', 'archived' ), true ) ) { $visible = 'all';
            }
            $counts = array( 'all' => count( $list ), 'active' => 0, 'draft' => 0, 'archived' => 0 );
            foreach ( $list as $entry ) {
                $status = ! empty( $entry['archived'] ) ? 'archived' : ( $entry['active'] ? 'active' : 'draft' );
                $counts[$status]++;
            }
            $services = RewardCatalogueEditor::services();
            ?>
            <h3>Saved offers (<?php echo esc_html( (string) $counts['all'] ); ?>)</h3>
            <p class="description">Each offer has one set of conditions and one reward. Editing an active offer affects future qualifying bookings; previously issued benefits keep their original terms.</p>
            <p class="subsubsub" style="float:none;margin:12px 0 20px">
                <?php foreach ( array( 'all' => 'All', 'active' => 'Active', 'draft' => 'Drafts', 'archived' => 'Archived' ) as $status => $label ) : ?>
                    <a href="<?php echo esc_url( add_query_arg( 'filter', $status, $url ) ); ?>" class="<?php echo $visible === $status ? 'current' : ''; ?>"><?php echo esc_html( $label . ' (' . $counts[$status] . ')' ); ?></a>
                    <?php if ( 'archived' !== $status ) { echo '&nbsp; | &nbsp;';} ?>
                <?php endforeach; ?>
            </p>
            <?php if ( $list && 0 === $counts[$visible] ) : ?>
                <p class="description">No <?php echo esc_html( 'all' === $visible ? 'saved' : $visible ); ?> offers in this view.</p>
            <?php endif; ?>
            <?php if ( ! $list ) : ?>
                <div style="padding:20px;background:#fff;border:1px solid #dcdcde;border-radius:8px">
                    <strong>No rewards created yet</strong>
                    <p>Create your first reward above. You can edit it, copy it, disable it or delete it later.</p>
                </div>
            <?php endif; ?>
            <?php foreach ( $list as $rule ) :
                $status = ! empty( $rule['archived'] ) ? 'archived' : ( $rule['active'] ? 'active' : 'draft' );
                if ( 'all' !== $visible && $status !== $visible ) { continue;
                }
                $reward = LoyaltyOfferLifecycle::reward( $c, $rule );
                $label = (string) ( $reward['label'] ?? $rule['name'] );
                if ( 'points' === $rule['kind'] ) {
                    $benefit = number_format_i18n( $rule['points'] ) . ' bonus points';
                } elseif ( ! $reward ) {
                    $benefit = 'Missing reward definition — review required';
                } elseif ( 'percentage_discount' === $reward['type'] ) {
                    $benefit = (float) $reward['percent'] . '% off, capped at ' .
                        Currency::show( (int) round( (float) $reward['max_discount'] * ( 10 ** Currency::decimals() ) ) );
                } elseif ( 'free_addon' === $reward['type'] ) {
                    $variation_id = (int) ( $reward['variation_id'] ?? 0 );
                    $benefit = 'Free ' . (string) ( $services[$variation_id]['label'] ?? $reward['label'] );
                } else {
                    $benefit = Currency::show( (int) round( (float) ( $reward['value'] ?? 0 ) * ( 10 ** Currency::decimals() ) ) ) . ' off';
                }
                $condition = array(
                    'booking' => 'Every qualifying completed and paid booking',
                    'spend' => 'Booking reaches spending threshold',
                    'visit' => 'After visit ' . (int) $rule['visit'],
                    'service_visits' => 'After ' . (int) $rule['visit'] . ' visits for selected services',
                    'first_booking' => 'First booking only',
                )[$rule['trigger']] ?? 'Qualifying booking';
                if ( $rule['min_paid_minor'] > 0 ) {
                    $condition .= ' · ' . ( 'first_booking' === $rule['trigger'] ? 'Above ' : 'At least ' ) .
                        Currency::show( (int) $rule['min_paid_minor'] );
                }
                $delivery = 'in_order' === $rule['delivery'] ? 'Same booking, free item' :
                    ( 'scratch' === $rule['delivery'] ? 'Scratch card' : 'Automatically' );
                $expiry = 'first_booking' === $rule['trigger'] ? 'Used in the same booking' :
                    ( $reward ? ( empty( $reward['valid_days'] ) ? 'No expiry' : (int) $reward['valid_days'] . ' days' ) : 'Not applicable' );
            ?>
                <div style="background:#fff;border:1px solid #c3c4c7;border-radius:9px;padding:16px;margin:12px 0;max-width:950px">
                    <div style="display:flex;gap:12px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap">
                        <div><strong style="font-size:15px"><?php echo esc_html( $label ); ?></strong>
                            <p class="description" style="margin:5px 0"><?php echo esc_html( $benefit ); ?></p>
                        </div>
                        <span style="padding:5px 10px;background:#f0f0f1;border-radius:16px;font-weight:600"><?php echo esc_html( ucfirst( $status ) ); ?></span>
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:12px 0">
                        <div><small>When</small><br><strong><?php echo esc_html( $condition ); ?></strong></div>
                        <div><small>Delivery</small><br><strong><?php echo esc_html( $delivery ); ?></strong></div>
                        <div><small>Reward expiry</small><br><strong><?php echo esc_html( $expiry ); ?></strong></div>
                        <div><small>Per-customer limit</small><br><strong><?php echo esc_html( $rule['max_per_customer'] ? (string) $rule['max_per_customer'] : 'Unlimited' ); ?></strong></div>
                    </div>
                    <?php if ( $reward && '' !== (string) $reward['description'] ) : ?>
                        <p class="description"><?php echo esc_html( $reward['description'] ); ?></p>
                    <?php endif; ?>
                    <?php if ( $status !== 'archived' ) : ?>
                        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;padding-top:12px;border-top:1px solid #e4e4e7">
                            <a class="button" href="<?php echo esc_url( add_query_arg( 'edit', $rule['id'], $url ) ); ?>">Edit</a>
                            <form method="post" style="display:inline">
                                <?php wp_nonce_field( self::NONCE, 'unified_nonce' ); ?>
                                <input type="hidden" name="unified_action" value="duplicate_offer">
                                <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rule['id'] ); ?>">
                                <input type="hidden" name="rule_version" value="<?php echo esc_attr( (string) $rule['version'] ); ?>">
                                <button type="submit" class="button">Duplicate</button>
                            </form>
                            <form method="post" style="display:inline">
                                <?php wp_nonce_field( self::NONCE, 'unified_nonce' ); ?>
                                <input type="hidden" name="unified_action" value="toggle_rule">
                                <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rule['id'] ); ?>">
                                <input type="hidden" name="rule_version" value="<?php echo esc_attr( (string) $rule['version'] ); ?>">
                                <input type="hidden" name="rule_enabled" value="<?php echo $rule['active'] ? '0' : '1'; ?>">
                                <button type="submit" class="button <?php echo $rule['active'] ? '' : 'button-primary'; ?>"><?php echo $rule['active'] ? 'Disable' : 'Enable'; ?></button>
                            </form>
                            <form method="post" style="display:inline" onsubmit="return confirm('Delete this unused offer? Already-issued benefits will be protected by archiving instead.');">
                                <?php wp_nonce_field( self::NONCE, 'unified_nonce' ); ?>
                                <input type="hidden" name="unified_action" value="delete_offer">
                                <input type="hidden" name="rule_id" value="<?php echo esc_attr( $rule['id'] ); ?>">
                                <input type="hidden" name="rule_version" value="<?php echo esc_attr( (string) $rule['version'] ); ?>">
                                <input type="hidden" name="confirm_delete" value="1">
                                <button type="submit" class="button button-link-delete" style="color:#b32d2e">Delete</button>
                            </form>
                        </div>
                    <?php else : ?>
                        <p class="description">Retired to preserve issued benefits and audit history. This offer cannot create new rewards.</p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <div style="border:1px solid #dcdcde;background:#fff;border-radius:9px;padding:15px;margin:16px 0">
                <h3>Scratch-card delivery</h3>
                <p class="description">Scratch delivery reveals the reward already earned by the customer—never a second voucher. Keep scratch offers as drafts until their email, reveal, refund and expiry tests pass.</p>
            </div>
        </section>
        <?php
    }
}
