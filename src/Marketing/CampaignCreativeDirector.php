<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;
use HVACB\Core\TerminologyRegistry;
use HVACB\Catalogue\BookableCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Provider-neutral creative direction for owner-requested marketing programs.
 * Every response is read-only. These are editorial instructions, never a send
 * request, campaign, subject-line generator, creative asset or scheduled workflow.
 */
final class CampaignCreativeDirector {
    const VERSION = 1;

    /** Intent-specific visual and editorial direction rather than a fixed template. */
    private static function profiles(): array {
        return array(
            'repeat_bookings' => array(
                'archetype' => 'service_reminder',
                'design' => 'Calm, practical editorial note. A concise headline, useful service context and a prominent single booking button.',
                'goal' => 'Help a customer recognize a genuine repeat-service need.',
                'length' => 'short_to_medium',
                'images' => 'Use at most one approved product/service image when it aids recognition; text-only is fine.',
                'initial' => array(
                    'angle' => 'Useful service-timing guidance, without assuming something is broken.',
                    'opening' => 'Lead with the actual completed service and its configured return timing.',
                    'required_sections' => array( 'personal_relevance', 'why_this_service_may_be_due', 'real_service_details', 'verified_booking_cta' ),
                    'optional_sections' => array( 'approved_service_photo', 'practical_care_tip' ),
                ),
                'followup' => array(
                    'angle' => 'Make booking easier or answer a common service question; do not simply repeat the initial reminder.',
                    'opening' => 'Lead with convenience, availability of a self-service booking link or a genuinely helpful tip.',
                    'required_sections' => array( 'new_customer_value', 'short_booking_cta' ),
                    'optional_sections' => array( 'verified_service_faq' ),
                ),
                'conversion' => 'completed_repeat_booking',
                'never_claim' => array( 'guaranteed performance improvement', 'unverified maintenance requirement', 'discount without approved reward' ),
            ),
            'winback' => array(
                'archetype' => 'warm_invitation',
                'design' => 'Welcoming, human and reassuring. A strong headline with generous whitespace; one relevant visual if genuinely available.',
                'goal' => 'Give an inactive customer a good reason to return.',
                'length' => 'medium',
                'images' => 'Use a real service, team or environment image when available; omit imagery rather than use generic stock.',
                'initial' => array(
                    'angle' => 'A warm reconnection with a relevant actual service or approved reward.',
                    'opening' => 'Welcome them back without suggesting they were forgotten or tracked intrusively.',
                    'required_sections' => array( 'warm_welcome', 'relevant_actual_services', 'clear_booking_cta' ),
                    'optional_sections' => array( 'approved_existing_winback_benefit', 'verified_service_image' ),
                ),
                'followup' => array(
                    'angle' => 'Offer helpful choice, an alternative service angle or practical information rather than resending the same discount.',
                    'opening' => 'Highlight an independently useful benefit or service, not pressure or artificial expiry.',
                    'required_sections' => array( 'fresh_reason_to_engage', 'simple_next_step' ),
                    'optional_sections' => array( 'verified_service_selection' ),
                ),
                'conversion' => 'reactivated_booking',
                'never_claim' => array( 'limited-time reward without confirmed terms', 'fake last chance', 'personal visit details not confirmed' ),
            ),
            'vip' => array(
                'archetype' => 'premium_recognition',
                'design' => 'Editorial, elegant and minimal. Refined typography, restrained colours and no generic discount-banner overload.',
                'goal' => 'Make genuinely qualifying loyal customers feel valued.',
                'length' => 'short',
                'images' => 'Prefer an authentic service, team or brand detail; a well-typeset text-only email is excellent.',
                'initial' => array(
                    'angle' => 'Personal appreciation for actual qualifying loyalty.',
                    'opening' => 'Lead with genuine thanks and recognition, not a fabricated exclusive reward.',
                    'required_sections' => array( 'personal_appreciation', 'reason_for_recognition', 'appropriate_next_step' ),
                    'optional_sections' => array( 'verified_existing_loyalty_perk' ),
                ),
                'followup' => array(
                    'angle' => 'Provide a useful recommendation or genuine new privilege, not another congratulations message.',
                    'opening' => 'Share a relevant verified service, recommendation or program update.',
                    'required_sections' => array( 'fresh_value_to_vip', 'optional_engagement_cta' ),
                    'optional_sections' => array( 'approved_new_benefit' ),
                ),
                'conversion' => 'vip_retained_or_repeat_booking',
                'never_claim' => array( 'VIP tier not proven by current thresholds', 'nonexistent member benefits', 'exclusive access not actually available' ),
            ),
            'reviews' => array(
                'archetype' => 'personal_thank_you',
                'design' => 'Very short personal thank-you with one honest-feedback button. Avoid heavy marketing or excessive imagery.',
                'goal' => 'Invite an authentic, voluntary review after a real completed service.',
                'length' => 'very_short',
                'images' => 'Logo only or no image; avoid decorative stars that appear to prejudge the rating.',
                'initial' => array(
                    'angle' => 'Thank the customer, then invite honest feedback.',
                    'opening' => 'Reference a completed service if verified, otherwise thank them generically.',
                    'required_sections' => array( 'real_thank_you', 'neutral_review_request', 'verified_review_cta' ),
                    'optional_sections' => array( 'short_service_reference' ),
                ),
                'followup' => array(
                    'angle' => 'Generally avoid a second review request; when specifically approved, use one respectful, brief nudge.',
                    'opening' => 'Give an easy option to leave feedback without implying any obligation.',
                    'required_sections' => array( 'polite_optional_nudge', 'verified_review_cta' ),
                    'optional_sections' => array(),
                ),
                'conversion' => 'legitimate_feedback',
                'never_claim' => array( 'only positive reviews wanted', 'reward for a positive rating', 'a customer testimonial that was not written by them' ),
            ),
            'promotions' => array(
                'archetype' => 'curated_service_spotlight',
                'design' => 'Visual product/service editorial. One strong hero or a small curated grid, verified detail and a clear CTA.',
                'goal' => 'Make an actual relevant offer or service easy to understand and book.',
                'length' => 'medium',
                'images' => 'Prefer actual FluentCart product hero/variation media; no fabricated photos, prices, awards or availability.',
                'initial' => array(
                    'angle' => 'Highlight a specific relevant product or service with truthful benefits.',
                    'opening' => 'Start with customer relevance and a real offering rather than a generic loud sale headline.',
                    'required_sections' => array( 'relevant_use_case', 'verified_service_details', 'authentic_media_if_available', 'verified_service_cta' ),
                    'optional_sections' => array( 'confirmed_price', 'eligible_promotion_terms' ),
                ),
                'followup' => array(
                    'angle' => 'Show a different use case, answer a practical question or feature another verified complementary offering.',
                    'opening' => 'Lead with new information; do not repeat the hero and subject of the first message.',
                    'required_sections' => array( 'different_benefit_or_use_case', 'verified_product_cta' ),
                    'optional_sections' => array( 'alternate_service_image', 'verified_faq' ),
                ),
                'conversion' => 'verified_service_booking_or_purchase',
                'never_claim' => array( 'invented percentage discount', 'fabricated before/after results', 'unverified current price or stock' ),
            ),
            'referrals' => array(
                'archetype' => 'personal_recommendation',
                'design' => 'Warm, personal, and very easy to share. Compact copy and a single truthful referral action.',
                'goal' => 'Invite satisfied customers to share an existing referral program.',
                'length' => 'short',
                'images' => 'Usually text and business identity; no invented happy-customer portraits or endorsements.',
                'initial' => array(
                    'angle' => 'Explain the genuine existing invitation and what both parties receive, if configured.',
                    'opening' => 'Lead with gratitude and sharing, not a made-up reward amount.',
                    'required_sections' => array( 'why_share', 'verified_referral_steps', 'real_referral_destination' ),
                    'optional_sections' => array( 'existing_approved_referral_benefits' ),
                ),
                'followup' => array(
                    'angle' => 'Clarify how sharing works or explain a genuinely different customer benefit.',
                    'opening' => 'Provide a short helpful how-to, not another copy of the invitation.',
                    'required_sections' => array( 'clear_new_explanation', 'verified_share_path' ),
                    'optional_sections' => array(),
                ),
                'conversion' => 'qualified_referral',
                'never_claim' => array( 'referral code not assigned to this customer', 'automatic reward before qualification', 'existing referral code shared across all customers' ),
            ),
        );
    }

