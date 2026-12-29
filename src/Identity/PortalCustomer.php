<?php
namespace HVACB\Identity;

use HVACB\Integrations\BitCRM\BitCRMGateway;

defined( 'ABSPATH' ) || exit;

/**
 * A Bit CRM client-portal user is a CUSTOMER only while Bit CRM access is active.
 * Team/administrator actors are never eligible for a customer-auth flow.
 */
final class PortalCustomer {
    public static function for_user( $user_id ) {
        $user = get_userdata( absint( $user_id ) );
        if ( ! $user || ! is_email( $user->user_email ) ) { return null;
        }
        if ( user_can( $user, 'manage_options' ) || user_can( $user, 'hvacb_manage_bookings' ) ||
             user_can( $user, 'hvacb_manage_settings' ) || user_can( $user, 'edit_users' ) ) { return null;
        }
        foreach ( (array) $user->roles as $role ) {
            if ( in_array( $role, array( 'administrator', 'editor', 'author', \HVACB\Core\AccessControl::OWNER_ROLE, \HVACB\Core\AccessControl::MANAGER_ROLE, \HVACB\Core\AccessControl::STAFF_ROLE ), true ) ) { return null;
            }
        }
        $meta_key = 'has_bit_crm_portal_capabilities';
        if ( class_exists( '\\BitApps\\CrmPro\\Services\\ClientPortalService' ) ) {
            $meta_key = \BitApps\CrmPro\Services\ClientPortalService::HAS_CRM_PORTAL_CAPABILITIES_META_KEY;
        }
        if ( ! get_user_meta( $user->ID, $meta_key, true ) ) { return null;
        }
        if ( ! class_exists( '\\BitApps\\Crm\\Model\\Contact' ) ) { return null;
        }
        $contact_id = BitCRMGateway::find_contact_id_by_column( 'email', sanitize_email( $user->user_email ) );
        if ( ! $contact_id ) { return null;
        }
        return array( 'user' => $user, 'user_id' => (int) $user->ID, 'contact_id' => (int) $contact_id, 'email' => sanitize_email( $user->user_email ) );
    }

    public static function current() {
        return is_user_logged_in() ? self::for_user( get_current_user_id() ) : null;
    }

    public static function for_email( $email ) {
        $email = sanitize_email( $email );
        if ( ! is_email( $email ) ) { return null;
        }
        $user_id = email_exists( $email );
        $customer = $user_id ? self::for_user( $user_id ) : null;
        return $customer && strtolower( $customer['email'] ) === strtolower( $email ) ? $customer : null;
    }

    public static function profile( array $customer ) {
        $user = $customer['user'];
        $first = (string) get_user_meta( $user->ID, 'first_name', true );
        $last  = (string) get_user_meta( $user->ID, 'last_name', true );
        $phone = (string) get_user_meta( $user->ID, 'billing_phone', true );
        try {
            $contact = \BitApps\Crm\Model\Contact::findOne( array( 'id' => $customer['contact_id'] ) );
            if ( $contact && strtolower( (string) $contact->email ) === strtolower( $customer['email'] ) ) {
                $first = (string) ( $contact->first_name ?: $first );
                $last = (string) ( $contact->last_name ?: $last );
                $phone = (string) ( $contact->phone ?: $phone );
            }
        } catch ( \Throwable $e ) { /* Missing CRM details never authorize a different identity. */ }
        return array(
            'name' => trim( $first . ' ' . $last ) ?: $user->display_name,
            'email' => $customer['email'],
            'phone' => $phone,
            'masked_email' => \HVACB\Support\EmailVerification::mask_email( $customer['email'] ),
        );
    }
}
