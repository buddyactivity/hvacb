<?php
namespace HVACB\Team;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: who may change a team member's hours. Managers and owners: anyone's. A team member: only their own, and only while the owner allows it. */
final class TeamAccess {
	const OPTION = 'hvacb_staff_edit_own_hours';

	public static function can_edit_hours( bool $can_manage_team, int $member_user_id, int $user_id, bool $self_service ): bool {
		if ( $can_manage_team ) {
			return true;
		}
		return $self_service && $user_id > 0 && $member_user_id === $user_id;
	}

	/** Stored as '1' / '0'; on until the owner switches it off. */
	public static function enabled( $stored ): bool {
		return false === $stored || '' === $stored || null === $stored ? true : '0' !== (string) $stored;
	}
}
