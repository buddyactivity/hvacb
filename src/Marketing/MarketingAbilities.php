<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

/**
 * Optional WordPress Abilities API bridge. AcrossAI's existing MCP toolsets
 * discover these abilities automatically; ChatGPT and Claude use the same
 * constrained operations. Does not depend on an AI provider.
 *
 * For WP <6.9 the authenticated HVACB REST read endpoints remain available.
 */
final class MarketingAbilities {
	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ) );
	}

	public static function category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category( 'hvacb-marketing', array(
				'label' => 'HVACB Marketing',
				'description' => 'Marketing program requirements and safe Smart Audience preparation.',
			) );
		}
	}

	private static function spec( string $label, string $description, array $input, array $output, callable $execute, bool $readonly, bool $operator = false ): array {
		return array(
			'label' => $label,
			'description' => $description,
			'category' => 'hvacb-marketing',
			'execute_callback' => $execute,
			'permission_callback' => static function () use ( $operator ): bool {
				return current_user_can( $operator ? 'manage_options' : 'hvacb_manage_campaigns' );
			},
			'input_schema' => array_merge( array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ), $input ),
			'output_schema' => array(
				'type' => 'object',
				'properties' => $output,
				'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array(
					'tab_group' => 'other',
					'sub_group' => 'hvacb-marketing',
					'sub_group_label' => 'HVACB Marketing',
				),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array(
					'readonly' => $readonly, 'destructive' => false, 'idempotent' => true,
				),
			),
		);
	}

	public static function abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}



		wp_register_ability( 'hvacb-marketing/get-activation-readiness', self::spec(
			'Read prerequisite-driven marketing and loyalty activation checklists',
			'Read-only readiness for an individual marketing goal, referral rewards, Win-Back rewards or all programs. Returns exact missing prerequisites, action links, owner setup status and whether activation is allowed. A fresh site with zero customers can be ready.',
			array(
				'properties' => array(
					'program' => array( 'type' => 'string', 'maxLength' => 80 ),
					'feature' => array( 'type' => 'string', 'enum' => array( 'marketing', 'reward', 'all' ), 'default' => 'all' ),
				),
			),
			array( 'success' => array( 'type' => 'boolean' ), 'results' => array( 'type' => 'object', 'additionalProperties' => true ) ),
			static function ( array $input = array() ): array {
				$feature = sanitize_key( (string) ( $input['feature'] ?? 'all' ) );
				$key = sanitize_key( (string) ( $input['program'] ?? '' ) );
				$results = array();
				if ( 'reward' === $feature || 'all' === $feature ) {
					foreach ( array( 'referral', 'winback' ) as $scope ) {
						if ( '' === $key || $key === $scope || ( 'referrals' === $key && 'referral' === $scope ) ) {
							$results['reward_' . $scope] = ActivationReadiness::growth( $scope );
						}
					}
				}
				if ( 'marketing' === $feature || 'all' === $feature ) {
					foreach ( array_keys( MarketingPrograms::definitions() ) as $program ) {
						if ( '' === $key || $key === $program ) {
							$results['marketing_' . $program] = ActivationReadiness::marketing( $program );
						}
					}
				}
				return array( 'success' => ! empty( $results ), 'results' => $results, 'no_configuration_changed' => true );
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/check-activation-safeguards', self::spec(
			'Run read-only activation prerequisites safety checks',
			'Read-only integration diagnostic: validate new installation logic, no-customer handling, no implicit approval, and deny unknown/unrequested programs without saving or sending anything.',
			array(),
			array( 'total' => array( 'type' => 'integer' ), 'passed' => array( 'type' => 'integer' ) ),
			static function ( array $input = array() ): array {
				$a = ActivationReadiness::smoke_test();
				$b = MarketingActivation::self_check();
				return array( 'total' => $a['total'] + $b['total'],
					'passed' => $a['passed'] + $b['passed'],
					'checks' => array_merge( $a['checks'], $b['checks'] ), 'no_data_modified' => true );
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/check-engagement-integrity', self::spec(
			'Run read-only HVACB engagement integration diagnostics',
			'Checks live WordPress hook registrations, confirmed referral private Inbox routing, reward and points synchronization, MailerPress owner-approval gating, customer field contracts and absence of auto-created campaigns. Does not emit hooks, create subscribers or modify data.',
			array(),
			array(
				'total' => array( 'type' => 'integer' ),
				'passed' => array( 'type' => 'integer' ),
				'checks' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ),
			),
			static function ( array $input = array() ): array {
				return EngagementCoordinator::self_check();
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/get-engagement-map', self::spec(
			'Read the unified HVACB Loyalty, Notifications and MailerPress integration',
			'Read current marketing approval, native reward/referral/win-back configuration, verified benefit catalogue, existing notification channel ownership, segment fields and MailerPress custom-trigger readiness. Read-only, never generates a workflow or sends an email.',
			array(),
			array(
				'version' => array( 'type' => 'integer' ),
				'programs' => array( 'type' => 'object', 'additionalProperties' => true ),
				'event_channels' => array( 'type' => 'object', 'additionalProperties' => true ),
				'triggers' => array( 'type' => 'object', 'additionalProperties' => true ),
			),
			static function ( array $input = array() ): array {
				return EngagementCoordinator::report();
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/get-brief', self::spec(
			'Read HVACB marketing requirements',
			'Read the owner-selected programs, available customer intelligence, service cycles, audience definitions, marketing restrictions and deployment state. Read-only. Never creates a campaign or segment.',
			array(),
			array(
				'success' => array( 'type' => 'boolean' ),
				'brief' => array( 'type' => 'object', 'additionalProperties' => true ),
			),
			static function ( array $input = array() ): array {
				return array( 'success' => true, 'brief' => MarketingPrograms::brief() );
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/preview-audience', self::spec(
			'Preview HVACB customer audience',
			'Read aggregate matching-customer and subscribed-recipient counts using native MailerPress rules. No customer lists, segments, or campaigns are created.',
			array(
				'properties' => array( 'key' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 90 ) ),
				'required' => array( 'key' ),
			),
			array(
				'success' => array( 'type' => 'boolean' ),
				'key' => array( 'type' => 'string' ),
				'opportunity_count' => array( 'type' => array( 'integer', 'null' ) ),
				'sendable_count' => array( 'type' => array( 'integer', 'null' ) ),
			),
			static function ( array $input ): array {
				$key = sanitize_key( (string) ( $input['key'] ?? '' ) );
				$defs = AudienceEngine::catalogue();
				if ( ! isset( $defs[ $key ] ) ) { return array( 'success' => false, 'error' => 'unknown_audience' );
				}
				$opportunities = AudienceEngine::count( $defs[ $key ], false );
				$sendable = AudienceEngine::count( $defs[ $key ], true );
				return array( 'success' => null !== $opportunities && null !== $sendable,
					'key' => $key, 'opportunity_count' => $opportunities, 'sendable_count' => $sendable );
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/provision-requested-audience', self::spec(
			'Provision one approved HVACB audience',
			'Create or update exactly one MailerPress Pro segment, only when needed by an owner-requested marketing program. Uses HVACB native validated rule format, preserves manual changes, creates no campaign, does not send.',
			array(
				'properties' => array( 'key' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 90 ) ),
				'required' => array( 'key' ),
			),
			array(
				'success' => array( 'type' => 'boolean' ),
				'id' => array( 'type' => 'integer' ),
				'created' => array( 'type' => 'boolean' ),
				'code' => array( 'type' => 'string' ),
			),
			static function ( array $input ): array {
				return AudienceEngine::provision_requested( (string) ( $input['key'] ?? '' ) );
			},
			false, true
		) );


		wp_register_ability( 'hvacb-marketing/get-campaign-guide', self::spec(
			'Read tailored HVACB campaign setup and email design guide',
			'Get the business-specific strategy, native brand identity, email design rules, campaign requirements, service names and readiness checklist for one chosen marketing outcome. Read-only: never create or activate anything by reading.',
			array(
				'properties' => array( 'program' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ) ),
				'required' => array( 'program' ),
			),
			array( 'success' => array( 'type' => 'boolean' ) ),
			static function ( array $input ): array {
				return CampaignFoundation::guide( sanitize_key( (string) ( $input['program'] ?? '' ) ) );
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/validate-email-draft', self::spec(
			'Validate email draft before saving or sending',
			'Read-only content and identity QA for one owner-requested HVACB program. Checks compiled email HTML and subject, MailerPress placeholders, unsubscribe, identity, images and prohibited markup. Does not prove native compilation, deliverability or permission to activate.',
			array(
				'properties' => array(
					'program' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
					'subject' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
					'html' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 1048576 ),
				),
				'required' => array( 'program', 'subject', 'html' ),
			),
			array(
				'success' => array( 'type' => 'boolean' ),
				'content_checks_passed' => array( 'type' => 'boolean' ),
				'activation_ready' => array( 'type' => 'boolean' ),
			),
			static function ( array $input ): array {
				return CampaignFoundation::validate_draft(
					sanitize_key( (string) ( $input['program'] ?? '' ) ),
					(string) ( $input['subject'] ?? '' ),
					(string) ( $input['html'] ?? '' )
				);
			},
			true
		) );


		wp_register_ability( 'hvacb-marketing/get-creative-direction', self::spec(
			'Read industry-aware HVACB Campaign Creative Director',
			'Get tailored editorial style, email design archetype, content data provenance, verified product images where available, initial message and optional follow-up guidance for a requested marketing objective. Read-only; does not create emails or authorize follow-ups.',
			array(
				'properties' => array(
					'program' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
					'stage' => array( 'type' => 'string', 'enum' => array( 'all', 'initial', 'followup' ), 'default' => 'all' ),
				),
				'required' => array( 'program' ),
			),
			array( 'success' => array( 'type' => 'boolean' ) ),
			static function ( array $input ): array {
				return CampaignCreativeDirector::direction(
					sanitize_key( (string) ( $input['program'] ?? '' ) ),
					sanitize_key( (string) ( $input['stage'] ?? 'all' ) )
				);
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/review-creative-sequence', self::spec(
			'Review initial and follow-up campaign content for duplication',
			'Read-only check for repeated subject, preheader and body copy across a proposed one- or two-message campaign sequence. Results are editorial screening, not approval, scheduling or permission to send.',
			array(
				'properties' => array(
					'program' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
					'messages' => array(
						'type' => 'array', 'minItems' => 1, 'maxItems' => 2,
						'items' => array(
							'type' => 'object',
							'properties' => array(
								'subject' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
								'preheader' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 300 ),
								'body_text' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 12000 ),
							),
							'required' => array( 'subject', 'preheader', 'body_text' ),
							'additionalProperties' => false,
						),
					),
				),
				'required' => array( 'program', 'messages' ),
			),
			array(
				'success' => array( 'type' => 'boolean' ),
				'creative_differences_passed' => array( 'type' => 'boolean' ),
				'activation_ready' => array( 'type' => 'boolean' ),
			),
			static function ( array $input ): array {
				return CampaignCreativeDirector::review_sequence(
					sanitize_key( (string) ( $input['program'] ?? '' ) ),
					(array) ( $input['messages'] ?? array() )
				);
			},
			true
		) );

		wp_register_ability( 'hvacb-marketing/link-program', self::spec(
			'Link approved marketing workflow',
			'After manually reviewing a requested campaign, associate an existing MailerPress workflow, its matching campaign, and optional segment ids with the owner request. Does not activate or send.',
			array(
				'properties' => array(
					'program' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
					'workflow_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'campaign_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'segment_ids' => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ),
				),
				'required' => array( 'program', 'workflow_id', 'campaign_id' ),
			),
			array( 'success' => array( 'type' => 'boolean' ) ),
			static function ( array $input ): array {
				return array( 'success' => MarketingPrograms::link(
					sanitize_key( (string) $input['program'] ), absint( $input['workflow_id'] ),
					absint( $input['campaign_id'] ), (array) ( $input['segment_ids'] ?? array() )
				) );
			},
			false, true
		) );
	}
}
