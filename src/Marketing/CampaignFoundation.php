<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;
use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Brand- and provider-neutral campaign design contract for ChatGPT/Claude.
 * No campaigns, templates, segments, contacts or messages are created here.
 * Owner approval, marketing permission and MailerPress validation are separate gates.
 */
final class CampaignFoundation {
    const VERSION = 1;

    /**
     * Marketing strategies are outcome-driven and require business data.
     * They are NOT prebuilt MailerPress campaigns or assumed owner consent.
     */
    public static function playbooks(): array {
        return array(
            'repeat_bookings' => array(
                'objective' => 'Help customers return when a specific completed service is due again.',
                'audience_intent' => 'Customers with a due or overdue product-specific return cycle.',
                'message_angle' => 'Helpful, timely service reminder, not an invented urgency or promotional discount.',
                'recommended_structure' => array( 'Personal relevance', 'Why the service may be due', 'What the service includes', 'Book again CTA' ),
                'cta' => 'Book your next service',
                'creative_direction' => 'Calm editorial service reminder with a single clear booking button.',
                'workflow' => array( 'Read service cycles and completed services', 'Use the configured due/overdue audience', 'Exclude upcoming bookings for that service', 'Check eligibility again immediately before send', 'Send at most one initial reminder per due cycle' ),
                'required_dependencies' => array( 'published_bookable_services', 'configured_service_cycles', 'verified_booking_url' ),
                'do_not' => array( 'Treat bookings as completed services', 'Set arbitrary due dates for products without a configured cycle', 'Send when a matching future booking exists' ),
            ),
            'winback' => array(
                'objective' => 'Reconnect with customers who have not returned after a completed visit.',
                'audience_intent' => 'Inactive or dormant customers, excluding upcoming bookings.',
                'message_angle' => 'A warm, genuine welcome-back invitation with a service benefit when one is approved.',
                'recommended_structure' => array( 'Warm recognition', 'Relevant services', 'Approved reward if available', 'Book a visit CTA' ),
                'cta' => 'Explore appointments',
                'creative_direction' => 'Warm, inviting, concise, with the next step prominent.',
                'workflow' => array( 'Use owner-configured inactivity threshold', 'Exclude upcoming bookings', 'Read existing HVACB Win-Back eligibility', 'Include rewards only when current and valid', 'Cap re-engagement frequency and stop upon return booking' ),
                'required_dependencies' => array( 'completed_visit_history', 'verified_booking_url' ),
                'do_not' => array( 'Promise automatic rewards', 'Invent expiry dates or discounts', 'Duplicate an already active Win-Back workflow' ),
            ),
            'vip' => array(
                'objective' => 'Recognize valuable or frequent customers and encourage retention.',
                'audience_intent' => 'VIP, high-value or frequent based on the owner-defined segment thresholds.',
                'message_angle' => 'Personal appreciation with a real benefit or exclusive experience if available.',
                'recommended_structure' => array( 'Recognition', 'Concrete reason for gratitude', 'Relevant next experience', 'Optional approved benefit', 'View services CTA' ),
                'cta' => 'Explore your next service',
                'creative_direction' => 'Elegant, premium and understated. Avoid a cluttered sale banner.',
                'workflow' => array( 'Use configured VIP/frequent thresholds', 'Verify membership and suppression', 'Check existing loyalty rewards rather than creating a competing program', 'Send sparingly; avoid repeated status congratulations' ),
                'required_dependencies' => array( 'customer_value_definitions' ),
                'do_not' => array( 'Claim VIP status without qualifying data', 'Promise points or perks not configured in HVACB', 'Assume a single spending threshold suits all currencies' ),
            ),
            'reviews' => array(
                'objective' => 'Invite customers to share authentic feedback after service completion.',
                'audience_intent' => 'Recently completed service customers eligible for a review invitation.',
                'message_angle' => 'A short, polite request for honest feedback and a direct review destination.',
                'recommended_structure' => array( 'Thank-you', 'Brief experience reminder', 'Neutral feedback request', 'Verified review CTA' ),
                'cta' => 'Share your experience',
                'creative_direction' => 'Minimal, personal and credible; clear destination link.',
                'workflow' => array( 'Check the existing HVACB Reputation review-request workflow first', 'Avoid duplicate invitations', 'Use only the real configured review destination', 'Observe frequency and consent requirements applicable to the channel' ),
                'required_dependencies' => array( 'completed_visit_history', 'review_url' ),
                'do_not' => array( 'Reward only positive reviews', 'Write or imply a customer review', 'Duplicate existing Reputation notifications' ),
            ),
            'promotions' => array(
                'objective' => 'Introduce published services and approved offers to relevant customers.',
                'audience_intent' => 'Returning or interested customers with a justified service/category affinity.',
                'message_angle' => 'A clear customer benefit based on an actual eligible service.',
                'recommended_structure' => array( 'Relevant customer need', 'Verified service details', 'Actual price or offer terms if used', 'Browse or book CTA' ),
                'cta' => 'Explore services',
                'creative_direction' => 'Editorial product spotlight; one hero service or a small curated selection.',
                'workflow' => array( 'Verify published FluentCart product and current variations', 'Read actual offer eligibility and dates', 'Build a relevant rather than indiscriminate audience', 'Suppress recent or ineligible purchasers as appropriate' ),
                'required_dependencies' => array( 'published_services', 'verified_product_or_booking_url' ),
                'do_not' => array( 'Make up prices, stock, product images, percentage discounts or expiry dates', 'Invent testimonials', 'Advertise unpublished products' ),
            ),
            'referrals' => array(
                'objective' => 'Help satisfied eligible customers recommend the business to others.',
                'audience_intent' => 'Existing customers, including frequent and referral advocates, when appropriate.',
                'message_angle' => 'A genuine invitation to recommend a trusted service.',
                'recommended_structure' => array( 'Why referrals matter', 'How the existing program works', 'Accurate benefit if active', 'Refer a friend CTA' ),
                'cta' => 'Refer a friend',
                'creative_direction' => 'Friendly, personal and benefit-led, with no invented reward.',
                'workflow' => array( 'Reuse existing HVACB referral and loyalty program', 'Verify that referral sharing is enabled', 'Check any reward eligibility and redemption instructions', 'Avoid repetitive requests to the same customer' ),
                'required_dependencies' => array( 'verified_referral_path' ),
                'do_not' => array( 'Create another referral or points system', 'Invent a referral code or benefit', 'Suggest rewards are payable before qualification' ),
            ),
        );
    }

