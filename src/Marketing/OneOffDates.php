<?php
/**
 * The new-service announcement: which service to announce and the day it goes out.
 *
 * (Seasonal and holiday messages keep their own list of occasions: see OccasionCalendar.)
 *
 * The day is stored per campaign and the chosen service beside it. LifecycleEmails reads
 * both during the daily scan; no day, or no service, means nothing is sent. The service
 * name comes from the booking catalogue, never from typed text, so the email can only
 * name a service the business really offers.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class OneOffDates {

    const OPTION = 'hvacb_one_off_dates_v1';
    const NONCE  = 'hvacb_one_off_date';

    /** Which service the announcement is about, and an optional line from the owner. */
    const ANNOUNCEMENT = 'hvacb_announcement_v1';
    const NOTE_MAX     = 280;

    public static function register(): void {
        add_action( 'admin_post_hvacb_one_off_date_save', array( __CLASS__, 'handle_save' ) );
    }

    public static function applies( string $program ): bool {
        return in_array( $program, LifecycleRules::ONE_OFF, true );
    }

    /** The chosen Y-m-d, or '' when none is set. */
    public static function get( string $program ): string {
        $all = get_option( self::OPTION, array() );
        $d   = is_array( $all ) ? (string) ( $all[ $program ] ?? '' ) : '';
        return self::valid( $d ) ? $d : '';
    }

    /**
     * The service being announced.
     *
     * @return array{service_id:int,name:string,note:string}
     */
    public static function announcement(): array {
        $a  = get_option( self::ANNOUNCEMENT, array() );
        $a  = is_array( $a ) ? $a : array();
        $id = (int) ( $a['service_id'] ?? 0 );
        $name = '';
        $desc = '';
        if ( $id > 0 && class_exists( '\HVACB\Catalogue\BookableCatalogue' ) ) {
            $all = \HVACB\Catalogue\BookableCatalogue::by_id();
            if ( isset( $all[ $id ] ) ) {
                $name = trim( (string) ( $all[ $id ]['name'] ?? '' ) );
                $desc = trim( (string) ( $all[ $id ]['description'] ?? '' ) );
            }
        }
        $note = trim( (string) ( $a['note'] ?? '' ) );
        if ( '' === $note ) {
            $note = '' !== $desc ? $desc : __( 'We have just added this service. Book a visit whenever it suits you.', 'hvacb' );
        }
        return array( 'service_id' => '' === $name ? 0 : $id, 'name' => $name, 'note' => $note );
    }

    public static function valid( string $date ): bool {
        return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && null !== LifecycleRules::days_between( $date, $date );
    }

    public static function handle_save(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'hvacb' ) );
        }
        check_admin_referer( self::NONCE );
        $program = isset( $_POST['program'] ) ? sanitize_key( wp_unslash( $_POST['program'] ) ) : '';
        $date    = isset( $_POST['send_on'] ) ? sanitize_text_field( wp_unslash( $_POST['send_on'] ) ) : '';
        $back    = add_query_arg( array( 'page' => \HVACB\Admin\MarketingPage::PAGE, 'tab' => 'programs', 'program' => $program ), admin_url( 'admin.php' ) );
        if ( 'service_announcement' === $program ) {
            $sid  = isset( $_POST['service_id'] ) ? absint( wp_unslash( $_POST['service_id'] ) ) : 0;
            $note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
            $note = function_exists( 'mb_substr' ) ? mb_substr( trim( $note ), 0, self::NOTE_MAX ) : substr( trim( $note ), 0, self::NOTE_MAX );
            update_option( self::ANNOUNCEMENT, array( 'service_id' => $sid, 'note' => $note ), false );
        }
        if ( self::applies( $program ) ) {
            $all = get_option( self::OPTION, array() );
            $all = is_array( $all ) ? $all : array();
            if ( '' === $date ) {
                unset( $all[ $program ] );
            } elseif ( self::valid( $date ) ) {
                $all[ $program ] = $date;
            }
            update_option( self::OPTION, $all, false );
        }
        wp_safe_redirect( $back );
        exit;
    }

    /** The service picker and the day, for the new-service card. */
    public static function render_form( string $program ): void {
        if ( 'service_announcement' !== $program ) {
            return;
        }
        $current  = self::get( $program );
        $chosen   = self::announcement();
        $services = class_exists( '\\HVACB\\Catalogue\\BookableCatalogue' ) ? \HVACB\Catalogue\BookableCatalogue::bookable() : array();
        $saved    = get_option( self::ANNOUNCEMENT, array() );
        $own_note = is_array( $saved ) ? (string) ( $saved['note'] ?? '' ) : '';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hve-oneoff hve-fam--blue">'
            . '<input type="hidden" name="action" value="hvacb_one_off_date_save"><input type="hidden" name="program" value="' . esc_attr( $program ) . '">';
        wp_nonce_field( self::NONCE );
        echo '<div><label class="hve-label" for="hvacb-announce-service">' . esc_html__( 'Which service are you announcing?', 'hvacb' ) . '</label>';
        if ( ! $services ) {
            echo '<p class="hve-note">' . esc_html__( 'There are no services in your Booking catalogue yet. Add the service there first, then pick it here.', 'hvacb' ) . '</p>';
        } else {
            echo '<select id="hvacb-announce-service" class="hve-input" name="service_id"><option value="0">' . esc_html__( 'Choose a service', 'hvacb' ) . '</option>';
            foreach ( $services as $p ) {
                $pid = (int) ( $p['product_id'] ?? 0 );
                if ( $pid < 1 ) { continue; }
                echo '<option value="' . $pid . '"' . selected( $pid, (int) $chosen['service_id'], false ) . '>' . esc_html( (string) ( $p['name'] ?? '' ) ) . '</option>';
            }
            echo '</select>';
        }
        echo '</div>';
        echo '<div><label class="hve-label" for="hvacb-announce-note">' . esc_html__( 'A line about it (optional)', 'hvacb' ) . '</label>'
            . '<textarea id="hvacb-announce-note" class="hve-input" name="note" rows="3" maxlength="' . (int) self::NOTE_MAX . '">' . esc_textarea( $own_note ) . '</textarea>'
            . '<p class="hve-note">' . esc_html__( 'Leave it empty and the service\'s own description is used.', 'hvacb' ) . '</p></div>';
        echo '<div><label class="hve-label" for="hvacb-send-on">' . esc_html__( 'Day it goes out', 'hvacb' ) . '</label>'
            . '<div class="hve-oneoff__row">'
            . '<input type="date" id="hvacb-send-on" class="hve-input hve-input--auto" name="send_on" value="' . esc_attr( $current ) . '" min="' . esc_attr( current_time( 'Y-m-d' ) ) . '">'
            . '<button type="submit" class="hve-btn hve-btn--fam">' . esc_html__( 'Save', 'hvacb' ) . '</button></div></div>';
        $missing = array();
        if ( 0 === (int) $chosen['service_id'] ) { $missing[] = __( 'choose a service', 'hvacb' ); }
        if ( '' === $current ) { $missing[] = __( 'pick a day', 'hvacb' ); }
        echo '<p class="hve-note">' . esc_html(
            $missing
                ? sprintf( /* translators: %s: what is still needed */ __( 'Nothing will be sent until you %s. Saving does not send anything.', 'hvacb' ), implode( ' ' . __( 'and', 'hvacb' ) . ' ', $missing ) )
                : __( 'It goes once, on this day, to every customer who agreed to offers. Clear the day to stop it.', 'hvacb' )
        ) . '</p></form>';
    }
}
