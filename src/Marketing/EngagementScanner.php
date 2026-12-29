<?php
/**
 * The once-a-day engagement scan.
 *
 * It owns the shared plumbing only: the schedule, an overlap lock, a batch size,
 * a time budget and a resumable cursor per program. It knows nothing about any
 * card. Each card adds its own source with the hvacb_engagement_scan_sources
 * filter, so a card that is switched off costs one array lookup and no query.
 *
 * Shared hosting first: a run stops at the batch size or the time budget,
 * whichever comes first, and resumes from the stored cursor on the next run.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class EngagementScanner {

    const CRON   = 'hvacb_engagement_daily';
    const FILTER = 'hvacb_engagement_scan_sources';
    const CURSOR = 'hvacb_engagement_cursor_v1';
    const RESULT = 'hvacb_engagement_last_run_v1';
    const LOCK   = 'hvacb_engagement_scan_lock_v1';

    /** Rows one program may examine in a single run. */
    const BATCH = 50;

    /** Seconds one run may spend across every program. */
    const BUDGET = 20.0;

    public static function register(): void {
        add_action( self::CRON, array( __CLASS__, 'run' ) );
        self::schedule();
    }

    /**
     * Daily, early morning in the business's own timezone. Deactivation clears
     * HVACB's recurring jobs, so this re-schedules itself on the next load.
     */
    public static function schedule(): void {
        if ( wp_next_scheduled( self::CRON ) ) {
            return;
        }
        $first = time() + DAY_IN_SECONDS;
        try {
            $first = ( new \DateTimeImmutable( 'tomorrow 03:20', wp_timezone() ) )->getTimestamp();
        } catch ( \Exception $e ) {
            $first = time() + DAY_IN_SECONDS;
        }
        wp_schedule_event( $first, 'daily', self::CRON );
    }

    /**
     * The scan sources, keyed by program.
     *
     * A source is called with ( int $cursor, int $limit ) and must return
     * array( 'next' => int, 'done' => bool, 'checked' => int, 'fired' => int,
     * 'skipped' => int ). It must never send more than $limit emails in one
     * call, and it must claim the ledger key before each send.
     *
     * @return array<string,callable>
     */
    public static function sources(): array {
        $sources = apply_filters( self::FILTER, array() );
        return is_array( $sources ) ? $sources : array();
    }

    /**
     * One pass over every registered source.
     *
     * @return array The run summary, also stored for the owner's screens.
     */
    public static function run(): array {
        $started = microtime( true );
        $summary = array(
            'started_at'    => current_time( 'mysql', true ),
            'programs'      => array(),
            'checked'       => 0,
            'fired'         => 0,
            'skipped'       => 0,
            'stopped_early' => false,
            'seconds'       => 0.0,
        );
        if ( get_transient( self::LOCK ) ) {
            $summary['skipped_run'] = 'already_running';
            return $summary;
        }
        set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );

        $cursors = get_option( self::CURSOR, array() );
        $cursors = is_array( $cursors ) ? $cursors : array();

        foreach ( self::sources() as $program => $source ) {
            $program = (string) $program;
            if ( ! EngagementTriggers::supports( $program ) || ! is_callable( $source ) ) {
                continue;
            }
            if ( EngagementTriggers::out_of_time( $started, microtime( true ), self::BUDGET ) ) {
                $summary['stopped_early'] = true;
                break;
            }
            $cursor = isset( $cursors[ $program ] ) ? max( 0, (int) $cursors[ $program ] ) : 0;
            try {
                $outcome = $source( $cursor, self::BATCH );
            } catch ( \Throwable $e ) {
                // One broken source must not stop the others, and must not
                // move its own cursor past rows it never looked at.
                $summary['programs'][ $program ] = array( 'error' => 'source_failed' );
                continue;
            }
            if ( ! is_array( $outcome ) ) {
                $summary['programs'][ $program ] = array( 'error' => 'source_returned_nothing' );
                continue;
            }
            $cursors[ $program ]            = max( 0, (int) ( $outcome['next'] ?? 0 ) );
            $checked                        = max( 0, (int) ( $outcome['checked'] ?? 0 ) );
            $fired                          = max( 0, (int) ( $outcome['fired'] ?? 0 ) );
            $skipped                        = max( 0, (int) ( $outcome['skipped'] ?? 0 ) );
            $summary['programs'][ $program ] = array(
                'checked' => $checked,
                'fired'   => $fired,
                'skipped' => $skipped,
                'done'    => ! empty( $outcome['done'] ),
                'cursor'  => $cursors[ $program ],
            );
            $summary['checked'] += $checked;
            $summary['fired']   += $fired;
            $summary['skipped'] += $skipped;
        }

        update_option( self::CURSOR, $cursors, false );
        delete_transient( self::LOCK );
        $summary['seconds'] = round( microtime( true ) - $started, 3 );
        update_option( self::RESULT, $summary, false );
        return $summary;
    }

    /** Read-only state for the owner's screens and for QA. */
    public static function status(): array {
        $last = get_option( self::RESULT, array() );
        $next = wp_next_scheduled( self::CRON );
        return array(
            'scheduled'     => (bool) $next,
            'next_run_utc'  => $next ? gmdate( 'Y-m-d H:i:s', (int) $next ) : '',
            'batch_size'    => self::BATCH,
            'budget_seconds' => self::BUDGET,
            'sources'       => array_keys( self::sources() ),
            'cursors'       => (array) get_option( self::CURSOR, array() ),
            'last_run'      => is_array( $last ) ? $last : array(),
            'locked'        => (bool) get_transient( self::LOCK ),
        );
    }
}
