<?php
namespace HVACB\Admin;

use HVACB\Growth\RewardsService;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's reward catalogue and visit milestones.
 *
 * - Rewards are a fixed amount off, or a free service picked from the FluentCart catalogue by name (no raw IDs).
 * - Every reward keeps a permanent id; renaming one never changes it. A reward is archived (switched off), not deleted,
 *   so rewards already issued keep their meaning.
 * - Points cost is never typed: it is worked out from the reward's value and the one point value, so the catalogue and
 *   checkout redemption always agree.
 * - A reward a milestone gives cannot be archived or left without a valid service.
 */
final class RewardCatalogueEditor {
    const NONCE = 'hvacb_catalogue';

    public static function boot() {
        static $done = false;
        if ( $done ) { return;
        }
        $done = true;
        add_action( 'admin_init', array( __CLASS__, 'handle' ) );
    }

    private static function allowed() { return current_user_can( 'hvacb_manage_rewards' ) || current_user_can( 'manage_options' ); }

    /**
     * One-time services a reward can give, by name.
     *
     * @return array<int,array{label:string,price:int}> variation id => label and stored price
     */
    public static function services(): array {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT v.id, v.variation_title, v.item_price, p.post_title FROM {$wpdb->prefix}fct_product_variations v INNER JOIN {$wpdb->posts} p ON p.ID = v.post_id WHERE v.payment_type = 'onetime' AND p.post_status = 'publish' ORDER BY p.post_title ASC, v.id ASC LIMIT 400", ARRAY_A ) ?: array();
        $out = array();
        foreach ( $rows as $r ) {
            $name = trim( wp_strip_all_tags( (string) $r['post_title'] ) );
            $var  = trim( wp_strip_all_tags( (string) $r['variation_title'] ) );
            if ( '' !== $var && 0 !== strcasecmp( $var, $name ) ) { $name .= ' - ' . $var;
            }
            $out[ (int) $r['id'] ] = array( 'label' => $name . ' (' . Currency::show( (int) $r['item_price'] ) . ')', 'price' => (int) $r['item_price'] );
        }
        return $out;
    }

