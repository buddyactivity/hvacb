<?php
namespace HVACB\Growth;

use HVACB\Core\AccessControl;

defined( 'ABSPATH' ) || exit;

/**
 * Business-side accounts never earn, hold or spend loyalty points.
 *
 * Staff, Managers, Business Owners and Administrators sometimes place bookings
 * on a customer's behalf, or test the booking page while logged in. Their own
 * accounts must never collect points by mistake.
 *
 * Two layers, so one cannot be bypassed by the other:
 *  1. HVACB's own points ledger (MyCredLedger) refuses to award, subtract or
 *     report a balance for these accounts. This is the authoritative guard.
 *  2. The same rule is given to MyCred through its own "exclude user" filter,
 *     so MyCred's built-in hooks (sign-up, logins, etc.) skip these accounts too.
 *
 * A booking placed BY staff FOR a customer is unaffected: the customer is a
 * different account and still earns points as usual.
 *
 * Who counts as business-side: any user holding one of the HVACB roles, or any
 * user with the hvacb_view capability (which also covers custom roles an owner
 * has opted into HVACB). Filter 'hvacb_points_excluded_roles' adjusts the roles.
 */
final class PointsExclusion {

    public static function register() {
        add_filter( 'mycred_exclude_user', array( __CLASS__, 'filter' ), 20, 3 );
    }

    public static function roles() {
        $roles = array( 'administrator', AccessControl::OWNER_ROLE, AccessControl::MANAGER_ROLE, AccessControl::STAFF_ROLE );
        $roles = apply_filters( 'hvacb_points_excluded_roles', $roles );
        return array_values( array_filter( array_map( 'sanitize_key', (array) $roles ) ) );
    }

    public static function is_excluded( $user_id ) {
        $user_id = absint( $user_id );
        if ( ! $user_id ) { return false;
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) { return false;
        }
        if ( array_intersect( self::roles(), (array) $user->roles ) ) { return true;
        }
        return user_can( $user, 'hvacb_view' );
    }

    /** Callback for MyCred's 'mycred_exclude_user' filter. */
    public static function filter( $excluded, $user_id = 0, $settings = null ) {
        if ( $excluded ) { return $excluded;
        }
        return self::is_excluded( $user_id ) ? true : $excluded;
    }
}
