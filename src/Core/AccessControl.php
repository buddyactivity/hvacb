<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB application roles and capabilities.
 *
 * Roles and their capability maps are seeded once — on activation, and re-asserted
 * only when CAPS_VERSION changes — and never re-written on every request. HVACB owns
 * record-level restrictions itself (see Integrations\BitCRM\CRMRecordAccess), so no
 * separate capability-editor plugin is needed. The business owner's own choices for
 * Staff and Manager (HVACB > Permissions, see Permissions) are re-applied after a re-seed.
 */
final class AccessControl {
    const STAFF_ROLE     = 'hvacb_staff';
    const MANAGER_ROLE   = 'hvacb_manager';
    const OWNER_ROLE      = 'hvacb_business_owner';
    const CAPS_VERSION   = '8';
    const VERSION_OPTION = 'hvacb_caps_version';

    /**
     * Creation hierarchy (7.10): who may assign which role. Enforced via
     * map_meta_cap rather than WordPress's default create_users/promote_users,
     * which has no built-in concept of "only roles below my own" — without
     * this, a Manager given plain create_users could create another Owner.
     */
    const ROLE_HIERARCHY = array(
        self::OWNER_ROLE   => array( self::OWNER_ROLE, self::MANAGER_ROLE, self::STAFF_ROLE ),
        self::MANAGER_ROLE => array( self::MANAGER_ROLE, self::STAFF_ROLE ),
        self::STAFF_ROLE   => array(),
    );

    public static function boot() {
        add_action( 'init', array( __CLASS__, 'maybe_upgrade_roles' ), 1 );
        add_filter( 'option_page_capability_hvacb_settings_group', array( __CLASS__, 'settings_capability' ) );
        add_filter( 'map_meta_cap', array( __CLASS__, 'enforce_role_hierarchy' ), 10, 4 );
        // The owner's saved Staff/Manager choices, put back after any re-seed (runs after maybe_upgrade_roles).
        Permissions::boot();
        // Private record of sensitive actions (HVACB > Activity log).
        AuditLog::boot();
        if ( is_admin() ) {
            \HVACB\Admin\PermissionsPage::register();
        }
    }

    /**
     * Feature capabilities owned by HVACB. hvacb_export_data (CSV export of customer details)
     * is held by Manager, Owner and Administrator, not by Staff.
     */
    public static function capabilities() {
        return array( 'hvacb_view', 'hvacb_manage', 'hvacb_view_staff', 'hvacb_manage_staff', 'hvacb_manage_bookings', 'hvacb_manage_customers', 'hvacb_manage_services', 'hvacb_manage_payments', 'hvacb_manage_settings', 'hvacb_manage_rewards', 'hvacb_manage_campaigns', 'hvacb_export_data' );
    }

    /**
     * Capabilities reserved for the business owner tier only (5.3/7.11):
     * brand-identity decisions (industry, terminology) and user management
     * within the owner/manager/staff hierarchy. Manager gets everything in
     * capabilities() above but NOT these.
     */
    public static function owner_only_capabilities() {
        return array( 'hvacb_manage_business_profile', 'hvacb_manage_terminology', 'hvacb_manage_team', 'hvacb_issue_rewards', 'hvacb_adjust_points', 'hvacb_manage_challenges' );
    }

    /** Bit CRM capabilities granted through role membership (not stamped per user). */
    public static function crm_capabilities( $level = 'staff' ) {
        $caps = array( 'bit_crm_menu', 'bit_crm_contact_menu', 'bit_crm_contact_view', 'bit_crm_contact_create', 'bit_crm_contact_update', 'bit_crm_deal_menu', 'bit_crm_deal_view', 'bit_crm_deal_create', 'bit_crm_deal_update', 'bit_crm_invoice_menu', 'bit_crm_invoice_view',
            // Notes, activities and files on a record. Staff still only reach the records they own (CRMRecordAccess).
            'bit_crm_note_view', 'bit_crm_note_create', 'bit_crm_note_update', 'bit_crm_activity_view', 'bit_crm_activity_create', 'bit_crm_activity_update', 'bit_crm_attachment_view', 'bit_crm_attachment_create', 'bit_crm_attachment_update' );
        if ( 'manager' === $level ) {
            $caps = array_merge( $caps, array( 'bit_crm_dashboard', 'bit_crm_contact_delete', 'bit_crm_deal_delete', 'bit_crm_invoice_create', 'bit_crm_invoice_update', 'bit_crm_tag_menu', 'bit_crm_tag_view', 'bit_crm_tag_create', 'bit_crm_tag_update', 'bit_crm_note_delete', 'bit_crm_activity_delete', 'bit_crm_attachment_delete' ) );
        }
        return $caps;
    }

    /**
     * Extra customer-area capabilities for the business owner only: leads, companies, workflows, history and the business settings.
     * Left out on purpose: connection keys and passwords, mail server, data deletion, user and licence management, AI and API access.
     *
     * @return string[]
     */
    public static function crm_owner_capabilities() {
        $caps = array( 'bit_crm_workflow_menu', 'bit_crm_workflow_view', 'bit_crm_workflow_create', 'bit_crm_workflow_update', 'bit_crm_workflow_delete', 'bit_crm_history_menu', 'bit_crm_history_view', 'bit_crm_settings_menu', 'bit_crm_setting_menu', 'bit_crm_setting_general', 'bit_crm_setting_contact', 'bit_crm_setting_deal', 'bit_crm_setting_lead', 'bit_crm_setting_company', 'bit_crm_setting_workflow', 'bit_crm_setting_history', 'bit_crm_setting_invoice', 'bit_crm_setting_tax', 'bit_crm_setting_currency' );
        foreach ( array( 'lead', 'company' ) as $m ) {
            foreach ( array( 'menu', 'view', 'create', 'update', 'delete', 'import', 'export' ) as $a ) { $caps[] = 'bit_crm_' . $m . '_' . $a;
            }
        }
        return $caps;
    }