    /** Advises expression, not sector-specific facts or universal design stereotypes. */
    private static function industry_profiles(): array {
        return array(
            'hvac' => array( 'tone' => 'Helpful, precise and reassuring', 'emphasis' => 'Comfort, reliable service, convenience and routine care', 'visual' => 'Genuine equipment/service photography and a clean utilitarian layout', 'avoid' => 'Guaranteed energy savings or invented technical outcomes' ),
            'salon' => array( 'tone' => 'Warm, polished and personal', 'emphasis' => 'Confidence, expert care, appointments and appropriate services', 'visual' => 'Elegant editorial style; real treatment/team/gallery photography', 'avoid' => 'Beauty claims without evidence or unrealistic transformations' ),
            'bakery' => array( 'tone' => 'Warm, sensory and celebratory', 'emphasis' => 'Freshness when verified, craftsmanship, occasion and ease of ordering', 'visual' => 'Authentic product photography, airy layout and pleasing restraint', 'avoid' => 'Unverified freshness, ingredients, dietary certifications or delivery promises' ),
            'cakes' => array( 'tone' => 'Celebratory, personal and inviting', 'emphasis' => 'Occasion, real product detail and ordering convenience', 'visual' => 'Verified cake imagery as hero; let craftsmanship lead', 'avoid' => 'Unverified customisation, delivery timing or allergen claims' ),
            'cake-shop' => array( 'tone' => 'Celebratory, personal and inviting', 'emphasis' => 'Occasion, real product detail and ordering convenience', 'visual' => 'Verified product photos and expressive but legible type', 'avoid' => 'Unverified ingredients, availability or delivery promises' ),
            'pet-services' => array( 'tone' => 'Friendly, caring and clear', 'emphasis' => 'Pet comfort, familiarity and gentle service', 'visual' => 'Real pet/service photos with a friendly, uncluttered look', 'avoid' => 'Medical claims or guarantees of animal behaviour' ),
            'pet-clinic' => array( 'tone' => 'Reassuring, empathetic and factual', 'emphasis' => 'Professional care and clear appointment information', 'visual' => 'Trustworthy, understated photos of actual practice', 'avoid' => 'Diagnosis, medical promises or sensitive patient details' ),
            'automotive' => array( 'tone' => 'Practical, transparent and competent', 'emphasis' => 'Maintenance, scheduling and trustworthy service', 'visual' => 'Actual vehicle/service photos with strong visual hierarchy', 'avoid' => 'Guarantees of safety or performance not supported by service facts' ),
            'restaurant' => array( 'tone' => 'Welcoming, appetising and local', 'emphasis' => 'Genuine menu highlights and verified dining details', 'visual' => 'Real food photography with uncluttered editorial treatment', 'avoid' => 'Unverified menu prices, ingredients or availability' ),
            'cafe' => array( 'tone' => 'Relaxed, warm and approachable', 'emphasis' => 'Real specialties, neighbourhood welcome and visits', 'visual' => 'Real café interior/product photos and spacious typography', 'avoid' => 'Made-up menu items, prices or hours' ),
            'retail' => array( 'tone' => 'Clear, stylish and product-led', 'emphasis' => 'Product details, benefits and confirmed offers', 'visual' => 'Verified product imagery in a compact editorial commerce layout', 'avoid' => 'Artificial scarcity or unsupported product claims' ),
            'photographer' => array( 'tone' => 'Artistic, confident and considerate', 'emphasis' => 'Portfolio, real sessions and memorable moments', 'visual' => 'Authentic owned portfolio imagery, restrained captions', 'avoid' => 'Invented client testimonials or usage rights' ),
            'driving-school' => array( 'tone' => 'Encouraging, straightforward and supportive', 'emphasis' => 'Real lessons, learner confidence and clear next steps', 'visual' => 'Practical lessons/school photography', 'avoid' => 'Guarantees of passing tests' ),
            'pest-control' => array( 'tone' => 'Calm, transparent and service-oriented', 'emphasis' => 'Careful inspection, sensible care and clear services', 'visual' => 'Real team/equipment photos, no graphic scare tactics', 'avoid' => 'Promises of permanent eradication or medical claims' ),
            'plumber' => array( 'tone' => 'Reliable, responsive and direct', 'emphasis' => 'Actual services, transparent next steps and convenience', 'visual' => 'Professional service imagery and readable functional design', 'avoid' => 'Unsubstantiated emergency availability' ),
            'electrician' => array( 'tone' => 'Trustworthy, precise and helpful', 'emphasis' => 'Actual qualifications when verified and straightforward service', 'visual' => 'Professional project/team images', 'avoid' => 'Unverified safety guarantees or certifications' ),
            'lawyer' => array( 'tone' => 'Discreet, authoritative and careful', 'emphasis' => 'Appropriate consultation and real professional scope', 'visual' => 'Restrained text-first design, no client case imagery without permission', 'avoid' => 'Predictions of legal outcomes, client details or misleading expertise claims' ),
            'real-estate' => array( 'tone' => 'Credible, informed and aspirational', 'emphasis' => 'Real available listings and verified service facts', 'visual' => 'Licensed listing photography only', 'avoid' => 'Invented property prices, availability or investment returns' ),
            'generic' => array( 'tone' => 'Professional, friendly and relevant', 'emphasis' => 'Useful genuine services and one clear next step', 'visual' => 'Actual brand imagery when available; strong typography otherwise', 'avoid' => 'Generic unverifiable claims or excessive sales language' ),
        );
    }