    /**
     * Validate and store the catalogue and milestones. Returns the saved configuration, or a WP_Error naming the first problem.
     * Nothing is saved when there is a problem.
     *
     * @param array $in rewards[], milestones[] (already unslashed)
     * @return array|\WP_Error
     */
    public static function save( array $in ) {
        $cfg       = RewardsService::configuration();
        $per_point = max( 1, (int) round( (float) $cfg['redeem_point_value'] * 100 ) );
        $services  = self::services();
        $rewards   = array();

        foreach ( (array) ( $in['rewards'] ?? array() ) as $row ) {
            if ( ! is_array( $row ) ) { continue;
            }
            $label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
            if ( '' === $label ) { continue; // a blank row is ignored
            }
            $type = in_array( (string) ( $row['type'] ?? '' ), array( 'fixed_discount','percentage_discount','free_addon' ), true ) ? $row['type'] : 'fixed_discount';
            $id     = sanitize_key( (string) ( $row['id'] ?? '' ) );
            if ( '' === $id ) { $id = 'rw_' . bin2hex( random_bytes( 4 ) );
            }
            $active = ! empty( $row['active'] );
            $previous = array();
            foreach ( (array) $cfg['rewards'] as $old ) {
                if ( (string) $old['id'] === $id ) { $previous = $old; break; }
            }
            $item = array(
                'id' => $id, 'type' => $type, 'label' => $label,
                'description' => sanitize_text_field( (string) ( $row['description'] ?? '' ) ),
                'active' => $active, 'valid_days' => min( 3650, absint( $row['valid_days'] ?? 0 ) ),
                'eligible_variations' => \HVACB\Loyalty\RewardEligibility::ids( $previous['eligible_variations'] ?? array() ),
                'excluded_variations' => \HVACB\Loyalty\RewardEligibility::ids( $previous['excluded_variations'] ?? array() ),
            );
            if ( 'fixed_discount' === $type ) {
                $value = max( 0, round( (float) ( $row['value'] ?? 0 ), 2 ) );
                if ( $active && $value <= 0 ) {
                    return new \WP_Error( 'reward_value', sprintf( '"%s" needs a discount amount above zero before it can be offered.', $label ) );
                }
                $item['value'] = $value;
                $item['cost']  = max( 1, (int) ceil( ( $value * 100 ) / $per_point - 1e-9 ) );
            } elseif ( 'percentage_discount' === $type ) {
                $rate = max( 0, min( 100, (float) ( $row['percent'] ?? 0 ) ) );
                $cap = max( 0, (float) ( $row['max_discount'] ?? 0 ) );
                if ( $active && ( $rate <= 0 || $cap <= 0 ) ) {
                    return new \WP_Error( 'reward_percentage', 'An active percentage-off reward needs a percentage and a positive maximum money discount.' );
                }
                $item['percent'] = $rate;
                $item['max_discount'] = $cap;
                $item['cost'] = max( 1, (int) ceil( ( max( 1, $cap ) * 100 ) / $per_point ) );
            } else {
                $vid = absint( $row['variation_id'] ?? 0 );
                if ( $active && ! isset( $services[ $vid ] ) ) {
                    return new \WP_Error( 'reward_service', sprintf( '"%s" needs a service chosen from the list before it can be offered.', $label ) );
                }
                $item['variation_id'] = $vid;
                $item['cost']         = max( 1, (int) ceil( ( $services[ $vid ]['price'] ?? 0 ) / $per_point - 1e-9 ) );
            }
            $rewards[] = $item;
        }

        $active_ids = array();
        foreach ( $rewards as $r ) {
            if ( $r['active'] ) { $active_ids[ $r['id'] ] = true;
            }
        }
        $milestones = array();
        foreach ( (array) ( $in['milestones'] ?? array() ) as $m ) {
            if ( ! is_array( $m ) ) { continue;
            }
            $visit = absint( $m['visit'] ?? 0 );
            if ( $visit < 1 ) { continue;
            }
            $type   = 'reward' === ( $m['type'] ?? '' ) ? 'reward' : 'points';
            $reward = sanitize_key( (string) ( $m['reward'] ?? '' ) );
            if ( 'reward' === $type && ! isset( $active_ids[ $reward ] ) ) {
                return new \WP_Error( 'milestone_reward', 'A milestone gives a reward that is switched off or missing. Choose a reward that is offered, or switch the reward back on.' );
            }
            $milestones[] = array( 'visit' => $visit, 'every' => absint( $m['every'] ?? 0 ), 'type' => $type, 'points' => absint( $m['points'] ?? 0 ), 'reward' => 'reward' === $type ? $reward : '', 'label' => sanitize_text_field( (string) ( $m['label'] ?? '' ) ) );
        }

        return RewardsService::save_configuration( array(
            'enabled' => $cfg['enabled'], 'template' => $cfg['template'],
            'balance_redeem_enabled' => $cfg['balance_redeem_enabled'], 'redeem_require_otp' => $cfg['redeem_require_otp'],
            'redemption_approval' => $cfg['redemption_approval'], 'redemption_mode' => $cfg['redemption_mode'],
            'rewards' => $rewards, 'milestones' => $milestones,
        ) );
    }

