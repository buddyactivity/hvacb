<?php
/**
 * M2 / Group 1: shared, read-only transactional email discovery for AI clients.
 * Reuses the existing native catalogue and M1 authoring contract. It never
 * creates a campaign, approves a design, queries customer records, or sends mail.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailDefinitionDiscovery {
    public const SCHEMA_VERSION = 1;
    public const CATALOGUE_ABILITY = 'hvacb-email-design/list-notifications';
    public const CONTEXT_ABILITY = 'hvacb-email-design/inspect-notification';
    private const PROTECTED_KEY = 'identity.verification';

    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    public static function permission(): bool {
        // Same authoring role as M1. Do not grant these to arbitrary AI tokens.
        return current_user_can( 'hvacb_manage_campaigns' );
    }

    public static function catalogue(): array {
        $out = array();
        foreach ( EmailCatalogue::entries() as $key => $definition ) {
            $out[] = self::summarize( (string) $key, $definition );
        }
        return $out;
    }

    private static function summarize( string $key, array $definition ): array {
        $protected = self::PROTECTED_KEY === $key || ! empty( $definition['required'] );
        $supported = ! $protected && ( in_array( $key, array( EmailAuthoringContext::KEY, EmailRequestDesign::KEY, EmailEnquiryDesign::KEY ), true )
            || EmailNativeNonFinancialDesign::supports( $key ) );
        $available = ! empty( $definition['available'] );
        $enabled = ! empty( $definition['enabled'] );
        // Only an intact, immutable approved snapshot counts as an active design.
        $approved = $key === EmailAuthoringContext::KEY
            ? is_array( EmailDesignBinding::approved() )
            : ( $key === EmailRequestDesign::KEY ? is_array( EmailRequestDesign::approved() )
                : ( $key === EmailEnquiryDesign::KEY ? is_array( EmailEnquiryDesign::approved() )
                  : ( EmailNativeNonFinancialDesign::supports( $key )
                      && is_array( EmailNativeNonFinancialDesign::approved( $key ) ) ) ) );
        // M1 mutating Abilities require BOTH capabilities, not merely the
        // read-only authoring context capability.
        $canEdit = $supported && $available && current_user_can( 'manage_options' )
            && current_user_can( 'mailerpress_manage_campaigns' );
        $autoPublish = $key === EmailEnquiryDesign::KEY
            ? EmailEnquiryDesign::enabled_for_auto_publish()
            : ( EmailNativeNonFinancialDesign::supports( $key )
                ? EmailNativeNonFinancialDesign::auto_enabled( $key ) : EmailDesignAutoApproval::enabled_for( $key ) );
        return array(
            'key' => $key,
            'group' => (string) ( $definition['group'] ?? '' ),
            'label' => (string) ( $definition['label'] ?? '' ),
            'source' => 'HVACB',
            'feature' => (string) ( $definition['feature'] ?? '' ),
            'native_available' => $available,
            'native_enabled' => $enabled,
            'preview_available' => ! empty( $definition['preview'] ),
            'protected' => $protected,
            // This is authoring readiness, not a new copy of event routing.
            'authoring_status' => $protected ? 'protected'
                : ( $key === EmailAuthoringContext::KEY ? 'm1_supported'
                : ( $key === EmailRequestDesign::KEY ? 'm2_request_supported'
                : ( $key === EmailEnquiryDesign::KEY ? 'enquiry_supported'
                : ( EmailPlanDesignContract::supports( $key ) ? 'plan_native_intro_supported'
                : ( EmailRewardNoticeDesignContract::supports( $key ) ? 'loyalty_notice_native_intro_supported'
                : ( EmailLoyaltyDesignContract::supports( $key ) ? 'loyalty_native_intro_supported'
                : ( EmailBookingFinancialContract::supports( $key ) ? 'financial_native_intro_supported'
                : ( EmailNativeNonFinancialDesign::supports( $key ) ? 'nonfinancial_native_supported' : 'planned' ) ) ) ) ) ) ) ),
            'approved_design' => (bool) $approved,
            'design_status' => $protected ? 'protected' :
                ( ! $available ? 'unavailable' : ( ! $enabled ? 'disabled' :
                ( $approved ? 'approved' : 'standard' ) ) ),
            'may_create_draft' => $canEdit,
            'may_approve_design' => $canEdit,
            'may_activate_without_owner_approval' => $supported && $autoPublish,
            'approval_mode' => $supported && $autoPublish
                ? 'validated_automatic' : ( ( $key === EmailEnquiryDesign::KEY || EmailNativeNonFinancialDesign::supports( $key ) )
                    ? 'automatic_supported_site_policy_disabled' : 'owner_review_or_native' ),
        );
    }

    public static function context( string $key ): ?array {
        $definition = EmailCatalogue::get( $key );
        if ( ! is_array( $definition ) ) { return null;
        }
        $entry = self::summarize( $key, $definition );

        // The M1 fields and event meaning belong ONLY to booking.confirmed.
        // Never advertise its booking placeholders for payments, plans or identity.
        if ( EmailAuthoringContext::KEY === $key ) {
            $contract = EmailAuthoringContext::contract();
            $contract['schema_version'] = self::SCHEMA_VERSION;
            $contract['notification'] = $entry;
            $contract['authoring_status'] = 'm1_supported';
            $contract['may_activate_without_owner_approval'] = EmailDesignAutoApproval::enabled_for( $key );
            $contract['publication'] = EmailDesignAutoApproval::enabled_for( $key )
                ? 'Automatic validated snapshot after MailerPress editor save and quiet period; native sender unchanged.'
                : 'Owner approval of exact immutable revision required.';
            $contract['data_source'] = 'site_configuration_only';
            return $contract;
        }
        if ( EmailRequestDesign::KEY === $key ) {
            $contract = EmailAuthoringContext::contract();
            $fields = array();
            foreach ( EmailRequestDesign::fields() as $name => $purpose ) {
                $fields[] = array( 'key' => $name, 'token' => '[[HVACB:' . $name . ']]',
                    'type' => 'plain_text', 'meaning' => $purpose );
            }
            $contract['key'] = $key;
            $contract['schema_version'] = self::SCHEMA_VERSION;
            $contract['purpose'] = 'A customer submitted a request. It has been received but is NOT confirmed, completed or paid.';
            $contract['notification'] = $entry;
            $contract['fields'] = $fields;
            $contract['authoring_status'] = 'm2_request_supported';
            $contract['authoring_rules'] = array(
                'A request was received. Never claim a confirmed visit, payment or completed service.',
                'Use only the listed fields. A requested time is not a confirmed appointment.',
                'Preview uses fictional facts; real facts are server-controlled and escaped.',
                'Only a linked, validated, immutable revision can become live: when site automatic approval is enabled, the engine reviews both hashes, the supported fields and local assets after editor saves; otherwise owner review is required.',
            );
            $contract['may_activate_without_owner_approval'] = EmailDesignAutoApproval::enabled_for( $key );
            $contract['publication'] = EmailDesignAutoApproval::enabled_for( $key )
                ? 'Automatic validation after MailerPress saves, quiet period, immutable snapshot, native fallback on failure.'
                : 'Owner approval of the exact immutable revision required.';
            $contract['data_source'] = 'site_configuration_only';
            return $contract;
        }
        if ( EmailEnquiryDesign::KEY === $key ) {
            $contract = self::context( EmailRequestDesign::KEY );
            $contract['key'] = $key;
            $contract['purpose'] = 'An enquiry was received. No price, appointment, order or payment has been confirmed.';
            $contract['notification'] = $entry;
            $contract['authoring_status'] = 'enquiry_supported';
            $contract['authoring_rules'] = array(
                'Acknowledge the received enquiry; never claim a confirmed price, booking or payment.',
                'Use only listed verified text fields; no money, schedule, order or staff tokens.',
                'Use each site’s own brand, local Media Library assets and editor link.',
                'Save a consistent MailerPress editor tree and compiled HTML; validated auto-publication needs the site policy key.',
            );
            $contract['may_activate_without_owner_approval'] = EmailEnquiryDesign::enabled_for_auto_publish();
            $contract['publication'] = EmailEnquiryDesign::enabled_for_auto_publish()
                ? 'Automatic validated immutable snapshot after editor save; native event and sender rules unchanged.'
                : 'Draft-only until site policy enables automatic validated publication for this supported key.';
            return $contract;
        }
        if ( EmailNativeNonFinancialDesign::supports( $key ) ) {
            $base = EmailAuthoringContext::contract();
            $fields = array();
            foreach ( EmailNativeNonFinancialDesign::fields( $key ) as $name => $meaning ) {
                $fields[] = array( 'key' => $name, 'token' => '[[HVACB:' . $name . ']]',
                    'type' => 'plain_text', 'meaning' => $meaning );
            }
            return array(
                'schema_version' => self::SCHEMA_VERSION,
                'key' => $key,
                'purpose' => EmailPlanDesignContract::supports( $key )
                    ? EmailPlanDesignContract::purpose( $key )
                    : ( EmailRewardNoticeDesignContract::supports( $key )
                    ? EmailRewardNoticeDesignContract::purpose( $key )
                    : ( EmailLoyaltyDesignContract::supports( $key )
                    ? EmailLoyaltyDesignContract::purpose( $key )
                    : ( EmailBookingFinancialContract::supports( $key )
                    ? EmailBookingFinancialContract::purpose( $key )
                    : ( EmailBookingReminderContract::supports( $key )
                    ? EmailBookingReminderContract::purpose( $key )
                    : ( EmailBookingLifecycleContract::supports( $key )
                    ? EmailBookingLifecycleContract::purpose( $key )
                    : ( $key === 'booking.rescheduled'
                        ? 'A valid scheduled service booking changed to a new date/time. It may still be awaiting acceptance: do not imply final confirmation, service completion or payment.'
                        : 'The business declined the original service request. No appointment, service, price or payment is promised.' ) ) ) ) ) ),
                'purpose_category' => 'transactional',
                'industry' => (string) ( $base['industry'] ?? '' ),
                'industry_label' => (string) ( $base['industry_label'] ?? '' ),
                'labels' => (array) ( $base['labels'] ?? array() ),
                'brand' => (array) ( $base['brand'] ?? array() ),
                'notification' => $entry,
                'fields' => $fields,
                'sample_only' => true, 'data_source' => 'site_configuration_only',
                'authoring_status' => EmailPlanDesignContract::supports( $key )
                    ? 'plan_native_intro_supported'
                    : ( EmailRewardNoticeDesignContract::supports( $key )
                    ? 'loyalty_notice_native_intro_supported'
                    : ( EmailLoyaltyDesignContract::supports( $key )
                    ? 'loyalty_native_intro_supported'
                    : ( EmailBookingFinancialContract::supports( $key )
                        ? 'financial_native_intro_supported' : 'nonfinancial_native_supported' ) ) ),
                'may_activate_without_owner_approval' => EmailNativeNonFinancialDesign::auto_enabled( $key ),
                'publication' => EmailNativeNonFinancialDesign::auto_enabled( $key )
                    ? 'Automatic immutable validation after editor save and quiet period; native sender unchanged.'
                    : 'The existing MailerPress draft is isolated; automatic publication is not yet enabled by site policy.',
                'authoring_rules' => EmailPlanDesignContract::supports( $key )
                    ? EmailPlanDesignContract::authoring_rules( $key )
                    : ( EmailRewardNoticeDesignContract::supports( $key )
                    ? EmailRewardNoticeDesignContract::authoring_rules( $key )
                    : ( EmailLoyaltyDesignContract::supports( $key )
                    ? EmailLoyaltyDesignContract::authoring_rules( $key )
                    : ( EmailBookingFinancialContract::supports( $key )
                    ? EmailBookingFinancialContract::authoring_rules( $key )
                    : ( EmailBookingReminderContract::supports( $key )
                    ? EmailBookingReminderContract::authoring_rules( $key )
                    : ( EmailBookingLifecycleContract::supports( $key )
                    ? EmailBookingLifecycleContract::authoring_rules( $key )
                    : ( $key === 'booking.rescheduled' ? array(
                    'State that the time was changed. Show the exact newly recorded time using [[HVACB:booking.when]].',
                    'Native BookingLifecycle::reschedule accepts both requested and confirmed bookings. Never imply that a still-requested booking is confirmed.',
                    'Use only the seven verified text fields; no technician, price, payment, refund, service completion or old appointment time.',
                    'Native BookingMail calculates the new time with wp_date in the client WordPress timezone and preserves calendar links.',
                    'Use local Media Library images; design auto-publishing never creates a separate MailerPress send.',
                ) : array(
                    'State unambiguously that the original request was declined or cannot proceed.',
                    'Do not promise a confirmed appointment, final price, payment, refund or completed service.',
                    'Only use verified dynamic text fields; no time, staff, price or financial facts.',
                    'Use client-site Media Library and site-owned brand; never copy development-site IDs.',
                    'All legitimate sending remains controlled by the existing booking cancelled listener.',
                ) ) ) ) ) ) ),
            );
        }
        $base = EmailAuthoringContext::contract();
        $protected = ! empty( $entry['protected'] );
        return array(
            'schema_version' => self::SCHEMA_VERSION,
            'key' => $key,
            'purpose' => (string) ( $definition['label'] ?? '' ),
            'purpose_category' => 'transactional',
            'industry' => (string) ( $base['industry'] ?? '' ),
            'industry_label' => (string) ( $base['industry_label'] ?? '' ),
            'labels' => (array) ( $base['labels'] ?? array() ),
            'brand' => (array) ( $base['brand'] ?? array() ),
            'notification' => $entry,
            'fields' => array(), // No unsupported dynamic facts are implied.
            'grammar' => (string) ( $base['grammar'] ?? EmailAuthoringContext::GRAMMAR ),
            'sample_only' => true,
            'data_source' => 'site_configuration_only',
            'authoring_status' => $protected ? 'protected' : 'planned',
            'publication' => $protected
                ? 'Security-critical verification email: no AI design replacement.'
                : 'Native email remains authoritative; this key needs a separate field and sender integration review.',
            'may_create_draft' => false,
            'may_approve_design' => false,
            'may_activate_without_owner_approval' => false,
            'authoring_rules' => array(
                'Do not invent dynamic facts or reuse booking.confirmed fields for this event.',
                'Native event timing, enabled switches and duplicate claims remain authoritative.',
                'Use only fictitious preview data; do not expose customer records to AI.',
                'No design may publish until this notification has approved field definitions and native sender tests.',
            ),
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        $shared = array(
            'category' => 'hvacb-email-design',
            'permission_callback' => array( __CLASS__, 'permission' ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
                    'sub_group_label' => 'HVACB Email Design' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        );
        wp_register_ability( 'hvacb-release-qa/email-discovery-smoke', array(
            'label' => 'Verify shared transactional email discovery permissions and catalogue',
            'description' => 'Admin-only read-only audit: all 29 native keys, protected identity, M1 only, glossary and anonymous denial; no mail or customer data.',
            'category' => 'hvacb-release-qa',
            'execute_callback' => static function ( array $input = array() ): array {
                $rows = self::catalogue();
                $keys = array_column( $rows, 'key' );
                $byKey = array_column( $rows, null, 'key' );
                $confirmation = self::context( 'booking.confirmed' );
                $identity = self::context( self::PROTECTED_KEY );
                $future = self::context( 'booking.payment_received' );
                $user = get_current_user_id();
                $guestDenied = false;
                try {
                    wp_set_current_user( 0 );
                    $guestDenied = ! self::permission();
                } finally {
                    wp_set_current_user( $user );
                }
                $tests = array(
                    // Tripwire, not a derived fact: $rows IS the catalogue, so this only
                    // catches the catalogue changing size without anyone revisiting this test.
                    // 3.11.0 added loyalty.points_expiring, loyalty.voucher_expiring and
                    // loyalty.scratch_card, taking it from 26 to 29, and this number was not
                    // updated with them, so the check reported a failure that was not real.
                    // Update it deliberately whenever a native email key is added or removed.
                    'all_native_keys_present' => count( $rows ) === 29,
                    'keys_unique' => count( $rows ) === count( array_unique( $keys ) ),
                    'confirmation_state_matches_site_binding' => (bool) ( $byKey['booking.confirmed']['approved_design'] ?? false )
                        === is_array( EmailDesignBinding::approved() ),
                    'only_reviewed_keys_approvable' => ! array_filter( $rows, static fn( array $x ): bool =>
                        ! empty( $x['may_approve_design'] ) && ! in_array( $x['key'],
                            array_merge( array( EmailRequestDesign::KEY, EmailDesignBinding::KEY, EmailEnquiryDesign::KEY ),
                            EmailNativeNonFinancialDesign::keys() ), true ) ),
                    'request_received_supported' => ( $byKey[EmailRequestDesign::KEY]['authoring_status'] ?? '' ) === 'm2_request_supported',
                    'enquiry_supported' => ( $byKey[EmailEnquiryDesign::KEY]['authoring_status'] ?? '' ) === 'enquiry_supported',
                    'declined_supported_and_text_only' =>
                        ( $byKey['booking.declined']['authoring_status'] ?? '' ) === 'nonfinancial_native_supported'
                        && count( (array) ( self::context( 'booking.declined' )['fields'] ?? array() ) ) === 6,
                    'rescheduled_supported_with_seven_verified_fields' =>
                        ( $byKey['booking.rescheduled']['authoring_status'] ?? '' ) === 'nonfinancial_native_supported'
                        && count( (array) ( self::context( 'booking.rescheduled' )['fields'] ?? array() ) ) === 7
                        && array_key_exists( 'booking.when', EmailNativeNonFinancialDesign::fields( 'booking.rescheduled' ) ),
                    'group1_all_three_status_events_have_six_verified_fields' => ! array_filter(
                        array_keys( EmailBookingLifecycleContract::KINDS ), static function ( string $key ) use ( $byKey ): bool {
                            return ( $byKey[ $key ]['authoring_status'] ?? '' ) !== 'nonfinancial_native_supported'
                                || count( (array) ( self::context( $key )['fields'] ?? array() ) ) !== 6;
                        } ),
                    'no_show_off_by_default_still_declared' => in_array( 'no_show', BookingEmail::OFF_BY_DEFAULT, true ),
                    'group2_two_reminder_keys_supported_with_exact_new_time' => ! array_filter(
                        array_keys( EmailBookingReminderContract::KINDS ), static function ( string $reminderKey ) use ( $byKey ): bool {
                            return ( $byKey[$reminderKey]['authoring_status'] ?? '' ) !== 'nonfinancial_native_supported'
                                || count( (array) ( self::context( $reminderKey )['fields'] ?? array() ) ) !== 7
                                || ! array_key_exists( 'booking.when', EmailNativeNonFinancialDesign::fields( $reminderKey ) );
                        } ),
                    'group2_both_native_windows_unchanged' =>
                        ( BookingEmail::WINDOWS['reminder_24h'] ?? array() ) === array( 86400, 72000 )
                        && ( BookingEmail::WINDOWS['reminder_same_day'] ?? array() ) === array( 10800, 3600 ),
                    'confirmation_preserves_11_safe_fields' => count( $confirmation['fields'] ?? array() ) === 11,
                    'industry_and_owner_terms' => ! empty( $confirmation['industry'] )
                        && ! empty( $confirmation['labels']['booking']['singular'] ),
                    'group3_financial_safe_six_text_fields' => ! array_filter(
                        array_keys( EmailBookingFinancialContract::KINDS ),
                        static function ( string $financialKey ) use ( $byKey ): bool {
                            $contract = self::context( $financialKey );
                            $tokens = array_column( (array) ( $contract['fields'] ?? array() ), 'key' );
                            return ( $byKey[$financialKey]['authoring_status'] ?? '' ) !== 'financial_native_intro_supported'
                                || count( $tokens ) !== 6
                                || in_array( 'payment.amount', $tokens, true )
                                || in_array( 'refund.amount', $tokens, true );
                        } ),
                    'group3_paid_state_not_guessed_from_booking_creation' =>
                        ( $future['purpose'] ?? '' ) === EmailBookingFinancialContract::purpose( 'booking.payment_received' ),
                    'identity_immutable_and_uneditable' => ! empty( $identity['notification']['protected'] )
                        && empty( $identity['fields'] ) && empty( $identity['may_approve_design'] ),
                    'invalid_notification_rejected' => null === self::context( 'unknown.something' ),
                    'guest_cannot_read_authoring_context' => $guestDenied,
                    'administrator_identity_restored' => $user === get_current_user_id(),
                    'only_explicitly_supported_safe_key_can_auto_publish' => ! array_filter( $rows, static fn( array $x ): bool =>
                        ! empty( $x['may_activate_without_owner_approval'] )
                        && ! in_array( $x['key'], array_merge( array( EmailRequestDesign::KEY, EmailDesignBinding::KEY, EmailEnquiryDesign::KEY ),
                            EmailNativeNonFinancialDesign::keys() ), true ) ),
                    'auto_approval_state_is_correctly_advertised' =>
                        ! empty( $byKey[EmailRequestDesign::KEY]['may_activate_without_owner_approval'] )
                        === EmailDesignAutoApproval::enabled_for( EmailRequestDesign::KEY ),
                    'confirmation_auto_approval_state_correctly_advertised' =>
                        ! empty( $byKey[EmailDesignBinding::KEY]['may_activate_without_owner_approval'] )
                        === EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY ),
                    'enquiry_auto_publish_state_correctly_advertised' =>
                        ! empty( $byKey[EmailEnquiryDesign::KEY]['may_activate_without_owner_approval'] )
                        === EmailEnquiryDesign::enabled_for_auto_publish(),
                    'declined_auto_policy_correctly_advertised' =>
                        ! empty( $byKey['booking.declined']['may_activate_without_owner_approval'] )
                        === EmailNativeNonFinancialDesign::auto_enabled( 'booking.declined' ),
                    'rescheduled_auto_policy_correctly_advertised' =>
                        ! empty( $byKey['booking.rescheduled']['may_activate_without_owner_approval'] )
                        === EmailNativeNonFinancialDesign::auto_enabled( 'booking.rescheduled' ),
                    'group1_site_policy_state_correctly_advertised' => ! array_filter(
                        array_keys( EmailBookingLifecycleContract::KINDS ), static function ( string $key ) use ( $byKey ): bool {
                            return (bool) ( $byKey[ $key ]['may_activate_without_owner_approval'] ?? false )
                                !== EmailNativeNonFinancialDesign::auto_enabled( $key );
                        } ),
                    'group2_reminder_publication_policy_reflects_site_options' => ! array_filter(
                        array_keys( EmailBookingReminderContract::KINDS ), static function ( string $reminderKey ) use ( $byKey ): bool {
                            return (bool) ( $byKey[$reminderKey]['may_activate_without_owner_approval'] ?? false )
                                !== EmailNativeNonFinancialDesign::auto_enabled( $reminderKey );
                        } ),
                    'group3_financial_site_policy_exact' => ! array_filter(
                        array_keys( EmailBookingFinancialContract::KINDS ),
                        static function ( string $financialKey ) use ( $byKey ): bool {
                            return (bool) ( $byKey[$financialKey]['may_activate_without_owner_approval'] ?? false )
                                !== EmailNativeNonFinancialDesign::auto_enabled( $financialKey );
                        } ),
                    'group4_three_loyalty_events_have_verified_fields' => ! array_filter(
                        array_keys( EmailLoyaltyDesignContract::KINDS ),
                        static function ( string $loyaltyKey ) use ( $byKey ): bool {
                            $fields = (array) ( self::context( $loyaltyKey )['fields'] ?? array() );
                            $expected = $loyaltyKey === 'booking.points_earned' ? 6 : 3;
                            return ( $byKey[$loyaltyKey]['authoring_status'] ?? '' ) !== 'loyalty_native_intro_supported'
                                || count( $fields ) !== $expected;
                        } ),
                    'group4_loyalty_policy_is_site_owned' => ! array_filter(
                        array_keys( EmailLoyaltyDesignContract::KINDS ),
                        static function ( string $loyaltyKey ) use ( $byKey ): bool {
                            return (bool) ( $byKey[$loyaltyKey]['may_activate_without_owner_approval'] ?? false )
                                !== EmailNativeNonFinancialDesign::auto_enabled( $loyaltyKey );
                        } ),
                    'group5_seven_plan_emails_have_verified_four_fields' => ! array_filter(
                        array_keys( EmailPlanDesignContract::KINDS ),
                        static function ( string $planKey ) use ( $byKey ): bool {
                            $fields = (array) ( self::context( $planKey )['fields'] ?? array() );
                            return ( $byKey[$planKey]['authoring_status'] ?? '' ) !== 'plan_native_intro_supported'
                                || count( $fields ) !== 4
                                || ! array_key_exists( 'plan.name', EmailNativeNonFinancialDesign::fields( $planKey ) );
                        } ),
                    'group5_plan_owner_policy_reflected' => ! array_filter(
                        array_keys( EmailPlanDesignContract::KINDS ),
                        static function ( string $planKey ) use ( $byKey ): bool {
                            return (bool) ( $byKey[$planKey]['may_activate_without_owner_approval'] ?? false )
                                !== EmailNativeNonFinancialDesign::auto_enabled( $planKey );
                        } ),
                );
                $failed = array_keys( array_filter( $tests, static fn ( bool $v ): bool => ! $v ) );
                return array( 'success' => !$failed, 'passed_checks' => count( $tests ) - count( $failed ),
                    'failed_checks' => $failed, 'no_data_changed' => true );
            },
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && self::permission();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );

        wp_register_ability( self::CATALOGUE_ABILITY, array_merge( $shared, array(
            'label' => 'List HVACB transactional notifications and design readiness',
            'description' => 'List every email with its status (design, standard or disabled). To design an email, call get-design-package with its key next. No customer data, no sending.',
            'execute_callback' => static function ( array $input = array() ): array {
                $rows = self::catalogue();
                return array( 'success' => true, 'schema_version' => self::SCHEMA_VERSION,
                    'notifications' => $rows, 'count' => count( $rows ), 'no_data_changed' => true );
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(),
                'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ),
                'notifications' => array( 'type' => 'array', 'items' => array( 'type' => 'object',
                    'additionalProperties' => true ) ),
                'count' => array( 'type' => 'integer' ),
            ), 'additionalProperties' => true ),
        ) ) );

        wp_register_ability( self::CONTEXT_ABILITY, array_merge( $shared, array(
            'label' => 'Inspect industry-aware context for an HVACB notification',
            'description' => 'Facts and allowed fields for one email key. get-design-package returns this plus links, brand, rules and owner direction, so prefer it for designing.',
            'execute_callback' => static function ( array $input ): array {
                $key = strtolower( trim( (string) ( $input['key'] ?? '' ) ) );
                if ( ! preg_match( '/^[a-z0-9_.-]{1,100}$/D', $key ) ) {
                    return array( 'success' => false, 'error' => 'invalid_notification_key', 'no_data_changed' => true );
                }
                $result = self::context( $key );
                return $result
                    ? array( 'success' => true, 'context' => $result, 'no_data_changed' => true )
                    : array( 'success' => false, 'error' => 'unknown_notification_key', 'no_data_changed' => true );
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(
                'key' => array( 'type' => 'string', 'maxLength' => 100 ),
            ), 'required' => array( 'key' ), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ),
                'context' => array( 'type' => 'object', 'additionalProperties' => true ),
                'error' => array( 'type' => 'string' ),
                'no_data_changed' => array( 'type' => 'boolean' ),
            ), 'additionalProperties' => true ),
        ) ) );
    }
}