    /** Approximate editorial limits; never minimums or pressure to pad copy. */
    private static function word_budgets(): array {
        return array(
            'repeat_bookings' => array( 'initial' => array( 70, 145 ), 'followup' => array( 45, 100 ) ),
            'winback' => array( 'initial' => array( 80, 160 ), 'followup' => array( 55, 115 ) ),
            'vip' => array( 'initial' => array( 55, 110 ), 'followup' => array( 45, 95 ) ),
            'reviews' => array( 'initial' => array( 35, 75 ), 'followup' => array( 25, 60 ) ),
            'promotions' => array( 'initial' => array( 100, 190 ), 'followup' => array( 65, 135 ) ),
            'referrals' => array( 'initial' => array( 60, 120 ), 'followup' => array( 45, 90 ) ),
        );
    }

    /** Non-persistent industry lookups allow pure tests without changing site settings. */
    public static function industry_profile( string $industry ): array {
        $profiles = self::industry_profiles();
        $key = sanitize_key( $industry );
        return $profiles[ $key ] ?? $profiles['generic'];
    }

    /** Per-program content sources; never fetch contact-level PII in creative briefing. */
    private static function evidence_map( string $program ): array {
        $base = array(
            'business_identity' => array( 'source' => 'HVACB Storefront / FluentCart settings', 'status' => 'read_from_config', 'requirements' => 'Name, colours, truthful contact details and verified URL.' ),
            'customer_segmentation' => array( 'source' => 'HVACB Smart Customer Segmentation', 'status' => 'rules_available_not_recipient_authorization', 'requirements' => 'Read owner-defined thresholds, active program and eligible subscribed recipients.' ),
            'personalization' => array( 'source' => 'MailerPress authorized merge tags', 'status' => 'must_validate', 'requirements' => 'Only supported merge tags with fallback. Never include private appointment/spending details without verified consent and context.' ),
        );
        $specific = array(
            'repeat_bookings' => array( 'service_due' => array( 'source' => 'Completed HVACB service + configured product cycle', 'status' => 'per_recipient_verification', 'requirements' => 'Real performed date, service/product and absence of matching upcoming booking.' ) ),
            'winback' => array( 'winback_offer' => array( 'source' => 'HVACB Win-Back reward options', 'status' => 'requires_current_eligibility', 'requirements' => 'Actual configured reward, expiry and eligibility. Remove offer section when none exists.' ) ),
            'vip' => array( 'loyalty_benefit' => array( 'source' => 'HVACB Rewards and myCred', 'status' => 'requires_active_program', 'requirements' => 'Only currently eligible loyalty benefits. VIP classification must match configured thresholds.' ) ),
            'reviews' => array( 'review_destination' => array( 'source' => 'HVACB Reputation', 'status' => 'requires_real_link', 'requirements' => 'Existing genuine review link; never gate by rating or offer incentives for positive reviews.' ) ),
            'promotions' => array( 'catalogue' => array( 'source' => 'Published FluentCart products/variations', 'status' => 'read_only_needs_current_verification', 'requirements' => 'Confirm product, image usage, price, variation, availability and offer terms before composing copy.' ) ),
            'referrals' => array( 'referral_link' => array( 'source' => 'HVACB Referral Program', 'status' => 'requires_customer_specific_link', 'requirements' => 'Correct eligible customer-specific referral link and verified reward rules; never substitute generic site code.' ) ),
        );
        return array_merge( $base, $specific[ $program ] ?? array() );
    }

