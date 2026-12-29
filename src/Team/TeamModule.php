<?php
namespace HVACB\Team;

defined( 'ABSPATH' ) || exit;

/** Everything team assignment needs to listen for, registered once from Plugin::boot(). */
final class TeamModule {

	public static function register(): void {
		\HVACB\Rest\AssignmentRoutes::register();
		AssignmentFrontend::register();
		AssignmentNotices::register();
	}
}