    public static function handle() {
        self::handle_rules();
        ScratchEditor::handle();
        if ( empty( $_POST['hvacb_catalogue_nonce'] ) || ! self::allowed() ) { return;
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hvacb_catalogue_nonce'] ) ), self::NONCE ) ) { return;
        }
        $result = self::save( wp_unslash( $_POST ) );
        $args   = array( 'page' => RewardsHubPage::PAGE, 'tab' => 'settings' );
        if ( is_wp_error( $result ) ) {
            $args['cat']    = 'error';
            $args['catmsg'] = rawurlencode( $result->get_error_message() );
        } else {
            $args['cat'] = 'saved';
        }
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function handle_rules() {
        if ( empty( $_POST['hvacb_rules_nonce'] ) || ! self::allowed() ) { return;
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hvacb_rules_nonce'] ) ), 'hvacb_earn_rules' ) ) { return;
        }
        $in  = wp_unslash( $_POST );
        $cfg = RewardsService::configuration();
        RewardsService::save_configuration( array(
            'enabled' => $cfg['enabled'], 'template' => $cfg['template'],
            'balance_redeem_enabled' => $cfg['balance_redeem_enabled'], 'redeem_require_otp' => $cfg['redeem_require_otp'],
            'redemption_approval' => $cfg['redemption_approval'], 'redemption_mode' => $cfg['redemption_mode'],
            'earn_trigger' => sanitize_key( (string) ( $in['earn_trigger'] ?? '' ) ),
            'plan_purchase_points' => ! empty( $in['plan_purchase_points'] ),
            'points_expiry_days' => absint( $in['points_expiry_days'] ?? 0 ),
            'expiry_warning_days' => absint( $in['expiry_warning_days'] ?? 0 ),
        ) );
        wp_safe_redirect( add_query_arg( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'settings', 'rules' => 'saved' ), admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function render_rules( array $cfg ) {
        $saved = isset( $_GET['rules'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['rules'] ) );
        ?>
        <h2 class="hvacb-h2">When points are earned</h2>
        <?php if ( $saved ) : ?><div class="notice notice-success is-dismissible"><p>Earning rules saved.</p></div><?php endif; ?>
        <form method="post" class="hvacb-narrow">
            <?php wp_nonce_field( 'hvacb_earn_rules', 'hvacb_rules_nonce' ); ?>
            <p><label for="hvacb-earn-trigger"><strong>Points for a visit are given</strong></label><br>
            <select id="hvacb-earn-trigger" name="earn_trigger">
                <option value="completed_and_paid" <?php selected( $cfg['earn_trigger'], 'completed_and_paid' ); ?>>When the service is marked completed and the booking is paid (recommended)</option>
                <option value="paid" <?php selected( $cfg['earn_trigger'], 'paid' ); ?>>As soon as the booking is paid</option>
            </select></p>
            <p class="description">With the recommended choice, no points are given for work that was paid for but never done. Mark each booking completed to release its points. Visit milestones count the same way.</p>
            <p><input type="hidden" name="plan_purchase_points" value="0"><label><input type="checkbox" name="plan_purchase_points" value="1" <?php checked( ! empty( $cfg['plan_purchase_points'] ) ); ?>> Also give points when a customer buys a plan or pack</label></p>
            <p class="description">Off by default. Using a plan or pack earns no points either way, because nothing is paid at that visit.</p>
            <p><label for="hvacb-expiry"><strong>Points expire after</strong></label>
            <input type="number" id="hvacb-expiry" name="points_expiry_days" min="0" max="3650" class="small-text" value="<?php echo esc_attr( (string) (int) $cfg['points_expiry_days'] ); ?>"> days without earning or spending any points (0 = never)</p>
            <p class="description">When a customer is inactive for this long, the points they still hold expire. Earning or spending any points starts the clock again. Choose a period longer than your customers' usual gap between visits.</p>
            <p><label for="hvacb-warn"><strong>Warn customers by email</strong></label>
            <input type="number" id="hvacb-warn" name="expiry_warning_days" min="0" max="90" class="small-text" value="<?php echo esc_attr( (string) (int) $cfg['expiry_warning_days'] ); ?>"> days before points or a voucher expire (0 = no warning)</p>
            <p class="description">One email per expiry, sent once a day. Points warnings only apply when points expiry is on.</p>
            <p><button type="submit" class="button button-primary">Save earning rules</button></p>
        </form>
        <?php
    }

    private static function reward_row( $i, array $r, array $services, $show_cost ) {
        $n    = 'rewards[' . esc_attr( (string) $i ) . ']';
        $type = in_array( (string) ( $r['type'] ?? '' ), array( 'free_addon','percentage_discount' ), true ) ? $r['type'] : 'fixed_discount';
        $step = 0 === Currency::display_decimals() ? '1' : '0.01';
        ?>
        <tr class="hvacb-reward-row">
            <td>
                <input type="hidden" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[id]" value="<?php echo esc_attr( (string) ( $r['id'] ?? '' ) ); ?>">
                <input type="text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[label]" value="<?php echo esc_attr( (string) ( $r['label'] ?? '' ) ); ?>" class="regular-text" placeholder="What customers see, e.g. Free basic inspection">
                <br><input type="text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[description]" value="<?php echo esc_attr( (string) ( $r['description'] ?? '' ) ); ?>" class="regular-text" placeholder="Short description (optional)">
            </td>
            <td>
                <select class="hvacb-reward-type" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[type]">
                    <option value="fixed_discount" <?php selected( $type, 'fixed_discount' ); ?>>Amount off a booking</option>
                    <option value="percentage_discount" <?php selected( $type, 'percentage_discount' ); ?>>Percentage off</option>
                    <option value="free_addon" <?php selected( $type, 'free_addon' ); ?>>Free service</option>
                </select>
            </td>
            <td>
                <span class="hvacb-reward-value"><?php echo esc_html( Currency::symbol() ); ?><input type="number" min="0" step="<?php echo esc_attr( $step ); ?>" class="small-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[value]" value="<?php echo esc_attr( (string) ( $r['value'] ?? '' ) ); ?>"></span>
                <span class="hvacb-reward-percentage">Percent <input type="number" min="0" max="100" step="0.1" class="small-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[percent]" value="<?php echo esc_attr( (string) ( $r['percent'] ?? '' ) ); ?>">
                Max <?php echo esc_html( Currency::symbol() ); ?> <input type="number" min="0" step="<?php echo esc_attr( $step ); ?>" class="small-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[max_discount]" value="<?php echo esc_attr( (string) ( $r['max_discount'] ?? '' ) ); ?>"></span>
                <span class="hvacb-reward-service">
                    <select name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[variation_id]">
                        <option value="0">Choose a service</option>
                        <?php foreach ( $services as $vid => $s ) : ?>
                            <option value="<?php echo esc_attr( (string) $vid ); ?>" <?php selected( (int) ( $r['variation_id'] ?? 0 ), (int) $vid ); ?>><?php echo esc_html( $s['label'] ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </span>
            </td>
            <?php if ( $show_cost ) : ?>
            <td><?php echo isset( $r['cost'] ) ? esc_html( number_format_i18n( (int) $r['cost'] ) . ' ' . strtolower( RewardsService::point_label( (int) $r['cost'] ) ) ) : '&mdash;'; ?></td>
            <?php endif; ?>
            <td><input type="number" min="0" max="3650" class="small-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[valid_days]" value="<?php echo esc_attr( (string) (int) ( $r['valid_days'] ?? 0 ) ); ?>"> <span class="description">days (0 = no expiry)</span></td>
            <td><label><input type="checkbox" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[active]" value="1" <?php checked( ! isset( $r['active'] ) || ! empty( $r['active'] ) ); ?>> Offered</label></td>
        </tr>
        <?php
    }

    private static function milestone_row( $i, array $m, array $rewards ) {
        $n    = 'milestones[' . esc_attr( (string) $i ) . ']';
        $type = ( $m['type'] ?? 'points' ) === 'reward' ? 'reward' : 'points';
        ?>
        <tr>
            <td><input type="number" min="1" max="1000" class="small-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[visit]" value="<?php echo esc_attr( (string) ( $m['visit'] ?? '' ) ); ?>"></td>
            <td><input type="number" min="0" max="1000" class="small-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[every]" value="<?php echo esc_attr( (string) ( $m['every'] ?? 0 ) ); ?>"> <span class="description">0 = once</span></td>
            <td>
                <select name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[type]">
                    <option value="points" <?php selected( $type, 'points' ); ?>>Bonus points</option>
                    <option value="reward" <?php selected( $type, 'reward' ); ?>>A reward</option>
                </select>
            </td>
            <td>
                <input type="number" min="0" class="small-text" placeholder="Points" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[points]" value="<?php echo esc_attr( (string) ( $m['points'] ?? '' ) ); ?>">
                <select name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[reward]">
                    <option value="">Choose a reward</option>
                    <?php foreach ( $rewards as $r ) : if ( empty( $r['active'] ) ) { continue;} ?>
                        <option value="<?php echo esc_attr( $r['id'] ); ?>" <?php selected( (string) ( $m['reward'] ?? '' ), $r['id'] ); ?>><?php echo esc_html( $r['label'] ); ?></option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td><input type="text" class="regular-text" name="<?php echo $n; // phpcs:ignore WordPress.Security.EscapeOutput ?>[label]" value="<?php echo esc_attr( (string) ( $m['label'] ?? '' ) ); ?>"></td>
            <td><button type="button" class="button-link-delete hvacb-remove-row">Remove</button></td>
        </tr>
        <?php
    }

    public static function render() {
        if ( ! self::allowed() ) { return;
        }
        $cfg       = RewardsService::configuration();
        $services  = self::services();
        $show_cost = ! empty( $cfg['balance_redeem_enabled'] );
        $state     = isset( $_GET['cat'] ) ? sanitize_key( wp_unslash( $_GET['cat'] ) ) : '';
        $msg       = isset( $_GET['catmsg'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['catmsg'] ) ) ) : '';
        if ( ! Currency::loyalty_supported() ) { return;
        }
        ?>
        <?php self::render_rules( $cfg ); ?>
        <?php ScratchEditor::render(); ?>
        <h2 class="hvacb-h2">Rewards and milestones</h2>
        <?php if ( 'saved' === $state ) : ?><div class="notice notice-success is-dismissible"><p>Rewards and milestones saved.</p></div><?php endif; ?>
        <?php if ( 'error' === $state && '' !== $msg ) : ?><div class="notice notice-error"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
        <p class="description hvacb-narrow">Names and descriptions are what customers see. You can rename a reward at any time; rewards already issued keep working. A reward is switched off, not deleted, so nothing already earned is lost.<?php echo $show_cost ? ' Points cost is worked out for you from the reward\'s value and your point value.' : ''; ?></p>
        <form method="post">
            <?php wp_nonce_field( self::NONCE, 'hvacb_catalogue_nonce' ); ?>
            <table class="widefat striped hvacb-wide" id="hvacb-rewards-table">
                <thead><tr><th>Reward</th><th>Type</th><th>Value / service</th><?php if ( $show_cost ) { echo '<th>Costs</th>';} ?><th>Voucher valid for</th><th></th></tr></thead>
                <tbody>
                <?php foreach ( array_values( $cfg['rewards'] ) as $i => $r ) { self::reward_row( $i, $r, $services, $show_cost ); } ?>
                </tbody>
            </table>
            <p><button type="button" class="button" id="hvacb-add-reward">Add a reward</button></p>
            <template id="hvacb-reward-template"><?php self::reward_row( '__i__', array( 'active' => true ), $services, $show_cost ); ?></template>

            <h3 class="hvacb-h2">Visit milestones</h3>
            <p class="description hvacb-narrow">Choose which visits earn something. "Repeat every" brings a milestone back, for example every 5 visits after the 5th. Only completed, paid visits count.</p>
            <table class="widefat striped hvacb-wide" id="hvacb-milestones">
                <thead><tr><th>Visit</th><th>Repeat every</th><th>Gives</th><th>Points / reward</th><th>Label</th><th></th></tr></thead>
                <tbody>
                <?php foreach ( array_values( (array) $cfg['milestones'] ) as $i => $m ) { self::milestone_row( $i, $m, $cfg['rewards'] ); } ?>
                </tbody>
            </table>
            <p><button type="button" class="button" id="hvacb-add-milestone">Add a milestone</button></p>
            <template id="hvacb-milestone-template"><?php self::milestone_row( '__i__', array(), $cfg['rewards'] ); ?></template>

            <p><button type="submit" class="button button-primary">Save rewards and milestones</button></p>
        </form>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            function sync(row) {
                var t = row.querySelector('.hvacb-reward-type');
                if (!t) return;
                var free = t.value === 'free_addon';
                var percent = t.value === 'percentage_discount';
                row.querySelector('.hvacb-reward-value').style.display = (free || percent) ? 'none' : '';
                row.querySelector('.hvacb-reward-service').style.display = free ? '' : 'none';
                row.querySelector('.hvacb-reward-percentage').style.display = percent ? '' : 'none';
            }
            function wire(tableId, tplId, btnId, rows) {
                var body = document.querySelector('#' + tableId + ' tbody'), tpl = document.getElementById(tplId), add = document.getElementById(btnId);
                if (!body || !tpl || !add) return;
                var next = body.children.length + 100;
                add.addEventListener('click', function () { body.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__i__/g, String(next++))); if (rows) body.querySelectorAll('.hvacb-reward-row').forEach(sync); });
                body.addEventListener('click', function (e) { if (e.target.classList.contains('hvacb-remove-row')) e.target.closest('tr').remove(); });
                body.addEventListener('change', function (e) { if (rows && e.target.classList.contains('hvacb-reward-type')) sync(e.target.closest('tr')); });
            }
            document.querySelectorAll('.hvacb-reward-row').forEach(sync);
            wire('hvacb-rewards-table', 'hvacb-reward-template', 'hvacb-add-reward', true);
            wire('hvacb-milestones', 'hvacb-milestone-template', 'hvacb-add-milestone', false);
        });
        </script>
        <?php
    }
}