    /** Public published products only. Asset provenance rather than stock imagery. */
    public static function service_media( int $limit = 12 ): array {
        $limit = max( 1, min( 20, $limit ) );
        $posts = get_posts( array(
            'post_type' => BookableCatalogue::POST_TYPE,
            'post_status' => 'publish',
            'numberposts' => $limit,
            'orderby' => 'title',
            'order' => 'ASC',
            'suppress_filters' => false,
        ) );
        $items = array();
        foreach ( $posts as $p ) {
            $id = (int) $p->ID;
            $thumbnail_id = (int) get_post_thumbnail_id( $id );
            $image_url = $thumbnail_id ? wp_get_attachment_image_url( $thumbnail_id, 'medium_large' ) : false;
            $image_url = $image_url && 0 === strpos( (string) $image_url, 'https://' ) ? (string) $image_url : '';
            $permalink = get_permalink( $id );
            $items[] = array(
                'fluentcart_product_id' => $id,
                'name' => (string) $p->post_title,
                'url' => $permalink ? (string) $permalink : '',
                'product_image_url' => $image_url,
                'media_source' => $image_url ? 'published_product_featured_image' : 'none',
                'media_usage_approval' => 'verify_ownership_and_campaign_rights',
                'price_and_availability_verified' => false,
                'may_be_booked' => 'check_actual_booking_configuration_and_variant',
            );
        }
        return $items;
    }

