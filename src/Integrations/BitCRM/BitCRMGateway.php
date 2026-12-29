<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || exit;

/**
 * The ONLY class in HVACB permitted to touch Bit CRM's own classes (Contact,
 * Deal, Note, Tag, ContactService, DealService) or its raw tables. Everything
 * else goes through this gateway, so a Bit CRM update that renames a method
 * has exactly one file to fix and fails here, visibly, through available().
 *
 * HVACB uses Bit CRM for contacts, deals, tags, notes and ownership. Invoices
 * and payments are native FluentCart, so none of Bit CRM's invoice classes
 * are used.
 */
final class BitCRMGateway {

    public static function available(): bool {
        return class_exists( \BitApps\Crm\Services\ContactService::class )
            && class_exists( \BitApps\Crm\Services\DealService::class );
    }

    // --- Contacts -----------------------------------------------------

    public static function find_contact_id_by_column( string $column, string $value ): int {
        if ( '' === $value ) { return 0;
        }
        $service = new \BitApps\Crm\Services\ContactService();
        $ids = $service->getIdsByColumn( $column, $value );
        return ! empty( $ids ) ? absint( reset( $ids ) ) : 0;
    }

    /** @return array{success:bool,id:int,errors:mixed} */
    public static function create_contact( array $system_fields, array $new_tag_titles = array() ): array {
        $service = new \BitApps\Crm\Services\ContactService();
        $result = $service->store( array( 'systemDefinedFieldsValues' => $system_fields, 'newTagTitles' => $new_tag_titles ) );
        return array(
            'success' => ! empty( $result['success'] ) && ! empty( $result['data']->id ),
            'id'      => ! empty( $result['data']->id ) ? absint( $result['data']->id ) : 0,
            'errors'  => $result['errors'] ?? null,
        );
    }

    /** @return array{success:bool,errors:mixed} */
    public static function update_contact( int $contact_id, array $system_fields ): array {
        $service = new \BitApps\Crm\Services\ContactService();
        $result = $service->update( array( 'id' => $contact_id, 'systemDefinedFieldsValues' => $system_fields ) );
        return array( 'success' => ! empty( $result['success'] ), 'errors' => $result['errors'] ?? null );
    }

    /**
     * Normalise an address from either shape HVACB uses (booking snapshot:
     * address_line1 / postal_code, CRM style: line_1 / zip) to the CRM shape.
     *
     * @return array{line_1:string,line_2:string,city:string,state:string,zip:string,country:string}
     */
    public static function normalise_address( array $a ): array {
        $pick = static function ( array $keys ) use ( $a ): string {
            foreach ( $keys as $k ) {
                if ( isset( $a[ $k ] ) && '' !== trim( (string) $a[ $k ] ) ) { return (string) $a[ $k ];
                }
            }
            return '';
        };
        return array(
            'line_1'  => $pick( array( 'line_1', 'address_line1', 'line1' ) ),
            'line_2'  => $pick( array( 'line_2', 'address_line2', 'line2' ) ),
            'city'    => $pick( array( 'city' ) ),
            'state'   => $pick( array( 'state' ) ),
            'zip'     => $pick( array( 'zip', 'postal_code', 'postcode' ) ),
            'country' => $pick( array( 'country' ) ),
        );
    }

    /**
     * Fill the contact's address blocks from a booking, EMPTY BLOCKS ONLY.
     * Service address -> Bit CRM "shipping" block (Bit CRM's own name for it),
     * billing address -> Bit CRM "billing" block. A block that already holds a
     * line 1 is never changed, so anything the business owner typed in Bit CRM
     * stays. Customers see only "Service address" and "Billing address".
     *
     * @return array{billing:bool,shipping:bool} which blocks were written
     */
    public static function set_contact_addresses( int $contact_id, array $service, array $billing = array() ): array {
        $done = array( 'billing' => false, 'shipping' => false );
        if ( ! $contact_id ) { return $done;
        }
        global $wpdb;
        $table   = $wpdb->prefix . 'bit_crm_contacts';
        $current = $wpdb->get_row( $wpdb->prepare( "SELECT billing_address_line_1, shipping_address_line_1 FROM {$table} WHERE id = %d LIMIT 1", $contact_id ), ARRAY_A );
        if ( ! is_array( $current ) ) { return $done;
        }

        $limits = array( 'line_1' => 190, 'line_2' => 190, 'city' => 100, 'state' => 100, 'zip' => 30, 'country' => 100 );
        foreach ( array( 'shipping' => $service, 'billing' => $billing ) as $block => $source ) {
            $source = self::normalise_address( $source );
            if ( '' === trim( $source['line_1'] ) ) { continue;
            }
            if ( '' !== trim( (string) ( $current[ $block . '_address_line_1' ] ?? '' ) ) ) { continue; // already has an address
            }
            $row = array();
            foreach ( $limits as $part => $max ) {
                $suffix = ( 'line_1' === $part || 'line_2' === $part ) ? 'address_' . $part : $part;
                $row[ $block . '_' . $suffix ] = mb_substr( sanitize_text_field( $source[ $part ] ), 0, $max );
            }
            $ok = $wpdb->update( $table, $row, array( 'id' => $contact_id ), array_fill( 0, count( $row ), '%s' ), array( '%d' ) );
            $done[ $block ] = false !== $ok;
        }
        return $done;
    }




