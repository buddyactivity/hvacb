<?php
namespace HVACB\Reputation;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Reputation communication configuration. Templates invite honest experiences; none are
 * prewritten customer reviews. All public-review text stays customer-authored.
 */
final class WritingStudio {
    const OPTION = 'hvacb_reputation_writing_studio';
    const MAX_INVITES = 5;
    const MAX_PROMPTS = 6;

    public static function defaults(): array {
        return array(
            'invites' => array(
                __( 'Thank you for booking {{service}} with {{business_name}}. If you would like to share your experience, we would appreciate your honest feedback.', 'hvacb' ),
                __( 'We hope your appointment for {{service}} went smoothly. Your experience matters to {{business_name}}—you are welcome to share it in your own words.', 'hvacb' ),
            ),
            'active_invite' => 0,
            'prompts' => array(
                __( 'What happened during your visit?', 'hvacb' ),
                __( 'Is there a particular detail you remember?', 'hvacb' ),
                __( 'How did the service compare with your expectations?', 'hvacb' ),
            ),
            'products' => array(),
        );
    }

    public static function get(): array {
        $saved = get_option( self::OPTION, array() );
        $saved = is_array( $saved ) ? $saved : array();
        return array_merge( self::defaults(), $saved );
    }

    public static function prompts( int $product_id = 0 ): array {
        $settings = self::get();
        if ( $product_id > 0 && isset( $settings['products'][ $product_id ] ) && is_array( $settings['products'][ $product_id ] ) ) {
            return (array) $settings['products'][ $product_id ];
        }
        return (array) $settings['prompts'];
    }

    /** Limited to neutral questions; promotional directions must not be used as prompts. */
    private static function text( $raw, int $max ): string {
        $v = trim( sanitize_textarea_field( (string) $raw ) );
        $v = function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
        return $v;
    }

    public static function validate_prompts( array $inputs ): array {
        $out = array();
        foreach ( $inputs as $line ) {
            $text = self::text( $line, 180 );
            if ( '' === $text ) { continue;
            }
            if ( preg_match( '/(?:five[\s-]*star|5[\s-]*star|positive review|good review|rate (?:us|me)|leave us a review|recommend us|give us|reward|discount|gift|mention (?:our|the) staff|what (?:was|is) (?:great|excellent|amazing|perfect)|why (?:did you|would you) (?:love|recommend)|how (?:great|excellent|amazing))/iu', $text ) ) {
                return array( 'errors' => array( __( 'Writing prompts must be neutral and cannot ask for praise, ratings, incentives or particular mentions.', 'hvacb' ) ), 'values' => array() );
            }
            if ( ! preg_match( '/[?？]$/u', $text ) ) {
                return array( 'errors' => array( __( 'Write prompts as open-ended questions, not instructions to praise the business.', 'hvacb' ) ), 'values' => array() );
            }
            if ( ! in_array( $text, $out, true ) ) { $out[] = $text;
            }
            if ( count( $out ) >= self::MAX_PROMPTS ) { break;
            }
        }
        if ( ! $out ) { return array( 'errors' => array( __( 'Keep at least one neutral writing prompt.', 'hvacb' ) ), 'values' => array() );
        }
        return array( 'errors' => array(), 'values' => $out );
    }

    public static function validate_invites( array $input ): array {
        $out = array();
        foreach ( $input as $line ) {
            $text = self::text( $line, 600 );
            if ( '' === $text ) { continue;
            }
            // No HTML, rating-based conditions, review rewards or claims about customer sentiment.
            if ( preg_match( '/(?:five[\s-]*star|5[\s-]*star|positive review|good review|reward|discount|free gift|only if|if you were happy|if you loved|if you enjoyed|if you had a good experience|highly recommend)/iu', $text ) ) {
                return array( 'errors' => array( __( 'Invitations cannot ask for positive reviews or offer incentives.', 'hvacb' ) ), 'values' => array() );
            }
            if ( preg_match_all( '/\{\{([^}]+)\}\}/', $text, $matches ) ) {
                foreach ( $matches[1] as $field ) {
                    if ( ! in_array( $field, array( 'business_name', 'service' ), true ) ) {
                        return array( 'errors' => array( __( 'Use only supported placeholders: business_name and service.', 'hvacb' ) ), 'values' => array() );
                    }
                }
            }
            if ( ! in_array( $text, $out, true ) ) { $out[] = $text;
            }
            if ( count( $out ) >= self::MAX_INVITES ) { break;
            }
        }
        if ( ! $out ) { return array( 'errors' => array( __( 'Keep at least one invitation template.', 'hvacb' ) ), 'values' => array() );
        }
        return array( 'errors' => array(), 'values' => $out );
    }

    public static function save_invites( array $lines, int $active ): array {
        $result = self::validate_invites( $lines );
        if ( $result['errors'] ) { return $result['errors'];
        }
        $settings = self::get();
        $settings['invites'] = $result['values'];
        $settings['active_invite'] = max( 0, min( count( $result['values'] ) - 1, $active ) );
        update_option( self::OPTION, $settings, false );
        return array();
    }

    public static function save_prompts( int $product_id, array $lines ): array {
        $result = self::validate_prompts( $lines );
        if ( $result['errors'] ) { return $result['errors'];
        }
        $settings = self::get();
        if ( $product_id ) { $settings['products'][ $product_id ] = $result['values'];
        } else { $settings['prompts'] = $result['values'];
        }
        update_option( self::OPTION, $settings, false );
        return array();
    }

    public static function reset( string $section, int $product_id = 0 ): void {
        $settings = self::get();
        $defaults = self::defaults();
        if ( 'invitation' === $section ) {
            $settings['invites'] = $defaults['invites'];
            $settings['active_invite'] = 0;
        } elseif ( $product_id > 0 ) {
            unset( $settings['products'][ $product_id ] );
        } else {
            $settings['prompts'] = $defaults['prompts'];
        }
        update_option( self::OPTION, $settings, false );
    }

    public static function invitation( string $business, string $service ): string {
        $settings = self::get();
        $templates = (array) $settings['invites'];
        $index = max( 0, min( count( $templates ) - 1, (int) $settings['active_invite'] ) );
        $tpl = (string) ( $templates[ $index ] ?? self::defaults()['invites'][0] );
        return strtr( $tpl, array(
            '{{business_name}}' => sanitize_text_field( $business ),
            '{{service}}' => sanitize_text_field( $service ),
        ) );
    }
}
