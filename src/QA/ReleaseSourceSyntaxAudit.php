<?php
/**
 * Read-only source syntax smoke: parse every installed HVACB PHP file without
 * executing it. Distinct from external php -l and min-PHP compatibility tests.
 * File enumeration is confined to HVACB_PATH; never reads WordPress config,
 * credentials, external plugin files, customer records, or mail logs.
 */
namespace HVACB\QA;

defined( 'ABSPATH' ) || exit;

final class ReleaseSourceSyntaxAudit {
    public static function scan(): array {
        $base = realpath( HVACB_PATH );
        if ( ! $base || ! is_dir( $base ) ) {
            return array( 'success' => false, 'error' => 'plugin_root_missing' );
        }
        $prefix = rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
        $count = 0; $total = 0; $skipped = array(); $errors = array();
        $limit_files = 1200;
        $limit_bytes = 33554432; // 32 MiB, memory and runtime safety.
        $max_file = 3145728; // 3 MiB per PHP file.
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS )
            );
            foreach ( $iterator as $info ) {
                if ( ! $info instanceof \SplFileInfo || ! $info->isFile()
                    || $info->isLink() || strtolower( $info->getExtension() ) !== 'php' ) {
                    continue;
                }
                $absolute = realpath( $info->getPathname() );
                if ( ! $absolute || strpos( $absolute, $prefix ) !== 0 ) {
                    $errors[] = 'path_outside_plugin_root';
                    continue;
                }
                $relative = substr( $absolute, strlen( $prefix ) );
                $size = (int) $info->getSize();
                if ( ++$count > $limit_files || $size > $max_file || $total + $size > $limit_bytes ) {
                    $skipped[] = $relative;
                    continue;
                }
                $total += $size;
                $code = file_get_contents( $absolute );
                if ( ! is_string( $code ) ) {
                    $errors[] = $relative . ': unreadable';
                    continue;
                }
                try {
                    token_get_all( $code, TOKEN_PARSE );
                } catch ( \ParseError $e ) {
                    $errors[] = $relative . ': ' . $e->getMessage();
                } catch ( \Throwable $e ) {
                    $errors[] = $relative . ': unexpected tokenizer failure';
                }
            }
        } catch ( \Throwable $e ) {
            $errors[] = 'plugin_file_walk_failed';
        }
        return array(
            'success' => ! $errors && ! $skipped,
            'checked_php_files' => $count - count( $skipped ),
            'php_files_discovered' => $count,
            'checked_bytes' => $total,
            'errors' => array_slice( $errors, 0, 30 ),
            'skipped' => array_slice( $skipped, 0, 30 ),
            'php_runtime' => PHP_VERSION,
            'method' => 'token_get_all(TOKEN_PARSE), PHP server runtime, no execution',
            'not_equivalent_to_php_cli_lint' => true,
            'not_php_7_4_compatibility_proof' => true,
            'no_mail_sent' => true,
            'no_data_changed' => true,
        );
    }

    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-source-syntax-audit', array(
            'label' => 'Read-only PHP parser scan of installed HVACB source files',
            'description' => 'Nonexecuting PHP runtime tokenizer parse of plugin-owned PHP files only, bounded by file count and size; not php -l.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::scan();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(),
                'additionalProperties' => false ),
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
    }
}
