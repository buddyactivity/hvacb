<?php
/**
 * The review follow-up: one nudge per booking, and only to people who never
 * opened the invitation they already had.
 *
 * Reputation\Feedback already appends a signed "Share your experience" link to
 * the completed email, and records invite_shown the moment that page loads.
 * So a booking with no reputation event at all is a customer who never opened
 * it, and that is the only customer followed up here. The link is built by
 * Feedback::link(), not rebuilt, so there is one signed-link implementation and
 * one expiry rule.
 *
 * Five things stop it, strongest first: the customer's own choice; the
 * reputation feature being switched off; a reputation event on the booking;
 * the age window in ReviewNudgeRules; and the owner's switch here. It is off
 * until the owner turns it on.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessContext;
use HVACB\Reputation\ChoiceLibrary;
use HVACB\Reputation\Feedback;
use HVACB\Reputation\Settings as ReputationSettings;

defined( 'ABSPATH' ) || exit;

final class ReviewNudges {

    const OPTION  = 'hvacb_review_nudges_v1';
    const PROGRAM = ReviewNudgeRules::PROGRAM;

    public static function register(): void {
        add_filter( EngagementScanner::FILTER, array( __CLASS__, 'add_source' ) );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    /** @return array{enabled:bool,lead_days:int,daily_cap:int} */
    public static function settings(): array {
        return ReviewNudgeRules::settings( get_option( self::OPTION, array() ) );
    }

    /** @return array{enabled:bool,lead_days:int,daily_cap:int} The settings as saved. */
    public static function save( bool $enabled, int $lead_days, int $daily_cap ): array {
        $settings = ReviewNudgeRules::settings( array(
            'enabled'   => $enabled,
            'lead_days' => $lead_days,
            'daily_cap' => $daily_cap,
        ) );
        update_option( self::OPTION, $settings, false );
        return $settings;
    }

    /** True only when the whole chain is on: the owner here, and reputation itself. */
    public static function live(): bool {
        if ( ! self::settings()['enabled'] ) {
            return false;
        }
        $reputation = ReputationSettings::get();
        return is_array( $reputation ) && ! empty( $reputation['enabled'] );
    }

    /**
     * Joins the daily scan only while it is really live, so a business that
     * does not want it pays for one option read and no query.
     *
     * @param mixed $sources
     * @return array<string,callable>
     */
    public static function add_source( $sources ): array {
        $sources = is_array( $sources ) ? $sources : array();
        if ( self::live() ) {
            $sources[ self::PROGRAM ] = array( __CLASS__, 'scan' );
        }
        return $sources;
    }

    /**
     * Candidates after $cursor, oldest first.
     *
     * The LEFT JOIN is the whole point: a booking with any reputation event is
     * a customer who opened the invitation, and is excluded in SQL rather than
     * fetched and then discarded.
     *
     * @return array<int,array{id:int,completed_on:string}>
     */
    private static function candidates( int $cursor, int $limit ): array {
        global $wpdb;
        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT b.id AS id, DATE(b.completed_at) AS completed_on
                   FROM {$wpdb->prefix}hvacb_bookings b
                   LEFT JOIN {$wpdb->prefix}hvacb_reputation_events e ON e.booking_id = b.id
                  WHERE b.business_id = %d AND b.id > %d
                    AND b.is_test = 0 AND b.is_enquiry = 0
                    AND b.status = 'success' AND b.fulfilment_status = 'completed'
                    AND b.email_verified = 1 AND b.completed_at IS NOT NULL
                    AND e.booking_id IS NULL
                  GROUP BY b.id
                  ORDER BY b.id ASC
                  LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix
                (int) BusinessContext::business_id(),
                max( 0, $cursor ),
                $limit
            ),
            ARRAY_A
        );
        $out = array();
        foreach ( (array) $rows as $row ) {
            $out[] = array(
                'id'           => (int) ( $row['id'] ?? 0 ),
                'completed_on' => (string) ( $row['completed_on'] ?? '' ),
            );
        }
        return $out;
    }

    /** How many follow-ups have already gone out today, against the owner's cap. */
    public static function sent_today(): int {
        return EngagementLedger::count_since( self::PROGRAM, gmdate( 'Y-m-d 00:00:00' ) );
    }

    /**
     * One slice of the daily scan.
     *
     * @return array{next:int,done:bool,checked:int,fired:int,skipped:int}
     */
    public static function scan( int $cursor, int $limit ): array {
        $result   = array( 'next' => 0, 'done' => true, 'checked' => 0, 'fired' => 0, 'skipped' => 0 );
        $settings = self::settings();
        if ( ! self::live() ) {
            return $result;
        }
        $limit = max( 1, min( 200, $limit ) );
        $rows  = self::candidates( $cursor, $limit );
        $today = current_time( 'Y-m-d' );
        $repo  = new BookingRepository();
        $cap   = (int) $settings['daily_cap'];
        $sent  = self::sent_today();
        $last  = 0;
        foreach ( $rows as $row ) {
            $last = (int) $row['id'];
            ++$result['checked'];
            // The cap stops the run, but the cursor still advances past the rows
            // already judged, so tomorrow resumes rather than starting over.
            if ( $sent >= $cap ) {
                ++$result['skipped'];
                continue;
            }
            $decision = ReviewNudgeRules::decide(
                array( 'completed_on' => (string) $row['completed_on'], 'engaged' => false ),
                $today,
                (int) $settings['lead_days']
            );
            if ( empty( $decision['send'] ) ) {
                ++$result['skipped'];
                continue;
            }
            $booking = $repo->find( (int) $row['id'] );
            if ( ! is_array( $booking ) || ! self::send( $booking ) ) {
                ++$result['skipped'];
                continue;
            }
            ++$result['fired'];
            ++$sent;
        }
        $done           = count( $rows ) < $limit;
        $result['next'] = $done ? 0 : $last;
        $result['done'] = $done;
        return $result;
    }

    /**
     * Send one follow-up, or decline to.
     *
     * The ledger key is claimed before wp_mail: if the claim and the send
     * cannot both be guaranteed, a missed follow-up is the safer failure.
     */
    private static function send( array $booking ): bool {
        $email = strtolower( sanitize_email( (string) ( $booking['customer_email'] ?? '' ) ) );
        if ( ! is_email( $email ) ) {
            return false;
        }
        // The customer's own choice outranks the owner's switch.
        if ( ServiceReminderOptOut::opted_out( $email, 'followups' ) ) {
            return false;
        }
        // Nobody with an unresolved complaint is asked for a public review.
        if ( EngagementCoordinator::marketing_recovery_pause( $email ) ) {
            return false;
        }
        // Feedback decides for itself whether this booking may be reviewed.
        if ( ! Feedback::eligible( $booking ) ) {
            return false;
        }
        $link = Feedback::link( $booking );
        if ( '' === $link ) {
            return false;
        }
        $key = EngagementTriggers::dedupe_key(
            self::PROGRAM,
            ReviewNudgeRules::dedupe_parts( (int) ( $booking['id'] ?? 0 ) )
        );
        if ( '' === $key || EngagementLedger::sent( $key ) ) {
            return false;
        }
        // The same service label the invitation used, so the two emails agree.
        $service = '';
        try {
            $service = (string) ChoiceLibrary::service( $booking );
        } catch ( \Throwable $ignored ) {
            $service = '';
        }
        $mail = ReviewNudgeEmail::build( $booking, $link, CampaignBuilder::brand(), $service );
        if ( ! is_array( $mail ) ) {
            return false;
        }
        $title = __( 'Review follow-up sent', 'hvacb' );
        if ( ! EngagementLedger::claim( $key, self::PROGRAM, $title, (int) ( $booking['id'] ?? 0 ) ) ) {
            return false;
        }
        return (bool) wp_mail(
            $email,
            (string) $mail['subject'],
            (string) $mail['html'],
            array( 'Content-Type: text/html; charset=UTF-8' )
        );
    }

    /**
     * What the next run would do, without sending anything.
     *
     * @param int $limit Candidates to look at.
     */
    public static function preview( int $limit = 100 ): array {
        $settings   = self::settings();
        $limit      = max( 1, min( 200, $limit ) );
        $rows       = self::candidates( 0, $limit );
        $today      = current_time( 'Y-m-d' );
        $reputation = ReputationSettings::get();
        $would      = array();
        $reasons    = array();
        foreach ( $rows as $row ) {
            $decision = ReviewNudgeRules::decide(
                array( 'completed_on' => (string) $row['completed_on'], 'engaged' => false ),
                $today,
                (int) $settings['lead_days']
            );
            if ( empty( $decision['send'] ) ) {
                $reason             = (string) $decision['reason'];
                $reasons[ $reason ] = (int) ( $reasons[ $reason ] ?? 0 ) + 1;
                continue;
            }
            if ( count( $would ) < 25 ) {
                $would[] = array(
                    'booking_row_id' => (int) $row['id'],
                    'completed_on'   => (string) $row['completed_on'],
                    'days_ago'       => $decision['age'],
                );
            }
        }
        $eligible = count( $rows ) - array_sum( $reasons );
        return array(
            'success'                   => true,
            'enabled'                   => (bool) $settings['enabled'],
            'reputation_feature_on'     => is_array( $reputation ) && ! empty( $reputation['enabled'] ),
            'live'                      => self::live(),
            'lead_days'                 => (int) $settings['lead_days'],
            'daily_cap'                 => (int) $settings['daily_cap'],
            'today'                     => $today,
            'never_opened_the_invite'   => count( $rows ),
            'eligible_now'              => $eligible,
            'would_send_in_next_run'    => min( $eligible, (int) $settings['daily_cap'] ),
            'already_sent_today'        => self::sent_today(),
            'examples'                  => $would,
            'skipped_because'           => $reasons,
            'rules'                     => ReviewNudgeRules::smoke(),
            'opted_out_count'           => count( ServiceReminderOptOut::all() ),
            'no_email_sent'             => true,
            'note'                      => 'Nothing was sent. Customers who opened the invitation are excluded in SQL, '
                . 'so they never appear here. The daily cap is what stops a backlog going out all at once.',
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        $meta = static function ( bool $readonly ): array {
            return array(
                'show_in_rest' => true,
                'acrossai'     => array(
                    'tab_group'       => 'other',
                    'sub_group'       => 'hvacb-marketing',
                    'sub_group_label' => 'HVACB Marketing',
                ),
                'mcp'         => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => true ),
            );
        };
        $perm = static function (): bool {
            return current_user_can( 'hvacb_manage_campaigns' );
        };

        wp_register_ability( 'hvacb-marketing/preview-review-followups', array(
            'label'       => 'Preview the review follow-ups',
            'description' => 'Read-only. Shows how many customers never opened the review invitation they were '
                . 'already sent, which of them are inside the age window, and what the next run would do. Sends nothing.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => $perm,
            'execute_callback' => static function ( array $input = array() ): array {
                return self::preview( isset( $input['limit'] ) ? (int) $input['limit'] : 100 );
            },
            'input_schema' => array(
                'type'       => 'object',
                'properties' => array(
                    'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta'          => $meta( true ),
        ) );

        wp_register_ability( 'hvacb-marketing/set-review-followups', array(
            'label'       => 'Turn the review follow-up on or off',
            'description' => 'The business owner\'s decision. Turning it on starts asking customers for a review a '
                . 'second time, so it needs the exact confirmation phrase. Preview it first, and check the daily cap: '
                . 'a business with a backlog of finished jobs has many customers inside the window at once.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => $perm,
            'execute_callback' => static function ( array $input = array() ): array {
                $enable = ! empty( $input['enabled'] );
                if ( $enable && 'SEND REVIEW FOLLOWUPS TO MY CUSTOMERS' !== (string) ( $input['confirm'] ?? '' ) ) {
                    return array( 'success' => false, 'error' => 'exact_confirmation_required' );
                }
                $saved = self::save(
                    $enable,
                    isset( $input['lead_days'] ) ? (int) $input['lead_days'] : ReviewNudgeRules::DEFAULT_LEAD,
                    isset( $input['daily_cap'] ) ? (int) $input['daily_cap'] : ReviewNudgeRules::DEFAULT_CAP
                );
                $reputation = ReputationSettings::get();
                $ready      = is_array( $reputation ) && ! empty( $reputation['enabled'] );
                return array(
                    'success'               => true,
                    'enabled'               => $saved['enabled'],
                    'lead_days'             => $saved['lead_days'],
                    'daily_cap'             => $saved['daily_cap'],
                    'reputation_feature_on' => $ready,
                    'live'                  => self::live(),
                    'note'                  => ! $saved['enabled']
                        ? 'Off. The daily scan no longer looks at review follow-ups at all.'
                        : ( $ready
                            ? 'On. The daily scan will send up to the daily cap from its next run.'
                            : 'Saved, but nothing will send: the review feature itself is switched off in Reputation settings.' ),
                );
            },
            'input_schema' => array(
                'type'       => 'object',
                'properties' => array(
                    'enabled'   => array( 'type' => 'boolean' ),
                    'lead_days' => array( 'type' => 'integer', 'minimum' => 2, 'maximum' => 21 ),
                    'daily_cap' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ),
                    'confirm'   => array( 'type' => 'string', 'maxLength' => 64 ),
                ),
                'required'             => array( 'enabled' ),
                'additionalProperties' => false,
            ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta'          => $meta( false ),
        ) );
    }
}
