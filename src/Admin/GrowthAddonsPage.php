<?php
namespace HVACB\Admin;

use HVACB\Growth\ReferralAttribution;
use HVACB\Growth\RewardsService;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Unified Loyalty setup for the two new growth strategies.
 * Phase-one editor saves drafts only. Do not automatically enable campaigns.
 */
final class GrowthAddonsPage {
    /**
     * Independently save either growth booster. Saving must never activate,
     * pause or overwrite the other booster.
     */
    public static function save( array $post ) {
        if ( ! current_user_can( 'hvacb_manage_rewards' ) ) {
            return new \WP_Error( 'growth_permission', 'Only an authorized business owner can change growth programs.' );
        }
        $scope = sanitize_key( (string) ( $post['growth_scope'] ?? '' ) );
        if ( ! in_array( $scope, array( 'winback', 'referral' ), true ) ) {
            return new \WP_Error( 'growth_invalid', 'Choose a growth program to save.' );
        }
        $current = ReferralAttribution::settings();
        $existing = get_option( ReferralAttribution::SETTINGS, array() );
        $existing = is_array( $existing ) ? $existing : array();
        if ( 'winback' === $scope ) {
            if ( $current['winback_enabled'] ) {
                return new \WP_Error( 'growth_pause_first', 'Pause Win-Back before changing its reward terms.' );
            }
            $days = absint( $post['winback_days'] ?? 0 );
            $cooldown = absint( $post['winback_cooldown'] ?? 180 );
            if ( $days < 30 || $days > 730 || $cooldown < 30 || $cooldown > 3650 ) {
                return new \WP_Error( 'growth_invalid', 'Choose valid inactivity and cooldown periods.' );
            }
            $draft = \HVACB\Growth\WinBackRewardOptions::from_post( $post );
            if ( is_wp_error( $draft ) ) { return $draft;
            }
            $reward_id = \HVACB\Growth\WinBackRewardOptions::ID;
            $cfg = RewardsService::configuration();
            $found = false;
            foreach ( $cfg['rewards'] as &$reward ) {
                if ( (string) ( $reward['id'] ?? '' ) === $reward_id ) {
                    $reward = $draft;
                    $found = true;
                    break;
                }
            }
            unset( $reward );
            if ( ! $found ) { $cfg['rewards'][] = $draft;
            }
            if ( ! is_array( RewardsService::save_configuration( $cfg ) ) ) {
                return new \WP_Error( 'growth_save_failed', 'The Win-Back reward could not be saved.' );
            }
            $existing['winback_reward_id'] = $reward_id;
            $existing['winback_days'] = $days;
            $existing['winback_cooldown'] = $cooldown;
            $existing['winback_validity'] = (int) $draft['valid_days'];
            $existing['winback_kind'] = \HVACB\Growth\WinBackRewardOptions::kind( $draft );
            $existing['winback_amount'] = (float) ( $draft['value'] ?? 0 );
            $existing['winback_percent'] = (float) ( $draft['percent'] ?? 0 );
            $existing['winback_max_discount'] = (float) ( $draft['max_discount'] ?? 0 );
            $existing['winback_free_variation'] = (int) ( $draft['variation_id'] ?? 0 );
            // Keep unrelated referral settings and both activation flags.
        } else {
            $min_raw = $post['referral_minimum'] ?? null;
            if ( ! is_scalar( $min_raw ) || ! is_numeric( (string) $min_raw ) ||
                (float) $min_raw <= 0 || (float) $min_raw > 10000000 ) {
                return new \WP_Error( 'growth_invalid', 'Enter a positive minimum qualifying booking amount.' );
            }
            $referrer = \HVACB\Growth\ReferralBenefitOptions::from_post( 'referrer', $post );
            if ( is_wp_error( $referrer ) ) { return $referrer;
            }
            $friend = \HVACB\Growth\ReferralBenefitOptions::from_post( 'friend', $post );
            if ( is_wp_error( $friend ) ) { return $friend;
            }
            $existing['referrer_benefit'] = $referrer;
            $existing['friend_benefit'] = $friend;
            $existing['referral_min_minor'] = (int) round( (float) $min_raw * ( 10 ** Currency::decimals() ) );
            // Historical fallback values stay in sync when their corresponding
            // types are selected. Previously captured bookings use snapshots.
            if ( 'points' === $referrer['kind'] ) { $existing['referral_points'] = (int) $referrer['points'];
            }
            if ( 'percentage' === $friend['kind'] ) {
                $existing['friend_percent'] = (float) $friend['percent'];
                $existing['friend_cap_minor'] = (int) round( (float) $friend['cap'] * ( 10 ** Currency::decimals() ) );
            }
        }
        update_option( ReferralAttribution::SETTINGS, $existing, false );
        // Reward terms are saved here. MailerPress is prepared only from requested marketing goals.
        return 'growth_saved';
    }

