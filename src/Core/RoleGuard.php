<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Lets Business Owners and Managers manage their team on WordPress's own Users
 * screen (shown as "Team"), without ever being able to see, create, edit or
 * delete anyone above their own level.
 *
 *  - grants the user-management capabilities to Owner and Manager (once per version);
 *  - restricts the role dropdown (editable_roles) to what the current user may assign;
 *  - blocks editing/deleting/promoting users who sit above the actor, and administrators.
 */
final class RoleGuard {
    const VERSION = '1';
    const VERSION_OPTION = 'hvacb_role_guard_version';

    public static function boot() {
        add_action( 'init', array( __CLASS__, 'ensure_caps' ), 3 );
        add_filter( 'editable_roles', array( __CLASS__, 'editable_roles' ) );
        add_filter( 'map_meta_cap', array( __CLASS__, 'guard_user_caps' ), 20, 4 );
    }

    public static function ensure_caps() {
        if ( get_option( self::VERSION_OPTION ) === self::VERSION ) { return;
        }
        $caps = array( 'list_users', 'create_users', 'edit_users', 'delete_users', 'promote_users', 'remove_users' );
        foreach ( array( AccessControl::OWNER_ROLE, AccessControl::MANAGER_ROLE ) as $slug ) {
            $role = get_role( $slug );
            if ( $role ) { foreach ( $caps as $cap ) { $role->add_cap( $cap );
            }
            }
        }
        update_option( self::VERSION_OPTION, self::VERSION, false );
    }

    public static function editable_roles( $roles ) {
        if ( current_user_can( 'manage_options' ) ) { return $roles;
        }
        $allowed = AccessControl::assignable_roles_for_current_user();
        return array_intersect_key( (array) $roles, (array) $allowed );
    }

    public static function guard_user_caps( $caps, $cap, $user_id, $args ) {
        if ( ! in_array( $cap, array( 'edit_user', 'delete_user', 'remove_user', 'promote_user' ), true ) ) { return $caps;
        }
        $target_id = isset( $args[0] ) ? absint( $args[0] ) : 0;
        if ( ! $target_id || (int) $target_id === (int) $user_id ) { return $caps;
        }
        $actor = get_userdata( $user_id );
        if ( ! $actor || in_array( 'administrator', (array) $actor->roles, true ) ) { return $caps;
        }
        $target = get_userdata( $target_id );
        if ( ! $target ) { return $caps;
        }
        if ( in_array( 'administrator', (array) $target->roles, true ) ) { return array( 'do_not_allow' );
        }

        $allowed = array();
        foreach ( AccessControl::ROLE_HIERARCHY as $actor_role => $can ) {
            if ( in_array( $actor_role, (array) $actor->roles, true ) ) { $allowed = array_merge( $allowed, $can );
            }
        }
        foreach ( (array) $target->roles as $role ) {
            if ( 0 === strpos( $role, 'hvacb_' ) && ! in_array( $role, $allowed, true ) ) { return array( 'do_not_allow' );
            }
        }
        // A user with no HVACB role (e.g. a customer account) can only be managed by someone with team rights.
        if ( empty( $allowed ) ) { return array( 'do_not_allow' );
        }
        return $caps;
    }
}
