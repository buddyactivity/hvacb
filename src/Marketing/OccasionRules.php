<?php
/**
 * When each seasonal or holiday message is due, as pure rules.
 *
 * An occasion has a name, a day, a short greeting and an on/off switch. It either
 * repeats every year on that day (New Year, Christmas) or happens once on the exact
 * day the owner gave (a festival whose date moves). Nothing here touches WordPress,
 * the database or email, so every rule is unit tested on a plain PHP binary.
 *
 * Like the other one-off cards, an occasion goes out on its day and for two days
 * after, in case a daily run was missed. The send ledger stops a second email.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class OccasionRules {

    /** The most occasions an owner can keep, so the daily scan stays small. */
    const MAX = 24;

    const NAME_MAX     = 60;
    const GREETING_MAX = 280;

    /** Whether $date is a real Y-m-d. */
    public static function valid_date( string $date ): bool {
        return null !== LifecycleRules::days_between( $date, $date );
    }

    /**
     * Clean one occasion from raw input. Returns array() when it is not usable.
     *
     * @param array $in Raw values: name, date, repeat, greeting, enabled, id.
     * @return array{id:string,name:string,date:string,repeat:bool,greeting:string,enabled:bool}|array{}
     */
    public static function clean( array $in ): array {
        $name     = trim( preg_replace( '/\s+/', ' ', (string) ( $in['name'] ?? '' ) ) );
        $date     = trim( (string) ( $in['date'] ?? '' ) );
        $greeting = trim( preg_replace( '/[ \t]+/', ' ', (string) ( $in['greeting'] ?? '' ) ) );
        if ( strlen( $name ) < 2 || ! self::valid_date( $date ) ) {
            return array();
        }
        if ( function_exists( 'mb_substr' ) ) {
            $name     = mb_substr( $name, 0, self::NAME_MAX );
            $greeting = mb_substr( $greeting, 0, self::GREETING_MAX );
        } else {
            $name     = substr( $name, 0, self::NAME_MAX );
            $greeting = substr( $greeting, 0, self::GREETING_MAX );
        }
        $id = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $in['id'] ?? '' ) ) );
        return array(
            'id'       => '' !== $id ? substr( $id, 0, 16 ) : '',
            'name'     => $name,
            'date'     => $date,
            'repeat'   => ! empty( $in['repeat'] ),
            'greeting' => $greeting,
            'enabled'  => ! array_key_exists( 'enabled', $in ) || ! empty( $in['enabled'] ),
        );
    }

    /** The day this occasion falls on in $year. A 29 February is kept on 28 February in other years. */
    public static function day_in_year( string $date, int $year ): string {
        $month = (int) substr( $date, 5, 2 );
        $day   = (int) substr( $date, 8, 2 );
        if ( 2 === $month && 29 === $day && ! checkdate( 2, 29, $year ) ) {
            $day = 28;
        }
        return sprintf( '%04d-%02d-%02d', $year, $month, $day );
    }

    /**
     * The days an occasion counts as "today" for: the day itself and the window after it.
     *
     * @return string[] Y-m-d values, newest year first.
     */
    private static function candidates( array $item, string $today ): array {
        if ( empty( $item['repeat'] ) ) {
            return array( (string) $item['date'] );
        }
        $year = (int) substr( $today, 0, 4 );
        return array( self::day_in_year( (string) $item['date'], $year ), self::day_in_year( (string) $item['date'], $year - 1 ) );
    }

    /**
     * Occasions that are due today.
     *
     * @param array[] $items Saved occasions.
     * @return array[] Each: id, name, greeting, on (the Y-m-d it is being sent for).
     */
    public static function due( array $items, string $today ): array {
        $out = array();
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) || empty( $item['enabled'] ) || empty( $item['id'] ) ) {
                continue;
            }
            foreach ( self::candidates( $item, $today ) as $on ) {
                $gap = LifecycleRules::days_between( $on, $today );
                if ( null !== $gap && $gap >= 0 && $gap <= LifecycleRules::ONE_OFF_WINDOW_DAYS ) {
                    $out[] = array( 'id' => (string) $item['id'], 'name' => (string) $item['name'], 'greeting' => (string) $item['greeting'], 'on' => $on );
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Where an occasion stands, for the owner's screen.
     *
     * @return array{state:string,date:string} state is one of: off, next, upcoming, today, passed.
     *         date is the next day it goes out, or '' when it has passed and needs a new date.
     */
    public static function standing( array $item, string $today ): array {
        if ( empty( $item['enabled'] ) ) {
            return array( 'state' => 'off', 'date' => (string) ( $item['date'] ?? '' ) );
        }
        $gap = self::gap_to_next( $item, $today );
        if ( null === $gap ) {
            return array( 'state' => 'passed', 'date' => '' );
        }
        $next = gmdate( 'Y-m-d', (int) strtotime( $today . ' UTC' ) + $gap * 86400 );
        if ( 0 === $gap ) {
            return array( 'state' => 'today', 'date' => $next );
        }
        return array( 'state' => ! empty( $item['repeat'] ) ? 'next' : 'upcoming', 'date' => $next );
    }

    /** Whole days until it next goes out, or null when a one-time day has passed. */
    private static function gap_to_next( array $item, string $today ): ?int {
        if ( empty( $item['repeat'] ) ) {
            $gap = LifecycleRules::days_between( $today, (string) $item['date'] );
            return ( null !== $gap && $gap >= -LifecycleRules::ONE_OFF_WINDOW_DAYS ) ? max( 0, $gap ) : null;
        }
        $year = (int) substr( $today, 0, 4 );
        foreach ( array( $year, $year + 1 ) as $y ) {
            $gap = LifecycleRules::days_between( $today, self::day_in_year( (string) $item['date'], $y ) );
            if ( null !== $gap && $gap >= -LifecycleRules::ONE_OFF_WINDOW_DAYS ) {
                return max( 0, $gap );
            }
        }
        return null;
    }
}