    /** Business-specific design facts from existing settings, never a duplicate onboarding form. */
    public static function brand(): array {
        $b = Brand::get();
        $email_brand = CampaignBuilder::brand();
        $storefront_colors = Settings::colors();
        $sender = get_option( 'mailerpress_default_settings', array() );
        if ( ! is_array( $sender ) ) { $sender = array();
        }
        $currency = (string) BusinessContext::get()->getCurrency();
        return array(
            'name' => (string) $b['name'],
            'industry' => (string) BusinessContext::type(),
            'currency' => $currency,
            'locale' => get_locale(),
            'timezone' => wp_timezone_string(),
            'website' => home_url( '/' ),
            'booking_url' => Settings::page_url( 'home' ) ?: home_url( '/' ),
            'services_url' => Settings::page_url( 'home' ) ?: home_url( '/' ),
            'review_url' => (string) ( $b['review_url'] ?? '' ),
            'logo_url' => (string) $b['logo'],
            'address' => (string) $b['address'],
            'phone' => (string) $b['phone'],
            'public_email' => (string) $b['email'],
            'short_business_description' => (string) ( $b['about'] ?? '' ),
            'palette' => array(
                'primary' => (string) $email_brand['color'],
                'primary_text' => EmailBrand::on_color( (string) $email_brand['color'] ),
                'source' => (string) $email_brand['color_source'],
                'surface' => '#ffffff',
                'page_background' => '#f6f8fb',
                'heading_text' => '#172333',
                'body_text' => '#455468',
                'storefront' => $storefront_colors,
            ),
            'sender' => array(
                'from_name' => (string) ( $sender['fromName'] ?? '' ),
                'from_email' => (string) ( $sender['fromAddress'] ?? '' ),
                'reply_to_email' => (string) ( $sender['replyToAddress'] ?? '' ),
                'verified_domain' => null, // cannot be inferred from an address or saved MailerPress settings
            ),
        );
    }