    private static function stage( array $spec, string $stage ): array {
        $block_order = 'initial' === $stage
            ? array( 'brand_identity', 'concise_human_headline', 'relevant_main_message', 'verified_proof_or_service', 'single_primary_action', 'compliant_footer' )
            : array( 'brand_identity', 'different_short_headline', 'new_information_or_objection_resolution', 'verified_next_action', 'compliant_footer' );
        return array(
            'stage' => $stage,
            'objective' => 'initial' === $stage ? 'Introduce a relevant reason to act' : 'Offer different value without repeating the first email',
            'message_role' => $spec[ $stage ]['angle'],
            'opening_direction' => $spec[ $stage ]['opening'],
            'required_content_sections' => $spec[ $stage ]['required_sections'],
            'optional_content_sections' => $spec[ $stage ]['optional_sections'],
            'layout_blocks' => $block_order,
            'subject_line_strategy' => 'initial' === $stage ? 'Clear useful benefit; avoid misleading urgency' : 'A distinct topic; no Re:, Fwd:, fake last chance or repeat of the initial subject',
            'preheader_strategy' => 'Add a different helpful detail not already present in the subject.',
            'default_state' => 'draft_only',
        );
    }

    /**
     * Read-only; optional second message is an editorial option, never scheduled
     * or approved by simply selecting the program.
     */
    public static function direction( string $program, string $stage = 'all' ): array {
        $definitions = MarketingPrograms::definitions();
        if ( ! isset( $definitions[ $program ] ) ) { return array( 'success' => false, 'error' => 'unknown_program' );
        }
        if ( ! in_array( $stage, array( 'initial', 'followup', 'all' ), true ) ) { return array( 'success' => false, 'error' => 'invalid_stage' );
        }
        $specs = self::profiles();
        $spec = $specs[ $program ];
        $industry = BusinessContext::type();
        $industry_spec = self::industry_profile( $industry );
        $brand = CampaignFoundation::brand();
        $brand_has_images = '' !== (string) $brand['logo_url'];
        $media = self::service_media();
        $has_service_images = count( array_filter( $media, static function ( $p ) { return '' !== $p['product_image_url']; } ) ) > 0;
        $stage_plans = array();
        foreach ( ( 'all' === $stage ? array( 'initial', 'followup' ) : array( $stage ) ) as $key ) {
            $stage_plans[ $key ] = self::stage( $spec, $key );
        }
        return array(
            'success' => true,
            'creative_director_version' => self::VERSION,
            'program' => $program,
            'business_industry' => $industry,
            'owner_requested' => MarketingPrograms::requested( $program ),
            'brand' => array(
                'name' => $brand['name'], 'currency' => $brand['currency'], 'locale' => $brand['locale'],
                'colour' => $brand['palette']['primary'], 'text_on_colour' => $brand['palette']['primary_text'],
                'has_logo' => $brand_has_images, 'actual_logo_url' => $brand['logo_url'],
            ),
            'industry_creative_profile' => $industry_spec,
            'campaign_creative_profile' => array(
                'archetype' => $spec['archetype'],
                'objective' => $spec['goal'],
                'creative_style' => $spec['design'],
                'length' => $spec['length'],
                'editorial_word_count_ranges' => self::word_budgets()[ $program ],
                'word_count_guidance' => 'Indicative only; choose the shortest amount of truthful, useful copy needed. Never pad a message.',
                'image_policy' => $spec['images'],
                'conversion_goal' => $spec['conversion'],
                'claims_prohibited_without_evidence' => $spec['never_claim'],
            ),
            'recommended_email_count' => 1,
            'possible_followup' => array(
                'available_as_optional_creative_direction' => true,
                'requested_or_scheduled' => false,
                'default_action' => 'Do not create or schedule follow-up without separately approved sequence and suppression/frequency configuration.',
                'conditions' => array(
                    'explicit_owner_sequence_approval',
                    'verified_eligibility_at_send_time',
                    'exclude_rebooked_or_converted_contacts',
                    'honour_unsubscribes_and_suppression',
                    'prevent_duplicate_or_overlapping_workflows',
                ),
                'recommended_spacing_days' => null,
                'note' => 'No timing is assumed. A fresh business can have zero customers; plan remains valid.',
            ),
            'message_stages' => $stage_plans,
            'content_sources' => self::evidence_map( $program ),
            'available_service_media' => $media,
            'visual_policy' => array(
                'has_verified_service_image_candidate' => $has_service_images,
                'choose_images_from_source_only' => 'Use actual business or FluentCart media after verifying permission and relevance.',
                'no_images_fallback' => 'Strong text-led visual hierarchy with real brand colours and a readable single CTA.',
                'editable_blocks' => 'Native MailerPress page/section/column/text/button/image blocks, plus compiled HTML.',
            ),
            'copy_rules' => array(
                'purpose_driven' => true,
                'different_subject_and_message_angle_per_stage' => true,
                'avoid_generic_ai_phrases' => true,
                'avoid_unverified_prices_discounts_claims_reviews_urgency' => true,
                'no_fake_customer_testimonials' => true,
                'no_detailed_contact_data_in_brief' => true,
                'real_locality_only' => true,
                'personalize_only_when_eligibility_and_merge_tags_verified' => true,
                'one_verified_cta' => true,
                'real_business_footer_and_mailerpress_unsubscribe' => true,
            ),
            'implementation' => array(
                'read_first' => 'hvacb-marketing/get-brief and hvacb-marketing/get-campaign-guide',
                'draft_only' => true,
                'do_not_create_a_campaign_on_guide_access' => true,
                'review_copy_and_email_html_before_linking' => 'hvacb-marketing/validate-email-draft',
                'review_stages_together' => 'hvacb-marketing/review-creative-sequence',
                'native_mailerpress_send_readiness_required' => true,
                'owner_approval_required_to_activate' => true,
            ),
        );
    }

