<?php
namespace HVACB\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A thin wrapper on WordPress's own Object Cache API. It never depends on a third-party
 * persistent-cache plugin (Redis Object Cache, Docket Cache, etc.) being
 * installed. It calls wp_cache_get()/wp_cache_set() either way. With
 * nothing extra installed, WordPress's default in-request cache still
 * collapses repeated calls within one page load. If a business's host
 * later adds a persistent backend, these same calls become persistent
 * across requests with zero code changes here.
 */
final class Cache {
    const GROUP = 'hvacb';

    /**
     * Get a cached value, computing and storing it via $callback on miss.
     *
     * @param string   $key      Cache key (unprefixed — GROUP separates HVACB's keys from everyone else's).
     * @param int      $ttl      Seconds to keep the value. 0 = no expiry (until explicitly invalidated).
     * @param callable $callback Produces the value on a cache miss.
     */
    public static function remember( string $key, int $ttl, callable $callback ) {
        $found = false;
        $value = wp_cache_get( $key, self::GROUP, false, $found );
        if ( false !== $found ) {
            return $value;
        }
        $value = $callback();
        wp_cache_set( $key, $value, self::GROUP, $ttl );
        return $value;
    }

    public static function get( string $key, $default = null ) {
        $found = false;
        $value = wp_cache_get( $key, self::GROUP, false, $found );
        return false !== $found ? $value : $default;
    }



    /**
     * Invalidate every key under a logical prefix (e.g. "catalog:", "terminology:").
     * WordPress's Object Cache API has no native prefix-delete, so callers that
     * need this should route writes through a version-stamped key instead
     * (e.g. "catalog:{$version}:list") and bump the version option on save —
     * that pattern is what invalidate_group() implements.
     */
    public static function group_version( string $group_key ): int {
        $found = false;
        $version = wp_cache_get( "version:{$group_key}", self::GROUP, false, $found );
        if ( false === $found ) {
            $version = 1;
            wp_cache_set( "version:{$group_key}", $version, self::GROUP, 0 );
        }
        return (int) $version;
    }

    public static function invalidate_group( string $group_key ): void {
        $current = self::group_version( $group_key );
        wp_cache_set( "version:{$group_key}", $current + 1, self::GROUP, 0 );
    }

    /**
     * Build a versioned key for a logical group, so invalidate_group() can
     * "delete" every key in that group without enumerating them.
     */
    public static function versioned_key( string $group_key, string $suffix ): string {
        return $group_key . ':' . self::group_version( $group_key ) . ':' . $suffix;
    }
}
