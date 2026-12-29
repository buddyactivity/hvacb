<?php
namespace HVACB\Admin;

use HVACB\Reputation\ChoiceLibrary;
use HVACB\Reputation\QuestionConfig;
use HVACB\Reputation\ServiceContext;
use HVACB\Reputation\WritingStudio;

defined( 'ABSPATH' ) || exit;

/** One calm owner workspace; progressive sections rather than simultaneous nested settings. */
final class ReputationQuestionsPage {
    const ACTION = 'hvacb_reputation_questions_save';
    const STUDIO_ACTION = 'hvacb_reputation_studio_save';
    const NONCE = 'hvacb_reputation_questions_v1';

    public static function register(): void {
        HybridBuilderPage::register();
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save_questions' ) );
        add_action( 'admin_post_' . self::STUDIO_ACTION, array( __CLASS__, 'save_studio' ) );
    }
    private static function url( string $section = 'writing', int $service = 0, array $extra = array() ): string {
        return add_query_arg( array_merge( array(
            'page' => ReputationPage::PAGE, 'tab' => 'assistant', 'section' => $section,
            'service' => $service,
        ), $extra ), admin_url( 'admin.php' ) );
    }
    private static function guard(): void {
        if ( ! current_user_can( ReputationPage::CAP ) ) { wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( self::NONCE );
    }
    private static function scope_from_request( array $input ): int {
        $product = absint( $input['service_id'] ?? 0 );
        if ( $product && ! ServiceContext::is_valid_product( $product ) ) {
            wp_die( esc_html__( 'The selected service is not available.', 'hvacb' ), '', array( 'response' => 400 ) );
        }
        return $product;
    }
    public static function save_questions(): void {
        self::guard();
        $product = self::scope_from_request( $_POST );
        $intent = sanitize_key( (string) wp_unslash( $_POST['intent'] ?? 'save' ) );
        if ( 'restore' === $intent ) {
            QuestionConfig::reset( $product );
            wp_safe_redirect( self::url( 'feedback', $product, array( 'restored' => 1 ) ) ); exit;
        }
        $base = ChoiceLibrary::base_groups( array( 'id' => 0 ), ServiceContext::preview( $product ) );
        $raw = isset( $_POST['questions'] ) && is_array( $_POST['questions'] ) ? wp_unslash( $_POST['questions'] ) : array();
        $result = QuestionConfig::normalize( $raw, $base );
        if ( $result['errors'] ) {
            wp_safe_redirect( self::url( 'feedback', $product, array( 'invalid' => 1 ) ) ); exit;
        }
        QuestionConfig::save( $product, $result['groups'] );
        wp_safe_redirect( self::url( 'feedback', $product, array( 'saved' => 1 ) ) ); exit;
    }
    public static function save_studio(): void {
        self::guard();
        $section = sanitize_key( (string) wp_unslash( $_POST['section'] ?? 'writing' ) );
        if ( ! in_array( $section, array( 'invitation', 'writing' ), true ) ) {
            wp_die( esc_html__( 'Invalid editor section.', 'hvacb' ), '', array( 'response' => 400 ) );
        }
        $product = $section === 'writing' ? self::scope_from_request( $_POST ) : 0;
        $intent = sanitize_key( (string) wp_unslash( $_POST['intent'] ?? 'save' ) );
        if ( 'restore' === $intent ) {
            WritingStudio::reset( $section, $product );
            wp_safe_redirect( self::url( $section, $product, array( 'restored' => 1 ) ) ); exit;
        }
        $items = isset( $_POST['items'] ) && is_array( $_POST['items'] )
            ? array_slice( wp_unslash( $_POST['items'] ), 0, 25 ) : array();
        $errors = 'invitation' === $section
            ? WritingStudio::save_invites( $items, absint( $_POST['active_invite'] ?? 0 ) )
            : WritingStudio::save_prompts( $product, $items );
        wp_safe_redirect( self::url( $section, $product, array( $errors ? 'invalid' : 'saved' => 1 ) ) ); exit;
    }
    public static function render(): void {
        $section = sanitize_key( (string) ( $_GET['section'] ?? 'templates' ) );
        if ( in_array( $section, array( 'templates', 'questions', 'preview' ), true ) ) {
            HybridBuilderPage::render( $section, absint( $_GET['service'] ?? 0 ) );
            return;
        }
        if ( ! in_array( $section, array( 'invitation', 'writing', 'feedback', 'preview' ), true ) ) { $section = 'writing';
        }
        $product = absint( $_GET['service'] ?? 0 );
        if ( $product && ! ServiceContext::is_valid_product( $product ) ) { $product = 0;
        }
        echo '<section class="hvacb-studio" id="hvacb-studio">';
        echo '<div class="hvacb-studio-hero"><div><span class="hvacb-studio-eyebrow">' .
            esc_html__( 'REPUTATION / CUSTOMER EXPERIENCE', 'hvacb' ) . '</span><h2>' .
            esc_html__( 'Customer Experience Studio', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Create thoughtful invitations and help customers share their experiences in their own words. No manufactured review text.', 'hvacb' ) .
            '</p></div><a class="button button-secondary" href="' . esc_url( self::url( 'preview', $product ) ) . '">' .
            esc_html__( 'Preview customer experience', 'hvacb' ) . '</a></div>';
        echo '<div class="hvacb-studio-layout"><nav class="hvacb-studio-menu" aria-label="' .
            esc_attr__( 'Experience studio sections', 'hvacb' ) . '">';
        $sections = array(
            'invitation' => array( __( 'Review invitation', 'hvacb' ), __( 'The message customers receive', 'hvacb' ), '1' ),
            'writing' => array( __( 'Guided writing', 'hvacb' ), __( 'Neutral, customer-first prompts', 'hvacb' ), '2' ),
            'feedback' => array( __( 'Private feedback', 'hvacb' ), __( 'Operational questions and cases', 'hvacb' ), '3' ),
            'preview' => array( __( 'Customer preview', 'hvacb' ), __( 'Try the journey without sending', 'hvacb' ), '4' ),
        );
        foreach ( $sections as $key => $item ) {
            echo '<a class="hvacb-studio-navitem ' . ( $section === $key ? 'is-current' : '' ) .
                '" href="' . esc_url( self::url( $key, $product ) ) . '"' .
                ( $section === $key ? ' aria-current="page"' : '' ) .
                '><span class="hvacb-studio-navnum">' . esc_html( $item[2] ) .
                '</span><span><strong>' . esc_html( $item[0] ) . '</strong><small>' . esc_html( $item[1] ) .
                '</small></span></a>';
        }
        echo '</nav><div class="hvacb-studio-main">';
        if ( isset( $_GET['saved'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Changes saved.', 'hvacb' ) . '</p></div>';
        }
        if ( isset( $_GET['restored'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Defaults restored for this section.', 'hvacb' ) . '</p></div>';
        }
        if ( isset( $_GET['invalid'] ) ) { echo '<div class="notice notice-error inline"><p>' .
            esc_html__( 'Nothing was saved. Check the wording and required fields. Templates must be honest and prompts must be neutral questions.', 'hvacb' ) . '</p></div>';
        }
        if ( 'invitation' === $section ) { self::invitation_editor();
        } elseif ( 'writing' === $section ) { self::writing_editor( $product );
        } elseif ( 'feedback' === $section ) { self::feedback_editor( $product );
        } else { self::preview( $product );
        }
        echo '</div></div></section>';
    }
    private static function form_start( string $action, string $section, int $product = 0, string $id = 'hvacb-studio-form' ): void {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '" class="hvacb-studio-form">';
        wp_nonce_field( self::NONCE );
        echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="section" value="' .
            esc_attr( $section ) . '"><input type="hidden" name="service_id" value="' . (int) $product . '">';
    }
    private static function form_end( string $primary = 'Save changes' ): void {
        echo '<div class="hvacb-studio-actions"><button type="submit" name="intent" value="save" class="button button-primary">' .
            esc_html( $primary ) . '</button><button type="submit" name="intent" value="restore" class="button" formnovalidate data-studio-restore>' .
            esc_html__( 'Restore defaults', 'hvacb' ) . '</button><span class="hvacb-studio-unsaved" role="status" hidden>' .
            esc_html__( 'Unsaved changes', 'hvacb' ) . '</span></div></form>';
    }
    private static function invitation_editor(): void {
        $s = WritingStudio::get(); $invites = (array) $s['invites'];
        echo '<div class="hvac-studio-panel"><span class="hvacb-studio-eyebrow">' . esc_html__( 'STEP 1', 'hvacb' ) . '</span><h3>' .
            esc_html__( 'Review invitation templates', 'hvacb' ) . '</h3><p class="description">' .
            esc_html__( 'Personalize the invitation customers receive after an eligible completed booking. You can add examples and select which message to use. These are invitations, never suggested customer testimonials.', 'hvacb' ) . '</p>';
        echo '<div class="hvacb-studio-tip"><strong>' . esc_html__( 'Available details', 'hvacb' ) .
            '</strong><p>' . esc_html__( 'Click a token while editing to insert a verified detail automatically.', 'hvacb' ) .
            '</p><div class="hvacb-studio-tokens"><button type="button" class="button" data-insert-token="{{business_name}}">{{business_name}}</button><button type="button" class="button" data-insert-token="{{service}}">{{service}}</button></div></div>';
        self::form_start( self::STUDIO_ACTION, 'invitation' );
        echo '<div id="hvacb-studio-items" data-kind="invitation" data-limit="5">';
        foreach ( $invites as $i => $value ) {
            echo '<div class="hvacb-studio-item"><div class="hvacb-studio-item-head"><label><input type="radio" name="active_invite" value="' . (int) $i .
                '"' . checked( (int) $s['active_invite'], (int) $i, false ) . '> <strong>' .
                esc_html__( 'Use this invitation', 'hvacb' ) . '</strong></label><button type="button" class="button-link-delete" data-remove-item>' .
                esc_html__( 'Remove', 'hvacb' ) . '</button></div><textarea rows="3" maxlength="600" name="items[]" aria-label="' .
                esc_attr__( 'Invitation template', 'hvacb' ) . '">' . esc_textarea( $value ) . '</textarea></div>';
        }
        echo '</div><button type="button" class="button" data-add-item>' . esc_html__( '+ Add invitation', 'hvacb' ) . '</button>';
        echo '<div class="hvacb-studio-inline-preview" data-preview-business="' . esc_attr( get_bloginfo( 'name' ) ) .
            '" data-preview-service="' . esc_attr__( 'Example completed service', 'hvacb' ) .
            '"><strong>' . esc_html__( 'Selected invitation preview', 'hvacb' ) .
            '</strong><p data-invite-preview></p></div>';
        self::form_end( __( 'Save invitations', 'hvacb' ) );
        echo '</div>';
    }
    private static function scope( int $product, string $section ): void {
        echo '<form method="get" class="hvacb-studio-scope"><input type="hidden" name="page" value="' .
            esc_attr( ReputationPage::PAGE ) . '"><input type="hidden" name="tab" value="assistant"><input type="hidden" name="section" value="' .
            esc_attr( $section ) . '"><label for="hvacb-rep-service"><strong>' . esc_html__( 'Apply to', 'hvacb' ) .
            '</strong></label><select name="service" id="hvacb-rep-service"><option value="0">' .
            esc_html__( 'All services · industry defaults', 'hvacb' ) . '</option>';
        foreach ( ServiceContext::products() as $id ) {
            $id = absint( $id );
            echo '<option value="' . $id . '"' . selected( $product, $id, false ) . '>' .
                esc_html( ServiceContext::plain( (string) get_the_title( $id ) ) ) . '</option>';
        }
        echo '</select><button class="button" type="submit">' . esc_html__( 'Load service', 'hvacb' ) . '</button></form>';
    }
    private static function writing_editor( int $product ): void {
        echo '<div class="hvac-studio-panel"><span class="hvacb-studio-eyebrow">' . esc_html__( 'STEP 2', 'hvacb' ) .
            '</span><h3>' . esc_html__( 'Guided writing prompts', 'hvacb' ) . '</h3><p class="description">' .
            esc_html__( 'Customers write their own experiences. These optional questions help them remember details; answers are never prefilled into a public review. Keep prompts neutral and open-ended.', 'hvacb' ) . '</p>';
        self::scope( $product, 'writing' );
        self::form_start( self::STUDIO_ACTION, 'writing', $product );
        echo '<div id="hvacb-studio-items" data-kind="writing" data-limit="6">';
        foreach ( WritingStudio::prompts( $product ) as $i => $prompt ) {
            echo '<div class="hvacb-studio-item"><div class="hvacb-studio-item-head"><strong>' .
                esc_html( sprintf( __( 'Prompt %d', 'hvacb' ), $i + 1 ) ) .
                '</strong><button type="button" class="button-link-delete" data-remove-item>' .
                esc_html__( 'Remove', 'hvacb' ) . '</button></div><input class="large-text" type="text" maxlength="180" name="items[]" value="' .
                esc_attr( $prompt ) . '" aria-label="' . esc_attr__( 'Neutral writing prompt', 'hvacb' ) . '"></div>';
        }
        echo '</div><button type="button" class="button" data-add-item>' .
            esc_html__( '+ Add a prompt', 'hvacb' ) . '</button><p class="description">' .
            esc_html__( 'A maximum of six prompts per service. When no service-specific prompts are saved, the industry-wide prompts apply.', 'hvacb' ) .
            '</p>';
        self::form_end( __( 'Save prompts', 'hvacb' ) );
        echo '</div>';
    }
    private static function feedback_editor( int $product ): void {
        $base = ChoiceLibrary::base_groups( array( 'id' => 0 ), ServiceContext::preview( $product ) );
        $groups = QuestionConfig::apply( $base, $product, true );
        echo '<div class="hvac-studio-panel"><span class="hvacb-studio-eyebrow">' . esc_html__( 'STEP 3', 'hvacb' ) .
            '</span><h3>' . esc_html__( 'Private customer feedback', 'hvacb' ) . '</h3><p class="description">' .
            esc_html__( 'Use optional questions to understand what happened and follow up on service issues. These responses never become Google review text. Use Move up and Move down to reorder questions.', 'hvacb' ) . '</p>';
        self::scope( $product, 'feedback' );
        self::form_start( self::ACTION, 'feedback', $product, 'hvacb-rep-question-form' );
        echo '<div id="hvacb-rep-question-cards">';
        foreach ( $groups as $g ) { self::card( $g );
        }
        echo '</div><button type="button" class="button" data-add-question>' .
            esc_html__( '+ Add private question', 'hvacb' ) . '</button>';
        self::form_end( __( 'Save private questions', 'hvacb' ) );
        echo '</div>';
    }
    private static function preview( int $product ): void {
        echo '<div class="hvac-studio-panel hvacb-studio-preview-page"><span class="hvacb-studio-eyebrow">' .
            esc_html__( 'STEP 4 / SAFE SIMULATION', 'hvacb' ) . '</span><h3>' .
            esc_html__( 'Customer journey preview', 'hvacb' ) . '</h3><p class="description">' .
            esc_html__( 'Try the invitation, writing assistant, Google path and private-help journey. No email is sent, no Google page opens, and no feedback case is created.', 'hvacb' ) . '</p>';
        self::scope( $product, 'preview' );
        $business = get_bloginfo( 'name' );
        $service = (string) ServiceContext::preview( $product )['label'];
        $config = array(
            'service' => $service, 'invitation' => WritingStudio::invitation( (string) $business, $service ),
            'prompts' => WritingStudio::prompts( $product ),
        );
        echo '<script type="application/json" id="hvacb-studio-preview-data">' .
            wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . '</script>';
        echo '<div class="hvacb-studio-device-switch"><button type="button" class="button button-primary" data-preview-device="mobile">' .
            esc_html__( 'Mobile', 'hvacb' ) . '</button><button type="button" class="button" data-preview-device="desktop">' .
            esc_html__( 'Desktop', 'hvacb' ) . '</button></div>';
        echo '<div class="hvacb-studio-simulator" data-device="mobile">';
        echo '<div class="hvacb-studio-simbrand">' . esc_html( $business ) .
            '<small>' . esc_html__( 'Safe customer journey simulation', 'hvacb' ) . '</small></div>';
        echo '<div class="hvacb-studio-simservice"><small>' . esc_html__( 'SERVICE BEING REVIEWED', 'hvacb' ) .
            '</small><strong>' . esc_html( $service ) . '</strong></div>';
        echo '<section data-studio-step="invitation"><h4>' .
            esc_html__( 'Would you like to share your experience?', 'hvacb' ) .
            '</h4><p data-sim-invitation></p><div class="hvacb-studio-simbuttons"><button type="button" data-studio-step-to="writing">' .
            esc_html__( 'Help me express my experience', 'hvacb' ) .
            '</button><button type="button" data-studio-step-to="google">' .
            esc_html__( 'Write directly on Google', 'hvacb' ) . '</button></div></section>';
        echo '<section data-studio-step="writing" hidden><h4>' .
            esc_html__( 'Tell us about your experience', 'hvacb' ) . '</h4><p>' .
            esc_html__( 'Your own words are best. You may write as much or as little as you like.', 'hvacb' ) .
            '</p><label for="hvacb-studio-simtext">' . esc_html__( 'Your words', 'hvacb' ) .
            '</label><textarea rows="5" id="hvacb-studio-simtext" placeholder="' .
            esc_attr__( 'What happened during your visit?', 'hvacb' ) .
            '"></textarea><div data-sim-prompts class="hvacb-studio-sim-prompts"></div><div class="hvacb-studio-simbuttons"><button type="button" data-studio-step-to="draft">' .
            esc_html__( 'Continue with my words', 'hvacb' ) . '</button><button type="button" data-studio-step-to="google">' .
            esc_html__( 'Go directly to Google', 'hvacb' ) . '</button></div></section>';
        echo '<section data-studio-step="draft" hidden><h4>' .
            esc_html__( 'Your review, your words', 'hvacb' ) . '</h4><p>' .
            esc_html__( 'Nothing is added automatically. A real customer can edit and copy their own text.', 'hvacb' ) .
            '</p><textarea rows="6" id="hvacb-studio-simdraft"></textarea><button type="button" data-studio-step-to="google">' .
            esc_html__( 'Continue to Google preview', 'hvacb' ) . '</button></section>';
        echo '<section data-studio-step="google" hidden><h4>' .
            esc_html__( 'Google review destination', 'hvacb' ) . '</h4><p>' .
            esc_html__( 'This action opens the configured Google review page in the real customer journey, regardless of customer sentiment.', 'hvacb' ) . '</p></section>';
        echo '<section data-studio-step="help" hidden><h4>' .
            esc_html__( 'Private customer assistance', 'hvacb' ) . '</h4><p>' .
            esc_html__( 'A real customer can optionally share a service concern with your team. The demo never submits a case.', 'hvacb' ) . '</p></section>';
        echo '<div class="hvacb-studio-simfooter"><button type="button" data-studio-step-to="help">' .
            esc_html__( 'Contact team privately', 'hvacb' ) . '</button><button type="button" data-studio-step-to="invitation">' .
            esc_html__( 'Restart preview', 'hvacb' ) . '</button></div></div></div>';
    }
    private static function card( array $g ): void {
        $id = sanitize_key( (string) $g['id'] );
        $custom = 'custom' === (string) ( $g['type'] ?? '' );
        echo '<details class="hvacb-rep-question-card" data-question-id="' . esc_attr( $id ) . '" data-kind="' .
            ( $custom ? 'custom' : 'built_in' ) . '" data-initial-question="' . esc_attr( $g['question'] ) . '" ' . ( $custom ? 'open' : '' ) . '>';
        echo '<summary><strong>' . esc_html( $g['question'] ) . '</strong><span>' .
            ( $custom ? esc_html__( 'Custom · private context', 'hvacb' ) : esc_html__( 'Default', 'hvacb' ) ) .
            '</span></summary><div class="hvacb-rep-question-fields">';
        echo '<label><input type="checkbox" name="questions[' . esc_attr( $id ) . '][enabled]" value="1"' .
            checked( ! empty( $g['enabled'] ), true, false ) . '> ' . esc_html__( 'Show this question', 'hvacb' ) . '</label>';
        echo '<label>' . esc_html__( 'Question', 'hvacb' ) . '<input class="large-text" type="text" maxlength="160" required name="questions[' .
            esc_attr( $id ) . '][question]" value="' . esc_attr( $g['question'] ) . '"></label>';
        echo '<label>' . esc_html__( 'Position (smaller numbers appear first)', 'hvacb' ) .
            '<input type="number" min="0" max="999" name="questions[' . esc_attr( $id ) . '][order]" value="' . (int) $g['order'] . '"></label>';
        echo '<div class="hvacb-rep-answers"><span class="hvacb-rep-answers-title">' . esc_html__( 'Selectable answers', 'hvacb' ) . '</span>';
        foreach ( $g['options'] as $opt ) {
            $oid = sanitize_key( (string) $opt['id'] );
            echo '<div class="hvacb-rep-answer"><input type="text" maxlength="120" required aria-label="' .
                esc_attr__( 'Answer wording', 'hvacb' ) . '" name="questions[' . esc_attr( $id ) . '][options][' .
                esc_attr( $oid ) . '][label]" value="' . esc_attr( (string) $opt['label'] ) .
                '" data-initial-label="' . esc_attr( (string) $opt['label'] ) .
                '" data-sentence="' . esc_attr( (string) ( $opt['sentence'] ?? '' ) ) . '">';
            if ( $custom ) { echo '<label><input type="checkbox" name="questions[' . esc_attr( $id ) . '][options][' .
                esc_attr( $oid ) . '][concern]" value="1"' . checked( ! empty( $opt['concern'] ), true, false ) . '> ' .
                esc_html__( 'Can flag a concern', 'hvacb' ) . '</label>';
            }
            echo '</div>';
        }
        echo '</div>';
        if ( $custom ) { echo '<button class="button-link-delete" type="button" data-remove-custom>' .
            esc_html__( 'Remove custom question', 'hvacb' ) . '</button>';
        } else { echo '<p class="description">' . esc_html__( 'These options are for private customer feedback and service resolution only. Public reviews always use customers’ own words.', 'hvacb' ) . '</p>';
        }
        echo '</div></details>';
    }
}