    public static function design_system(): array {
        return array(
            'version' => 1,
            'quality_standard' => 'Premium, readable, accessible, restrained and business-specific',
            'layout' => array(
                'width' => '560–640px centred single-column main body',
                'mobile' => 'Fluid to phone width, no horizontal scrolling, touch-friendly CTAs',
                'background' => 'Subtle page background with a clean white content surface',
                'spacing' => 'Consistent 8/16/24/32px rhythm; generous breathing room',
                'hierarchy' => 'Logo or business name, compact headline, relevant imagery if authentic, clear offer or useful information, one primary CTA, simple legal footer',
            ),
            'typography' => array(
                'headline' => '26–32px desktop, shorter headlines preferred',
                'body' => '15–17px, comfortable line height approximately 1.5',
                'footer' => '12–13px, still readable on mobile',
                'fonts' => 'Email-safe system fonts; do not depend on a hosted font',
            ),
            'colour' => array(
                'primary' => 'Use palette.primary from actual business settings',
                'cta_text' => 'Use palette.primary_text for readable contrast',
                'secondary' => 'Neutral accessible text, avoid low-contrast light grey',
            ),
            'email_compatibility' => array(
                'authoring' => 'Prefer native MailerPress block editor JSON when editable content is required; also compile and save sendable HTML',
                'html' => 'Inline critical CSS, reliable table-based email layout for broad client support, absolute HTTPS links and secure image URLs',
                'images' => 'Real business/product media only; meaningful alt text, dimensions, fallback and responsive max-width',
                'unsupported' => 'No scripts, embedded forms, background video, CSS-only interactive elements or external stylesheets required for rendering',
                'accessibility' => 'Semantic headings, accessible contrast, meaningful link text and legible content with images disabled',
                'plaintext' => 'Supply a readable plain-text fallback where MailerPress supports it',
            ),
            'content' => array(
                'tone' => 'Approachable, professional, helpful and confident; adapt to the business description',
                'subject' => 'Specific, natural, useful; no fake urgency or misleading claims',
                'preheader' => 'Supplement subject, never duplicate it word-for-word',
                'personalization' => 'Use confirmed MailerPress merge tags only, and provide fallbacks for optional customer fields',
                'offers' => 'Never invent discounts, rewards, prices, availability, deadlines, ratings or testimonials',
                'geography' => 'Use actual business or booking location where relevant; never stuff unrelated cities into subject or body',
                'cta' => 'One primary action linked to a verified booking, service, review or referral destination',
            ),
            'required_marketing_footer' => array(
                'business_identity' => true,
                'postal_address' => 'Use real business address; request missing details before activating',
                'unsubscribe_token' => '%UNSUB_LINK%',
                'manage_preferences_token' => '%MANAGE_SUB_LINK%',
                'footer_css_class' => 'footer-email',
            ),
            'native_mailerpress_workflow' => array(
                'discover' => array( 'mailerpress/list-workflow-triggers', 'mailerpress/list-workflow-conditions', 'mailerpress/list-workflow-actions' ),
                'create' => array( 'mailerpress/create-workflow', 'mailerpress/create-campaign', 'mailerpress/save-campaign-content', 'mailerpress/update-campaign-settings' ),
                'verify' => array( 'mailerpress/check-campaign-send-readiness', 'MailerPress native preview and test-send' ),
                'report' => array( 'mailerpress/get-campaign-stats', 'mailerpress/get-workflow-stats' ),
                'warning' => 'A saved JSON block tree is not proof that compiled sendable HTML exists or matches the editor. Check the compiled artifact with MailerPress before enabling.',
            ),
        );
    }

