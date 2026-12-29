<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Runs once after the plugin files change version, however they were replaced
 * (WordPress updater, zip upload, file copy). Steps are idempotent and never touch
 * a client's settings, email designs or their saved links.
 */
final class Upgrade {
	const VERSION_OPTION = 'hvacb_installed_version';
	const LOG_OPTION     = 'hvacb_upgrade_log';
	const LOCK           = 'hvacb_upgrade_lock';

	/** Cheap request-time check: one cached option read. */
	public static function maybe_run(): void {
		$from = (string) get_option( self::VERSION_OPTION, '' );
		if ( $from === HVACB_VERSION ) { return;
		}
		if ( get_transient( self::LOCK ) ) { return;
		}
		set_transient( self::LOCK, 1, 120 );
		$notes = array();
		try {
			\HVACB\Database\Installer::install();
			$err = (string) get_option( 'hvacb_install_error', '' );
			if ( '' !== $err ) {
				$notes[] = 'database: ' . $err;
				delete_transient( self::LOCK );
				return; // leave the version unset so the next request retries
			}
			$notes[] = 'database checked';
			do_action( 'hvacb_upgrade', $from, HVACB_VERSION );
			if ( class_exists( '\HVACB\Notifications\EmailHealth' ) && did_action( 'init' ) ) {
				$h = \HVACB\Notifications\EmailHealth::scan();
				$notes[] = 'health ' . $h['overall'];
			}
		} catch ( \Throwable $e ) {
			$notes[] = 'error: ' . $e->getMessage();
			delete_transient( self::LOCK );
			return;
		}
		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array( 'from' => '' === $from ? 'new install' : $from, 'to' => HVACB_VERSION, 'at_utc' => gmdate( 'Y-m-d H:i:s' ), 'notes' => $notes );
		update_option( self::LOG_OPTION, array_slice( $log, -10 ), false );
		update_option( self::VERSION_OPTION, HVACB_VERSION, false );
		delete_transient( self::LOCK );
	}
}