    /**
     * Keep a customer's phone number on the contact WITHOUT ever overwriting a number that is already there.
     *   - the contact has no phone yet      -> the number becomes the primary phone
     *   - it matches the primary/secondary  -> nothing to do
     *   - the secondary (mobile) is empty   -> the number is saved as the secondary number
     *   - both are taken by other numbers   -> nothing is written (the booking itself still keeps the number)
     * Numbers are compared by their last 10 digits, so +91 98xxxxxx and 098xxxxxx count as the same number.
     *
     * @return string 'primary' | 'secondary' | 'same' | 'full' | 'none'
     */
    public static function add_contact_phone( int $contact_id, string $phone ): string {
        $phone  = trim( $phone );
        $digits = preg_replace( '/\D+/', '', $phone );
        if ( ! $contact_id || strlen( (string) $digits ) < 7 ) { return 'none';
        }
        global $wpdb;
        $table = $wpdb->prefix . 'bit_crm_contacts';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT phone, mobile FROM {$table} WHERE id = %d LIMIT 1", $contact_id ), ARRAY_A );
        if ( ! is_array( $row ) ) { return 'none';
        }
        $same = static function ( $stored ) use ( $digits ) {
            $d = preg_replace( '/\D+/', '', (string) $stored );
            if ( '' === $d ) { return false;
            }
            if ( $d === $digits ) { return true;
            }
            return strlen( $d ) >= 10 && strlen( $digits ) >= 10 && substr( $d, -10 ) === substr( $digits, -10 );
        };
        if ( $same( $row['phone'] ?? '' ) || $same( $row['mobile'] ?? '' ) ) { return 'same';
        }
        $phone = mb_substr( sanitize_text_field( $phone ), 0, 30 );
        if ( '' === trim( (string) ( $row['phone'] ?? '' ) ) ) {
            $ok = $wpdb->update( $table, array( 'phone' => $phone ), array( 'id' => $contact_id ), array( '%s' ), array( '%d' ) );
            return false !== $ok ? 'primary' : 'none';
        }
        if ( '' === trim( (string) ( $row['mobile'] ?? '' ) ) ) {
            $ok = $wpdb->update( $table, array( 'mobile' => $phone ), array( 'id' => $contact_id ), array( '%s' ), array( '%d' ) );
            return false !== $ok ? 'secondary' : 'none';
        }
        return 'full';
    }

    public static function attach_contact_tags( int $contact_id, array $new_tags = array(), array $existing_tags = array() ): void {
        if ( ! $contact_id || ( empty( $new_tags ) && empty( $existing_tags ) ) ) { return;
        }
        ( new \BitApps\Crm\Services\ContactService() )->storeAndAttachTags( $contact_id, $new_tags, $existing_tags );
    }

    // --- Deals ----------------------------------------------------------

    /** @return array{success:bool,id:int,errors:mixed} */
    public static function create_deal( array $system_fields, array $line_items, array $tag_ids = array() ): array {
        $service = new \BitApps\Crm\Services\DealService();
        $result = $service->store( array( 'systemDefinedFieldsValues' => $system_fields, 'lineItems' => $line_items, 'tagIds' => $tag_ids ) );
        return array(
            'success' => ! empty( $result['success'] ) && ! empty( $result['data']->id ),
            'id'      => ! empty( $result['data']->id ) ? absint( $result['data']->id ) : 0,
            'errors'  => $result['errors'] ?? null,
        );
    }

    public static function attach_deal_tags( int $deal_id, array $tag_ids ): void {
        if ( ! $deal_id || empty( $tag_ids ) ) { return;
        }
        ( new \BitApps\Crm\Services\DealService() )->storeAndAttachTags( $deal_id, $tag_ids, array() );
    }

    /** Current stage before an owner-configured automatic transition. */
    public static function deal_stage( int $deal_id ): string {
        if ( $deal_id < 1 ) { return '';
        }
        try {
            $deal = \BitApps\Crm\Model\Deal::findOne( array( 'id' => $deal_id ) );
            return $deal ? sanitize_key( (string) $deal->stage ) : '';
        } catch ( \Throwable $e ) {
            return '';
        }
    }

