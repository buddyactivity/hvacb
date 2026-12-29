<?php
namespace HVACB\Reputation;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Owner-adjustable neutral question wording, answer labels and private-only custom questions. */
final class QuestionConfig {
    const OPTION = 'hvacb_reputation_question_rules';
    const MAX_CUSTOM = 8;
    const MAX_OPTIONS = 4;

    public static function saved(): array {
        $raw = get_option( self::OPTION, array() );
        return is_array( $raw ) ? $raw : array();
    }

    private static function scope( int $product_id ): ?array {
        $all = self::saved();
        if ( $product_id > 0 && ! empty( $all['products'][ $product_id ]['groups'] ) ) {
            return $all['products'][ $product_id ];
        }
        return ! empty( $all['global']['groups'] ) ? $all['global'] : null;
    }

    /** Allows editor to include disabled cards, whereas customer sees enabled only. */
    public static function apply( array $base, int $product_id = 0, bool $show_disabled = false ): array {
        $scope = self::scope( $product_id );
        $overrides = array();
        if ( $scope ) { foreach ( (array) $scope['groups'] as $group ) {
            if ( ! empty( $group['id'] ) ) { $overrides[ $group['id'] ] = $group;
            }
        }
        }
        $out = array();
        $index = 0;
        foreach ( $base as $g ) {
            $index++;
            $cfg = $overrides[ $g['id'] ] ?? array();
            $g['type'] = 'built_in';
            $g['enabled'] = isset( $cfg['enabled'] ) ? (int) $cfg['enabled'] : 1;
            $g['order'] = isset( $cfg['order'] ) ? (int) $cfg['order'] : $index * 10;
            $question_changed = isset( $cfg['question'] ) && '' !== trim( (string) $cfg['question'] ) && $cfg['question'] !== $g['question'];
            if ( isset( $cfg['question'] ) && '' !== trim( (string) $cfg['question'] ) ) { $g['question'] = $cfg['question'];
            }
            foreach ( $g['options'] as &$opt ) {
                $changed = isset( $cfg['options'][ $opt['id'] ]['label'] ) &&
                    (string) $cfg['options'][ $opt['id'] ]['label'] !== (string) $opt['label'];
                if ( $changed ) { $opt['label'] = $cfg['options'][ $opt['id'] ]['label'];
                }
                // If owners change what a factual question/answer means, stop auto-drafting
                // its built-in sentence rather than asserting a possibly contradictory claim.
                if ( $changed || $question_changed ) { $opt['sentence'] = '';
                }
            }
            unset( $opt );
            if ( $show_disabled || $g['enabled'] ) { $out[] = $g;
            }
        }
        if ( $scope ) { foreach ( (array) $scope['groups'] as $g ) {
            if ( ( $g['type'] ?? '' ) !== 'custom' ) { continue;
            }
            $options = array();
            foreach ( (array) ( $g['options'] ?? array() ) as $id => $o ) {
                $options[] = array( 'id' => (string) $id, 'label' => (string) ( $o['label'] ?? '' ),
                    'sentence' => '', 'concern' => ! empty( $o['concern'] ) );
            }
            $item = array( 'id' => $g['id'], 'question' => $g['question'], 'options' => $options,
                'type' => 'custom', 'enabled' => (int) $g['enabled'], 'order' => (int) $g['order'] );
            if ( $show_disabled || $item['enabled'] ) { $out[] = $item;
            }
        }
        }
        usort( $out, static function ( $a, $b ) {
            return (int) $a['order'] <=> (int) $b['order'];
        } );
        return $out;
    }

    /** Remove potentially leading/paid-review solicitation content from editable questions. */
    private static function safe_text( $text, int $max ): string {
        $text = trim( sanitize_text_field( (string) $text ) );
        $text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
        if ( preg_match( '/(?:\b(?:five.star|5.star|positive review|google review|rate us|reward|discount|free gift|amazing|perfect|excellent|best ever)\b)/i', $text ) ) {
            return '';
        }
        return $text;
    }