    /**
     * Reusable, UNSENT native MailerPress block-tree starting structure. Created
     * in memory only when an AI asks for a guide. Not a campaign or template.
     * The AI must replace all example copy and verify any CTA before saving.
     */
    public static function editor_skeleton( string $program ): array {
        if ( ! isset( self::playbooks()[ $program ] ) ) { return array();
        }
        $brand = self::brand();
        $accent = EmailBrand::hex( $brand['palette']['primary'] ) ?: EmailBrand::FALLBACK;
        $contrast = EmailBrand::on_color( $accent );
        $h = static function ( $s ): string {
            return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
        };
        $header = '' !== $brand['logo_url']
            ? array( EmailBlocks::image( $brand['logo_url'], $brand['name'], 120 ) )
            : array( EmailBlocks::text( $h( $brand['name'] ), array(
                'size' => 22, 'weight' => 700, 'color' => $contrast,
                'align' => 'center', 'bottom' => 0,
            ) ) );
        $body = array(
            EmailBlocks::text( 'Replace with a business-specific headline', array(
                'size' => 30, 'weight' => 700, 'color' => '#172333', 'bottom' => 16, 'lh' => 1.25,
            ) ),
            EmailBlocks::text( 'Replace with concise, relevant customer-focused copy.', array(
                'size' => 16, 'color' => '#455468', 'bottom' => 18,
            ) ),
        );
        $destination = 'reviews' === $program
            ? $brand['review_url'] : $brand['booking_url'];
        if ( 'referrals' === $program ) { $destination = ''; // Never invent a personal referral link.
        }
        if ( '' !== $destination ) {
            $body[] = EmailBlocks::button( self::playbooks()[ $program ]['cta'], $destination, $accent, $contrast );
        }
        $contact = array_filter( array( $brand['name'], $brand['phone'], $brand['address'] ) );
        $footer = array(
            EmailBlocks::text( implode( '<br>', array_map( $h, $contact ) ), array(
                'size' => 13, 'color' => '#455468', 'align' => 'center', 'bottom' => 10, 'class' => 'footer-email',
            ) ),
            EmailBlocks::text( '<a href="%UNSUB_LINK%">Unsubscribe</a> &middot; <a href="%MANAGE_SUB_LINK%">Manage preferences</a>', array(
                'size' => 12, 'color' => '#64748b', 'align' => 'center', 'bottom' => 0, 'class' => 'footer-email',
            ) ),
        );
        $page = EmailBlocks::page( array(
            EmailBlocks::section( $header, $accent, array( 24, 30, 24, 30 ) ),
            EmailBlocks::section( $body, '#ffffff', array( 32, 36, 32, 36 ) ),
            EmailBlocks::section( $footer, '#f6f8fb', array( 22, 30, 24, 30 ), 'footer-email' ),
        ), '#f6f8fb' );
        return array(
            'status' => 'structural_example_only_not_ready_for_sending',
            'content' => $page,
            'source' => 'HVACB native EmailBlocks; same MailerPress editor structure as existing email templates',
            'instructions' => 'Replace both placeholder text blocks, adapt hierarchy and creative to the requested program. The footer and verified brand palette are reusable. Build and save a matching compiled HTML artifact. Do not claim this is a completed campaign.',
        );
    }