    public static function update_deal( int $deal_id, array $fields ): bool {
        try {
            $deal = \BitApps\Crm\Model\Deal::findOne( array( 'id' => $deal_id ) );
            if ( ! $deal ) { return false;
            }
            $changed = false;
            foreach ( $fields as $k => $v ) {
                if ( ! is_scalar( $v ) || (string) ( $deal->$k ?? '' ) !== (string) $v ) { $changed = true; break;
                }
            }
            if ( $changed ) { $deal->update( $fields ); } // nothing different: no write, so no "updated" entry
            return true;
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * Keep the two native Bit CRM deal money columns synchronized when a paid
     * service order is amended. The home amount is not recomputed by Deal::update.
     * For multi-currency deals retain the conversion ratio used at creation.
     */
    public static function sync_deal_amount( int $deal_id, float $amount, string $currency ): bool {
        if ( $deal_id < 1 || $amount < 0 ) { return false;
        }
        try {
            $deal = \BitApps\Crm\Model\Deal::findOne( array( 'id' => $deal_id ) );
            if ( ! $deal ) { return false;
            }
            global $wpdb;
            $home = strtoupper( trim( (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT setting_value FROM {$wpdb->prefix}bit_crm_settings WHERE setting_key = %s LIMIT 1",
                'home_currency'
            ) ) ) );
            $currency = strtoupper( trim( $currency ) );
            $previous = (float) ( $deal->amount ?? 0 );
            $previous_home = (float) ( $deal->home_currency_amount ?? 0 );
            if ( '' === $home || '' === $currency ) { return false;
            }
            if ( $home === $currency ) {
                $home_amount = $amount;
            } elseif ( $previous > 0 && $previous_home >= 0 ) {
                $home_amount = round( $amount * $previous_home / $previous, 6 );
            } elseif ( 0.0 === $amount ) {
                $home_amount = 0;
            } else {
                return false; // Cannot invent a currency conversion.
            }
            $deal->update( array( 'amount' => $amount, 'home_currency_amount' => $home_amount ) );
            $verified = \BitApps\Crm\Model\Deal::findOne( array( 'id' => $deal_id ) );
            return $verified
                && abs( (float) $verified->amount - $amount ) < 0.00001
                && abs( (float) $verified->home_currency_amount - $home_amount ) < 0.00001;
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * The line items currently on a deal, as plain arrays.
     * Staff edit these on the Bit CRM deal (labour, parts, etc.).
     *
     * @return array<int,array<string,mixed>>
     */
    /** Refresh Bit CRM product rows on an existing deal, preserving stage and owner. */
    public static function sync_deal_lines( int $deal_id, array $lines, string $currency ): bool {
        if ( $deal_id < 1 || ! $lines ) { return false;
        }
        try {
            $svc = new \BitApps\Crm\Services\LineItemService( $deal_id, \BitApps\Crm\Model\Deal::MODULE_NAME );
            return false !== $svc->syncLineItems( $lines, $currency );
        } catch ( \Throwable $e ) {
            return false;
        }
    }


    // --- Tags -------------------------------------------------------------

    public static function tag_id( string $title, string $module ): int {
        if ( '' === $title ) { return 0;
        }
        $tag = \BitApps\Crm\Model\Tag::findOne( array( 'title' => $title, 'module' => $module ) );
        return $tag && ! empty( $tag->id ) ? absint( $tag->id ) : 0;
    }

    public static function deal_module(): string { return \BitApps\Crm\Model\Deal::MODULE_NAME; }
    public static function contact_module(): string { return \BitApps\Crm\Model\Contact::MODULE_NAME; }

    // --- Ownership (raw Bit CRM tables) -----------------------------------

    public static function get_owner( string $entity, int $id ): int {
        if ( ! $id || ! in_array( $entity, array( 'contacts', 'deals' ), true ) ) { return 0;
        }
        global $wpdb;
        return absint( $wpdb->get_var( $wpdb->prepare( "SELECT owner_id FROM {$wpdb->prefix}bit_crm_{$entity} WHERE id = %d LIMIT 1", $id ) ) );
    }

    public static function set_owner( string $entity, int $id, int $owner_id ): bool {
        if ( ! $id || ! $owner_id || ! in_array( $entity, array( 'contacts', 'deals' ), true ) ) { return false;
        }
        global $wpdb;
        return false !== $wpdb->update( $wpdb->prefix . 'bit_crm_' . $entity, array( 'owner_id' => $owner_id ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
    }

    // --- Notes --------------------------------------------------------------

    public static function ensure_note( int $entity_id, string $module, string $title, string $details ): bool {
        try {
            $existing = \BitApps\Crm\Model\Note::findOne( array( 'entity_id' => $entity_id, 'module' => $module, 'title' => $title ) );
            if ( $existing ) {
                if ( (string) ( $existing->details ?? '' ) !== $details ) { $existing->update( array( 'details' => $details ) ); } // unchanged text: no write, so no "updated" entry
                return true;
            }
            \BitApps\Crm\Model\Note::insert( array( 'title' => $title, 'details' => $details, 'entity_id' => $entity_id, 'module' => $module, 'is_shared' => false, 'created_by' => get_current_user_id() ) );
            return true;
        } catch ( \Throwable $e ) {
            return false;
        }
    }
}
