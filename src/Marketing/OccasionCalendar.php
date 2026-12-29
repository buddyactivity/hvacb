<?php
/**
 * The owner's list of seasonal and holiday occasions, and the screen to manage it.
 *
 * Each occasion has a name, a day, a short greeting and its own On/Off switch. One that
 * repeats every year (New Year) never needs touching again. One with a moving date (a
 * festival) is entered with its exact day and shows "set the day" once that day has
 * passed, so nothing goes out on a stale date. The rules live in OccasionRules.
 *
 * Saving only stores the list. Nothing is sent until the "Seasonal and holiday messages"
 * campaign is live and an occasion's day arrives.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class OccasionCalendar {

    const OPTION = 'hvacb_occasions_v1';
    const NONCE  = 'hvacb_occasion';
    const ACTION = 'hvacb_occasion';

    public static function register(): void {
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
    }

    /** @return array[] Saved occasions. */
    public static function all(): array {
        $all = get_option( self::OPTION, array() );
        return is_array( $all ) ? array_values( array_filter( $all, 'is_array' ) ) : array();
    }

    /** Occasions due today, for the daily scan. */
    public static function due(): array {
        return OccasionRules::due( self::all(), current_time( 'Y-m-d' ) );
    }

    private static function default_greeting(): string {
        $brand = \HVACB\Storefront\Brand::get();
        return sprintf(
            /* translators: %s: business name. */
            __( 'Warm wishes from everyone at %s. Thank you for trusting us with your comfort.', 'hvacb' ),
            (string) ( $brand['name'] ?? get_bloginfo( 'name' ) )
        );
    }

    /** Occasions with a fixed day that most businesses want. The owner can add any other. */
    private static function suggestions(): array {
        return array(
            'new_year'  => array( 'name' => __( 'New Year', 'hvacb' ), 'date' => ( (int) current_time( 'Y' ) + 1 ) . '-01-01' ),
            'christmas' => array( 'name' => __( 'Christmas', 'hvacb' ), 'date' => current_time( 'Y' ) . '-12-25' ),
        );
    }

    private static function back( string $note = '' ): void {
        $args = array( 'page' => \HVACB\Admin\MarketingPage::PAGE, 'tab' => 'programs', 'program' => 'occasions' );
        if ( '' !== $note ) {
            $args['occasion_note'] = $note;
        }
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#hvacb-occasions' );
        exit;
    }

    /** One handler for every change, so each is checked the same way. */
    public static function handle(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'hvacb' ) );
        }
        check_admin_referer( self::NONCE );
        $op    = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
        $id    = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
        $items = self::all();
        $note  = 'saved';

        if ( 'remove' === $op ) {
            $items = array_values( array_filter( $items, static function ( array $i ) use ( $id ): bool { return (string) ( $i['id'] ?? '' ) !== $id; } ) );
            $note  = 'removed';
        } elseif ( 'toggle' === $op ) {
            foreach ( $items as $k => $i ) {
                if ( (string) ( $i['id'] ?? '' ) === $id ) {
                    $items[ $k ]['enabled'] = empty( $i['enabled'] );
                    $note = $items[ $k ]['enabled'] ? 'on' : 'off';
                }
            }
        } elseif ( 'suggest' === $op ) {
            $pick = isset( $_POST['suggestion'] ) ? sanitize_key( wp_unslash( $_POST['suggestion'] ) ) : '';
            $sug  = self::suggestions();
            if ( isset( $sug[ $pick ] ) ) {
                $clean = OccasionRules::clean( array(
                    'name' => $sug[ $pick ]['name'], 'date' => $sug[ $pick ]['date'], 'repeat' => true,
                    'greeting' => self::default_greeting(), 'enabled' => true,
                ) );
                $note = self::append( $items, $clean );
            }
        } elseif ( 'add' === $op || 'edit' === $op ) {
            $clean = OccasionRules::clean( array(
                'id'       => 'edit' === $op ? $id : '',
                'name'     => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
                'date'     => isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '',
                'repeat'   => ! empty( $_POST['repeat'] ),
                'greeting' => isset( $_POST['greeting'] ) ? sanitize_textarea_field( wp_unslash( $_POST['greeting'] ) ) : '',
                'enabled'  => true,
            ) );
            if ( ! $clean ) {
                $note = 'invalid';
            } elseif ( '' === $clean['greeting'] ) {
                $clean['greeting'] = self::default_greeting();
            }
            if ( $clean && 'edit' === $op ) {
                foreach ( $items as $k => $i ) {
                    if ( (string) ( $i['id'] ?? '' ) === $id ) {
                        $clean['enabled'] = ! empty( $i['enabled'] );
                        $items[ $k ]      = $clean;
                    }
                }
            } elseif ( $clean ) {
                $note = self::append( $items, $clean );
            }
        }
        update_option( self::OPTION, $items, false );
        self::back( $note );
    }

    /** Add one occasion to the list. Returns the note to show. */
    private static function append( array &$items, array $clean ): string {
        if ( ! $clean ) {
            return 'invalid';
        }
        if ( count( $items ) >= OccasionRules::MAX ) {
            return 'full';
        }
        $clean['id'] = strtolower( wp_generate_password( 8, false ) );
        $items[]     = $clean;
        return 'saved';
    }

    private static function note(): string {
        $n   = isset( $_GET['occasion_note'] ) ? sanitize_key( wp_unslash( $_GET['occasion_note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $map = array(
            'saved'   => array( true, __( 'Saved. Nothing was sent.', 'hvacb' ) ),
            'removed' => array( true, __( 'Occasion removed.', 'hvacb' ) ),
            'on'      => array( true, __( 'Occasion switched on.', 'hvacb' ) ),
            'off'     => array( true, __( 'Occasion switched off.', 'hvacb' ) ),
            'invalid' => array( false, __( 'Please give the occasion a name and a real day.', 'hvacb' ) ),
            'full'    => array( false, __( 'You have reached the most occasions you can keep. Remove one first.', 'hvacb' ) ),
        );
        if ( ! isset( $map[ $n ] ) ) {
            return '';
        }
        return $map[ $n ][0]
            ? '<div role="status" class="hve-toast">' . esc_html( $map[ $n ][1] ) . '</div>'
            : '<div role="status" class="hve-notice hve-notice--warn"><span class="hve-notice__text">' . esc_html( $map[ $n ][1] ) . '</span></div>';
    }

    private static function post_form( string $op, string $id, string $inner, string $class = 'hve-inline' ): string {
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( $class ) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">'
            . ( '' !== $id ? '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">' : '' )
            . wp_nonce_field( self::NONCE, '_wpnonce', true, false ) . $inner . '</form>';
    }

    private static function btn( string $label, bool $primary = false ): string {
        return '<button type="submit" class="hve-btn hve-btn--sm' . ( $primary ? ' hve-btn--fam' : '' ) . '">' . esc_html( $label ) . '</button>';
    }

    /** The fields shared by the add and change forms. */
    private static function fields( array $v, string $uid ): string {
        $u = esc_attr( $uid );
        return '<div class="hve-occ__fields">'
            . '<div class="hve-occ__name"><label class="hve-label" for="occ-name-' . $u . '">' . esc_html__( 'Occasion name', 'hvacb' ) . '</label>'
            . '<input id="occ-name-' . $u . '" class="hve-input" type="text" name="name" required maxlength="' . (int) OccasionRules::NAME_MAX . '" value="' . esc_attr( (string) ( $v['name'] ?? '' ) ) . '"></div>'
            . '<div><label class="hve-label" for="occ-date-' . $u . '">' . esc_html__( 'Day', 'hvacb' ) . '</label>'
            . '<input id="occ-date-' . $u . '" class="hve-input" type="date" name="date" required value="' . esc_attr( (string) ( $v['date'] ?? '' ) ) . '"></div></div>'
            . '<label class="hve-checkline"><input type="checkbox" class="hve-ck" name="repeat" value="1" ' . checked( ! array_key_exists( 'repeat', $v ) || ! empty( $v['repeat'] ), true, false ) . '>'
            . '<span>' . esc_html__( 'Goes out every year on this day. Leave this off for a festival whose date changes.', 'hvacb' ) . '</span></label>'
            . '<label class="hve-label" for="occ-greet-' . $u . '">' . esc_html__( 'Your short greeting', 'hvacb' ) . '</label>'
            . '<textarea id="occ-greet-' . $u . '" class="hve-input" name="greeting" rows="3" maxlength="' . (int) OccasionRules::GREETING_MAX . '">'
            . esc_textarea( (string) ( $v['greeting'] ?? '' ) ) . '</textarea>'
            . '<p class="hve-note">' . esc_html__( 'Leave it empty and a warm default greeting is used.', 'hvacb' ) . '</p>';
    }

    /** The whole occasions screen, shown inside the "Seasonal and holiday messages" card. */
    public static function render(): void {
        $today = current_time( 'Y-m-d' );
        $items = self::all();
        echo '<div id="hvacb-occasions" class="hve-stack hve-fam--blue" style="gap:10px">';
        echo self::note(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside note().
        echo '<h3 class="hve-h3 hve-h3--black" style="font-size:15px">' . esc_html__( 'Your occasions', 'hvacb' ) . '</h3>';
        if ( ! $items ) {
            echo '<div class="hve-soft">'
                . esc_html__( 'No occasions yet, so nothing will be sent. Add one below. Each occasion goes out once, on its own day.', 'hvacb' ) . '</div>';
        }
        foreach ( $items as $i ) {
            $st    = OccasionRules::standing( $i, $today );
            $id    = (string) ( $i['id'] ?? '' );
            $words = array(
                'off'      => array( __( 'Off', 'hvacb' ), '' ),
                'next'     => array( __( 'On', 'hvacb' ), ' hve-chip--ok' ),
                'upcoming' => array( __( 'On', 'hvacb' ), ' hve-chip--ok' ),
                'today'    => array( __( 'Going out now', 'hvacb' ), ' hve-chip--ok' ),
                'passed'   => array( __( 'Needs a new day', 'hvacb' ), ' hve-chip--warn' ),
            );
            list( $label, $cls ) = $words[ $st['state'] ];
            if ( 'passed' === $st['state'] ) {
                $line = __( 'This day has passed. Change the day to use it again. Nothing will be sent until you do.', 'hvacb' );
            } elseif ( 'off' === $st['state'] ) {
                $line = __( 'Switched off. Nothing will be sent for it.', 'hvacb' );
            } else {
                $line = sprintf(
                    /* translators: %s: a date. */
                    ! empty( $i['repeat'] ) ? __( 'Next goes out on %s, then every year.', 'hvacb' ) : __( 'Goes out once, on %s.', 'hvacb' ),
                    wp_date( 'j M Y', (int) strtotime( $st['date'] . ' 12:00 UTC' ) )
                );
            }
            echo '<div class="hve-occ">';
            echo '<div class="hve-occ__top">'
                . '<div class="hve-head__text"><div class="hve-gname">' . esc_html( (string) $i['name'] ) . '</div>'
                . '<div class="hve-gdesc">' . esc_html( $line ) . '</div></div>'
                . '<span class="hve-chip' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</span>'
                . self::post_form( 'toggle', $id, self::btn( empty( $i['enabled'] ) ? __( 'Turn on', 'hvacb' ) : __( 'Turn off', 'hvacb' ) ) )
                . '</div>';
            echo '<p class="hve-note" style="margin-top:8px">&ldquo;' . esc_html( (string) $i['greeting'] ) . '&rdquo;</p>';
            echo '<details style="margin-top:8px"><summary>' . esc_html__( 'Change this occasion', 'hvacb' ) . '</summary>'
                . '<div class="hve-stack" style="padding-top:8px;gap:8px">' . self::post_form( 'edit', $id, self::fields( $i, $id ) . '<div style="margin-top:10px">' . self::btn( __( 'Save changes', 'hvacb' ), true ) . '</div>', 'hve-form' )
                . self::post_form( 'remove', $id, self::btn( __( 'Remove this occasion', 'hvacb' ) ) ) . '</div></details>';
            echo '</div>';
        }

        echo '<div class="hve-panel"><h3 class="hve-h3 hve-h3--black" style="font-size:15px">'
            . esc_html__( 'Add an occasion', 'hvacb' ) . '</h3>';
        echo self::post_form( 'add', '', self::fields( array( 'repeat' => true ), 'new' ) . '<div style="margin-top:10px">' . self::btn( __( 'Add occasion', 'hvacb' ), true ) . '</div>', 'hve-form' );
        $have = array();
        foreach ( $items as $i ) {
            $have[ strtolower( (string) $i['name'] ) ] = true;
        }
        $quick = '';
        foreach ( self::suggestions() as $key => $s ) {
            if ( ! isset( $have[ strtolower( $s['name'] ) ] ) ) {
                $quick .= self::post_form( 'suggest', '', '<input type="hidden" name="suggestion" value="' . esc_attr( $key ) . '">' . self::btn( '+ ' . $s['name'] ) );
            }
        }
        if ( '' !== $quick ) {
            echo '<p class="hve-note">' . esc_html__( 'Or add one that has a fixed day:', 'hvacb' ) . '</p>'
                . '<div class="hve-actions">' . $quick . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside post_form() and btn().
        }
        echo '</div>';
        echo '<p class="hve-note">' . esc_html__( 'Saving does not send anything. An email goes to customers who agreed to offers, once, on the occasion\'s day.', 'hvacb' ) . '</p>';
        echo '</div>';
    }
}
