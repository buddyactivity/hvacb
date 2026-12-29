<?php
/**
 * Read-only QA for the engagement rails.
 *
 * It runs the pure registry's own synthetic checks inside WordPress, where the
 * live hook constants exist, and reports the daily scan's state. It sends
 * nothing, reads no customer record and changes nothing.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class EngagementAbilities {

    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
    }

    /** @return array The registry self-check plus the scan's state. */
    public static function report(): array {
        $smoke = EngagementTriggers::smoke();
        return array(
            'success'         => ! empty( $smoke['success'] ),
            'registry'        => $smoke,
            'scan'            => EngagementScanner::status(),
            'programs'        => EngagementTriggers::hooks(),
            'no_email_sent'   => true,
            'no_data_changed' => true,
            'note'            => 'Synthetic checks only. A real send is proved by each card\'s own tests, not here.',
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }
        wp_register_ability( 'hvacb-marketing/check-engagement-rails', array(
            'label'       => 'Check the engagement rails',
            'description' => 'Read-only. Runs the engagement registry\'s synthetic checks, confirms the two live '
                . 'MailerPress hook names are unchanged, and reports the daily scan\'s schedule, cursors and last run.',
            'category'    => 'hvacb-marketing',
            'permission_callback' => static function (): bool {
                return current_user_can( 'hvacb_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::report();
            },
            'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai'     => array(
                    'tab_group'       => 'other',
                    'sub_group'       => 'hvacb-marketing',
                    'sub_group_label' => 'HVACB Marketing',
                ),
                'mcp'         => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
