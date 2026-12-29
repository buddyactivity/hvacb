<?php
namespace HVACB\Notifications;

use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Connection health: is everything HVACB depends on present, and is every email design
 * either working or safely falling back to the standard email? Read-only.
 */
final class EmailHealth {
	const REQUIRED = array(
		'mailerpress/mailerpress.php'                                  => 'MailerPress',
		'fluent-cart/fluent-cart.php'                                  => 'FluentCart',
		'mycred/mycred.php'                                            => 'myCred',
		'bit-crm-sales-marketing-automation/bit-crm-sales-marketing-automation.php' => 'Bit CRM',
		'acrossai-mcp-manager/acrossai-mcp-manager.php'               => 'AI connector',
		'acrossai-abilities-manager/acrossai-abilities-manager.php'   => 'AI connector abilities',
	);

	public static function register(): void {
		if ( function_exists( 'wp_register_ability' ) ) { add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ), 20 );
		}
	}

	private static function plugin_active( string $file ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( $file );
	}

	public static function placeholder_phone( string $phone ): bool {
		$d = preg_replace( '/\D/', '', $phone );
		if ( ! is_string( $d ) || strlen( $d ) < 7 ) { return true;
		}
		return 1 === count( array_unique( str_split( $d ) ) ) || false !== strpos( $d, '1234567890' ) || false !== strpos( $d, '9999999999' );
	}

	public static function scan(): array {
		$site = array();
		foreach ( self::REQUIRED as $file => $label ) {
			if ( ! self::plugin_active( $file ) ) { $site[] = array( 'level' => 'blocking', 'item' => $label . ' is not active', 'fix' => 'Install and activate ' . $label . '.' );
			}
		}
		$brand = Brand::get();
		if ( '' === trim( (string) $brand['name'] ) ) { $site[] = array( 'level' => 'attention', 'item' => 'Business name is empty', 'fix' => 'Set the business name in Settings.' );
		}
		if ( self::placeholder_phone( (string) $brand['phone'] ) ) { $site[] = array( 'level' => 'attention', 'item' => 'Business phone looks like a placeholder or is missing', 'fix' => 'Enter the real phone number; emails use it for the call button.' );
		}
		if ( '' === trim( (string) $brand['address'] ) ) { $site[] = array( 'level' => 'attention', 'item' => 'Business address is empty', 'fix' => 'Enter the address; directions links and footers need it.' );
		}
		$dir = Brand::directions();
		if ( '' !== $dir ) { $site[] = array( 'level' => 'check', 'item' => 'Directions link in emails: ' . $dir, 'fix' => 'Open it once and confirm it shows this business.' );
		}
		$about = trim( (string) ( $brand['about'] ?? '' ) );
		if ( '' === $about || preg_match( '/this is something about us|lorem ipsum|your business description/i', $about ) ) {
			$site[] = array( 'level' => 'attention', 'item' => 'Business description is empty or a placeholder; the AI uses it when writing', 'fix' => 'Write two or three real sentences about the business in Settings.' );
		}
		$fm = \HVACB\Marketing\CampaignFoundation::brand();
		$sender = strtolower( (string) ( $fm['sender']['from_email'] ?? '' ) );
		if ( '' !== $sender && preg_match( '/@(gmail|yahoo|hotmail|outlook|icloud|rediffmail)\./', $sender ) ) {
			$site[] = array( 'level' => 'attention', 'item' => 'Marketing emails are set to send from a free mail address (' . $sender . ')', 'fix' => 'Use an address on the business domain and verify the domain, or promotional mail will often land in spam.' );
		}
		if ( '' === (string) get_option( 'hvacb_email_brand_color', '' ) ) { $site[] = array( 'level' => 'check', 'item' => 'No email brand colour chosen; the logo or site accent is used', 'fix' => 'Choose a brand colour in Customer emails.' );
		}

		$emails = array();
		$counts = array( 'designed' => 0, 'standard' => 0, 'needs_attention' => 0 );
		foreach ( EmailDefinitionDiscovery::catalogue() as $row ) {
			if ( empty( $row['key'] ) || ! empty( $row['protected'] ) || 'planned' === ( $row['authoring_status'] ?? '' ) ) { continue;
			}
			$key    = (string) $row['key'];
			$link   = EmailCatalogueEditor::link_for( $key );
			$linked = (int) ( $link['campaign_id'] ?? 0 ) > 0;
			$issues = array();
			$state  = 'standard';
			if ( ! empty( $row['approved_design'] ) ) {
				$state = 'designed';
				if ( ! $linked ) { $issues[] = 'The design still sends, but its editable draft is missing. Prepare an editor draft before changing it.';
				}
			} elseif ( $linked ) {
				$issues[] = 'A draft exists but is not published. The standard email is being sent.';
			}
			if ( $issues ) { $state = 'needs_attention'; }
			$counts[ $state ] = ( $counts[ $state ] ?? 0 ) + 1;
			$emails[] = array( 'key' => $key, 'label' => (string) ( $row['label'] ?? $key ), 'sending' => ! empty( $row['native_enabled'] ),
				'state' => $state, 'issues' => $issues );
		}
		$pending = count( EmailRevisionPolicy::pending() );
		$blocking = count( array_filter( $site, static function ( $s ) { return 'blocking' === $s['level']; } ) );
		return array(
			'success' => true, 'checked_at_utc' => gmdate( 'Y-m-d H:i:s' ), 'plugin_version' => HVACB_VERSION,
			'overall' => $blocking ? 'blocking' : ( ( $counts['needs_attention'] || $pending || array_filter( $site, static function ( $s ) { return 'attention' === $s['level']; } ) ) ? 'attention' : 'healthy' ),
			'designs' => $counts, 'waiting_for_approval' => $pending, 'site' => $site, 'emails' => $emails,
			'note' => 'Emails marked standard are working: they send the built-in email in this business\'s brand. A design that cannot be used always falls back to it.',
		);
	}

	public static function abilities(): void {
		wp_register_ability( 'hvacb-email-design/connection-health', array(
			'label' => 'Check email and plugin connection health',
			'description' => 'Read-only. Lists missing required plugins, placeholder business details, and for each email whether it uses a design, the standard email, or needs attention. Run after every update.',
			'category' => 'hvacb-email-design',
			'permission_callback' => static function (): bool { return EmailDefinitionDiscovery::permission(); },
			'execute_callback' => static function ( array $input = array() ): array { return self::scan(); },
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
			'meta' => array( 'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
		) );
	}
}
