<?php
namespace HVACB\Reputation;

use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessContext;
use HVACB\Storefront\Brand;
use HVACB\Support\RateLimiter;
use HVACB\Support\SignedLink;

defined( 'ABSPATH' ) || exit;

/** Two-route customer review experience and optional, explicit service-resolution request. */
final class Feedback {
    const PURPOSE = 'reputation_feedback';

    public static function register(): void {
        add_filter( 'hvacb_booking_email', array( __CLASS__, 'completed_email' ), 40, 3 );
        add_action( 'template_redirect', array( __CLASS__, 'page' ), 1 );
        add_action( 'admin_post_nopriv_hvacb_reputation_event', array( __CLASS__, 'track' ) );
        add_action( 'admin_post_hvacb_reputation_event', array( __CLASS__, 'track' ) );
    }

    public static function eligible( array $booking ): bool {
        return ! empty( $booking['id'] ) && ! empty( $booking['booking_id'] ) &&
            (int) ( $booking['business_id'] ?? 0 ) === (int) BusinessContext::business_id() &&
            'success' === (string) ( $booking['status'] ?? '' ) &&
            'completed' === (string) ( $booking['fulfilment_status'] ?? '' ) &&
            ! empty( $booking['email_verified'] ) && empty( $booking['is_test'] ) &&
            is_email( (string) ( $booking['customer_email'] ?? '' ) );
    }

    public static function link( array $booking ): string {
        return add_query_arg( 'hvacb_review', SignedLink::make(
            (string) $booking['booking_id'], self::PURPOSE, 60 * DAY_IN_SECONDS
        ), home_url( '/' ) );
    }

    public static function completed_email( $mail, $kind, $booking ) {
        if ( 'completed' !== $kind || ! is_array( $mail ) || ! is_array( $booking ) ||
            ! self::eligible( $booking ) || ! Settings::get()['enabled'] ) { return $mail;
        }
        $brand = Brand::get();
        $business = (string) ( $brand['name'] ?? get_bloginfo( 'name' ) );
        $service = ChoiceLibrary::service( $booking );
        $intro = WritingStudio::invitation( $business, $service );
        $cta = '<div style="margin:20px 0"><p>' . nl2br( esc_html( $intro ) ) . '</p>' .
            '<p style="text-align:center"><a href="' . esc_url( self::link( $booking ) ) .
            '">' . esc_html__( 'Share your experience', 'hvacb' ) . '</a></p></div>';
        $html = (string) ( $mail['html'] ?? '' );
        $mail['html'] = false !== strpos( $html, '</body>' )
            ? str_replace( '</body>', $cta . '</body>', $html )
            : $html . $cta;
        return $mail;
    }

    public static function booking_from_token( string $token ): ?array {
        $ref = SignedLink::verify( $token, self::PURPOSE );
        if ( ! $ref ) { return null;
        }
        $booking = ( new BookingRepository() )->find_by_public_id( $ref );
        return is_array( $booking ) && self::eligible( $booking ) ? $booking : null;
    }

    /** Best-effort, distinct non-sensitive interaction events; never counts actual Google reviews. */
    public static function track(): void {
        $token = sanitize_text_field( (string) wp_unslash( $_POST['token'] ?? '' ) );
        $booking = self::booking_from_token( $token );
        $kind = sanitize_key( (string) wp_unslash( $_POST['kind'] ?? '' ) );
        if ( ! $booking || ! Settings::get()['enabled'] || ! in_array( $kind, array( 'assistant_opened', 'google_opened', 'draft_copied' ), true ) ||
             ! RateLimiter::hit( 'repute_evt_' . substr( hash( 'sha256', $token ), 0, 12 ), 80, HOUR_IN_SECONDS ) ) {
            status_header( 400 );
            exit;
        }
        Events::record( $booking, $kind );
        status_header( 204 );
        exit;
    }