    /** Readiness is guidance, not independent authorization to send. */
    public static function readiness( string $program ): array {
        $defs = MarketingPrograms::definitions();
        if ( ! isset( $defs[ $program ] ) ) { return array( 'valid' => false, 'errors' => array( 'Unknown program.' ) );
        }
        $b = self::brand();
        $requirements = array();
        $required = static function ( string $key, bool $ok, string $message ) use ( &$requirements ): void {
            $requirements[] = array( 'key' => $key, 'ok' => $ok, 'message' => $message );
        };
        $required( 'owner_requested', MarketingPrograms::requested( $program ), 'Business owner must explicitly request this marketing program.' );
        $required( 'business_name', '' !== trim( $b['name'] ), 'Enter business name in FluentCart store settings.' );
        $required( 'contact_address', '' !== trim( $b['address'] ), 'Add the business postal address in FluentCart store settings for the email footer.' );
        $required( 'sender_from', is_email( $b['sender']['from_email'] ), 'Configure the email sender in MailerPress.' );
        // External sender authentication is an activation check, not a drafting prerequisite.
        $required( 'mailerpress', MarketingSync::available(), 'MailerPress must be installed and enabled.' );
        $products = AudienceEngine::products();
        if ( in_array( $program, array( 'repeat_bookings', 'promotions' ), true ) ) {
            $required( 'published_services', ! empty( $products ), 'Publish the relevant FluentCart product or service.' );
        }
        if ( 'repeat_bookings' === $program ) {
            $cfg = AudienceEngine::config();
            $required( 'service_cycles', ! empty( array_filter( (array) $cfg['cycles'] ) ), 'Configure at least one return cycle for the relevant service.' );
        }
        if ( 'reviews' === $program ) {
            $required( 'review_destination', '' !== trim( (string) $b['review_url'] ), 'Configure the business review destination in HVACB Reputation.' );
        }
        // Subscriber availability is informational. A new site may have zero customers,
        // which must never be treated as a platform configuration failure.
        $totals = AudienceEngine::totals();
        $blocking = array_values( array_filter( $requirements, static function ( array $r ) { return ! $r['ok']; } ) );
        return array(
            'valid' => true, 'program' => $program,
            'setup_ready' => ! $blocking, 'requirements' => $requirements,
            'unresolved' => array_column( $blocking, 'key' ),
            'subscribed_contacts_now' => (int) $totals['subscribed'],
            'external_verifications' => array( 'sender_domain_authentication', 'native_mailerpress_compiled_html', 'test_send', 'audience_suppression', 'owner_activation_approval' ),
            'zero_customers_is_valid_fresh_setup' => true,
            'activation_ready' => false,
            'activation_note' => 'Actual campaign recipient eligibility, verified offers, compiled HTML, workflow wiring, native send-readiness and explicit approval must be checked separately.',
        );
    }

    /** Operator/assistant implementation contract; this function never writes data. */
    public static function guide( string $program ): array {
        $all = MarketingPrograms::definitions();
        if ( ! isset( $all[ $program ] ) ) { return array( 'success' => false, 'error' => 'unknown_program' );
        }
        $d = $all[ $program ];
        $guide = self::playbooks()[ $program ];
        $cfg = AudienceEngine::config();
        $product_list = array();
        foreach ( AudienceEngine::products() as $id => $name ) {
            $product_list[] = array(
                'fluentcart_product_id' => $id,
                'name' => $name,
                'configured_repeat_days' => (int) ( $cfg['cycles'][ $id ] ?? 0 ),
                'price_verified' => false,
            );
        }
        return array(
            'success' => true,
            'schema_version' => self::VERSION,
            'program' => $program,
            'owner_request' => MarketingPrograms::status( $program ),
            'brief' => array(
                'business_goal' => $d['name'], 'business_description' => $d['description'],
                'implementation' => $guide, 'allowed_audiences' => $d['audiences'],
                'existing_source_of_truth' => $d['source'],
            ),
            'brand' => self::brand(),
            'design_system' => self::design_system(),
            'native_mailerpress_editor_skeleton' => self::editor_skeleton( $program ),
            'loyalty_and_communication_integrations' => EngagementCoordinator::report(),
            'creative_director' => CampaignCreativeDirector::direction( $program ),
            'owner_direction' => \HVACB\Notifications\EmailDesignPackage::active_for( $program ),
            'owner_message_rules' => \HVACB\Notifications\EmailDesignPackage::owner_rules(),
            'loyalty_merge_fields' => self::loyalty_merge_fields(),
            'published_service_catalogue' => $product_list,
            'readiness' => self::readiness( $program ),
            'assistant_runbook' => array(
                array(
                    'step' => 1, 'name' => 'Understand',
                    'instruction' => 'Read hvacb-marketing/get-brief and this guide. Confirm the owner requested this specific program. Read configured thresholds and only the real business/service data. An empty customer database is a normal new installation.',
                ),
                array(
                    'step' => 2, 'name' => 'Verify dependencies',
                    'instruction' => 'Inspect existing active MailerPress workflows and HVACB loyalty, referral and reputation systems first. Confirm any offer, service price, URL or customer reward from its authoritative source. Missing facts remain unresolved; do not invent them.',
                ),
                array(
                    'step' => 3, 'name' => 'Prepare audience',
                    'instruction' => 'Use hvacb-marketing/preview-audience for aggregate counts. Only when an approved requested program needs a persisted audience, call hvacb-marketing/provision-requested-audience for its permitted key. Do not create every available segment.',
                ),
                array(
                    'step' => 4, 'name' => 'Design and save drafts',
                    'instruction' => 'Read creative_director and use its industry-specific art direction, verified content sources, real media and individual message-stage plans. Discover MailerPress triggers, conditions and actions. Create only the authorized workflow (DRAFT) and associated automated campaign draft. Save native editable blocks and compiled HTML. Do not create an optional follow-up unless separately approved.',
                ),
                array(
                    'step' => 5, 'name' => 'Validate before linking',
                    'instruction' => 'Call hvacb-marketing/validate-email-draft on HTML; when multiple messages are proposed, call hvacb-marketing/review-creative-sequence. Independently inspect actual factual accuracy and visual quality. Use mailerpress/check-campaign-send-readiness to validate saved compiled HTML; review targeting, unsubscribe, sender, offers and duplicate workflows. Run an authorized test send and inspect actual rendering before linking.',
                ),
                array(
                    'step' => 6, 'name' => 'Request activation approval',
                    'instruction' => 'Summarize what was built and any unresolved checks. The owner request authorizes setup, not sending. Do not turn on workflows or enqueue campaigns without separate explicit authorization. Keep MailerPress as the source of campaign statistics.',
                ),
            ),
            'execution_policy' => array(
                'preview_is_not_approval' => true,
                'create_only_when_owner_requested' => true,
                'new_campaign_and_workflow_status' => 'DRAFT',
                'create_only_required_segments' => true,
                'check_no_duplicate_existing_workflow' => true,
                'verify_sendable_audience_consent' => true,
                'use_existing_hvacb_loyalty_referral_reputation' => true,
                'do_not_create_new_reward_rules' => true,
                'do_not_send_or_enable_without_explicit_owner_approval' => true,
                'verify_compiled_html_using_native_mailerpress_readiness' => true,
                'perform_real_client_preview_and_authorized_test_send_before_activation' => true,
                'recheck_booking_and_offer_eligibility_before_delivery' => true,
            ),
        );
    }