    /** A punctuation-insensitive similarity signal for distinct creative angles. */
    private static function tokens( string $s ): array {
        $s = wp_strip_all_tags( $s );
        $s = strtolower( html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        preg_match_all( '/[\p{L}\p{N}]+/u', $s, $hits );
        $ignore = array_flip( array( 'the','and','for','with','your','you','our','are','can','this','that','from','will','have','a','an','to','of','in','on','at','is','be','or','it','we','us','get','now','more','my','by','as','do','so' ) );
        return array_values( array_unique( array_filter( $hits[0] ?? array(), static function( $v ) use ( $ignore ) {
            return strlen( $v ) >= 3 && ! isset( $ignore[ $v ] );
        } ) ) );
    }
    private static function overlap( string $left, string $right ): float {
        $l = self::tokens( $left );
        $r = self::tokens( $right );
        if ( ! $l || ! $r ) { return 0.0;
        }
        $both = array_intersect( $l, $r );
        $union = array_unique( array_merge( $l, $r ) );
        return count( $both ) / count( $union );
    }

    /**
     * Content QA on two proposed messages; never interprets this as permission
     * to create or send either. It is a heuristic, not semantic assessment.
     */
    public static function review_sequence( string $program, array $messages ): array {
        if ( ! isset( MarketingPrograms::definitions()[ $program ] ) ) { return array( 'success' => false, 'error' => 'unknown_program' );
        }
        if ( count( $messages ) < 1 || count( $messages ) > 2 ) { return array( 'success' => false, 'error' => 'invalid_message_count' );
        }
        $results = array(); $problems = array();
        foreach ( $messages as $index => $msg ) {
            if ( ! is_array( $msg ) ) { return array( 'success' => false, 'error' => 'invalid_message' );
            }
            $subject = trim( (string) ( $msg['subject'] ?? '' ) );
            $preheader = trim( (string) ( $msg['preheader'] ?? '' ) );
            $body = trim( (string) ( $msg['body_text'] ?? '' ) );
            $valid = '' !== $subject && '' !== $preheader && '' !== $body
                && strlen( $subject ) <= 255 && strlen( $preheader ) <= 300 && strlen( $body ) <= 12000;
            $results[] = array( 'stage' => 0 === $index ? 'initial' : 'followup', 'has_required_fields' => $valid );
            if ( ! $valid ) { $problems[] = 'Message ' . ( $index + 1 ) . ' needs a subject, preheader and nonempty copy.';
            }
        }
        $signals = array();
        if ( count( $messages ) === 2 ) {
            $a = $messages[0]; $b = $messages[1];
            $subject = self::overlap( (string) $a['subject'], (string) $b['subject'] );
            $body = self::overlap( (string) $a['body_text'], (string) $b['body_text'] );
            $identical = trim( strtolower( (string) $a['subject'] ) ) === trim( strtolower( (string) $b['subject'] ) );
            $signals = array(
                'subject_overlap' => round( $subject, 3 ),
                'body_overlap' => round( $body, 3 ),
                'same_subject' => $identical,
            );
            if ( $identical || $subject >= 0.72 ) { $problems[] = 'Follow-up subject repeats the initial message too closely.';
            }
            if ( trim( strtolower( (string) $a['preheader'] ) ) === trim( strtolower( (string) $b['preheader'] ) ) ) {
                $problems[] = 'Follow-up preheader repeats the initial message.';
            }
            if ( $body >= 0.68 ) { $problems[] = 'Follow-up body repeats too much of the initial message; add new value.';
            }
        }
        if ( ! MarketingPrograms::requested( $program ) ) { $problems[] = 'This marketing program has not been requested by the business owner.';
        }
        return array(
            'success' => true,
            'program' => $program,
            'creative_differences_passed' => ! $problems,
            'activation_ready' => false,
            'sequence_approved' => false,
            'issues' => $problems,
            'messages' => $results,
            'similarity_signals' => $signals,
            'limitations' => 'Text similarity is a screening heuristic; an editor must review actual usefulness, factual claims, permission and visual differentiation. No follow-up is authorized by this result.',
        );
    }
}
