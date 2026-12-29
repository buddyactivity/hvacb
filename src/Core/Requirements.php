<?php
/**
 * Runtime requirements. Kept free of namespaced dependencies so it can run before the autoloader.
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class Requirements {

	/** @return string[] Human-readable problems; empty when everything is fine. */
	public static function problems(): array {
		$problems = array();
		if ( version_compare( PHP_VERSION, HVACB_MIN_PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: current PHP version. */
			$problems[] = sprintf( 'HVACB needs PHP %1$s or newer. This site runs PHP %2$s.', HVACB_MIN_PHP, PHP_VERSION );
		}
		return $problems;
	}

	public static function met(): bool {
		return array() === self::problems();
	}

	public static function notice(): void {
		foreach ( self::problems() as $problem ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $problem ) . '</p></div>';
		}
	}
}