    /**
     * Roles a staff account may be assigned to: any role granted hvacb_view
     * (the built-in roles plus any custom role opted in),
     * excluding administrator so staff creation can never mint an admin.
     */
    public static function assignable_roles() {
        $out   = array();
        $roles = function_exists( 'wp_roles' ) ? wp_roles()->roles : array();
        foreach ( $roles as $slug => $role ) {
            if ( 'administrator' === $slug ) { continue;
            }
            if ( ! empty( $role['capabilities']['hvacb_view'] ) ) { $out[ $slug ] = $role['name'];
            }
        }
        if ( empty( $out ) ) { $out = array( self::STAFF_ROLE => 'Staff', self::MANAGER_ROLE => 'Manager', self::OWNER_ROLE => 'Business Owner' );
        }
        return $out;
    }

    /** Roles the CURRENT user is allowed to assign to someone else, per the hierarchy (7.10). */
    public static function assignable_roles_for_current_user() {
        $user = wp_get_current_user();
        if ( current_user_can( 'manage_options' ) ) { return self::assignable_roles();
        }
        $allowed = array();
        foreach ( self::ROLE_HIERARCHY as $actor_role => $can_create ) {
            if ( in_array( $actor_role, (array) $user->roles, true ) ) { $allowed = array_merge( $allowed, $can_create );
            }
        }
        $allowed = array_unique( $allowed );
        $all = self::assignable_roles();
        return array_intersect_key( $all, array_flip( $allowed ) );
    }

    /**
     * The map_meta_cap enforcement itself (7.10). WordPress checks 'promote_user'
     * (changing an existing user's role) and 'create_users' (the create-user
     * screen capability) — neither carries "which role" information by default,
     * so this only narrows the *coarse* capability when we can identify the
     * target role from $args; the fine-grained per-role check also happens at
     * the point roles are actually assigned (HVACB's own Team UI, Batch D).
     */
    public static function enforce_role_hierarchy( $caps, $cap, $user_id, $args ) {
        if ( ! in_array( $cap, array( 'promote_user', 'create_users' ), true ) ) { return $caps;
        }
        $actor = get_userdata( $user_id );
        if ( ! $actor ) { return $caps;
        }
        if ( in_array( 'administrator', (array) $actor->roles, true ) ) { return $caps;
        }

        // Staff creates no one, regardless of any plugin granting them create_users.
        if ( in_array( self::STAFF_ROLE, (array) $actor->roles, true ) ) { return array( 'do_not_allow' );
        }

        // 'promote_user' carries the target user id in $args[0]; if a target role
        // is discoverable (edit-user.php posts new_role) and it's Owner while the
        // actor is only a Manager, block it.
        if ( 'promote_user' === $cap && ! empty( $_REQUEST['new_role'] ) ) {
            $target_role = sanitize_key( wp_unslash( $_REQUEST['new_role'] ) );
            if ( in_array( self::MANAGER_ROLE, (array) $actor->roles, true ) && self::OWNER_ROLE === $target_role ) {
                return array( 'do_not_allow' );
            }
        }

        return $caps;
    }

    public static function maybe_upgrade_roles() {
        if ( get_option( self::VERSION_OPTION ) !== self::CAPS_VERSION ) { self::install();
        }
    }

    /** Seed roles + capability maps. Idempotent; runs on activation and version bumps only. */
    public static function install() {
        $owner = get_role( self::OWNER_ROLE );
        if ( ! $owner ) { add_role( self::OWNER_ROLE, 'Business Owner', array( 'read' => true ) ); $owner = get_role( self::OWNER_ROLE ); }
        $manager = get_role( self::MANAGER_ROLE );
        if ( ! $manager ) { add_role( self::MANAGER_ROLE, 'Manager', array( 'read' => true ) ); $manager = get_role( self::MANAGER_ROLE ); }
        $staff = get_role( self::STAFF_ROLE );
        if ( ! $staff ) { add_role( self::STAFF_ROLE, 'Staff', array( 'read' => true ) ); $staff = get_role( self::STAFF_ROLE ); }

        if ( $owner ) { foreach ( array_merge( self::capabilities(), self::owner_only_capabilities(), self::crm_capabilities( 'manager' ), self::crm_owner_capabilities() ) as $cap ) { $owner->add_cap( $cap );
        }
        }
        if ( $manager ) { foreach ( array_merge( self::capabilities(), self::crm_capabilities( 'manager' ) ) as $cap ) { $manager->add_cap( $cap );
        }
        }
        if ( $staff ) {   foreach ( array_merge( array( 'hvacb_view', 'hvacb_manage', 'hvacb_view_staff', 'hvacb_manage_bookings', 'hvacb_manage_customers' ), self::crm_capabilities( 'staff' ) ) as $cap ) { $staff->add_cap( $cap );
        }
        }

        $administrator = get_role( 'administrator' );
        if ( $administrator ) { foreach ( array_merge( self::capabilities(), self::owner_only_capabilities() ) as $cap ) { $administrator->add_cap( $cap );
        }
        }

        update_option( self::VERSION_OPTION, self::CAPS_VERSION, false );
    }


    public static function settings_capability() { return 'hvacb_manage_settings'; }
    public static function can( $cap ) { return current_user_can( $cap ); }
}
