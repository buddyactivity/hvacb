<?php
/**
 * Provider-independent Email Studio.
 *
 * This screen shows native notification switches plus one explicit admin-approved booking design.
 * All M1 creation/approval actions are separate, administrator-only and never send email.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailStudio {
    const PREVIEW_ACTION = 'hvacb_email_studio_preview';

    public static function register(): void {
        add_action( 'admin_post_' . self::PREVIEW_ACTION, array( __CLASS__, 'preview' ) );
    }

    private static function can_manage(): bool {
        return current_user_can( 'hvacb_manage_settings' ) || current_user_can( 'hvacb_manage_campaigns' );
    }

    private static function url( string $key ): string {
        return wp_nonce_url( add_query_arg( array(
            'action' => self::PREVIEW_ACTION,
            'template' => $key,
        ), admin_url( 'admin-post.php' ) ), self::PREVIEW_ACTION . ':' . $key );
    }

    /**
     * Render the real business's brand with fictional event data.
     * Use a visible ribbon to prevent anyone mistaking a sample for a receipt.
     */
    public static function preview(): void {
        if ( ! self::can_manage() ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        $key = isset( $_GET['template'] ) ? sanitize_text_field( wp_unslash( $_GET['template'] ) ) : '';
        check_admin_referer( self::PREVIEW_ACTION . ':' . $key );
        $facts = EmailCatalogue::sample_facts();
        if ( EmailDesignBinding::KEY === $key ) {
            $mail = EmailDesignBinding::preview_approved();
            if ( ! $mail ) {
                // Show the same native wrapper used for a real booking, not the Studio-only layout.
                $native = BookingEmail::build( 'confirmed', array_merge( $facts, array(
                    'word' => strtolower( \HVACB\Core\TerminologyRegistry::singular( 'booking' ) ),
                    'custom' => (string) ( BookingMail::texts()['confirmed'] ?? '' ),
                ) ) );
                $mail = $native ? array(
                    'subject' => $native['subject'],
                    'html' => TransactionalLayout::wrap( \HVACB\Marketing\CampaignBuilder::brand(), $native['subject'], $native['html'] ),
                ) : null;
            }
        } elseif ( EmailRequestDesign::KEY === $key ) {
            $mail = EmailRequestDesign::preview_approved();
            if ( ! $mail ) {
                $native = BookingEmail::build( 'request_received', array_merge( $facts, array(
                    'word' => strtolower( \HVACB\Core\TerminologyRegistry::singular( 'booking' ) ),
                    'custom' => (string) ( BookingMail::texts()['request_received'] ?? '' ),
                ) ) );
                $mail = $native ? array(
                    'subject' => $native['subject'],
                    'html' => TransactionalLayout::wrap(
                        \HVACB\Marketing\CampaignBuilder::brand(), $native['subject'], $native['html']
                    ),
                ) : null;
            }
        } else {
            $mail = EmailCatalogue::compose( $key, $facts );
        }
        if ( ! $mail ) {
            wp_die( esc_html__( 'No sample is available for this email and business.', 'hvacb' ), '', array( 'response' => 404 ) );
        }
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow' );
        header( 'Content-Type: text/html; charset=UTF-8' );
        $html = (string) $mail['html'];
        $ribbon = '<div role="note" style="box-sizing:border-box;width:100%;padding:14px 22px;background:#13243b;color:#fff;text-align:center;font:600 14px/1.5 Arial,sans-serif;">'
            . 'SAMPLE PREVIEW — fictional customer and amounts. Nothing has been sent.'
            . '</div>';
        if ( preg_match( '/<body\b[^>]*>/i', $html ) ) {
            $html = preg_replace( '/(<body\b[^>]*>)/i', '$1' . $ribbon, $html, 1 );
        } else {
            $html = $ribbon . $html;
        }
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- native composers escape customer and business data; fixed decorative ribbon.
        exit;
    }

    private static function group_hint( string $group ): string {
        $hints = array(
            'Bookings & appointments' => 'Messages about requests, confirmations, changes and visits.',
            'Payments & invoices' => 'Financial messages. The store remains the order and payment source of truth.',
            'Loyalty' => 'Point movements and eligible rewards, available only when loyalty is enabled.',
            'Plans & packages' => 'Plan membership and visit updates, governed by the plan feature.',
            'Identity & security' => 'Essential verification messages; not marketing campaigns.',
            'Promotional programs' => 'Owner-selected campaigns. Marketing consent, audiences and workflow activation remain authoritative.', 
        );
        return $hints[ $group ] ?? 'Emails related to this business feature.';
    }

    private static function filter_url( string $view ): string {
        return add_query_arg( array(
            'page' => 'hvacb-marketing',
            'tab' => 'transactional',
            'email_view' => $view,
        ), admin_url( 'admin.php' ) );
    }

    public static function render(): void {
        if ( ! self::can_manage() ) { return;
        }

        $identity = EmailCatalogue::identity();
        $rows = EmailCatalogueEditor::definitions();
        $count = array( 'enabled' => 0, 'off' => 0, 'unavailable' => 0 );
        foreach ( $rows as $entry ) {
            if ( empty( $entry['available'] ) ) { ++$count['unavailable'];
            } elseif ( ! empty( $entry['enabled'] ) ) { ++$count['enabled'];
            } else { ++$count['off'];
            }
        }
        // GET filtering changes only the current screen, never notification preferences.
        $view = isset( $_GET['email_view'] ) ? sanitize_key( wp_unslash( $_GET['email_view'] ) ) : 'enabled';
        if ( ! in_array( $view, array( 'enabled', 'all', 'off' ), true ) ) { $view = 'enabled';
        }

        $grouped = array();
        foreach ( $rows as $entry ) {
            $show = 'all' === $view
                || ( 'enabled' === $view && ! empty( $entry['enabled'] ) )
                || ( 'off' === $view && empty( $entry['enabled'] ) );
            if ( $show ) { $grouped[ $entry['group'] ][] = $entry;
            }
        }

        $edit_url = add_query_arg( array( 'page' => 'hvacb-marketing', 'tab' => 'transactional', 'panel' => 'settings' ), admin_url( 'admin.php' ) ) . '#transactional-settings';
        $marketing_url = add_query_arg( array( 'page' => 'hvacb-marketing', 'tab' => 'programs' ), admin_url( 'admin.php' ) );
        $profile_url = add_query_arg( array( 'page' => 'hvacb-business' ), admin_url( 'admin.php' ) );
        $brand = \HVACB\Storefront\Brand::get();

        echo '<div class="hvm-email-studio">';
        echo '<section class="hmes-hero" aria-labelledby="hmes-heading">';
        echo '<div><h2 id="hmes-heading">Customer emails</h2>';
        echo '<p>Every message your customers receive about a booking, payment, reward or plan. Switch messages on or off, change the wording, preview a sample, or give a message its own design.</p>';
        echo '<div class="hmes-hero-actions">';
        if ( current_user_can( 'hvacb_manage_settings' ) ) { echo '<a href="' . esc_url( $edit_url ) . '" class="button button-primary">Switches and wording</a>';
        }
        echo '<a href="' . esc_url( $marketing_url ) . '" class="button">Marketing programs</a></div></div></section>';

        EmailRevisionPolicy::render_panel();

        echo '<div class="hmes-stats" aria-label="Email summary">';
        echo '<div class="hmes-stat"><strong>' . (int) $count['enabled'] . '</strong><span>Switched on</span></div>';
        echo '<div class="hmes-stat"><strong>' . (int) $count['off'] . '</strong><span>Switched off</span></div>';
        echo '<div class="hmes-stat"><strong>' . (int) $count['unavailable'] . '</strong><span>Need a feature turned on first</span></div>';
        echo '</div>';

        echo '<section class="hmes-panel" aria-labelledby="hmes-identity"><div class="hmes-panel-head"><div><h3 id="hmes-identity">How customers see you</h3></div></div>';
        echo '<div class="hmes-sender">';
        if ( ! empty( $brand['logo'] ) && wp_http_validate_url( (string) $brand['logo'] ) ) {
            echo '<img class="hmes-logo" src="' . esc_url( (string) $brand['logo'] ) . '" alt="" loading="lazy">';
        } else {
            echo '<span class="hmes-monogram" aria-hidden="true">' . esc_html( \HVACB\Storefront\Brand::get()['initial'] ?? 'B' ) . '</span>';
        }
        echo '<div><strong>' . esc_html( $identity['business'] ) . '</strong><span>' . esc_html( $identity['host'] ) . '</span></div></div>';
        echo '<dl class="hmes-dl"><div><dt>Replies go to</dt><dd>' . ( $identity['reply_to'] ? esc_html( $identity['reply_to'] ) : '<em>Not set yet</em>' ) . '</dd></div></dl>';
        echo '<p class="hmes-footnote">Emails use your business name, logo and colours. The sending address is set by your website’s mail service.</p>';
        if ( current_user_can( 'hvacb_manage_business_profile' ) ) { echo '<a class="hmes-textlink" href="' . esc_url( $profile_url ) . '">Update business details</a>';
        }
        echo '</section>';

        // Design editing is owned by the per-message catalogue below.
        // The advanced approval/rollback handlers remain registered for maintenance and recovery,
        // but duplicate M1/M2 full-page owner panels are intentionally no longer rendered.

        echo '<section class="hmes-library" aria-labelledby="hmes-library-heading">';
        echo '<div class="hmes-section-head"><div><h3 id="hmes-library-heading">Message catalogue</h3>';
        echo '<p>On means the message is sent when its event happens. Edit design opens the message in the email designer; preparing a design never sends anything.</p></div>';
        echo '<div class="hmes-filters" role="group" aria-label="Filter messages by activation">';
        foreach ( array( 'enabled' => 'Enabled', 'all' => 'All messages', 'off' => 'Off / unavailable' ) as $mode => $label ) {
            echo '<a class="hmes-filter' . ( $view === $mode ? ' is-active' : '' ) . '"'
                . ( $view === $mode ? ' aria-current="page"' : '' )
                . ' href="' . esc_url( self::filter_url( $mode ) ) . '">' . esc_html( $label ) . '</a>';
        }
        echo '</div></div>';
        if ( ! $grouped ) {
            echo '<div class="hmes-empty">There are no messages in this view. <a href="' . esc_url( self::filter_url( 'all' ) ) . '">Show all messages</a>.</div>';
        }
        foreach ( $grouped as $group => $items ) {
            echo '<details class="hmes-group" open><summary><span><strong>' . esc_html( $group ) . '</strong><small>' . esc_html( self::group_hint( $group ) ) . '</small></span>';
            echo '<span class="hmes-group-count">' . (int) count( $items ) . ' messages</span></summary><div class="hmes-list">';
            foreach ( $items as $entry ) {
                $available = ! empty( $entry['available'] );
                $required  = ! empty( $entry['required'] );
                $enabled   = ! empty( $entry['enabled'] );
                $status = ! $available ? 'Feature off' : ( $required ? 'Essential' : ( $enabled ? 'Enabled' : 'Switched off' ) );
                $class = ! $available ? 'hmes-status-off' : ( $required ? 'hmes-status-fixed' : ( $enabled ? 'hmes-status-on' : 'hmes-status-off' ) );
                echo '<div class="hmes-item"><div class="hmes-item-copy"><strong>' . esc_html( $entry['label'] ) . '</strong>';
                echo '<code>' . esc_html( $entry['key'] ) . '</code></div><span class="hmes-status ' . esc_attr( $class ) . '">' . esc_html( $status ) . '</span>';
                if ( $available && ! empty( $entry['preview'] ) ) {
                    echo '<a class="button button-small hmes-preview" href="' . esc_url( self::url( $entry['key'] ) ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( 'Preview sample for ' . $entry['label'] ) . '">Preview sample</a>';
                } elseif ( $required ) {
                    echo '<span class="hmes-no-preview">Protected email</span>';
                } elseif ( 'promotional' === ( $entry['design_family'] ?? '' ) ) {
                    echo '<span class="hmes-no-preview">Preview in designer</span>';
                } else {
                    echo '<span class="hmes-no-preview">Feature unavailable</span>';
                }
                // The native catalogue and actual MailerPress draft refer to the same stable key.
                // Unsupported events may be prepared as isolated design-only drafts, not live senders.
                $edit = EmailCatalogueEditor::link_for( (string) $entry['key'] );
                $can_design = current_user_can( 'manage_options' )
                    && current_user_can( 'mailerpress_manage_campaigns' );
                if ( $can_design && ! empty( $edit['editor_url'] ) ) {
                    echo '<a class="button button-small" href="' . esc_url( $edit['editor_url'] )
                        . '" aria-label="' . esc_attr( 'Edit ' . $entry['label'] . ' in the email designer' )
                        . '">Edit design</a>';
                } elseif ( $can_design && ! empty( $edit['can_prepare'] ) ) {
                    echo '<a class="button button-small" href="' . esc_url( EmailCatalogueEditor::prepare_url( (string) $entry['key'] ) )
                        . '" aria-label="' . esc_attr( 'Prepare editable email design for ' . $entry['label'] )
                        . '">Prepare &amp; edit</a>';
                }
                if ( $can_design && empty( $edit['live_design_adapter'] )
                    && ! empty( $edit['selected'] ) && empty( $required ) ) {
                    echo '<span class="description" title="' . esc_attr( (string) $edit['delivery_note'] )
                        . '">Design only; native delivery unchanged</span>';
                }
                echo '</div>';
            }
            echo '</div></details>';
        }
        echo '</section>';

        echo '<section class="hmes-conclusion"><div><p class="hmes-eyebrow">DESIGN WORKFLOW</p><h3>Edit design. Keep native delivery safeguards.</h3>';
        echo '<p>The message catalogue opens the linked email designer. Validated request-received and booking-confirmed revisions automatically update immutable designs after saving; other event types keep their native sender until event-specific field adapters are verified. Promotional sending still requires subscription consent and a connected workflow.</p></div>';
        if ( current_user_can( 'hvacb_manage_settings' ) ) { echo '<a href="' . esc_url( $edit_url ) . '" class="button button-primary">Choose enabled messages</a>';
        }
        echo '</section>';
        echo '</div>';
    }
}
