<?php
/**
 * Maps the HVACB\ namespace to src/ (one class per file, file name equals class name).
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	public static function register( string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class ) use ( $base_dir ): void {
				$prefix = 'HVACB\\';
				if ( 0 !== strpos( $class, $prefix ) ) {
					return;
				}
				$file = $base_dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}
}
