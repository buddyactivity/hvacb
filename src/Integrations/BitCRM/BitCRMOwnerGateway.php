<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || exit;

/**
 * The owner-list half of BitCRMGateway, in its own file. Same rule: the only other class in HVACB that touches Bit CRM.
 *
 * Bit CRM's Owner picker lists only administrators and users carrying its CRM flag. A team member's login has
 * neither, so it never appears as a choice. This sets the flag and nothing else: the person becomes pickable as an
 * owner but is granted no CRM permission, so they cannot open or change anything. Access rules are a separate step.
 */
final class BitCRMOwnerGateway {

	/** @return bool true when the login is (now) listed as an owner choice */
	public static function make_assignable( int $user_id ): bool {
		if ( $user_id < 1 || ! class_exists( '\BitApps\Crm\Services\CrmUserService' ) ) {
			return false;
		}
		$key = \BitApps\Crm\Services\CrmUserService::HAS_CRM_CAPABILITIES_META_KEY;
		if ( get_user_meta( $user_id, $key, true ) ) {
			return true;
		}
		return false !== update_user_meta( $user_id, $key, true );
	}
}
