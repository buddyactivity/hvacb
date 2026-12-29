<?php
namespace HVACB\Admin;

use HVACB\Marketing\AudienceEngine;
use HVACB\Marketing\MarketingPrograms;
use HVACB\Marketing\MarketingSync;
use HVACB\Marketing\EngagementCoordinator;
use HVACB\Marketing\ActivationReadiness;
use HVACB\Marketing\MarketingActivation;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** One owner-first marketing screen and a deliberately simple intelligence view. */
final class ProgramsPage {
    private static function css(): void {
        echo '<style>
.hvmp{max-width:1140px;margin:4px 0 28px;color:#18253c}
.hvmp *{box-sizing:border-box}
.hvmp-hero{display:flex;justify-content:space-between;align-items:center;gap:22px;padding:26px 28px;border:1px solid #dbe5ef;border-radius:18px;background:linear-gradient(115deg,#f5f9ff,#fff 72%);margin-bottom:18px}
.hvmp-eyebrow{text-transform:uppercase;letter-spacing:.12em;font-weight:800;color:#557290;font-size:10px}
.hvmp h2{font-size:26px;line-height:1.18;margin:7px 0 9px;font-weight:750;color:#18253c}
.hvmp-hero p{max-width:670px;font-size:14px;line-height:1.65;color:#546478;margin:0}
.hvmp-hero-mark{width:64px;height:64px;flex:0 0 64px;background:#e8f2fd;border:1px solid #cadef6;border-radius:18px;display:grid;place-items:center;color:#275c91;font-size:29px;font-weight:800}
.hvmp-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:19px}
.hvmp-stat{background:white;border:1px solid #e2e8f0;border-radius:14px;padding:17px 20px}
.hvmp-stat strong{display:block;font-size:25px;color:#193657;letter-spacing:-.045em}.hvmp-stat span{color:#69788a;font-size:12px}
.hvmp-intro{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:19px 0 12px}.hvmp-intro h3{font-size:17px;margin:0;color:#21334d}.hvmp-intro p{margin:4px 0 0;color:#708095;font-size:12px}
.hvmp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:16px}
.hvmp-card{display:block;border:1px solid #dce4ed;background:#fff;border-radius:16px;padding:19px 20px;position:relative;cursor:pointer;transition:border-color .15s,box-shadow .15s}
.hvmp-card:hover{border-color:#9dbdda;box-shadow:0 4px 16px #213b5b0b}.hvmp-card.is-selected{border-color:#4c8abf;background:#fbfdff;box-shadow:0 0 0 2px #d9ecfb inset}
.hvmp-card-top{display:flex;align-items:flex-start;gap:13px}.hvmp-card-icon{width:41px;height:41px;border-radius:12px;background:#edf3f9;color:#376b94;flex:0 0 41px;display:grid;place-items:center}
.hvmp-card-icon .dashicons{font-size:19px;width:19px;height:19px}
.hvmp-card-copy{flex:1;min-width:0}.hvmp-card-title{font-size:15px;font-weight:750;color:#213149;line-height:1.35;display:block}
.hvmp-card-desc{display:block;color:#69788d;font-size:12px;line-height:1.6;margin-top:6px;max-width:370px}
.hvmp-card input{width:19px;height:19px;margin:2px 0 0;flex:0 0 19px;accent-color:#2777b6}
.hvmp-card-bottom{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:18px;padding-top:12px;border-top:1px solid #ecf0f5}
.hvmp-pill{font-size:11px;font-weight:700;border-radius:30px;padding:5px 9px;background:#f0f2f6;color:#64748b}
.hvmp-pill.active{background:#e5f6eb;color:#14763c}.hvmp-pill.ready{background:#e8f2ff;color:#2766a5}.hvmp-pill.requested{background:#fff5df;color:#875c0e}.hvmp-pill.pause_required{background:#ffedea;color:#9f3529}
.hvmp-subtle{color:#79889a;font-size:11px}
.hvmp-actions{padding:18px 20px;border:1px solid #dce5ee;background:#f7fafd;border-radius:14px;display:flex;gap:18px;align-items:center;justify-content:space-between}
.hvmp-actions p{font-size:12px;line-height:1.6;color:#62758a;margin:4px 0 0;max-width:660px}
.hvmp-actions .button-primary{border-radius:9px;min-height:41px;padding:0 20px;font-weight:700}
.hvmp-panel{background:#fff;border:1px solid #e1e7ef;border-radius:16px;padding:24px;margin:14px 0}
.hvmp-panel h3{font-size:17px;margin:0 0 10px}.hvmp-panel p{font-size:13px;line-height:1.6;color:#60718a}
.hvmp-inline{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
.hvmp-chip{font-size:12px;padding:7px 10px;border:1px solid #e1e7ef;border-radius:8px;background:#f8fafc}
.hvmp-split{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.hvmp-row{display:flex;align-items:baseline;justify-content:space-between;gap:14px;border-bottom:1px solid #eef2f5;padding:12px 0;font-size:13px}
.hvmp-row:last-child{border-bottom:0}.hvmp-row strong{color:#24364e}.hvmp-row span{color:#66778d;text-align:right}
.hvmp-activation{margin:22px 0 8px}
.hvmp-activation>header{display:flex;justify-content:space-between;align-items:end;gap:12px;margin:0 0 14px}
.hvmp-activation>header h3{font-size:19px;margin:0 0 5px;color:#18253c}
.hvmp-activation>header p{font-size:12px;margin:0;color:#68788c;line-height:1.5}
.hvmp-activation-card{background:#fff;border:1px solid #dce5ef;border-radius:16px;padding:20px 22px;margin:0 0 12px}
.hvmp-activation-top{display:flex;justify-content:space-between;align-items:start;gap:14px}
.hvmp-activation-top h4{font-size:16px;letter-spacing:-.01em;margin:0;color:#18253c}
.hvmp-activation-top p{font-size:12px;color:#69788d;margin:5px 0 0}
.hvmp-activation-state{font-size:11px;font-weight:700;background:#f2f6fa;border:1px solid #e0e8f0;color:#5a6b80;border-radius:100px;padding:6px 11px;white-space:nowrap}
.hvmp-activation-state.is-active{color:#14763c;background:#edf9ef;border-color:#d0ebda}
.hvmp-activation-state.is-ready{color:#1b639b;background:#edf7ff;border-color:#c8e6f9}
.hvmp-activation-state.is-paused{color:#57687d;background:#f1f4f8;border-color:#dbe2ea}
.hvmp-activation-state.is-needed{color:#956323;background:#fff8eb;border-color:#f4e0bf}
.hvmp-checklist{list-style:none;padding:0;margin:16px 0 10px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.hvmp-check{display:flex;align-items:start;gap:10px;border:1px solid #edf1f5;background:#fbfcfe;border-radius:10px;padding:11px 12px}
.hvmp-check.is-missing{background:#fffdfa;border-color:#f3e7d7}
.hvmp-checkmark{font-size:13px;font-weight:900;color:#167745;line-height:1.25;flex:0 0 15px}
.hvmp-check.is-missing .hvmp-checkmark{color:#a97928}
.hvmp-check strong{font-size:12px;color:#25374b;font-weight:650;display:block}
.hvmp-check small{font-size:11px;line-height:1.5;color:#738196;display:block;margin:4px 0 0}
.hvmp-check a{font-size:11px;font-weight:700;display:inline-block;margin-top:4px}
.hvmp-next-steps{margin-top:16px}.hvmp-next-steps>strong{font-size:12px;color:#2b4056}
.hvmp-next-steps .hvmp-checklist{margin-top:10px;margin-bottom:6px}
.hvmp-next-steps>.hvmp-muted{margin:4px 0 10px}
.hvmp-audit{margin-top:14px}.hvmp-audit summary{font-size:12px;font-weight:650;color:#476b8a;cursor:pointer}
.hvmp-audit .hvmp-checklist{margin-top:12px}
.hvmp-all-set{font-size:12px;color:#166343;background:#f0faf2;border:1px solid #d6eddf;padding:12px 14px;border-radius:10px;margin:14px 0 8px}
.hvmp-activation-actions{border-top:1px solid #edf1f5;margin-top:16px;padding-top:16px;display:flex;flex-wrap:wrap;align-items:center;gap:15px}
.hvmp-activation-actions .button{min-height:37px;border-radius:8px;padding:3px 14px}
.hvmp-approval{margin:0;width:100%}
.hvmp-approval fieldset{border:0;margin:0;padding:0}
.hvmp-approval legend{font-weight:700;font-size:13px;margin-bottom:10px}
.hvmp-approval label{display:flex;align-items:start;gap:8px;font-size:12px;color:#40536a;line-height:1.55;margin:7px 0}
.hvmp-approval label input{margin:2px 0 0;flex-shrink:0}
.hvmp-approval button{margin:12px 0 0}
.hvmp-muted{font-size:12px;color:#738196}
.hvmp-system-summary{border:1px solid #e1e7ef;border-radius:14px;background:#fff;padding:16px 20px;margin-top:19px}
.hvmp-system-summary summary{font-size:14px;font-weight:700;cursor:pointer;color:#26384f}
.hvmp-system-summary p{font-size:12px;color:#65768a;line-height:1.55}
.hvmp-card-bottom{flex-wrap:wrap}.hvmp-pill.needs_setup,.hvmp-pill.needs_review{background:#fff4e6;color:#8e5b20}
.hvmp-pill.ready_to_activate{background:#e8f3fe;color:#23618c}
@media(max-width:850px){.hvmp-checklist{grid-template-columns:1fr}.hvmp-activation-top{flex-direction:column}.hvmp-activation-card{padding:18px}}
@media(max-width:800px){.hvmp-grid,.hvmp-stats,.hvmp-split{grid-template-columns:1fr}.hvmp-hero{padding:20px}.hvmp-hero-mark{display:none}.hvmp-actions{align-items:stretch;flex-direction:column}}
</style>';
    }

    /** Outcomes first, only requested goals show detailed prerequisites and activation. */
    public static function programs(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) { return;
        }
        self::css();
        $defs = MarketingPrograms::definitions();
        $statuses = array();
        $readiness = array();
        $requested = 0;
        $active = 0;
        foreach ( $defs as $key => $definition ) {
            $statuses[ $key ] = MarketingPrograms::status( $key );
            $readiness[ $key ] = ActivationReadiness::marketing( $key );
            if ( $statuses[ $key ]['requested'] ) { $requested++;
            }
            if ( 'active' === $readiness[ $key ]['state'] ) { $active++;
            }
        }
        $icons = array(
            'repeat_bookings' => 'dashicons-calendar-alt', 'winback' => 'dashicons-update',
            'vip' => 'dashicons-heart', 'reviews' => 'dashicons-star-filled',
            'promotions' => 'dashicons-megaphone', 'referrals' => 'dashicons-groups',
            'welcome' => 'dashicons-smiley', 'first_thanks' => 'dashicons-heart',
            'second_nudge' => 'dashicons-calendar-alt', 'anniversary' => 'dashicons-awards',
        );
        $notices = array(
            'activated' => 'Campaign activated. Marketing is now responsible for delivery to eligible subscribed customers.',
            'paused' => 'Campaign paused. Waiting automation jobs were cancelled.',
            'pause_review' => 'Campaign paused, but some emails were already queued or processing. Review the sending queue immediately.',
            'approval_incomplete' => 'Review and confirm each final activation requirement.',
            'prerequisites_missing' => 'Activation blocked. Complete the checklist below first.',
            'workflow_activation_failed' => 'The email workflow could not be enabled. It remains unapproved.',
            'activation_recheck_failed' => 'The final safety check failed. The campaign was paused.',
            'workflow_not_draft' => 'The workflow must be saved as an email draft before activation.',
            'approval_not_saved' => 'Unable to save approval. No campaign was activated.',
            'not_allowed' => 'You are not authorised to activate this campaign.',
            'failed' => 'The action could not be completed. Review the checklist.',
        );
        ?>
        <div class="hvmp">
            <div class="hvmp-hero">
                <div>
                    <div class="hvmp-eyebrow">Growth &amp; marketing</div>
                    <h2>More customers. Better reasons to return.</h2>
                    <p>Choose what you want to achieve. HVACB checks your loyalty rules, services and Marketing setup before anything can be activated. No campaigns are created just by selecting a goal.</p>
                </div>
                <div class="hvmp-hero-mark" aria-hidden="true">↗</div>
            </div>
            <?php if ( isset( $_GET['saved_programs'] ) ) : ?>
                <div class="notice notice-success inline"><p>Choices saved. Selected goals are now ready for setup; nothing has been sent.</p></div>
            <?php endif;
            $message = sanitize_key( (string) ( $_GET['activation_notice'] ?? '' ) );
            if ( isset( $notices[ $message ] ) ) : ?>
                <div class="notice notice-<?php echo in_array( $message, array( 'activated','paused' ), true ) ? 'success' : 'warning'; ?> inline">
                    <p><?php echo esc_html( $notices[ $message ] ); ?></p>
                </div>
            <?php endif; ?>
            <div class="hvmp-stats" aria-label="Marketing overview">
                <div class="hvmp-stat"><strong><?php echo esc_html( (string) count( $defs ) ); ?></strong><span>Programs available</span></div>
                <div class="hvmp-stat"><strong><?php echo esc_html( (string) $requested ); ?></strong><span>Selected goals</span></div>
                <div class="hvmp-stat"><strong><?php echo esc_html( (string) $active ); ?></strong><span>Approved campaigns active</span></div>
            </div>
            <div class="hvmp-intro"><div>
                <h3>What would you like to achieve?</h3>
                <p>Choose one or more goals. You can complete the setup as the business grows.</p>
            </div></div>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="hvacb_marketing_programs_save">
                <?php wp_nonce_field( MarketingPrograms::NONCE ); ?>
                <div class="hvmp-grid">
                    <?php foreach ( $defs as $key => $def ) :
                        $st = $statuses[ $key ];
                        $r = $readiness[ $key ];
                        $chosen = (bool) $st['requested'];
                        $label = ! $chosen ? 'Not selected' : (
                            'active' === $r['state'] ? 'Active' : ( 'paused' === $r['state'] ? 'Paused' : ( $r['ready'] ? 'Ready to activate' : 'Needs setup' ) )
                        );
                        $tone = ! $chosen ? '' : ( 'active' === $r['state'] ? 'active' : ( 'paused' === $r['state'] ? 'paused' : ( $r['ready'] ? 'ready_to_activate' : 'needs_setup' ) ) );
                        ?>
                        <label class="hvmp-card<?php echo $chosen ? ' is-selected' : ''; ?>">
                            <span class="hvmp-card-top">
                                <span class="hvmp-card-icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr( $icons[ $key ] ?? 'dashicons-email-alt' ); ?>"></span></span>
                                <span class="hvmp-card-copy">
                                    <span class="hvmp-card-title"><?php echo esc_html( $def['name'] ); ?></span>
                                    <span class="hvmp-card-desc"><?php echo esc_html( $def['description'] ); ?></span>
                                </span>
                                <input type="checkbox" name="programs[]" value="<?php echo esc_attr( $key ); ?>"
                                    aria-label="<?php echo esc_attr( 'Select ' . $def['name'] ); ?>" <?php checked( $chosen ); ?>>
                            </span>
                            <span class="hvmp-card-bottom">
                                <span class="hvmp-pill <?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span>
                                <span class="hvmp-subtle"><?php echo $chosen ? esc_html( (string) ( count( $r['checks'] ) - count( $r['missing'] ) ) . ' of ' . count( $r['checks'] ) . ' ready' ) : 'Choose to set up'; ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="hvmp-actions">
                    <div><strong>Saving is not activation.</strong><p>We only prepare selected programs when asked. No email, segment or workflow is automatically created by this choice.</p></div>
                    <button class="button button-primary" type="submit">Save my marketing choices</button>
                </div>
            </form>
            <?php if ( $requested ) : ?>
                <section class="hvmp-activation" aria-label="Program setup and activation">
                    <header><div><h3>Setup &amp; activation</h3>
                        <p>What is configured, what still needs attention, and when a campaign can safely go live.</p>
                    </div></header>
                    <?php foreach ( $defs as $key => $def ) :
                        $st = $statuses[ $key ];
                        if ( ! $st['requested'] ) { continue;
                        }
                        $r = $readiness[ $key ];
                        $is_active = 'active' === $r['state'];
                        $is_ready = $r['ready'];
                        $is_paused = 'paused' === $r['state'];
                        $state_label = $is_active ? 'Active' : ( $is_paused ? 'Paused' : ( $is_ready ? 'Ready to activate' : 'Needs setup' ) );
                        $state_class = $is_active ? 'is-active' : ( $is_paused ? 'is-paused' : ( $is_ready ? 'is-ready' : 'is-needed' ) );
                        ?>
                        <article class="hvmp-activation-card" id="hvmp-setup-<?php echo esc_attr( $key ); ?>">
                            <div class="hvmp-activation-top">
                                <div><h4><?php echo esc_html( $def['name'] ); ?></h4>
                                    <p><?php echo esc_html( (string) ( count( $r['checks'] ) - count( $r['missing'] ) ) ); ?> of <?php echo esc_html( (string) count( $r['checks'] ) ); ?> prerequisites complete · No eligible customers are required to finish setup</p>
                                </div>
                                <span class="hvmp-activation-state <?php echo esc_attr( $state_class ); ?>"><?php echo esc_html( $state_label ); ?></span>
                            </div>
                            <?php $missing_steps = array_values( array_filter( $r['checks'],
                                static function ( array $step ) { return ! $step['ok']; } ) ); ?>
                            <?php if ( $missing_steps ) : ?>
                                <div class="hvmp-next-steps"><strong>Next steps</strong>
                                    <ul class="hvmp-checklist" aria-label="<?php echo esc_attr( 'Next steps for ' . $def['name'] ); ?>">
                                        <?php foreach ( array_slice( $missing_steps, 0, 3 ) as $check ) : ?>
                                            <li class="hvmp-check is-missing">
                                                <span class="hvmp-checkmark" aria-hidden="true">○</span>
                                                <span><strong><?php echo esc_html( $check['title'] ); ?></strong>
                                                    <small><?php echo esc_html( $check['help'] ); ?></small>
                                                    <?php if ( ! empty( $check['url'] ) ) : ?>
                                                        <a href="<?php echo esc_url( $check['url'] ); ?>">Open setup</a>
                                                    <?php endif; ?>
                                                </span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php if ( count( $missing_steps ) > 3 ) : ?>
                                        <p class="hvmp-muted"><?php echo esc_html( (string) ( count( $missing_steps ) - 3 ) ); ?> more items in the full checklist.</p>
                                    <?php endif; ?>
                                </div>
                            <?php else : ?>
                                <p class="hvmp-all-set">✓ All technical prerequisites are complete. Final email and sender review is required before activation.</p>
                            <?php endif; ?>
                            <details class="hvmp-audit">
                                <summary>View all <?php echo esc_html( (string) count( $r['checks'] ) ); ?> prerequisite checks</summary>
                                <ul class="hvmp-checklist" aria-label="<?php echo esc_attr( 'All prerequisites for ' . $def['name'] ); ?>">
                                    <?php foreach ( $r['checks'] as $check ) : ?>
                                        <li class="hvmp-check<?php echo empty( $check['ok'] ) ? ' is-missing' : ''; ?>">
                                            <span class="hvmp-checkmark" aria-hidden="true"><?php echo ! empty( $check['ok'] ) ? '✓' : '○'; ?></span>
                                            <span><strong><?php echo esc_html( $check['title'] ); ?></strong>
                                                <?php if ( empty( $check['ok'] ) ) : ?>
                                                    <small><?php echo esc_html( $check['help'] ); ?></small>
                                                <?php endif; ?>
                                            </span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                            <div class="hvmp-activation-actions">
                                <?php if ( $is_active ) : ?>
                                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                        <input type="hidden" name="action" value="hvacb_marketing_activation">
                                        <input type="hidden" name="program" value="<?php echo esc_attr( $key ); ?>">
                                        <input type="hidden" name="command" value="pause">
                                        <?php wp_nonce_field( MarketingActivation::NONCE ); ?>
                                        <button class="button" type="submit">Pause campaign</button>
                                    </form>
                                    <span class="hvmp-muted">Pausing marketing does not disable loyalty rewards.</span>
                                <?php elseif ( $is_ready ) : ?>
                                    <form method="post" class="hvmp-approval" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                        <input type="hidden" name="action" value="hvacb_marketing_activation">
                                        <input type="hidden" name="program" value="<?php echo esc_attr( $key ); ?>">
                                        <input type="hidden" name="command" value="activate">
                                        <?php wp_nonce_field( MarketingActivation::NONCE ); ?>
                                        <fieldset>
                                            <legend>Final review before activating</legend>
                                            <label><input type="checkbox" name="approval[approved_email]" value="1" required> I approved the email design, wording, service claims and any reward terms.</label>
                                            <label><input type="checkbox" name="approval[tested_rendering]" value="1" required> I reviewed an authorized test email and its mobile appearance.</label>
                                            <label><input type="checkbox" name="approval[verified_sender]" value="1" required> I verified the sender domain, unsubscribe and applicable marketing permissions.</label>
                                        </fieldset>
                                        <button class="button button-primary" type="submit"><?php echo $is_paused ? 'Review &amp; resume campaign' : 'Activate campaign'; ?></button>
                                        <p class="hvmp-muted">Only the linked workflow will be enabled. Campaign analytics remain in Marketing.</p>
                                    </form>
                                <?php else : ?>
                                    <span class="hvmp-muted">Activation becomes available after the incomplete steps are resolved.</span>
                                    <button class="button" disabled aria-disabled="true" type="button">Activate campaign</button>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </section>
            <?php endif;
            $eng = EngagementCoordinator::report();
            $gr = ActivationReadiness::growth( 'referral' );
            $gw = ActivationReadiness::growth( 'winback' );
            ?>
            <details class="hvmp-system-summary">
                <summary>Connected loyalty, rewards &amp; communication systems</summary>
                <p>Your loyalty engine controls benefits, while approved email workflows handle marketing. Reward activity stays in your existing account notification system.</p>
                <div class="hvmp-row"><strong>Loyalty rewards</strong><span><?php echo ! empty( $eng['loyalty_enabled'] ) ? 'Enabled' : 'Not enabled'; ?></span></div>
                <div class="hvmp-row"><strong>Referral rewards</strong><span><?php echo ! empty( $eng['native_referral_rewards_enabled'] ) ? ( $gr['ready'] ? 'Enabled' : 'Needs attention' ) : ( $gr['ready'] ? 'Ready to activate in Loyalty' : 'Needs setup in Loyalty' ); ?></span></div>
                <div class="hvmp-row"><strong>Win-Back rewards</strong><span><?php echo ! empty( $eng['native_winback_rewards_enabled'] ) ? ( $gw['ready'] ? 'Configured' : 'Needs attention' ) : ( $gw['ready'] ? 'Ready to activate in Loyalty' : 'Needs setup in Loyalty' ); ?></span></div>
                <div class="hvmp-row"><strong>Marketing contact sync</strong><span><?php echo ! empty( $eng['mailerpress_contact_sync_enabled'] ) ? 'Connected' : 'Needs setup'; ?></span></div>
                <p>For campaign design and reporting, use Marketing. No extra reward or marketing settings are created by selecting a goal.</p>
            </details>
        </div>
        <?php
    }

    /** Simplified customer intelligence, while preserving full custom audience tools. */
    public static function intelligence(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) { return;
        }
        self::css();
        $cfg = AudienceEngine::config();
        $totals = AudienceEngine::totals();
        $guidance = \HVACB\Marketing\AudienceRecommendations::report();
        $cycles = count( array_filter( (array) $cfg['cycles'] ) );
        echo '<div class="hvmp"><div class="hvmp-hero"><div><div class="hvmp-eyebrow">Customer intelligence</div><h2>Know your customers better.</h2>';
        echo '<p>Your customer groups are derived from real bookings, completed visits, services and loyalty information. You do not need to create saved audiences before requesting a marketing program.</p></div><div class="hvmp-hero-mark" aria-hidden="true">◎</div></div>';
        echo '<div class="hvmp-stats"><div class="hvmp-stat"><strong>18</strong><span>Available audience definitions</span></div>';
        echo '<div class="hvmp-stat"><strong>' . esc_html( number_format_i18n( (int) $totals['subscribed'] ) ) . '</strong><span>Subscribed marketing contacts</span></div>';
        echo '<div class="hvmp-stat"><strong>' . esc_html( (string) $cycles ) . '</strong><span>Services with return timing configured</span></div></div>';
        echo '<div class="hvmp-split"><div class="hvmp-panel"><h3>Customer lifecycle</h3>';
        foreach ( array(
            'Recently served' => $cfg['recent_days'] . ' days',
            'Inactive customers' => $cfg['lapsed_days'] . ' days since last completed paid visit',
            'Long-absent customers' => $cfg['dormant_days'] . ' days since last completed paid visit',
            'Frequent customers' => $cfg['frequent_bookings'] . '+ qualifying bookings',
        ) as $label => $value ) {
            echo '<div class="hvmp-row"><strong>' . esc_html( $label ) . '</strong><span>' . esc_html( $value ) . '</span></div>';
        }
        echo '</div><div class="hvmp-panel"><h3>Customer value</h3>';
        $currency = (string) BusinessContext::get()->getCurrency();
        foreach ( array( 'High-value customer' => $cfg['high_spend'], 'VIP customer' => $cfg['vip_spend'] ) as $label => $value ) {
            echo '<div class="hvmp-row"><strong>' . esc_html( $label ) . '</strong><span>' . esc_html( $currency . ' ' . number_format_i18n( (float) $value, 0 ) ) . ' received spend</span></div>';
        }
        if ( $guidance['vip_spend'] && $guidance['high_value_spend'] ) {
            echo '<p>Observed customer lifetime spending suggests high value near <strong>' .
                esc_html( $currency . ' ' . number_format_i18n( $guidance['high_value_spend']['value'], 0 ) ) .
                '</strong> and VIP near <strong>' . esc_html( $currency . ' ' .
                number_format_i18n( $guidance['vip_spend']['value'], 0 ) ) .
                '</strong>, based on the top spending bands. These are suggestions only; refunds and standalone purchases are not yet fully reconciled.</p>';
        } else {
            echo '<p>We will suggest data-based VIP thresholds after enough customer history is available. Your current definitions remain unchanged.</p>';
        }
        echo '</div></div>';
        echo '<div class="hvmp-panel"><h3>Suggested return timing</h3>';
        $return = $guidance['revisit_days'];
        $source = 'observed_service_repeat_intervals' === $return['source'] ? 'Based on observed repeat visits' : 'Starting guideline for your industry';
        echo '<div class="hvmp-row"><strong>' . esc_html( $source ) . '</strong><span>' . esc_html( (string) $return['value'] ) . ' days</span></div>';
        echo '<p>A general starting point is not a promise that every service repeats at the same interval. Configure individual service cycles for repeat-booking campaigns.</p>';
        $suggestions = (array) ( $guidance['service_repeat_cycles'] ?? array() );
        if ( $suggestions ) {
            $products = AudienceEngine::products();
            foreach ( $suggestions as $pid => $suggestion ) {
                echo '<div class="hvmp-row"><strong>' . esc_html( $products[ (int) $pid ] ?? 'Product #' . $pid ) .
                    '</strong><span>' . esc_html( (string) $suggestion['days'] ) . ' days (observed)</span></div>';
            }
            echo '<p>Observed timings are suggestions only; no settings change automatically.</p>';
        }
        echo '</div>';
        echo '<div class="hvmp-panel"><h3>Customer groups available for marketing</h3>';
        echo '<p>HVACB knows how to identify each group; a saved audience is only created later when it is needed for a campaign.</p><div class="hvmp-inline">';
        foreach ( AudienceEngine::presets( $cfg ) as $def ) { echo '<span class="hvmp-chip">' . esc_html( $def['title'] ) . '</span>';
        }
        echo '</div><p style="margin-top:20px"><a class="button" href="' . esc_url( add_query_arg( array( 'page' => MarketingPage::PAGE, 'tab' => 'advanced' ), admin_url( 'admin.php' ) ) ) . '">Customize definitions and service intervals</a></p></div></div>';
    }
}
