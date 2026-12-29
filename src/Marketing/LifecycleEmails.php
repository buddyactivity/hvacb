<?php
/**
 * Four customer-lifecycle campaigns: Welcome, thank-you after the first
 * booking, the second-booking nudge and the anniversary of the first booking.
 *
 * Each is one email, sent by a MailerPress workflow the owner approved. This
 * class only decides who is due and fires that workflow's custom event. It
 * joins the shared daily scan (EngagementScanner), so a card that is not live
 * costs one option read and no query.
 *
 * Before an event fires, EngagementTriggers::decide() must allow it: the owner
 * asked for the card, its workflow is approved and live, the contact is
 * verified and subscribed, there is no open complaint, and this exact signal
 * is not already in the send ledger. The ledger key is claimed before the
 * event, so a retry can never send a second email.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class LifecycleEmails {

    public static function register(): void {
        add_filter( EngagementScanner::FILTER, array( __CLASS__, 'add_sources' ) );
    }

    /**
     * A source per card, only for cards that are live.
     *
     * @param mixed $sources
     * @return array<string,callable>
     */
    public static function add_sources( $sources ): array {
        $sources = is_array( $sources ) ? $sources : array();
        if ( ! MarketingSync::active() ) {
            return $sources;
        }
        foreach ( LifecycleRules::PROGRAMS as $program ) {
            if ( self::live( $program ) ) {
                $sources[ $program ] = static function ( int $cursor, int $limit ) use ( $program ): array {
                    return self::scan( $program, $cursor, $limit );
                };
            }
        }
        return $sources;
    }

    /** The owner asked for it and its approved workflow is switched on. */
    public static function live( string $program ): bool {
        return MarketingPrograms::requested( $program )
            && 'active' === (string) MarketingPrograms::status( $program )['state'];
    }

    private static function listener_attached( string $hook ): bool {
        return class_exists( '\MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger' )
            && false !== has_action( $hook, array(
                \MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger::class, 'handleCustomHook',
            ) );
    }

    /**
     * One slice of the daily scan: subscribed contacts after $cursor, by id.
     *
     * @return array{next:int,done:bool,checked:int,fired:int,skipped:int}
     */
    public static function scan( string $program, int $cursor, int $limit ): array {
        global $wpdb;
        $result = array( 'next' => 0, 'done' => true, 'checked' => 0, 'fired' => 0, 'skipped' => 0 );
        $hook   = EngagementTriggers::hook( $program );
        if ( '' === $hook || ! self::live( $program ) || ! self::listener_attached( $hook ) ) {
            return $result;
        }
        // What this card sends today: one entry per message. A one-off with nothing due sends nothing and costs no query.
        $today = current_time( 'Y-m-d' );
        $jobs  = self::jobs( $program, $today );
        if ( ! $jobs ) {
            return $result;
        }
        $limit = max( 1, min( 200, $limit ) );
        $c     = $wpdb->prefix . 'mailerpress_contact';
        $f     = $wpdb->prefix . 'mailerpress_contact_custom_fields';
        $rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT contact_id, email, created_at FROM {$c}
                  WHERE contact_id > %d AND subscription_status = 'subscribed'
                  ORDER BY contact_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix
                max( 0, $cursor ),
                $limit
            ),
            ARRAY_A
        );
        $rows = is_array( $rows ) ? $rows : array();
        if ( ! $rows ) {
            return $result;
        }
        $ids    = array_map( 'intval', array_column( $rows, 'contact_id' ) );
        $marks  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $fields = array();
        $found  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT contact_id, field_key, field_value FROM {$f}
                  WHERE contact_id IN ({$marks})
                    AND field_key IN ('hvacb_customer','total_bookings','first_booking_date','last_visit_date','has_upcoming_booking')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholder list are built here
                $ids
            ),
            ARRAY_A
        );
        foreach ( (array) $found as $row ) {
            $fields[ (int) $row['contact_id'] ][ (string) $row['field_key'] ] = (string) $row['field_value'];
        }
        $last  = 0;
        foreach ( $rows as $row ) {
            $id   = (int) $row['contact_id'];
            $last = $id;
            ++$result['checked'];
            $own = $fields[ $id ] ?? array();
            if ( 'yes' !== ( $own['hvacb_customer'] ?? '' ) ) {
                ++$result['skipped'];
                continue;
            }
            foreach ( $jobs as $job ) {
                $parts = LifecycleRules::signal( $program, array(
                    'today'              => $today,
                    'joined_on'          => substr( (string) $row['created_at'], 0, 10 ),
                    'total_bookings'     => (int) ( $own['total_bookings'] ?? 0 ),
                    'first_booking_date' => (string) ( $own['first_booking_date'] ?? '' ),
                    'last_visit_date'    => (string) ( $own['last_visit_date'] ?? '' ),
                    'has_upcoming'       => 'yes' === ( $own['has_upcoming_booking'] ?? '' ),
                    'send_on'            => (string) $job['send_on'],
                    'occasion_id'        => (string) $job['occasion_id'],
                ), 'c' . $id );
                if ( ! $parts ) {
                    ++$result['skipped'];
                    continue;
                }
                if ( self::fire( $program, strtolower( trim( (string) $row['email'] ) ), $parts, (array) $job['data'] ) ) {
                    ++$result['fired'];
                } else {
                    ++$result['skipped'];
                }
            }
        }
        $done           = count( $rows ) < $limit;
        $result['next'] = $done ? 0 : $last;
        $result['done'] = $done;
        return $result;
    }

    /**
     * What a card sends today, as a list of messages. Cards that follow the customer have one;
     * the new-service card has one once a service and a day are chosen; the seasonal card has
     * one for each occasion whose day it is. Each carries the details its email shows.
     *
     * @return array<int,array{send_on:string,occasion_id:string,data:array<string,array{value:string}>}>
     */
    private static function jobs( string $program, string $today ): array {
        if ( 'occasions' === $program ) {
            $jobs = array();
            foreach ( OccasionCalendar::due() as $o ) {
                $jobs[] = array(
                    'send_on'     => (string) $o['on'],
                    'occasion_id' => (string) $o['id'],
                    'data'        => array(
                        'occasion_name'     => array( 'value' => (string) $o['name'] ),
                        'occasion_greeting' => array( 'value' => (string) $o['greeting'] ),
                    ),
                );
            }
            return $jobs;
        }
        if ( 'service_announcement' === $program ) {
            $on = OneOffDates::get( $program );
            $sv = OneOffDates::announcement();
            if ( '' === $on || '' === $sv['name'] ) {
                return array();
            }
            return array( array(
                'send_on'     => $on,
                'occasion_id' => '',
                'data'        => array(
                    'service_name' => array( 'value' => $sv['name'] ),
                    'service_note' => array( 'value' => $sv['note'] ),
                ),
            ) );
        }
        return array( array( 'send_on' => '', 'occasion_id' => '', 'data' => array() ) );
    }

    /**
     * Fire one card's event for one customer, or decline to. Claims the
     * ledger key first, so a failure later can only miss an email, never
     * send a second one.
     */
    public static function fire( string $program, string $email, array $parts, array $data = array() ): bool {
        $hook = EngagementTriggers::hook( $program );
        $key  = EngagementTriggers::dedupe_key( $program, $parts );
        if ( '' === $hook || '' === $key || ! is_email( $email ) ) {
            return false;
        }
        $contact  = MarketingSync::state_for( $email );
        $decision = EngagementTriggers::decide( array(
            'program'        => $program,
            'valid_email'    => true,
            'already_sent'   => EngagementLedger::sent( $key ),
            'requested'      => MarketingPrograms::requested( $program ),
            'workflow_ready' => self::live( $program ) && self::listener_attached( $hook ),
            'verified'       => ! empty( $contact['verified'] ),
            'subscribed'     => ! empty( $contact['subscribed'] ),
            'open_case'      => EngagementCoordinator::marketing_recovery_pause( $email ),
            'card_ready'     => true,
        ) );
        if ( empty( $decision['allow'] ) ) {
            return false;
        }
        if ( ! EngagementLedger::claim( $key, $program, __( 'Campaign email started', 'hvacb' ) ) ) {
            return false;
        }
        if ( $data ) {
            do_action( $hook, $email, $data ); // The second argument becomes merge tags in the email, such as {{occasion_name}}.
        } else {
            do_action( $hook, $email );
        }
        return true;
    }
}