    /**
     * How to show loyalty values in a marketing email. Values are per customer and come from
     * the contact's synced fields; the reward amount and validity come from the reward catalogue.
     */
    public static function loyalty_merge_fields(): array {
        return array(
            'usage' => 'Use only these tags, always with a default. Never print a number, date or code that is not either in the reward catalogue or in one of these fields.',
            'fields' => array(
                array( 'tag' => '{{custom_data.hvacb_next_reward_expiry default="soon"}}', 'meaning' => 'Date the customer\'s next reward expires. Use for "use it by" lines.' ),
                array( 'tag' => '{{custom_data.hvacb_usable_rewards default="0"}}', 'meaning' => 'How many unused rewards the customer holds (a count, not an amount).' ),
                array( 'tag' => '{{custom_data.loyalty_points_balance default="0"}}', 'meaning' => 'Current points balance.' ),
                array( 'tag' => '{{custom_data.hvacb_referral_share_url default=""}}', 'meaning' => 'The customer\'s own referral link. Leave the block out if empty.' ),
            ),
            'reward_amount_rule' => 'State the reward amount and validity only from actual_rewards_catalogue for the reward this program uses (win-back: winback_reward_id). Say "valid for N days" using valid_days; do not invent a fixed end date.',
            'fallback_rule' => 'If a field is empty for a customer, the sentence that uses it must still read correctly with the default.',
        );
    }