    /** Same four native reward types used by the Win-Back reward editor. */
    private static function render_referral_benefit( string $side, array $benefit, array $services, string $symbol ): void {
        $kind = (string) ( $benefit['kind'] ?? 'points' );
        $label = 'referrer' === $side ? 'What will the referrer receive?' : 'What will the new customer receive?';
        ?>
        <fieldset class="hvacb-referral-benefit" data-hvacb-referral-side="<?php echo esc_attr( $side ); ?>" style="margin:14px 0;padding:12px;border:1px solid #dcdcde;border-radius:8px">
            <legend><strong><?php echo esc_html( $label ); ?></strong></legend>
            <p><label>Reward type
                <select name="<?php echo esc_attr( $side ); ?>_kind" data-hvacb-referral-select>
                    <?php foreach ( array( 'points' => 'Loyalty points', 'amount' => 'Fixed discount', 'percentage' => 'Percentage discount', 'free' => 'Complimentary service' ) as $value => $name ) : ?>
                    <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $kind, $value ); ?>><?php echo esc_html( $name ); ?></option>
                    <?php endforeach; ?>
                </select>
            </label></p>
            <div data-hvacb-referral-kind="points"><p><label>Points
                <input type="number" min="1" max="100000" step="1" name="<?php echo esc_attr( $side ); ?>_points"
                    value="<?php echo esc_attr( (string) ( $benefit['points'] ?? 150 ) ); ?>" class="small-text">
            </label></p></div>
            <div data-hvacb-referral-kind="amount"><p><label>Fixed discount (<?php echo esc_html( $symbol ); ?>)
                <input type="number" min="0.01" max="1000000" step="0.01" name="<?php echo esc_attr( $side ); ?>_amount"
                    value="<?php echo esc_attr( (string) ( $benefit['amount'] ?? 200 ) ); ?>" class="small-text">
            </label></p></div>
            <div data-hvacb-referral-kind="percentage">
                <p><label>Discount (%) <input type="number" min="0.1" max="100" step="0.1"
                    name="<?php echo esc_attr( $side ); ?>_percent" class="small-text"
                    value="<?php echo esc_attr( (string) ( $benefit['percent'] ?? 5 ) ); ?>"></label></p>
                <p><label>Maximum discount (<?php echo esc_html( $symbol ); ?>)
                    <input type="number" min="0.01" max="1000000" step="0.01"
                        name="<?php echo esc_attr( $side ); ?>_cap" class="small-text"
                        value="<?php echo esc_attr( (string) ( $benefit['cap'] ?? 200 ) ); ?>"></label></p>
            </div>
            <div data-hvacb-referral-kind="free"><p><label>Complimentary one-time service
                <select name="<?php echo esc_attr( $side ); ?>_variation_id">
                    <option value="">Choose a service</option>
                    <?php foreach ( $services as $id => $service ) : ?>
                    <option value="<?php echo esc_attr( (string) $id ); ?>"
                        <?php selected( (int) ( $benefit['variation_id'] ?? 0 ), (int) $id ); ?>><?php echo esc_html( $service['label'] ); ?></option>
                    <?php endforeach; ?>
                </select>
            </label></p></div>
            <div data-hvacb-referral-voucher-days>
                <p><label>Voucher validity (days)
                    <input type="number" name="<?php echo esc_attr( $side ); ?>_valid_days"
                        min="1" max="3650" step="1" class="small-text"
                        value="<?php echo esc_attr( (string) ( $benefit['valid_days'] ?? 30 ) ); ?>">
                </label></p>
            </div>
            <p class="description">
            <?php echo 'friend' === $side
                ? esc_html__( 'Fixed and percentage discounts apply to the first booking. Points and free-service vouchers are issued after completion and full payment.', 'hvacb' )
                : esc_html__( 'The referrer receives this benefit only after the friend completes and fully pays for the first qualifying booking.', 'hvacb' ); ?>
            </p>
        </fieldset>
        <?php
    }

    public static function render(): void {
        $s = ReferralAttribution::settings();
        $raw = get_option( ReferralAttribution::SETTINGS, array() );
        $raw = is_array( $raw ) ? $raw : array();
        $symbol = Currency::symbol();
        $winback_reward = \HVACB\Growth\WinBackRewardOptions::current() ?: array();
        $winback_kind = \HVACB\Growth\WinBackRewardOptions::kind( $winback_reward );
        $winback_services = RewardCatalogueEditor::services();
        $winback_included = (array) ( $winback_reward['eligible_variations'] ?? array() );
        $winback_excluded = (array) ( $winback_reward['excluded_variations'] ?? array() );
        wp_enqueue_script( 'hvacb-winback-reward-selector', \HVACB\Support\Assets::url( 'assets/js/winback-reward-selector.js' ), array(), HVACB_VERSION, true );
        $requirements = array(
            'winback' => \HVACB\Marketing\ActivationReadiness::growth( 'winback' ),
            'referral' => \HVACB\Marketing\ActivationReadiness::growth( 'referral' ),
        );
        $checks = array(
            'winback' => $requirements['winback']['checks'],
            'referral' => $requirements['referral']['checks'],
        );
        $can_activate = array(
            'winback' => $requirements['winback']['ready'],
            'referral' => $requirements['referral']['ready'],
        );
        ?>
        <section id="hvacb-growth-addons" class="hvacb-growth-boosters">


            <?php if ( (int) get_option( \HVACB\Database\Installer::OPTION, 0 ) >= 15 ) :
                global $wpdb;
                $review_count = (int) $wpdb->get_var(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_referral_attributions
                    WHERE status IN ('manual_review','partial_refund_review','refund_review')"
                );
                if ( $review_count > 0 ) : ?>
                    <p class="notice notice-warning inline" style="padding:10px">
                        <?php echo esc_html( (string) $review_count ); ?> referral(s) require owner review, including any reversed-payment or identity exceptions.
                        Never award points manually without checking the linked booking and payment.
                    </p>
                <?php endif;
            endif; ?>
            <p class="description">Referral and Win-Back rewards are part of your loyalty program. You configure the benefits here; customer notifications and email campaigns stay connected through Grow Your Business. Rewards do not automatically authorize promotional emails.</p>
                <div class="hvacb-growth-grid">
                    <div class="hvacb-growth-card hvacb-growth-card--winback">
                        <div class="hvacb-growth-card-head">
                            <span class="hvacb-growth-card-icon" aria-hidden="true">↻</span>
                            <div class="hvacb-growth-card-title">
                                <?php
                                $invitation = \HVACB\Marketing\EngagementCoordinator::signal_readiness(
                                    'winback', \HVACB\Marketing\EngagementCoordinator::WINBACK_HOOK
                                );
                                $ready_to_invite = ! empty( $invitation['ready'] );
                                ?>
                                <h3>Win-Back <span class="hvacb-growth-status <?php echo $ready_to_invite ? 'is-active' : ''; ?>"><?php echo $ready_to_invite ? 'Active' : ( $s['winback_enabled'] ? 'Awaiting campaign' : ( $can_activate['winback'] ? 'Ready' : 'Needs setup' ) ); ?></span></h3>
                                <p class="description"><strong>Reward rules:</strong> <?php echo esc_html( $s['winback_enabled'] ? 'Enabled' : 'Paused' ); ?>
                                · <strong>Invitations:</strong> <?php echo esc_html( $ready_to_invite ? 'Ready to deliver' : 'Not activated' ); ?></p>
                                <p>Bring inactive customers back with timely offers.</p>
                            </div>
                        </div>
                        <form method="post" class="hvacb-growth-settings-form">
                            <?php wp_nonce_field( LoyaltyUnifiedPage::NONCE, 'unified_nonce' ); ?>
                            <input type="hidden" name="unified_action" value="growth_addons_save">
                            <input type="hidden" name="growth_scope" value="winback">
                        <p class="hvacb-growth-info">Invitations require a completed-and-paid visit, customer consent and eligibility checks.</p>

                        <p class="hvacb-growth-field"><label><span class="hvacb-growth-field-label">Inactive for</span><span class="hvacb-growth-input"><input type="number" name="winback_days" min="30" max="730" value="<?php echo esc_attr( (string) $s['winback_days'] ); ?>" class="small-text"><span class="hvacb-growth-unit">days</span></span></label></p>
                        <p class="hvacb-growth-field"><label><span class="hvacb-growth-field-label"><strong>What will the customer receive?</strong></span>
                            <select name="winback_kind" class="hvacb-winback-kind">
                                <option value="amount" <?php selected( $winback_kind, 'amount' ); ?>>Fixed amount off</option>
                                <option value="percentage" <?php selected( $winback_kind, 'percentage' ); ?>>Percentage off</option>
                                <option value="free" <?php selected( $winback_kind, 'free' ); ?>>Complimentary service</option>
                            </select></label></p>
                        <div data-hvacb-winback-kind="amount" <?php if ( 'amount' !== $winback_kind ) { echo 'hidden';} ?>>
                            <p class="hvacb-growth-field"><label><span class="hvacb-growth-field-label">Fixed discount (<?php echo esc_html( $symbol ); ?>)</span>
                                <input type="number" name="winback_amount" min="0.01" max="1000000" step="0.01"
                                value="<?php echo esc_attr( (string) ( $winback_reward['value'] ?? $raw['winback_amount'] ?? 200 ) ); ?>" class="small-text"></label></p>
                        </div>
                        <div data-hvacb-winback-kind="percentage" <?php if ( 'percentage' !== $winback_kind ) { echo 'hidden';} ?>>
                            <p class="hvacb-growth-field"><label>Percentage off
                                <input name="winback_percent" type="number" min="0.1" max="100" step="0.1" class="small-text" value="<?php echo esc_attr( (string) ( $winback_reward['percent'] ?? $raw['winback_percent'] ?? 10 ) ); ?>"> %
                            </label></p>
                            <p class="hvacb-growth-field"><label>Maximum discount (<?php echo esc_html( $symbol ); ?>)
                                <input name="winback_max_discount" type="number" min="0.01" max="1000000" step="0.01" class="small-text" value="<?php echo esc_attr( (string) ( $winback_reward['max_discount'] ?? $raw['winback_max_discount'] ?? 500 ) ); ?>">
                            </label></p>
                        </div>
                        <div data-hvacb-winback-kind="free" <?php if ( 'free' !== $winback_kind ) { echo 'hidden';} ?>>
                            <p class="hvacb-growth-field"><label>Complimentary one-time service
                                <select name="winback_free_variation">
                                    <option value="">Choose a service</option>
                                    <?php foreach ( $winback_services as $vid => $service ) : ?>
                                        <option value="<?php echo esc_attr( (string) $vid ); ?>" <?php selected( (int) ( $winback_reward['variation_id'] ?? $raw['winback_free_variation'] ?? 0 ), (int) $vid ); ?>><?php echo esc_html( $service['label'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label></p>
                            <p class="description">The customer must include this service in an eligible booking and select the voucher to receive it free.</p>
                        </div>
                        <p class="hvacb-growth-field"><label><span class="hvacb-growth-field-label">Voucher expiry</span><span class="hvacb-growth-input"><input type="number" name="winback_validity" min="1" max="3650"
                                value="<?php echo esc_attr( (string) ( $raw['winback_validity'] ?? 30 ) ); ?>" class="small-text"><span class="hvacb-growth-unit">days</span></span></label></p>
                        <details class="hvacb-winback-advanced" style="margin:14px 0">
                            <summary>Advanced — eligible services and repeat reward cooldown</summary>
                            <p class="description">Leave the included services empty to allow all eligible one-time services. Hold Ctrl/Cmd to select several.</p>
                            <p><label>Allow voucher use on these services<br>
                                <select name="winback_redeem_include[]" multiple size="4" style="width:100%;max-width:360px">
                                    <?php foreach ( $winback_services as $vid => $service ) : ?>
                                        <option value="<?php echo esc_attr( (string) $vid ); ?>" <?php selected( in_array( (int) $vid, $winback_included, true ) ); ?>><?php echo esc_html( $service['label'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label></p>
                            <p><label>Exclude these services from voucher use<br>
                                <select name="winback_redeem_exclude[]" multiple size="4" style="width:100%;max-width:360px">
                                    <?php foreach ( $winback_services as $vid => $service ) : ?>
                                        <option value="<?php echo esc_attr( (string) $vid ); ?>" <?php selected( in_array( (int) $vid, $winback_excluded, true ) ); ?>><?php echo esc_html( $service['label'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label></p>
                            <p><label>Wait before another Win-Back reward
                                <input type="number" name="winback_cooldown" min="30" max="3650" class="small-text"
                                value="<?php echo esc_attr( (string) $s['winback_cooldown'] ); ?>"> days
                            </label></p>
                        </details>
                        <p class="description">Win-Back eligibility checks use completed-and-paid service history, marketing consent, upcoming bookings and existing plans. Marketing handles messages after a verified reward is issued.</p>
                            <p class="hvacb-growth-save-row"><button class="button button-primary hvacb-growth-save" type="submit">Save Win-Back settings</button></p>
                            <div class="hvacb-growth-readiness">
                                <strong>Activation readiness</strong>
                                <?php foreach ( $checks['winback'] as $check ) : ?>
                                    <p class="<?php echo $check['ok'] ? 'is-ready' : 'is-pending'; ?>"><?php echo $check['ok'] ? '✓ ' : '○ '; echo esc_html( $check['title'] ); ?></p>
                                <?php endforeach; ?>
                                <p class="description">These checks concern the reward program. Promotional emails are prepared and approved under Grow Your Business.</p>
                            </div>
                        </form>
                        <?php
                        $marketing_connection = \HVACB\Marketing\MarketingPrograms::status( 'winback' );
                        $mail_allowed = \HVACB\Marketing\EngagementCoordinator::signal_readiness(
                            'winback', \HVACB\Marketing\EngagementCoordinator::WINBACK_HOOK
                        );
                        ?>
                        <div class="hvacb-growth-readiness">
                            <strong>Connected marketing</strong>
                            <p><?php echo esc_html( $mail_allowed['ready']
                                ? 'Your approved Win-Back workflow is connected.'
                                : ( $marketing_connection['requested']
                                    ? 'Win-Back campaign setup has been requested. Return rewards will only be issued once approved campaign delivery is active.'
                                    : 'Win-Back rewards are available. Marketing email is not authorized until Win-Back is requested under Grow Your Business.' ) ); ?></p>
                            <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=hvacb-marketing&tab=programs' ) ); ?>">Open Grow Your Business</a></p>
                        </div>
                        <form method="post" class="hvacb-growth-action-form">
                            <?php wp_nonce_field( LoyaltyUnifiedPage::NONCE, 'unified_nonce' ); ?>
                            <input type="hidden" name="unified_action" value="growth_booster_change">
                            <input type="hidden" name="growth_scope" value="winback">
                            <input type="hidden" name="growth_command" value="<?php echo $s['winback_enabled'] ? 'pause' : 'activate'; ?>">
                            <button type="submit" class="button hvacb-growth-activate <?php echo $s['winback_enabled'] ? '' : 'button-secondary'; ?>"
                                <?php disabled( ! $s['winback_enabled'] && ! $can_activate['winback'] ); ?>>
                                <?php echo $s['winback_enabled'] ? 'Pause Win-Back' : 'Activate Win-Back'; ?>
                            </button>
                            <?php if ( ! $s['winback_enabled'] && ! $can_activate['winback'] ) : ?>
                                <p class="description">Complete the requirements above, save settings, then activate. This control remains unavailable until ready.</p>
                            <?php endif; ?>
                        </form>
                    </div>
                    <div class="hvacb-growth-card hvacb-growth-card--referral">
                        <div class="hvacb-growth-card-head">
                            <span class="hvacb-growth-card-icon" aria-hidden="true">♧</span>
                            <div class="hvacb-growth-card-title">
                                <h3>Refer &amp; Reward <span class="hvacb-growth-status <?php echo $s['referral_enabled'] ? 'is-active' : ''; ?>"><?php echo $s['referral_enabled'] ? ( $can_activate['referral'] ? 'Active' : 'Needs attention' ) : ( $can_activate['referral'] ? 'Ready' : 'Needs setup' ); ?></span></h3>
                                <p class="description"><strong>Operation:</strong> <?php echo esc_html( $s['referral_enabled'] ? 'Active' : 'Paused' ); ?>
                                · <strong>Reward processing:</strong> <?php echo esc_html( $can_activate['referral'] ? 'Ready' : 'Integration setup may be required' ); ?>
</p>
                                <p>Acquire customers through trusted referrals.</p>
                            </div>
                        </div>
                        <form method="post" class="hvacb-growth-settings-form">
                            <?php wp_nonce_field( LoyaltyUnifiedPage::NONCE, 'unified_nonce' ); ?>
                            <input type="hidden" name="unified_action" value="growth_addons_save">
                            <input type="hidden" name="growth_scope" value="referral">
                        <p class="hvacb-growth-info">Verified customers share their personal referral code. Choose what each person receives independently.</p>
                        <p class="hvacb-growth-field"><label><span class="hvacb-growth-field-label">Minimum qualifying first booking (<?php echo esc_html( $symbol ); ?>)</span><span class="hvacb-growth-input">
                            <input type="number" name="referral_minimum" min="0.01" max="10000000" step="0.01"
                            value="<?php echo esc_attr( (string) ( $s['referral_min_minor'] / ( 10 ** Currency::decimals() ) ) ); ?>" class="small-text">
                        </span></label></p>
                        <?php self::render_referral_benefit( 'referrer', $s['referrer_benefit'], $winback_services, $symbol ); ?>
                        <?php self::render_referral_benefit( 'friend', $s['friend_benefit'], $winback_services, $symbol ); ?>
                        <p class="description">Attribution, order pricing, points and voucher redemption use the original benefits saved for each booking. Full refunds reverse unspent rewards; spent vouchers or ambiguous points require owner review.</p>
                        <p class="description">You can edit these terms while Refer &amp; Reward is active. Changes apply to new referrals only; previous captured bookings retain the exact original benefit snapshot.</p>
                            <p class="hvacb-growth-save-row"><button class="button button-primary hvacb-growth-save" type="submit">Save Refer &amp; Reward settings</button></p>
                            <div class="hvacb-growth-readiness">
                                <strong>Activation readiness</strong>
                                <?php foreach ( $checks['referral'] as $check ) : ?>
                                    <p class="<?php echo $check['ok'] ? 'is-ready' : 'is-pending'; ?>"><?php echo $check['ok'] ? '✓ ' : '○ '; echo esc_html( $check['title'] ); ?></p>
                                <?php endforeach; ?>
                                <p class="description">Referral awards require a verified first qualifying booking, completion, full payment and native refund protection.</p>
                            </div>
                        </form>
                        <form method="post" class="hvacb-growth-action-form">
                            <?php wp_nonce_field( LoyaltyUnifiedPage::NONCE, 'unified_nonce' ); ?>
                            <input type="hidden" name="unified_action" value="growth_booster_change">
                            <input type="hidden" name="growth_scope" value="referral">
                            <input type="hidden" name="growth_command" value="<?php echo $s['referral_enabled'] ? 'pause' : 'activate'; ?>">
                            <button type="submit" class="button hvacb-growth-activate <?php echo $s['referral_enabled'] ? '' : 'button-secondary'; ?>"
                                <?php disabled( ! $s['referral_enabled'] && ! $can_activate['referral'] ); ?>>
                                <?php echo $s['referral_enabled'] ? 'Pause Refer &amp; Reward' : 'Activate Refer &amp; Reward'; ?>
                            </button>
                            <?php if ( ! $s['referral_enabled'] && ! $can_activate['referral'] ) : ?>
                                <p class="description">Complete the requirements above, save settings, then activate. This control remains unavailable until ready.</p>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
                <p class="description">Fresh installations begin with Referral and Win-Back paused. Configure the benefits, review the prerequisites, then activate each program separately. Win-Back marketing approval remains in Grow Your Business.</p>
                <?php GrowthActivityPanel::render(); ?>
        </section>
        <?php
    }
}
