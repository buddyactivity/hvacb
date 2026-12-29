<?php
/**
 * The "Customer emails" tab of Customer engagement, laid out like the approved prototype:
 * a grouped list of emails on the left, and on the right the one you picked, with a
 * preview, which version customers get, and what you can do with it.
 *
 * It only shows what exists. Every fact comes from the email catalogue and the design
 * engine; nothing here is invented. The one write is the test send, which goes to the
 * signed-in administrator's own address and never to a customer.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Notifications\EmailCatalogueEditor;
use HVACB\Notifications\EmailDefinitionDiscovery;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Notifications\EmailRevisionPolicy;
use HVACB\Notifications\EmailTestSend;

defined( 'ABSPATH' ) || exit;

final class CustomerEmailsView {

    const PAGE = 'hvacb-marketing';

    public static function register(): void {
        add_action( 'admin_post_hvacb_ce_test', array( __CLASS__, 'handle_test' ) );
        add_action( 'admin_post_hvacb_ce_toggle', array( __CLASS__, 'handle_toggle' ) );
        add_action( 'admin_post_hvacb_ce_renewal', array( __CLASS__, 'handle_renewal' ) );
    }

    /** What an owner must never lose from a design, for the emails where that is true. */
    private static function must_keep( string $key ): array {
        $map = array(
            'booking.completed'       => array( __( 'The Happy / Not happy buttons. HVACB adds them after any design.', 'hvacb' ) ),
            'booking.points_earned'   => array( __( 'The points earned and the new balance.', 'hvacb' ) ),
            'plan.visit_due'          => array( __( 'The due date, the book-by date and the visits left.', 'hvacb' ) ),
            'plan.visit_overdue'      => array( __( 'The due date, the book-by date and the visits left.', 'hvacb' ) ),
            'plan.visit_offer'        => array( __( 'The held time slots and how long they are held.', 'hvacb' ) ),
            'booking.invoice'         => array( __( 'All official invoice lines. They stay underneath.', 'hvacb' ) ),
            'booking.payment_received' => array( __( 'All official payment lines. They stay underneath.', 'hvacb' ) ),
            'booking.payment_due'     => array( __( 'All official payment lines. They stay underneath.', 'hvacb' ) ),
            'booking.payment_failed'  => array( __( 'All official payment lines. They stay underneath.', 'hvacb' ) ),
            'booking.refunded'        => array( __( 'All official refund lines. They stay underneath.', 'hvacb' ) ),
        );
        return $map[ $key ] ?? array();
    }

    private static function url( array $args ): string {
        return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => 'transactional' ), $args ), admin_url( 'admin.php' ) );
    }

    private static function preview_url( string $key ): string {
        return wp_nonce_url(
            add_query_arg( array( 'action' => 'hvacb_email_studio_preview', 'template' => $key ), admin_url( 'admin-post.php' ) ),
            'hvacb_email_studio_preview:' . $key
        );
    }

    /** Plain words for one email's state. Returns array( label, tone ) where tone is ok, warn, off or simple. */
    private static function chip( array $entry, array $found, bool $waiting ): array {
        if ( $waiting ) {
            return array( __( 'Waiting', 'hvacb' ), 'warn' );
        }
        if ( empty( $entry['available'] ) ) {
            return array( __( 'Needs a feature on', 'hvacb' ), 'off' );
        }
        if ( ! empty( $entry['required'] ) ) {
            return array( __( 'Always on', 'hvacb' ), 'ok' );
        }
        if ( ! empty( $entry['enabled'] ) ) {
            return array( __( 'On', 'hvacb' ), 'simple' );
        }
        return array( __( 'Off', 'hvacb' ), 'off' );
    }

    /** Which version customers get, in one sentence. */
    private static function mode_line( string $key, array $found, bool $protected ): string {
        if ( $protected ) {
            return __( 'Plain text. Always sent, and it cannot be changed.', 'hvacb' );
        }
        if ( empty( $found['approved_design'] ) ) {
            return __( 'Customers get the standard text. You have not added a design yet.', 'hvacb' );
        }
        $intro = EmailNativeNonFinancialDesign::supports( $key ) && 'replace' !== EmailTestSend::mode( $key );
        return $intro
            ? __( 'Your design sits above the standard text. The official details stay underneath.', 'hvacb' )
            : __( 'Your design replaces the standard text.', 'hvacb' );
    }

    public static function handle_test(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        $key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
        check_admin_referer( 'hvacb_ce_test:' . $key );
        $result = EmailNativeNonFinancialDesign::supports( $key ) ? EmailTestSend::send( $key ) : \HVACB\Notifications\EmailSampleMail::send( $key );
        $notice = ! empty( $result['success'] ) ? 'test_sent' : 'test_failed';
        if ( ! empty( $result['error'] ) && 0 === strpos( (string) $result['error'], 'please_wait' ) ) {
            $notice = 'test_wait';
        }
        wp_safe_redirect( self::url( array( 'email' => $key, 'ce_notice' => $notice ) ) );
        exit;
    }

    /** Which settings store holds this email's on/off switch, or '' when it has none the owner may change. */
    private static function switch_kind( string $key ): array {
        $parts = explode( '.', $key, 2 );
        if ( 2 !== count( $parts ) ) {
            return array( '', '' );
        }
        list( $family, $kind ) = $parts;
        if ( 'booking' === $family && in_array( $kind, \HVACB\Notifications\BookingEmail::KINDS, true ) ) {
            return array( 'booking', $kind );
        }
        if ( 'account' === $family && in_array( $kind, \HVACB\Notifications\AccountEmail::KINDS, true ) ) {
            return array( 'account', $kind );
        }
        if ( 'plan' === $family && \HVACB\Plans\PlanService::enabled() && in_array( $kind, \HVACB\Plans\PlanEmail::KINDS, true ) ) {
            return array( 'plan', $kind );
        }
        return array( '', '' );
    }

    /** Turn one customer email on or off. Changes only that one switch; wording and every other email are left as they are. */
    public static function handle_toggle(): void {
        if ( ! current_user_can( 'hvacb_manage_settings' ) ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        $key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
        check_admin_referer( 'hvacb_ce_toggle:' . $key );
        $turn = ( isset( $_POST['turn'] ) && 'on' === sanitize_key( wp_unslash( $_POST['turn'] ) ) ) ? 1 : 0;
        list( $family, $kind ) = self::switch_kind( $key );
        $notice = 'toggle_failed';
        if ( 'booking' === $family ) {
            $s = \HVACB\Notifications\BookingMail::settings();
            $s[ $kind ] = $turn;
            \HVACB\Notifications\BookingMail::save_settings( $s );
            $notice = $turn ? 'turned_on' : 'turned_off';
        } elseif ( 'account' === $family ) {
            $s = \HVACB\Notifications\AccountMail::settings();
            $s[ $kind ] = $turn;
            update_option( \HVACB\Notifications\AccountMail::OPTION, $s, false );
            $notice = $turn ? 'turned_on' : 'turned_off';
        } elseif ( 'plan' === $family ) {
            $s = \HVACB\Plans\PlanMail::settings();
            $s[ 'email_' . $kind ] = $turn;
            \HVACB\Plans\PlanMail::save_settings( $s );
            $notice = $turn ? 'turned_on' : 'turned_off';
        }
        wp_safe_redirect( self::url( array( 'email' => $key, 'ce_notice' => $notice ) ) );
        exit;
    }

    /** Save only the optional subscription-renewal reminder. */
    public static function handle_renewal(): void {
        if ( ! current_user_can( 'hvacb_manage_settings' ) ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'hvacb_ce_renewal' );
        $posted = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only two keys are read, by the settings rules.
        $days   = isset( $posted['subscription_reminder_days'] ) ? max( 1, min( 14, (int) $posted['subscription_reminder_days'] ) ) : 3;
        $posted = array( 'subscription_reminder_days' => $days, 'subscription_renewal_email' => ! empty( $posted['subscription_renewal_email'] ) ? 1 : 0 );
        \HVACB\Notifications\NotificationSettings::save( \HVACB\Notifications\MessagesRules::merge( \HVACB\Notifications\NotificationSettings::get(), $posted, \HVACB\Notifications\MessagesRules::TAB_CUSTOMER ) );
        wp_safe_redirect( self::url( array( 'email' => 'reminder.subscription_renewal', 'ce_notice' => 'renewal_saved' ) ) );
        exit;
    }

    /**
     * The emails HVACB sends by itself, shown in the same list as the designed ones.
     * They are about a job or a payment the customer already has, so they need no marketing consent.
     * They are built here, not in the catalogue, because they have no editable design.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function extras(): array {
        $group    = __( 'Reminders and follow-ups', 'hvacb' );
        $reminder = \HVACB\Marketing\ServiceDueReminders::settings();
        $nudge    = \HVACB\Marketing\ReviewNudges::settings();
        $notify   = \HVACB\Notifications\NotificationSettings::get();
        $base     = array( 'group' => $group, 'available' => true, 'required' => false, 'preview' => true, 'design_family' => 'transactional' );
        return array(
            'reminder.service_due' => $base + array(
                'key' => 'reminder.service_due', 'label' => __( 'Service reminder', 'hvacb' ), 'extra' => 'reminder',
                'enabled' => ! empty( $reminder['enabled'] ),
                'detail'  => sprintf(
                    /* translators: %d: number of days. */
                    _n( 'Sent %d day before a service is due again, and never for a job more than a month overdue.', 'Sent %d days before a service is due again, and never for a job more than a month overdue.', (int) $reminder['lead_days'], 'hvacb' ),
                    (int) $reminder['lead_days']
                ),
            ),
            'reminder.review_followup' => $base + array(
                'key' => 'reminder.review_followup', 'label' => __( 'Review follow-up', 'hvacb' ), 'extra' => 'review',
                'enabled' => ! empty( $nudge['enabled'] ) && \HVACB\Marketing\ReviewNudges::live(),
                'detail'  => sprintf(
                    /* translators: 1: number of days, 2: daily cap. */
                    __( 'One reminder %1$d days after a job, only to customers who never opened the first invitation, at most %2$d a day.', 'hvacb' ),
                    (int) $nudge['lead_days'],
                    (int) $nudge['daily_cap']
                ),
            ),
            'reminder.subscription_renewal' => $base + array(
                'key' => 'reminder.subscription_renewal', 'label' => __( 'Subscription renewal reminder', 'hvacb' ), 'extra' => 'renewal',
                'enabled' => ! empty( $notify['subscription_renewal_email'] ),
                'detail'  => __( 'The store creates the renewal invoices. This reminder goes only for unpaid manual renewals, once before the due date and once if overdue. Leave it off if the store already sends its own reminders.', 'hvacb' ),
            ),
        );
    }

    /** On/off for one of those emails. Turning one on asks for a tick first, because it starts emailing real customers. */
    private static function extra_switch_control( string $kind, bool $is_on ): string {
        $out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hve-inline">'
            . '<input type="hidden" name="action" value="hvacb_engagement_switch"><input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">'
            . '<input type="hidden" name="state" value="' . ( $is_on ? 'off' : 'on' ) . '">'
            . wp_nonce_field( 'hvacb_engagement_switch_' . $kind, '_wpnonce', true, false )
            . '<span class="hve-chip ' . ( $is_on ? 'hve-chip--ok' : 'hve-chip--warn' ) . '">'
            . esc_html( $is_on ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ) ) . '</span>';
        if ( ! $is_on ) {
            $out .= '<label class="hve-checkline"><input type="checkbox" class="hve-ck" required name="confirm" value="1"> '
                . esc_html__( 'I understand this emails my customers', 'hvacb' ) . '</label>';
        }
        return $out . '<button type="submit" class="hve-btn' . ( $is_on ? '' : ' hve-btn--fam' ) . '">'
            . esc_html( $is_on ? __( 'Turn off', 'hvacb' ) : __( 'Turn on', 'hvacb' ) ) . '</button></form>';
    }

    /** The test and preview forms for one of those emails. */
    private static function extra_preview_url( string $kind ): string {
        return wp_nonce_url(
            add_query_arg( array( 'action' => 'hvacb_engagement_preview', 'kind' => $kind ), admin_url( 'admin-post.php' ) ),
            'hvacb_engagement_preview_' . $kind
        );
    }

    private static function extra_test_form( string $kind ): string {
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hve-inline">'
            . '<input type="hidden" name="action" value="hvacb_engagement_test"><input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">'
            . wp_nonce_field( 'hvacb_engagement_test_' . $kind, '_wpnonce', true, false )
            . '<button type="submit" class="hve-btn">' . esc_html__( 'Send me a test', 'hvacb' ) . '</button></form>';
    }

    /** The one setting the renewal reminder has: how many days before the due date. */
    private static function renewal_days_form(): string {
        $s = \HVACB\Notifications\NotificationSettings::get();
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hve-soft hve-inline">'
            . '<input type="hidden" name="action" value="hvacb_ce_renewal">'
            . '<input type="hidden" name="subscription_renewal_email" value="' . ( ! empty( $s['subscription_renewal_email'] ) ? '1' : '0' ) . '">'
            . wp_nonce_field( 'hvacb_ce_renewal', '_wpnonce', true, false )
            . '<label>' . esc_html__( 'Remind them', 'hvacb' )
            . ' <input type="number" class="hve-input" name="subscription_reminder_days" min="1" max="14" value="' . (int) ( $s['subscription_reminder_days'] ?? 3 ) . '" style="width:90px"> '
            . esc_html__( 'days before the due date', 'hvacb' ) . '</label> '
            . '<button type="submit" class="hve-btn">' . esc_html__( 'Save', 'hvacb' ) . '</button></form>';
    }

    private static function notice(): string {
        $n = isset( $_GET['ce_notice'] ) ? sanitize_key( wp_unslash( $_GET['ce_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $map = array(
            'test_sent'   => array( true, __( 'A test is on its way to your own address. It uses sample details and no customer was emailed.', 'hvacb' ) ),
            'test_wait'   => array( false, __( 'Please wait a minute before testing the same email again.', 'hvacb' ) ),
            'turned_on'   => array( true, __( 'This email is now on.', 'hvacb' ) ),
            'turned_off'  => array( true, __( 'This email is now off. Customers will not receive it until you turn it back on.', 'hvacb' ) ),
            'toggle_failed' => array( false, __( 'That email could not be changed.', 'hvacb' ) ),
            'renewal_saved' => array( true, __( 'Saved.', 'hvacb' ) ),
            'test_failed' => array( false, __( 'The test could not be sent. Check your email connection under Bit SMTP.', 'hvacb' ) ),
        );
        if ( ! isset( $map[ $n ] ) ) {
            return '';
        }
        // A success is a toast that fades by itself, so nothing above the work shifts. A problem stays in place.
        return $map[ $n ][0]
            ? '<div role="status" class="hve-toast">' . esc_html( $map[ $n ][1] ) . '</div>'
            : '<div role="status" class="hve-notice hve-notice--warn"><span class="hve-notice__text">' . esc_html( $map[ $n ][1] ) . '</span></div>';
    }

    /** The on/off state of one email as a switch. It is a real form button that posts to handle_toggle(). */
    private static function switch_control( string $key, bool $is_on ): string {
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hve-inline">'
            . '<input type="hidden" name="action" value="hvacb_ce_toggle"><input type="hidden" name="key" value="' . esc_attr( $key ) . '">'
            . '<input type="hidden" name="turn" value="' . ( $is_on ? 'off' : 'on' ) . '">'
            . wp_nonce_field( 'hvacb_ce_toggle:' . $key, '_wpnonce', true, false )
            . '<button type="submit" class="hve-switch" role="switch" aria-checked="' . ( $is_on ? 'true' : 'false' ) . '" aria-label="' . esc_attr__( 'Email on or off', 'hvacb' ) . '" title="'
            . esc_attr( $is_on ? __( 'Turn off', 'hvacb' ) : __( 'Turn on', 'hvacb' ) ) . '"><span class="hve-switch__track" aria-hidden="true"></span>'
            . esc_html( $is_on ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ) ) . '</button></form>';
    }

    private static function btn_primary( string $label, string $href ): string {
        return '<a class="hve-btn hve-btn--fam" href="' . esc_url( $href ) . '">' . esc_html( $label ) . '</a>';
    }

    public static function render(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return;
        }
        $rows = array();
        foreach ( EmailCatalogueEditor::definitions() as $key => $row ) {
            if ( 'transactional' === ( $row['design_family'] ?? 'transactional' ) ) {
                $rows[ (string) $key ] = $row;
            }
        }
        $rows    = array_merge( $rows, self::extras() );
        $found   = array();
        foreach ( EmailDefinitionDiscovery::catalogue() as $item ) {
            $found[ (string) $item['key'] ] = $item;
        }
        $pending = array_keys( (array) EmailRevisionPolicy::pending() );

        $want = isset( $_GET['email'] ) ? sanitize_text_field( wp_unslash( $_GET['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if ( ! isset( $rows[ $want ] ) ) {
            $want = (string) ( $pending[0] ?? '' );
        }
        if ( ! isset( $rows[ $want ] ) ) {
            $want = (string) ( array_key_first( $rows ) ?? '' );
        }
        $phone = isset( $_GET['screen'] ) && 'phone' === sanitize_key( wp_unslash( $_GET['screen'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

        $groups = array();
        foreach ( $rows as $key => $row ) {
            $groups[ (string) $row['group'] ][ $key ] = $row;
        }

        echo self::notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside notice().
        EmailRevisionPolicy::render_panel();

        $cur = $rows[ $want ] ?? null;
        $cur_group = is_array( $cur ) ? (string) $cur['group'] : '';
        $chev = '<svg class="hve-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

        echo '<div class="hve-emails">';

        // Left: a plain column of collapsible categories. No box, so it reads as navigation and not as a second card.
        echo '<nav class="hve-list" aria-label="' . esc_attr__( 'Customer emails', 'hvacb' ) . '">';
        echo '<div class="hve-search"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#64748B" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>'
            . '<input type="search" data-hve-search placeholder="' . esc_attr__( 'Search emails', 'hvacb' ) . '" aria-label="' . esc_attr__( 'Search emails', 'hvacb' ) . '"></div>';
        echo '<div class="hve-cats">';
        $n = 0;
        foreach ( $groups as $title => $items ) {
            ++$n;
            $fam   = EngagementTheme::for_email_group( (string) $title );
            $open  = ( (string) $title === $cur_group ) || 1 === $n && '' === $cur_group;
            $off   = 0;
            foreach ( $items as $row ) {
                if ( empty( $row['enabled'] ) && empty( $row['required'] ) ) {
                    ++$off;
                }
            }
            $id = 'hve-cat-' . $n;
            echo '<div class="hve-cat ' . esc_attr( EngagementTheme::css( $fam ) ) . ( $open ? ' is-open' : '' ) . '">'
                . '<button type="button" class="hve-cat__head" aria-expanded="' . ( $open ? 'true' : 'false' ) . '" aria-controls="' . esc_attr( $id ) . '">'
                . '<span class="hve-ico" aria-hidden="true"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg></span>'
                . '<span class="hve-cat__name">' . esc_html( (string) $title ) . '</span>'
                . '<span class="hve-cat__count">' . (int) count( $items ) . '</span>'
                . ( $off > 0 ? '<span class="hve-chip">' . esc_html( sprintf( /* translators: %d: number of emails */ __( '%d off', 'hvacb' ), $off ) ) . '</span>' : '' )
                . $chev // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
                . '</button><div class="hve-cat__rows" id="' . esc_attr( $id ) . '">';
            foreach ( $items as $key => $row ) {
                list( $text, $tone ) = self::chip( $row, $found[ $key ] ?? array(), in_array( $key, $pending, true ) );
                $on  = $key === $want;
                $cls = 'warn' === $tone ? ' hve-chip--warn' : '';
                echo '<a class="hve-row" data-hve-swap data-name="' . esc_attr( strtolower( (string) $row['label'] ) ) . '" href="' . esc_url( self::url( array( 'email' => $key, 'screen' => $phone ? 'phone' : '' ) ) ) . '"'
                    . ( $on ? ' aria-current="page"' : '' ) . '><span>' . esc_html( (string) $row['label'] ) . '</span>';
                // Only the exceptions get a chip: a plain "On" is the normal state and stays quiet.
                if ( 'simple' !== $tone ) {
                    echo '<span class="hve-chip' . esc_attr( $cls ) . '">' . esc_html( $text ) . '</span>';
                }
                echo '</a>';
            }
            echo '</div></div>';
        }
        echo '<p class="hve-nomatch" hidden>' . esc_html__( 'No email matches that search.', 'hvacb' ) . '</p>';
        echo '</div></nav>';

        // Right: the one you picked. data-hve-region is what the script swaps in without reloading.
        echo '<div class="hve-detail" data-hve-region>';
        if ( ! is_array( $cur ) ) {
            echo '<div class="hve-card"><p class="hve-note">' . esc_html__( 'There are no customer emails to show yet.', 'hvacb' ) . '</p></div></div></div>';
            return;
        }
        $extra     = isset( $cur['extra'] ) ? (string) $cur['extra'] : '';
        $f         = $found[ $want ] ?? array();
        $protected = ! empty( $f['protected'] ) || ! empty( $cur['required'] );
        $available = ! empty( $cur['available'] );
        $edit      = '' === $extra ? EmailCatalogueEditor::link_for( $want ) : array();
        $can_design = '' === $extra && current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );

        list( $sw_family ) = self::switch_kind( $want );
        $can_switch = '' !== $sw_family && ! $protected && current_user_can( 'hvacb_manage_settings' );
        $can_extra  = '' !== $extra && current_user_can( 'manage_options' );
        $fam_css    = EngagementTheme::css( EngagementTheme::for_email_group( $cur_group ) );

        echo '<div class="hve-card hve-detail__card ' . esc_attr( $fam_css ) . '">';
        echo '<div class="hve-head"><div class="hve-head__text">';
        echo '<span class="hve-chip hve-chip--fam">' . esc_html( $cur_group ) . '</span>';
        echo '<h2 class="hve-h2" data-hve-focus>' . esc_html( (string) $cur['label'] ) . '</h2>';
        if ( '' !== $extra ) {
            echo '<p class="hve-sub"><b>' . esc_html__( 'Sent by HVACB on its own. The wording is fixed.', 'hvacb' ) . '</b></p>';
            echo '<p class="hve-sub">' . esc_html( (string) $cur['detail'] ) . '</p>';
            echo '<p class="hve-sub">' . esc_html__( 'It is about something the customer already has, so it needs no marketing consent. Each one lets the customer stop it.', 'hvacb' ) . '</p>';
        } else {
            echo '<p class="hve-sub"><b>' . esc_html( self::mode_line( $want, $f, $protected ) ) . '</b></p>';
        }
        if ( ! $available ) {
            echo '<p class="hve-sub">' . esc_html__( 'This email is sent only when the related feature is switched on for your business.', 'hvacb' ) . '</p>';
        }
        echo '</div>';
        if ( $can_switch ) {
            echo self::switch_control( $want, ! empty( $cur['enabled'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside switch_control().
        } elseif ( $can_extra ) {
            echo self::extra_switch_control( $extra, ! empty( $cur['enabled'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside extra_switch_control().
        }
        echo '</div>';

        // Actions sit under the title so the main one is never below the preview.
        if ( '' !== $extra ) {
            if ( $can_extra ) {
                echo '<div class="hve-actions">' . self::extra_test_form( $extra ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside extra_test_form().
                if ( 'renewal' === $extra ) {
                    echo self::renewal_days_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside renewal_days_form().
                }
            }
            $opted_out = 'renewal' === $extra ? 0 : count( \HVACB\Marketing\ServiceReminderOptOut::all() );
            if ( $opted_out > 0 ) {
                echo '<p class="hve-note">' . esc_html( sprintf(
                    /* translators: %d: number of customers. */
                    _n( '%d customer has asked not to receive one of these. That choice is always honoured.', '%d customers have asked not to receive one of these. That choice is always honoured.', $opted_out, 'hvacb' ),
                    $opted_out
                ) ) . '</p>';
            }
        } elseif ( ! $protected ) {
            echo '<div class="hve-actions">';
            if ( $can_design && ! empty( $edit['editor_url'] ) ) {
                echo self::btn_primary( __( 'Edit this email', 'hvacb' ), (string) $edit['editor_url'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside btn_primary().
            } elseif ( $can_design && ! empty( $edit['can_prepare'] ) ) {
                echo self::btn_primary( __( 'Set up a design', 'hvacb' ), EmailCatalogueEditor::prepare_url( $want ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
            if ( $available && ( EmailNativeNonFinancialDesign::supports( $want ) || ! empty( $cur['preview'] ) ) ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hve-inline">'
                    . '<input type="hidden" name="action" value="hvacb_ce_test"><input type="hidden" name="key" value="' . esc_attr( $want ) . '">'
                    . wp_nonce_field( 'hvacb_ce_test:' . $want, '_wpnonce', true, false )
                    . '<button type="submit" class="hve-btn">' . esc_html__( 'Send me a test', 'hvacb' ) . '</button></form>';
            } else {
                echo '<span class="hve-note">' . esc_html__( 'A test email is not available for this one yet.', 'hvacb' ) . '</span>';
            }
            echo '</div>';
        }

        if ( $available && ! empty( $cur['preview'] ) ) {
            $mk = static function ( string $label, bool $active, string $screen ) use ( $want ): string {
                return '<a data-hve-swap class="hve-seg__b' . ( $active ? ' is-on' : '' ) . '" href="' . esc_url( self::url( array( 'email' => $want, 'screen' => $screen ) ) ) . '">'
                    . esc_html( $label ) . '</a>';
            };
            echo '<div class="hve-previewbar"><span class="hve-pill">' . esc_html__( 'Sample with made-up details. Nothing is sent.', 'hvacb' ) . '</span>'
                . '<div class="hve-seg">' . $mk( __( 'Computer', 'hvacb' ), ! $phone, '' ) . $mk( __( 'Phone', 'hvacb' ), $phone, 'phone' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside $mk.
            echo '<div class="hve-stage">';
            echo '<iframe class="hve-frame' . ( $phone ? ' hve-frame--phone' : '' ) . '" title="' . esc_attr( sprintf( /* translators: %s: email name */ __( 'Sample of %s', 'hvacb' ), (string) $cur['label'] ) ) . '" src="' . esc_url( '' !== $extra ? self::extra_preview_url( $extra ) : self::preview_url( $want ) ) . '"></iframe>';
            echo '</div>';
        } elseif ( $protected ) {
            echo '<div class="hve-soft">' . esc_html__( 'This is the sign-in code email. It is plain on purpose so a code never depends on a design. It is always on.', 'hvacb' ) . '</div>';
        }

        $must = self::must_keep( $want );
        if ( $must ) {
            echo '<div class="hve-soft"><div class="hve-strong">' . esc_html__( 'Must keep in this email', 'hvacb' ) . '</div><div class="hve-note">'
                . esc_html__( 'HVACB keeps these itself, so a design cannot remove them.', 'hvacb' ) . '</div>';
            foreach ( $must as $line ) {
                echo '<div>&#10003; ' . esc_html( $line ) . '</div>';
            }
            echo '</div>';
        }
        echo '<p class="hve-note">' . esc_html__( 'Your business name, logo and colours come from your Business Profile.', 'hvacb' );
        if ( current_user_can( 'hvacb_manage_business_profile' ) ) {
            echo ' <a class="hve-link" href="' . esc_url( add_query_arg( array( 'page' => 'hvacb-business' ), admin_url( 'admin.php' ) ) ) . '">'
                . esc_html__( 'Open Business Profile', 'hvacb' ) . '</a>';
        }
        echo '</p>';
        echo '</div></div></div>';
    }
}