    public static function page(): void {
        if ( ! isset( $_GET['hvacb_review'] ) ) { return;
        }
        $token = sanitize_text_field( (string) wp_unslash( $_GET['hvacb_review'] ) );
        $booking = self::booking_from_token( $token );
        $enabled = Settings::get()['enabled'];
        $valid = $enabled && $booking;
        $case_id = 0;
        $error = '';
        if ( $valid && 'POST' === (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) && 'submit_case' === (string) ( $_POST['intent'] ?? '' ) ) {
            $nonce = sanitize_text_field( (string) wp_unslash( $_POST['_wpnonce'] ?? '' ) );
            if ( ! wp_verify_nonce( $nonce, 'hvacb_case_' . (int) $booking['id'] ) ) {
                $error = __( 'This form expired. Refresh the page and try again.', 'hvacb' );
            } elseif ( ! RateLimiter::hit( 'repute_case_' . substr( hash( 'sha256', $token ), 0, 12 ), 8, HOUR_IN_SECONDS ) ) {
                $error = __( 'Too many requests. Please try again later.', 'hvacb' );
            } else {
                $raw = wp_unslash( $_POST['issues'] ?? '[]' );
                $keys = is_string( $raw ) ? json_decode( $raw, true ) : array();
                $keys = is_array( $keys ) ? array_slice( array_filter( $keys, 'is_string' ), 0, 20 ) : array();
                $service_context = ServiceContext::resolve(
                    $booking, sanitize_key( (string) wp_unslash( $_POST['service_key'] ?? '' ) ),
                    (string) wp_unslash( $_POST['service_name'] ?? '' )
                );
                $case_id = Cases::submit( $booking, $keys,
                    (string) wp_unslash( $_POST['note'] ?? '' ), ! empty( $_POST['contact_requested'] ), $service_context );
                if ( ! $case_id ) { $error = __( 'We could not save your request. Please try again or contact the business.', 'hvacb' );
                }
            }
        }
        if ( $valid ) { Events::record( $booking, 'invite_shown' );
        }
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow', true );
        header( 'Referrer-Policy: no-referrer', true );
        status_header( $valid ? 200 : 404 );
        $brand = Brand::get();
        $business = (string) ( $brand['name'] ?? get_bloginfo( 'name' ) );
        $services = $valid ? ServiceContext::booked( $booking ) : array();
        $service_context = $valid ? $services[0] : array();
        $service = $valid ? (string) $service_context['label'] : '';
        $hybrid_by_service = array();
        $hybrid_contexts = array();
        $groups_by_service = array();
        $prompts_by_service = array();
        if ( $valid ) {
            foreach ( $services as $choice ) {
                $groups_by_service[ $choice['key'] ] = ChoiceLibrary::groups( $booking, $choice );
                $hybrid_by_service[ $choice['key'] ] = HybridBuilder::questions( (int) $choice['product_id'] );
                $hybrid_contexts[ $choice['key'] ] = HybridBuilder::context( $choice, $brand, $booking );
                $prompts_by_service[ $choice['key'] ] = WritingStudio::prompts( (int) $choice['product_id'] );
            }
            $groups_by_service['other'] = ChoiceLibrary::groups( $booking, ServiceContext::resolve( $booking, 'other' ) );
            $hybrid_by_service['other'] = HybridBuilder::questions();
            $hybrid_contexts['other'] = HybridBuilder::context( ServiceContext::resolve( $booking, 'other' ), $brand, $booking );
            $prompts_by_service['other'] = WritingStudio::prompts();
        }
        $google = Settings::google_url();
        $data = $valid ? array(
            'service' => $service,
            'services' => $services,
            'hybrid_questions_by_service' => $hybrid_by_service,
            'hybrid_context_by_service' => $hybrid_contexts,
            'hybrid_templates' => HybridBuilder::templates(),
            'groups_by_service' => $groups_by_service,
            'prompts_by_service' => $prompts_by_service,
            'groups' => ChoiceLibrary::groups( $booking, $service_context ),
            'intro_template' => __( 'I booked %s.', 'hvacb' ),
            'other_name' => __( 'What service did you receive?', 'hvacb' ),
            'service_changed' => __( 'Your experience questions were updated for the selected service.', 'hvacb' ),
            'token' => $token,
            'event_url' => admin_url( 'admin-post.php' ),
            'copy_ok' => __( 'Your words were copied. Open Google to paste them.', 'hvacb' ),
            'review_draft_note' => __( 'Suggested text uses your selected answers. Please review and edit anything you wish.', 'hvacb' ),
            'copy_fail' => __( 'Please select and copy the text manually.', 'hvacb' ),
            'nothing_selected' => __( 'Choose a few answers or write in your own words to prepare suggestions.', 'hvacb' ),
            'intro' => '',
            'general_help' => __( 'I would like help with this service.', 'hvacb' ),
            'prefer_not' => __( 'Prefer not to say', 'hvacb' ),
            'issue_heading' => __( 'Would you like our team to look into this?', 'hvacb' ),
            'issue_explain' => __( 'If you have a concern, you can share it privately. You can also leave a Google review.', 'hvacb' ),
            'issue_share' => __( 'Share the concern with our team', 'hvacb' ),
            'issues_selected' => __( 'You mentioned:', 'hvacb' ),
            'sending' => __( 'Sending…', 'hvacb' ),
        ) : array();
        $css = \HVACB\Support\Assets::url( 'assets/css/reputation.css' );
        $js = \HVACB\Support\Assets::url( 'assets/js/reputation.js' );
        $hybrid_js = \HVACB\Support\Assets::url( 'assets/js/hybrid-review.js' );
        $hybrid_v = is_file( HVACB_PATH . 'assets/js/hybrid-review.js' ) ? (string) filemtime( HVACB_PATH . 'assets/js/hybrid-review.js' ) : HVACB_VERSION;
        $css_v = is_file( HVACB_PATH . 'assets/css/reputation.css' ) ? (string) filemtime( HVACB_PATH . 'assets/css/reputation.css' ) : HVACB_VERSION;
        $js_v  = is_file( HVACB_PATH . 'assets/js/reputation.js' ) ? (string) filemtime( HVACB_PATH . 'assets/js/reputation.js' ) : HVACB_VERSION;
        ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo esc_html( sprintf( __( 'Your experience with %s', 'hvacb' ), $business ) ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>?v=<?php echo esc_attr( $css_v ); ?>">
</head>
<body class="hvacb-review-body">
<main class="review-wrap">
<header class="review-brand"><span class="review-logo" aria-hidden="true"><?php echo esc_html( (string) ( $brand['initial'] ?? 'B' ) ); ?></span><span><?php echo esc_html( $business ); ?></span></header>
<?php if ( ! $valid ) : ?>
<section class="review-panel"><h1><?php esc_html_e( 'This link is unavailable', 'hvacb' ); ?></h1><p><?php esc_html_e( 'The invitation may have expired or the review feature is unavailable. Please contact the business if you need assistance.', 'hvacb' ); ?></p></section>
<?php else : ?>
<div class="review-booking">
<div class="review-service-heading"><span class="review-booking-label"><?php esc_html_e( 'Service being reviewed', 'hvacb' ); ?></span><button class="review-text-button" type="button" data-change-service aria-controls="review-service-picker" aria-expanded="false"><?php esc_html_e( 'Change', 'hvacb' ); ?></button></div>
<strong id="review-selected-service"><?php echo esc_html( $service ); ?></strong>
<div id="review-service-picker" hidden>
<label for="review-service-select"><?php esc_html_e( 'Which service did you receive?', 'hvacb' ); ?></label>
<select id="review-service-select">
<?php foreach ( $services as $choice ) : ?><option value="<?php echo esc_attr( $choice['key'] ); ?>"><?php echo esc_html( $choice['label'] ); ?></option><?php endforeach; ?>
<option value="other"><?php esc_html_e( 'Another service / incorrect details', 'hvacb' ); ?></option>
</select>
<div id="review-other-service-wrap" hidden><label for="review-other-service"><?php esc_html_e( 'Service name (optional)', 'hvacb' ); ?></label><input id="review-other-service" type="text" maxlength="110" placeholder="<?php esc_attr_e( 'Describe the service you received', 'hvacb' ); ?>"></div>
<p class="review-muted"><?php esc_html_e( 'Your choice only changes this experience. It does not edit the booking or order.', 'hvacb' ); ?></p>
</div>
</div>
<?php if ( $error ) : ?><p class="review-notice review-error" role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
<?php if ( $case_id ) : ?>
<section class="review-panel" id="review-success">
<h1><?php esc_html_e( 'Your request was received', 'hvacb' ); ?></h1>
<p><?php echo esc_html( sprintf( __( 'Your reference is #%d. The team can now review the service details and follow up.', 'hvacb' ), $case_id ) ); ?></p>
<?php if ( $google ) : ?><a class="review-button review-secondary" href="<?php echo esc_url( $google ); ?>" rel="noopener noreferrer" target="_blank" data-google><?php esc_html_e( 'Write on Google', 'hvacb' ); ?></a><?php endif; ?>
</section>
<?php else : ?>
<section class="review-panel" id="review-intro">
<h1><?php esc_html_e( 'Would you like to share your experience?', 'hvacb' ); ?></h1>
<p class="review-muted"><?php esc_html_e( 'Choose what is easiest for you.', 'hvacb' ); ?></p>
<button class="review-option" type="button" data-start-assistant><strong><?php esc_html_e( 'Help me express my experience', 'hvacb' ); ?></strong><span><?php esc_html_e( 'Choose what happened, add your own detail, and review personalized suggestions before copying. Nothing is posted automatically.', 'hvacb' ); ?></span></button>
<?php if ( $google ) : ?>
<a class="review-option" href="<?php echo esc_url( $google ); ?>" target="_blank" rel="noopener noreferrer" data-google><strong><?php esc_html_e( 'Write directly on Google', 'hvacb' ); ?></strong><span><?php esc_html_e( 'Go straight to Google. No additional steps required.', 'hvacb' ); ?></span></a>
<?php else : ?><p class="review-notice"><?php esc_html_e( 'The business has not connected its Google review link yet. You can still contact the team.', 'hvacb' ); ?></p><?php endif; ?>
</section>
<section class="review-panel" id="review-writing" hidden>
<button class="review-text-button" type="button" data-go-home><?php esc_html_e( '← Back', 'hvacb' ); ?></button>
<h1><?php esc_html_e( 'Tell us about your experience', 'hvacb' ); ?></h1>
<p class="review-muted"><?php esc_html_e( 'Choose what actually happened, then add a personal detail if you like. Every question is optional; positive and negative experiences are equally welcome.', 'hvacb' ); ?></p>
<div class="review-location-choice" id="review-location-choice">
<div class="review-location-heading"><strong><?php esc_html_e( 'Location to mention (optional)', 'hvacb' ); ?></strong><span><?php esc_html_e( 'Use only the city, never your street address.', 'hvacb' ); ?></span></div>
<label for="review-location-mode"><?php esc_html_e( 'Where did the service take place?', 'hvacb' ); ?></label>
<select id="review-location-mode">
<option value="suggested"><?php esc_html_e( 'Use booking / business city', 'hvacb' ); ?></option>
<option value="other"><?php esc_html_e( 'Use another city or area', 'hvacb' ); ?></option>
<option value="none"><?php esc_html_e( 'Do not mention a location', 'hvacb' ); ?></option>
</select>
<div id="review-location-other-wrap" hidden><label for="review-location-other"><?php esc_html_e( 'City or area', 'hvacb' ); ?></label><input id="review-location-other" type="text" maxlength="90" autocomplete="address-level2" placeholder="<?php esc_attr_e( 'e.g. Thane', 'hvacb' ); ?>"></div>
<p class="review-muted review-small" id="review-location-hint"></p>
</div>
<div id="review-hybrid-questions" class="review-hybrid-questions"></div>
<details class="review-personal-detail"><summary><?php esc_html_e( 'Want to add a personal detail? (optional)', 'hvacb' ); ?></summary>
<label for="review-story"><?php esc_html_e( 'Add your own detail (optional)', 'hvacb' ); ?></label>
<textarea id="review-story" rows="6" maxlength="3000" placeholder="<?php esc_attr_e( 'What happened during your visit? What would you want someone else to know?', 'hvacb' ); ?>"></textarea>
<p id="review-story-status" role="status" aria-live="polite" class="review-muted"></p>
<p class="review-muted review-small"><?php esc_html_e( 'No writing is required. Your selected answers are enough to make a review suggestion.', 'hvacb' ); ?></p>
<div class="review-prompts" aria-label="<?php esc_attr_e( 'Optional inspiration', 'hvacb' ); ?>"><strong><?php esc_html_e( 'Need inspiration?', 'hvacb' ); ?></strong><div id="review-writing-prompts"></div></div>
</details>
<div class="review-actions"><button class="review-button" type="button" data-continue-writing><?php esc_html_e( 'See my review suggestions', 'hvacb' ); ?></button><?php if ( $google ) : ?><a class="review-button review-secondary" href="<?php echo esc_url( $google ); ?>" rel="noopener noreferrer" target="_blank" data-google><?php esc_html_e( 'Write directly on Google', 'hvacb' ); ?></a><?php endif; ?></div>
</section>
<section class="review-panel" id="review-draft" hidden>
<button class="review-text-button" type="button" data-back-writing><?php esc_html_e( '← Edit my answers', 'hvacb' ); ?></button>
<h1><?php esc_html_e( 'Your review suggestions', 'hvacb' ); ?></h1>
<p class="review-muted"><?php esc_html_e( 'These suggestions reflect your selections. Choose a version, correct anything you wish, and copy only if it represents your experience.', 'hvacb' ); ?></p>
<div id="review-suggestion-choices" class="review-suggestion-choices"></div>
<button class="review-text-button" type="button" data-short-review><?php esc_html_e( 'Make this review shorter', 'hvacb' ); ?></button>
<label for="review-draft-text"><?php esc_html_e( 'Your editable text', 'hvacb' ); ?></label>
<textarea id="review-draft-text" rows="7" maxlength="3000"></textarea>
<p id="review-copy-status" role="status" aria-live="polite" class="review-muted"></p>
<div class="review-actions"><button class="review-button" type="button" data-copy><?php esc_html_e( 'Copy my words', 'hvacb' ); ?></button><?php if ( $google ) : ?><button class="review-button review-secondary" type="button" data-copy-open><?php esc_html_e( 'Copy & open Google', 'hvacb' ); ?></button><a class="review-text-button" href="<?php echo esc_url( $google ); ?>" rel="noopener noreferrer" target="_blank" data-google><?php esc_html_e( 'Open Google without copying', 'hvacb' ); ?></a><?php endif; ?></div>
</section>
<section class="review-panel" id="review-help" hidden>
<button class="review-text-button" type="button" data-help-back><?php esc_html_e( '← Back', 'hvacb' ); ?></button>
<h1><?php esc_html_e( 'Would you like our team to help?', 'hvacb' ); ?></h1>
<p class="review-muted"><?php esc_html_e( 'You can privately share an issue for follow-up. You can still leave a Google review whenever you choose.', 'hvacb' ); ?></p>
<p class="review-muted review-small"><?php esc_html_e( 'If useful, select any service details below. These are for your business’s team, not for writing a public review.', 'hvacb' ); ?></p>
<div id="review-choices"></div>
<form method="post" id="review-case-form">
<?php wp_nonce_field( 'hvacb_case_' . (int) $booking['id'] ); ?>
<input type="hidden" name="intent" value="submit_case">
<input type="hidden" name="issues" id="review-issue-keys" value="[]">
<input type="hidden" name="service_key" id="review-service-key" value="<?php echo esc_attr( $service_context['key'] ); ?>">
<input type="hidden" name="service_name" id="review-service-name" value="">
<div id="review-selected-issues" class="review-context"></div>
<label for="review-note"><?php esc_html_e( 'Anything else you want the team to know? (optional)', 'hvacb' ); ?></label>
<textarea id="review-note" name="note" rows="3" maxlength="1500"></textarea>
<label class="review-check"><input type="checkbox" name="contact_requested" value="1"> <?php esc_html_e( 'Please contact me about this issue using my booking contact details.', 'hvacb' ); ?></label>
<button type="submit" class="review-button"><?php esc_html_e( 'Send my request to the team', 'hvacb' ); ?></button>
</form>
</section>
<div class="review-support">
<p><strong><?php esc_html_e( 'Need help with your service?', 'hvacb' ); ?></strong></p>
<button type="button" class="review-text-button" data-help><?php esc_html_e( 'Contact our team privately', 'hvacb' ); ?></button>
<?php if ( $google ) : ?><p><a href="<?php echo esc_url( $google ); ?>" target="_blank" rel="noopener noreferrer" data-google><?php esc_html_e( 'Or write directly on Google', 'hvacb' ); ?></a></p><?php endif; ?>
</div>
<?php endif; ?>
<script type="application/json" id="review-page-data"><?php echo wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></script>
<script defer src="<?php echo esc_url( $hybrid_js ); ?>?v=<?php echo esc_attr( $hybrid_v ); ?>"></script>
<script defer src="<?php echo esc_url( $js ); ?>?v=<?php echo esc_attr( $js_v ); ?>"></script>
<?php endif; ?>
</main>
</body></html><?php
        exit;
    }
}