    /**
     * Static creative validation. It cannot prove inbox delivery, segment execution,
     * sender authentication or that MailerPress compiled its block tree correctly.
     */
    public static function validate_draft( string $program, string $subject, string $html ): array {
        if ( ! isset( MarketingPrograms::definitions()[ $program ] ) ) { return array( 'success' => false, 'error' => 'unknown_program' );
        }
        $brand = self::brand();
        $checks = array();
        $add = static function ( string $key, bool $pass, string $severity, string $hint ) use ( &$checks ): void {
            $checks[] = array( 'key' => $key, 'pass' => $pass, 'severity' => $severity, 'message' => $hint );
        };
        $add( 'owner_request', MarketingPrograms::requested( $program ), 'blocker', 'Create only a program explicitly requested by its owner.' );
        $subject = trim( wp_strip_all_tags( $subject ) );
        $add( 'subject', ( function_exists( 'mb_strlen' ) ? mb_strlen( $subject ) : strlen( $subject ) ) >= 5 && ( function_exists( 'mb_strlen' ) ? mb_strlen( $subject ) : strlen( $subject ) ) <= 120, 'blocker', 'Provide a real, concise subject between 5 and 120 characters.' );
                $decoded = '{' === substr( ltrim( $html ), 0, 1 ) ? json_decode( $html, true ) : null;
        $is_editor_json = is_array( $decoded ) && ( isset( $decoded['type'] ) || isset( $decoded['children'] ) );
        $add( 'content_html', '' !== trim( $html ) && strlen( $html ) <= 1048576 && ! $is_editor_json && (bool) preg_match( '/<\s*(?:html|body|table|div|p|section)\b/i', $html ), 'blocker', 'Provide compiled, sendable HTML; a MailerPress JSON block tree alone is not HTML.' );
        $add( 'no_scripts', ! preg_match( '/<\s*(script|iframe|form|object|embed)\b/i', $html ) && ! preg_match( '/\bon[a-z]+\s*=/i', $html ), 'blocker', 'Email HTML must not include scripts, forms or event handlers.' );
        $add( 'no_sample_links', ! preg_match( '~https?://(?:example\.(?:com|test|org)|localhost)(?:[/"\x27?]|$)~i', $html ), 'blocker', 'Remove example.com/test links and use verified business destinations.' );
        $add( 'no_unedited_placeholder_copy', ! preg_match( '/\b(?:replace with|lorem ipsum|insert (?:copy|text|headline|content) here)\b/i', $html ), 'blocker', 'Replace skeleton placeholder copy with finished, business-specific content.' );
        $existing = EmailPreflight::check( $html, CampaignBuilder::brand(), true );
        foreach ( $existing['required'] as $row ) {
            $add( 'preflight_' . sanitize_key( (string) $row[0] ), (bool) $row[1], 'blocker', (string) $row[2] );
        }
        if ( in_array( $program, array( 'reviews', 'repeat_bookings', 'winback', 'promotions', 'referrals' ), true ) ) {
            $add( 'primary_https_cta', (bool) preg_match( '/<a\b[^>]*href\s*=\s*["\x27]https:\/\//i', $html ), 'blocker', 'Use at least one genuine, absolute HTTPS CTA link.' );
        }
        $add( 'email_images_alt', ! preg_match( '/<img\b(?![^>]*\balt\s*=)[^>]*>/i', $html ), 'advice', 'Use meaningful alt text for all images.' );
        $add( 'body_size', strlen( $html ) <= 200000, 'advice', 'Keep HTML lean to avoid email clipping.' );
        $add( 'sender_identity', is_email( $brand['sender']['from_email'] ) && '' !== trim( $brand['name'] ), 'blocker', 'Complete sender and business identity before sending.' );
        $add( 'sender_authentication', false, 'external', 'Verify SPF, DKIM and DMARC with the actual delivery provider before activation.' );
        $add( 'native_compilation', false, 'external', 'Run MailerPress check-campaign-send-readiness after saving editor JSON and compiled HTML.' );
        $add( 'real_client_preview', false, 'external', 'Preview in MailerPress, run an authorized test send, inspect mobile and dark mode rendering.' );
        $add( 'consent_and_workflow', false, 'external', 'Verify MailerPress recipient subscription filters, suppression, workflow triggers and owner activation approval.' );
        $blockers = array_values( array_filter( $checks, static function ( array $v ) { return 'blocker' === $v['severity'] && ! $v['pass']; } ) );
        $advice = array_values( array_filter( $checks, static function ( array $v ) { return 'advice' === $v['severity'] && ! $v['pass']; } ) );
        $external = array_values( array_filter( $checks, static function ( array $v ) { return 'external' === $v['severity']; } ) );
        return array(
            'success' => true, 'program' => $program,
            'content_checks_passed' => count( $blockers ) === 0,
            'activation_ready' => false, // unverified checks always remain outside draft validation
            'blocking_issues' => $blockers, 'advice' => $advice,
            'external_checks_required' => $external, 'checks' => $checks,
        );
    }
}
