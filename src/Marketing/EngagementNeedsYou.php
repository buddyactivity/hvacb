<?php
/**
 * "What do I need to do next?" for customer engagement.
 *
 * Nothing in the plugin answered that question. The state is spread across the
 * email designs, the six marketing programs, the two senders HVACB runs itself
 * and the reputation settings, and an owner had to visit four screens and know
 * what each one meant. This gathers it into one ordered list.
 *
 * It only reads. It decides nothing, sends nothing and changes nothing, so it
 * is safe to call from a screen render or from a read-only ability.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Notifications\EmailCatalogue;
use HVACB\Notifications\EmailRevisionPolicy;
use HVACB\Reputation\Settings as ReputationSettings;

defined( 'ABSPATH' ) || exit;

final class EngagementNeedsYou {
    /** Programs the owner retired; their jobs are done by HVACB's own reminder and follow-up. */
    public const RETIRED = array( 'repeat_bookings', 'reviews' );


    /** Highest first. The order an owner should work through them. */
    const URGENT = 30;
    const SOON   = 20;
    const IDEA   = 10;

    private static function admin( string $query ): string {
        return admin_url( 'admin.php?' . $query );
    }

    /**
     * Email designs the owner has been asked to approve and has not.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function pending_designs(): array {
        $out = array();
        foreach ( EmailRevisionPolicy::pending() as $key => $row ) {
            $entry = EmailCatalogue::get( (string) $key );
            $label = is_array( $entry ) ? (string) ( $entry['label'] ?? $key ) : (string) $key;
            $since = (string) ( $row['detected_at'] ?? '' );
            $out[] = array(
                'priority' => self::URGENT,
                'kind'     => 'email_design_waiting',
                'title'    => sprintf(
                    /* translators: %s: email name. */
                    __( 'Approve or keep the design for "%s"', 'hvacb' ),
                    $label
                ),
                'detail'   => '' !== $since
                    /* translators: %s: UTC date and time. */
                    ? sprintf( __( 'A new design has been waiting since %s UTC. The current one stays live until you decide.', 'hvacb' ), $since )
                    : __( 'A new design is waiting. The current one stays live until you decide.', 'hvacb' ),
                'url'      => self::admin( 'page=hvacb-marketing&tab=transactional' ),
                'action'   => __( 'Review it', 'hvacb' ),
            );
        }
        return $out;
    }

    /**
     * The two senders HVACB runs on its own, without MailerPress.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function direct_senders(): array {
        $out = array();

        $reminder = ServiceDueReminders::settings();
        if ( empty( $reminder['enabled'] ) ) {
            $out[] = array(
                'priority' => self::IDEA,
                'kind'     => 'service_reminder_off',
                'title'    => __( 'Service reminders are switched off', 'hvacb' ),
                'detail'   => __( 'Customers are not told when a service they already bought is due again. Preview it before switching it on. How long until each service is due is set per service in the Booking catalogue.', 'hvacb' ),
                'url'      => self::admin( 'page=hvacb-marketing&tab=transactional' ) . '#hvacb-senders',
                'action'   => __( 'Preview it', 'hvacb' ),
            );
        }

        $nudge      = ReviewNudges::settings();
        $reputation = ReputationSettings::get();
        $review_on  = is_array( $reputation ) && ! empty( $reputation['enabled'] );
        if ( ! $review_on ) {
            $out[] = array(
                'priority' => self::SOON,
                'kind'     => 'reputation_off',
                'title'    => __( 'The review feature is switched off', 'hvacb' ),
                'detail'   => __( 'Finished jobs are not inviting anyone to leave a review, so the follow-up cannot run either.', 'hvacb' ),
                'url'      => self::admin( 'page=hvacb-reputation' ),
                'action'   => __( 'Turn it on', 'hvacb' ),
            );
        } elseif ( empty( $nudge['enabled'] ) ) {
            $waiting = self::review_followup_waiting();
            $out[]   = array(
                'priority' => self::IDEA,
                'kind'     => 'review_followup_off',
                'title'    => __( 'Review follow-ups are switched off', 'hvacb' ),
                'detail'   => $waiting > 0
                    /* translators: %d: number of customers. */
                    ? sprintf(
                        _n(
                            '%d customer was invited to leave a review and never opened it. One follow-up is allowed per job.',
                            '%d customers were invited to leave a review and never opened it. One follow-up is allowed per job.',
                            $waiting,
                            'hvacb'
                        ),
                        $waiting
                    )
                    : __( 'Nobody is waiting for one right now.', 'hvacb' ),
                'url'      => self::admin( 'page=hvacb-marketing&tab=transactional' ) . '#hvacb-senders',
                'action'   => __( 'Preview it', 'hvacb' ),
            );
        }
        return $out;
    }

    /** How many customers the review follow-up would consider, or 0 on any doubt. */
    private static function review_followup_waiting(): int {
        try {
            $preview = ReviewNudges::preview( 200 );
            return is_array( $preview ) ? (int) ( $preview['eligible_now'] ?? 0 ) : 0;
        } catch ( \Throwable $ignored ) {
            return 0;
        }
    }

    /**
     * The six marketing programs, and only the ones that want attention.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function programs(): array {
        $programs = self::admin( 'page=hvacb-marketing&tab=programs' );
        $out      = array();
        foreach ( MarketingPrograms::definitions() as $key => $def ) {
            $status = MarketingPrograms::status( (string) $key );
            $state  = (string) ( $status['state'] ?? '' );
            $name   = (string) ( $def['name'] ?? $key );
            if ( 'active' === $state || 'not_requested' === $state ) {
                // Working, or the owner has not asked for it. Neither needs them.
                continue;
            }
            if ( in_array( (string) $key, self::RETIRED, true ) && ! in_array( $state, array( 'pause_required', 'needs_review' ), true ) ) {
                // Retired on 2 Dec 2026: the service reminder and review follow-up do these jobs
                // without needing marketing consent. Stay silent unless one is somehow still sending.
                continue;
            }
            $map = array(
                'pause_required' => array(
                    self::URGENT,
                    /* translators: %s: program name. */
                    __( '"%s" is still sending after being switched off', 'hvacb' ),
                    __( 'You withdrew this goal but its email workflow is still enabled or has queued jobs. This one is worth looking at now.', 'hvacb' ),
                ),
                'needs_review'   => array(
                    self::URGENT,
                    /* translators: %s: program name. */
                    __( 'Approve "%s" before it sends', 'hvacb' ),
                    __( 'The workflow is enabled but your approval is missing, so nothing will go out until you confirm the email, the rendering and the sender.', 'hvacb' ),
                ),
                'repair_needed'  => array(
                    self::SOON,
                    /* translators: %s: program name. */
                    __( '"%s" is linked to something that is no longer there', 'hvacb' ),
                    __( 'The saved workflow cannot be found. It needs linking again before it can be used.', 'hvacb' ),
                ),
                'paused'         => array(
                    self::SOON,
                    /* translators: %s: program name. */
                    __( '"%s" is paused', 'hvacb' ),
                    __( 'It is set up but not sending. Resume it when you are ready.', 'hvacb' ),
                ),
                'needs_setup'    => array(
                    self::SOON,
                    /* translators: %s: program name. */
                    __( '"%s" is set up but not sending yet', 'hvacb' ),
                    __( 'The email and its workflow are linked. Marketing shows exactly what is left, which is usually your own confirmation of the email, how it renders and the sender. Nothing goes out until you approve it.', 'hvacb' ),
                ),
                'requested'      => array(
                    self::SOON,
                    /* translators: %s: program name. */
                    __( '"%s" is waiting for its email', 'hvacb' ),
                    __( 'You asked for this goal. The next step is writing the email and linking it, which does not send anything.', 'hvacb' ),
                ),
            );
            if ( ! isset( $map[ $state ] ) ) {
                continue;
            }
            list( $priority, $title, $detail ) = $map[ $state ];
            $out[] = array(
                'priority' => $priority,
                'kind'     => 'program_' . $state,
                'program'  => (string) $key,
                'title'    => sprintf( $title, $name ),
                'detail'   => $detail,
                'url'      => $programs . '&program=' . rawurlencode( (string) $key ),
                'action'   => __( 'Open marketing', 'hvacb' ),
            );
        }
        return $out;
    }

    /**
     * Everything that wants the owner's attention, most pressing first.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function items(): array {
        return self::order( array_merge( self::pending_designs(), self::programs(), self::direct_senders() ) );
    }

    /**
     * Most pressing first, and stable: items of equal priority keep the order
     * they were gathered in, which is designs, then programs, then the senders
     * HVACB runs itself. Pure, so it can be tested on its own.
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>>
     */
    public static function order( array $items ): array {
        $items = array_values( $items );
        $keyed = array();
        foreach ( $items as $index => $item ) {
            // Descending priority, then ascending gathered order.
            $keyed[ $index ] = array( (int) ( $item['priority'] ?? 0 ), -$index );
        }
        uasort( $keyed, static function ( array $a, array $b ): int {
            return $b <=> $a;
        } );
        $sorted = array();
        foreach ( array_keys( $keyed ) as $index ) {
            $sorted[] = $items[ $index ];
        }
        return $sorted;
    }

    /** One line for a screen heading, plus the counts behind it. */
    public static function summary(): array {
        $items = self::items();
        $counts = array( 'urgent' => 0, 'soon' => 0, 'idea' => 0 );
        foreach ( $items as $item ) {
            if ( self::URGENT === (int) $item['priority'] ) {
                ++$counts['urgent'];
            } elseif ( self::SOON === (int) $item['priority'] ) {
                ++$counts['soon'];
            } else {
                ++$counts['idea'];
            }
        }
        if ( $counts['urgent'] > 0 ) {
            $line = _n( '%d thing needs you now', '%d things need you now', $counts['urgent'], 'hvacb' );
            $headline = sprintf( $line, $counts['urgent'] );
        } elseif ( $counts['soon'] > 0 ) {
            $line = _n( '%d thing is half set up', '%d things are half set up', $counts['soon'], 'hvacb' );
            $headline = sprintf( $line, $counts['soon'] );
        } elseif ( $counts['idea'] > 0 ) {
            $headline = __( 'Nothing needs you. There are a few things you could switch on.', 'hvacb' );
        } else {
            $headline = __( 'Nothing needs you.', 'hvacb' );
        }
        return array(
            'headline' => $headline,
            'counts'   => $counts,
            'total'    => count( $items ),
            'items'    => $items,
        );
    }

    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        wp_register_ability( 'hvacb-marketing/what-needs-me', array(
            'label'       => 'What needs the owner next, for customer engagement',
            'description' => 'Read-only. Gathers email designs waiting for approval, the state of the six marketing '
                . 'programs, and the two senders HVACB runs itself, into one list ordered by how pressing each is. '
                . 'Changes nothing and sends nothing.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => static function (): bool {
                return current_user_can( 'hvacb_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                $summary = self::summary();
                return array(
                    'success'         => true,
                    'headline'        => $summary['headline'],
                    'counts'          => $summary['counts'],
                    'total'           => $summary['total'],
                    'items'           => $summary['items'],
                    'no_data_changed' => true,
                    'no_email_sent'   => true,
                );
            },
            'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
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
    }
}