<?php
/**
 * Picks the file a browser should actually download for a plugin asset.
 *
 * Every JS and CSS file in assets/ has a built sibling (booking.js -> booking.min.js). This
 * returns the built one when it is safe to use, and the readable source otherwise, so one
 * decision covers every enqueue in the plugin.
 *
 * The source file is used when:
 *   - SCRIPT_DEBUG is on (the WordPress convention for debugging), or
 *   - no built sibling exists, or
 *   - the source is NEWER than the built file. That last check matters: if someone edits
 *     booking.js on the server and does not rebuild, a stale minified file would silently
 *     keep being served. Here the edit simply wins and the source is served instead.
 *
 * @package HVACB
 */

namespace HVACB\Support;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/** @var array<string,string> Resolved relative paths, per request. */
	private static $resolved = array();

	/**
	 * The relative path that should be served for an asset.
	 *
	 * @param string $relative Source path inside the plugin, e.g. assets/js/booking.js.
	 */
	public static function resolve( string $relative ): string {
		if ( isset( self::$resolved[ $relative ] ) ) {
			return self::$resolved[ $relative ];
		}
		$pick = $relative;
		$dot  = strrpos( $relative, '.' );
		if ( false !== $dot && ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ) {
			$built = substr( $relative, 0, $dot ) . '.min' . substr( $relative, $dot );
			$bp    = HVACB_PATH . $built;
			$sp    = HVACB_PATH . $relative;
			if ( is_readable( $bp ) ) {
				$bt = (int) @filemtime( $bp );
				$st = is_readable( $sp ) ? (int) @filemtime( $sp ) : 0;
				if ( $bt >= $st ) {
					$pick = $built;
				}
			}
		}
		self::$resolved[ $relative ] = $pick;
		return $pick;
	}

	/** Full URL of the file that should be served. */
	public static function url( string $relative ): string {
		return HVACB_URL . self::resolve( $relative );
	}

	/** Cache-busting version string, taken from whichever file is served. */
	public static function version( string $relative ): string {
		$path = HVACB_PATH . self::resolve( $relative );
		return is_readable( $path ) ? HVACB_VERSION . '.' . (int) filemtime( $path ) : HVACB_VERSION;
	}
}
