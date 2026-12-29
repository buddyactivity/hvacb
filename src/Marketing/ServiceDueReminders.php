<?php
/**
 * The service reminder: sends it, and only ever once per due date.
 *
 * It is a transactional reminder about a service the customer bought, sent by
 * HVACB through wp_mail, in the same way the plan visit reminder already works.
 * It carries no offer, so it needs no marketing consent. The version with an
 * offer is a separate, consent-checked campaign card.
 *
 * Four things can stop it, strongest first: the customer's own choice, kept by
 * ServiceReminderOptOut; the per-booking override on the booking page; the
 * per-service interval in the catalogue; and the owner's switch here. It is off
 * until the owner turns it on.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class ServiceDueReminders {

    const OPTION  = 'hvacb_service_reminders_v1';
    const PROGRAM = 'repeat_bookings';

    public static function register(): void {
        add_filter( EngagementScanner::FILTER, array( __CLASS__, 'add_source' ) );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    /** @return array{enabled:bool,lead_days:int} */
    public static function settings(): array {
        return ServiceDueRules::settings( get_option( self::OPTION, array() ) );
    }

    /** @return array{enabled:bool,lead_days:int} The settings as saved. */
    public static function save( bool $enabled, int $lead_days ): array {
        $settings = ServiceDueRules::settings( array( 'enabled' => $enabled, 'lead_days' => $lead_days ) );
        update_option( self::OPTION, $settings, false );
        return $settings;
    }

    /**
     * Joins the daily scan only while the owner has this switched on, so a
     * business that does not want it pays for one array lookup and no query.
     *
     * @param mixed $sources
     * @return array<string,callable>
     */
    public static function add_source( $sources ): array {
        $sources = is_array( $sources ) ? $sources : array();
        if ( self::settings()['enabled'] ) {
            $sources[ self::PROGRAM ] = array( __CLASS__, 'scan' );
        }
        return $sources;
    }

    /** Completed bookings after $cursor, oldest first, so a run resumes cleanly. */
    private static function booking_ids( int $cursor, int $limit ): array {
        global $wpdb;
        $ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}hvacb_bookings
                  WHERE business_id = %d AND id > %d AND is_test = 0 AND is_enquiry = 0
                    AND status = 'success' AND fulfilment_status = 'completed' AND email_verified = 1
                  ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
                (int) BusinessContext::business_id(),
                max( 0, $cursor ),
                $limit
            )
        );
        return array_values( array_map( 'intval', (array) $ids ) );
    }

    /**
     * One slice of the daily scan.
     *
     * @return array{next:int,done:bool,checked:int,fired:int,skipped:int}
     */
    public static function scan( int $cursor, int $limit ): array {
        $result   = array( 'next' => 0, 'done' => true, 'checked' => 0, 'fired' => 0, 'skipped' => 0 );
        $settings = self::settings();
        if ( empty( $settings['enabled'] ) ) {
            return $result;
        }
        $limit = max( 1, min( 200, $limit ) );
        $ids   = self::booking_ids( $cursor, $limit );
        $repo  = new BookingRepository();
        $today = current_time( 'Y-m-d' );
        $last  = 0;
        foreach ( $ids as $id ) {
            $last    = $id;
            $booking = $repo->find( $id );
            if ( ! is_array( $booking ) ) {
                continue;
            }
            foreach ( ServiceReturn::rows( $booking ) as $row ) {
                ++$result['checked'];
                $decision = ServiceDueRules::decide( $row, $today, (int) $settings['lead_days'] );
                if ( empty( $decision['send'] ) || ! self::send( $booking, $row ) ) {
                    ++$result['skipped'];
                    continue;
                }
                ++$result['fired'];
            }
        }
        $done           = count( $ids ) < $limit;
        $result['next'] = $done ? 0 : $last;
        $result['done'] = $done;
        return $result;
    }

    /**
     * Send one reminder, or decline to.
     *
     * The ledger key is claimed before wp_mail, not after: if the claim and the
     * send cannot both be guaranteed, a missed reminder is the safer failure. A
     * transport failure is visible in the Bit SMTP log.
     */
    private static function send( array $booking, array $row ): bool {
        $email = strtolower( sanitize_email( (string) ( $booking['customer_email'] ?? '' ) ) );
        if ( ! is_email( $email ) ) {
            return false;
        }
        // The customer's own choice outranks the owner's switch and every interval.
        if ( ServiceReminderOptOut::opted_out( $email ) ) {
            return false;
        }
        // Nobody with an unresolved complaint is chased for another booking.
        if ( EngagementCoordinator::marketing_recovery_pause( $email ) ) {
            return false;
        }
        $key = EngagementTriggers::dedupe_key(
            self::PROGRAM,
            ServiceDueRules::dedupe_parts( (int) ( $booking['id'] ?? 0 ), $row )
        );
        if ( '' === $key || EngagementLedger::sent( $key ) ) {
            return false;
        }
        // Several saved units due together go out as one message.
        $others = ! empty( $row['unit'] ) ? self::also_due( $email, (int) $booking['id'], $row ) : array();
        $row['also'] = array_column( $others, 'row' );
        $mail = ServiceDueEmail::build( $booking, $row, CampaignBuilder::brand() );
        if ( ! is_array( $mail ) ) {
            return false;
        }
        /* translators: %s: service name */
        $title = sprintf( __( 'Service reminder sent: %s', 'hvacb' ), (string) ( $row['name'] ?? '' ) );
        if ( ! EngagementLedger::claim( $key, self::PROGRAM, $title, (int) ( $booking['id'] ?? 0 ) ) ) {
            return false;
        }
        // Claim what this message also covers, so none of it is sent a second time.
        foreach ( $others as $other ) {
            EngagementLedger::claim( $other['key'], self::PROGRAM, $title, $other['booking'] );
        }
        return (bool) wp_mail(
            $email,
            (string) $mail['subject'],
            (string) $mail['html'],
            array( 'Content-Type: text/html; charset=UTF-8' )
        );
    }

    /**
     * Other services of saved units, for the same customer, that are due now and not yet reminded.
     *
     * @return array<int,array{row:array,key:string,booking:int}>
     */
    private static function also_due( string $email, int $current, array $primary ): array {
        global $wpdb;
        $ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}hvacb_bookings
                  WHERE business_id = %d AND customer_email = %s AND is_test = 0 AND is_enquiry = 0
                    AND status = 'success' AND fulfilment_status = 'completed' AND email_verified = 1
                  ORDER BY id DESC LIMIT 30", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
                (int) BusinessContext::business_id(),
                $email
            )
        );
        $repo     = new BookingRepository();
        $settings = self::settings();
        $today    = current_time( 'Y-m-d' );
        $seen     = array( (int) $primary['product_id'] . '|' . $primary['unit'] => true );
        $out      = array();
        foreach ( array_map( 'intval', (array) $ids ) as $id ) {
            $booking = $repo->find( $id );
            if ( ! is_array( $booking ) ) {
                continue;
            }
            foreach ( ServiceReturn::rows( $booking ) as $row ) {
                $same = (int) $row['product_id'] . '|' . ( $row['unit'] ?? '' );
                if ( ( $id === $current && (int) $row['product_id'] === (int) $primary['product_id'] ) || empty( $row['unit'] ) || isset( $seen[ $same ] )
                    || empty( ServiceDueRules::decide( $row, $today, (int) $settings['lead_days'] )['send'] ) ) {
                    continue;
                }
                $key = EngagementTriggers::dedupe_key( self::PROGRAM, ServiceDueRules::dedupe_parts( $id, $row ) );
                if ( '' === $key || EngagementLedger::sent( $key ) ) {
                    continue;
                }
                $seen[ $same ] = true;
                $out[]         = array( 'row' => $row, 'key' => $key, 'booking' => $id );
                if ( count( $out ) >= 9 ) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * What the next run would do, without sending anything.
     *
     * @param int $limit Bookings to look at.
     */
    public static function preview( int $limit = 50 ): array {
        $settings = self::settings();
        $limit    = max( 1, min( 200, $limit ) );
        $ids      = self::booking_ids( 0, $limit );
        $repo     = new BookingRepository();
        $today    = current_time( 'Y-m-d' );
        $would    = array();
        $reasons  = array();
        $checked  = 0;
        foreach ( $ids as $id ) {
            $booking = $repo->find( $id );
            if ( ! is_array( $booking ) ) {
                continue;
            }
            foreach ( ServiceReturn::rows( $booking ) as $row ) {
                ++$checked;
                $decision = ServiceDueRules::decide( $row, $today, (int) $settings['lead_days'] );
                $reason   = (string) $decision['reason'];
                if ( empty( $decision['send'] ) ) {
                    $reasons[ $reason ] = (int) ( $reasons[ $reason ] ?? 0 ) + 1;
                    continue;
                }
                if ( ServiceReminderOptOut::opted_out( (string) ( $booking['customer_email'] ?? '' ) ) ) {
                    $reasons['customer_asked_us_not_to'] = (int) ( $reasons['customer_asked_us_not_to'] ?? 0 ) + 1;
                    continue;
                }
                $key = EngagementTriggers::dedupe_key(
                    self::PROGRAM,
                    ServiceDueRules::dedupe_parts( (int) $booking['id'], $row )
                );
                if ( EngagementLedger::sent( $key ) ) {
                    $reasons['already_sent'] = (int) ( $reasons['already_sent'] ?? 0 ) + 1;
                    continue;
                }
                if ( count( $would ) < 25 ) {
                    $would[] = array(
                        'booking'  => (string) ( $booking['booking_id'] ?? '' ),
                        'service'  => (string) ( $row['name'] ?? '' ),
                        'due'      => (string) ( $row['due'] ?? '' ),
                        'days'     => $decision['days'],
                        'state'    => (string) ( $row['state'] ?? '' ),
                    );
                }
            }
        }
        return array(
            'success'         => true,
            'enabled'         => (bool) $settings['enabled'],
            'lead_days'       => (int) $settings['lead_days'],
            'today'           => $today,
            'bookings_looked_at' => count( $ids ),
            'services_checked' => $checked,
            'would_send_now'  => count( $would ),
            'examples'        => $would,
            'skipped_because' => $reasons,
            'rules'           => ServiceDueRules::smoke(),
            'opted_out_count' => count( ServiceReminderOptOut::all() ),
            'no_email_sent'   => true,
            'note'            => 'Nothing was sent. While the reminder is off, the daily scan does not include it at all.',
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        wp_register_ability( 'hvacb-marketing/preview-service-reminders', array(
            'label'       => 'Preview the service reminders',
            'description' => 'Read-only. Shows whether the service reminder is on, how many days ahead it sends, '
                . 'which services would be reminded now, and why the rest were skipped. Sends nothing.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => static function (): bool {
                return current_user_can( 'hvacb_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::preview( isset( $input['limit'] ) ? (int) $input['limit'] : 50 );
            },
            'input_schema' => array(
                'type'       => 'object',
                'properties' => array(
                    'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai'     => array(
                    'tab_group'       => 'other',
                    'sub_group'       => 'hvacb-marketing',
                    'sub_group_label' => 'HVACB Marketing',
                ),
                'mcp'         => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );

        wp_register_ability( 'hvacb-marketing/set-service-reminders', array(
            'label'       => 'Turn the service reminder on or off',
            'description' => 'The business owner\'s decision. Turning it on starts sending a reminder to customers '
                . 'whose service is due, so it needs the exact confirmation phrase. Preview it first.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => static function (): bool {
                return current_user_can( 'hvacb_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                $enable = ! empty( $input['enabled'] );
                if ( $enable && 'SEND SERVICE REMINDERS TO MY CUSTOMERS' !== (string) ( $input['confirm'] ?? '' ) ) {
                    return array( 'success' => false, 'error' => 'exact_confirmation_required' );
                }
                $saved = self::save( $enable, isset( $input['lead_days'] ) ? (int) $input['lead_days'] : ServiceDueRules::DEFAULT_LEAD );
                return array(
                    'success'   => true,
                    'enabled'   => $saved['enabled'],
                    'lead_days' => $saved['lead_days'],
                    'note'      => $saved['enabled']
                        ? 'On. The daily scan will send reminders from its next run. Preview first if you have not.'
                        : 'Off. The daily scan no longer looks at service reminders at all.',
                );
            },
            'input_schema' => array(
                'type'       => 'object',
                'properties' => array(
                    'enabled'   => array( 'type' => 'boolean' ),
                    'lead_days' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 30 ),
                    'confirm'   => array( 'type' => 'string', 'maxLength' => 64 ),
                ),
                'required'             => array( 'enabled' ),
                'additionalProperties' => false,
            ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai'     => array(
                    'tab_group'       => 'other',
                    'sub_group'       => 'hvacb-marketing',
                    'sub_group_label' => 'HVACB Marketing',
                ),
                'mcp'         => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