    /** Only approved base IDs may change public-review prompts. Custom options remain private-case context only. */
    public static function normalize( array $raw, array $base ): array {
        $errors = array(); $out = array(); $index = 0; $default_ids = array();
        foreach ( $base as $g ) {
            ++$index;
            $id = $g['id'];
            $default_ids[ $id ] = true;
            $posted = isset( $raw[ $id ] ) && is_array( $raw[ $id ] ) ? $raw[ $id ] : array();
            $question = self::safe_text( $posted['question'] ?? $g['question'], 160 );
            if ( '' === $question ) { $errors[] = __( 'A question has invalid or promotional wording.', 'hvacb' ); $question = $g['question']; }
            $labels = array();
            foreach ( $g['options'] as $o ) {
                $label = self::safe_text( $posted['options'][ $o['id'] ]['label'] ?? $o['label'], 120 );
                if ( '' === $label ) { $errors[] = __( 'An answer has invalid or promotional wording.', 'hvacb' ); $label = $o['label']; }
                $labels[ $o['id'] ] = $label === $o['label'] ? array() : array( 'label' => $label );
            }
            $out[] = array( 'id' => $id, 'type' => 'built_in', 'question' => $question === $g['question'] ? '' : $question,
                'options' => $labels, 'enabled' => ! empty( $posted['enabled'] ) ? 1 : 0,
                'order' => max( 0, min( 999, (int) ( $posted['order'] ?? $index * 10 ) ) ) );
        }
        $customs = 0;
        foreach ( $raw as $id => $posted ) {
            $id = sanitize_key( (string) $id );
            if ( isset( $default_ids[ $id ] ) || ! preg_match( '/^c_[a-z0-9]{6,24}$/D', $id ) || ! is_array( $posted ) ) { continue;
            }
            if ( ++$customs > self::MAX_CUSTOM ) { $errors[] = __( 'Too many custom questions.', 'hvacb' ); break; }
            $question = self::safe_text( $posted['question'] ?? '', 160 );
            if ( '' === $question ) { $errors[] = __( 'Custom questions must be neutral and cannot be empty.', 'hvacb' ); continue; }
            $options = array(); $seen_labels = array();
            foreach ( (array) ( $posted['options'] ?? array() ) as $oid => $option ) {
                if ( count( $options ) >= self::MAX_OPTIONS ) { break;
                }
                $oid = sanitize_key( (string) $oid );
                if ( ! preg_match( '/^a_[a-z0-9]{6,24}$/D', $oid ) || ! is_array( $option ) ) { continue;
                }
                $label = self::safe_text( $option['label'] ?? '', 120 );
                if ( '' === $label || isset( $seen_labels[ strtolower( $label ) ] ) ) { continue;
                }
                $seen_labels[ strtolower( $label ) ] = true;
                $options[ $oid ] = array( 'label' => $label, 'concern' => ! empty( $option['concern'] ) ? 1 : 0 );
            }
            if ( count( $options ) < 2 ) { $errors[] = __( 'Custom questions need at least two different answers.', 'hvacb' ); continue; }
            $out[] = array( 'id' => $id, 'type' => 'custom', 'question' => $question,
                'options' => $options, 'enabled' => ! empty( $posted['enabled'] ) ? 1 : 0,
                'order' => max( 0, min( 999, (int) ( $posted['order'] ?? ( $index + $customs ) * 10 ) ) ) );
        }
        return array( 'groups' => $out, 'errors' => $errors );
    }

    public static function save( int $product_id, array $groups ): void {
        $stored = self::saved();
        if ( $product_id ) { $stored['products'][ $product_id ] = array( 'groups' => $groups );
        } else { $stored['global'] = array( 'groups' => $groups );
        }
        update_option( self::OPTION, $stored, false );
    }

    public static function reset( int $product_id ): void {
        $stored = self::saved();
        if ( $product_id ) { unset( $stored['products'][ $product_id ] );
        } else { unset( $stored['global'] );
        }
        update_option( self::OPTION, $stored, false );
    }
}
