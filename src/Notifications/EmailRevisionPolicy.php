<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Owner approval for changed email designs.
 *
 * The first design that passes validation for an email is published immediately.
 * Once a design is live, any later change that passes validation is held here until
 * the owner approves it, so a live email never changes without a decision.
 * Switch: option hvacb_email_revision_mode = 'approve' (default) or 'auto'.
 */
final class EmailRevisionPolicy {
	const MODE_OPTION = 'hvacb_email_revision_mode';
	const OPTION      = 'hvacb_email_pending_revisions';
	const ACTION      = 'hvacb_email_revision_decide';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_post' ) );
		if ( function_exists( 'wp_register_ability' ) ) {
			add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ), 20 );
		}
	}

	public static function mode(): string {
		return 'auto' === get_option( self::MODE_OPTION, 'approve' ) ? 'auto' : 'approve';
	}

	/** @return array<string,array<string,mixed>> */
	public static function all(): array {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Called by every design engine just before it would publish a changed design.
	 * Returns 'publish' or 'hold'.
	 */
	public static function gate( string $key, string $approved_hash, string $hash, string $editor_hash, int $campaign_id ): string {
		if ( 'auto' === self::mode() ) { return 'publish';
		}
		if ( '' === $approved_hash ) {
			self::forget( $key );
			return 'publish'; // first publish for this email
		}
		$rows = self::all();
		$row  = $rows[ $key ] ?? null;
		if ( is_array( $row ) && ( $row['hash'] ?? '' ) === $hash && ( $row['base_hash'] ?? '' ) === $approved_hash ) {
			if ( 'approved' === ( $row['status'] ?? '' ) ) { return 'publish';
			}
			if ( 'declined' === ( $row['status'] ?? '' ) ) { return 'hold';
			}
			return 'hold'; // already waiting
		}
		$rows[ $key ] = array(
			'status' => 'pending', 'hash' => $hash, 'editor_hash' => $editor_hash,
			'campaign_id' => $campaign_id, 'base_hash' => $approved_hash,
			'detected_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( self::OPTION, $rows, false );
		do_action( 'hvacb_email_revision_pending', $key, $rows[ $key ] );
		return 'hold';
	}

	private static function forget( string $key ): void {
		$rows = self::all();
		if ( isset( $rows[ $key ] ) ) {
			unset( $rows[ $key ] );
			update_option( self::OPTION, $rows, false );
		}
	}

	public static function pending(): array {
		$out = array();
		foreach ( self::all() as $key => $row ) {
			if ( is_array( $row ) && 'pending' === ( $row['status'] ?? '' ) ) { $out[ $key ] = $row;
			}
		}
		return $out;
	}

	private static function run_engine( string $key ): array {
		if ( EmailDesignBinding::KEY === $key ) { return EmailConfirmedAutoApproval::run_due();
		}
		if ( EmailRequestDesign::KEY === $key ) { return EmailDesignAutoApproval::run_due();
		}
		if ( EmailEnquiryDesign::KEY === $key ) { return EmailEnquiryDesign::run_due();
		}
		if ( EmailNativeNonFinancialDesign::supports( $key ) ) { return EmailNativeNonFinancialDesign::run_due( $key );
		}
		return array( 'success' => false, 'status' => 'unsupported_key' );
	}

	/** Owner approves the exact revision that is waiting; publishes it now. */
	public static function approve( string $key ): array {
		$rows = self::all();
		$row  = $rows[ $key ] ?? null;
		if ( ! is_array( $row ) || 'pending' !== ( $row['status'] ?? '' ) ) {
			return array( 'success' => false, 'error' => 'no_pending_revision' );
		}
		$row['status']      = 'approved';
		$row['approved_by'] = get_current_user_id();
		$row['approved_at'] = gmdate( 'Y-m-d H:i:s' );
		$rows[ $key ] = $row;
		update_option( self::OPTION, $rows, false );
		// Run immediately, ignoring the editor quiet period: the owner just decided.
		$result = self::run_engine( $key );
		if ( 'editor_settling' === ( $result['status'] ?? '' ) ) {
			return array( 'success' => true, 'status' => 'approved_will_publish_after_editor_settles', 'email_sent' => false );
		}
		return array(
			'success' => ! empty( $result['success'] ), 'status' => (string) ( $result['status'] ?? '' ),
			'key' => $key, 'email_sent' => false,
		);
	}

	/** Owner keeps the live design; this exact revision is not asked about again. */
	public static function decline( string $key ): array {
		$rows = self::all();
		$row  = $rows[ $key ] ?? null;
		if ( ! is_array( $row ) || 'pending' !== ( $row['status'] ?? '' ) ) {
			return array( 'success' => false, 'error' => 'no_pending_revision' );
		}
		$row['status']      = 'declined';
		$row['declined_by'] = get_current_user_id();
		$row['declined_at'] = gmdate( 'Y-m-d H:i:s' );
		$rows[ $key ] = $row;
		update_option( self::OPTION, $rows, false );
		return array( 'success' => true, 'status' => 'kept_current_design', 'key' => $key );
	}

	private static function can_decide(): bool {
		return current_user_can( 'hvacb_manage_settings' ) || current_user_can( 'manage_options' );
	}

	public static function handle_post(): void {
		if ( ! self::can_decide() ) { wp_die( esc_html__( 'You do not have permission to do this.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		check_admin_referer( self::ACTION . ':' . $key );
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		$result = 'approve' === $choice ? self::approve( $key ) : self::decline( $key );
		$notice = ! empty( $result['success'] ) ? ( 'approve' === $choice ? 'approved' : 'kept' ) : 'failed';
		wp_safe_redirect( add_query_arg( array( 'page' => 'hvacb-notifications', 'revision_notice' => $notice ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Panel shown on the Customer emails screen. */
	public static function render_panel(): void {
		if ( ! self::can_decide() ) { return;
		}
		$notice = isset( $_GET['revision_notice'] ) ? sanitize_key( wp_unslash( $_GET['revision_notice'] ) ) : '';
		$text   = array( 'approved' => 'The new design is approved and now live.', 'kept' => 'The current design stays live.', 'failed' => 'That change could not be applied. Open the design and try again.' );
		if ( isset( $text[ $notice ] ) ) {
			echo '<div class="notice notice-' . ( 'failed' === $notice ? 'error' : 'success' ) . ' inline"><p>' . esc_html( $text[ $notice ] ) . '</p></div>';
		}
		$pending = self::pending();
		if ( ! $pending ) { return;
		}
		echo '<section class="hmes-panel" aria-labelledby="hmes-pending"><div class="hmes-panel-head"><div><h3 id="hmes-pending">Waiting for your approval</h3>';
		echo '<p>These emails have a new design that passed all safety checks. The current design stays live until you decide.</p></div></div>';
		foreach ( $pending as $key => $row ) {
			$entry = EmailCatalogue::get( $key );
			$label = is_array( $entry ) ? (string) ( $entry['label'] ?? $key ) : $key;
			$link  = EmailCatalogueEditor::link_for( $key );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hmes-pending-row" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:10px 0;border-top:1px solid #E2E8F0">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="key" value="' . esc_attr( $key ) . '">';
			wp_nonce_field( self::ACTION . ':' . $key );
			echo '<strong style="flex:1 1 200px">' . esc_html( $label ) . '<br><small>Changed ' . esc_html( (string) ( $row['detected_at'] ?? '' ) ) . ' UTC</small></strong>';
			if ( ! empty( $link['editor_url'] ) ) { echo '<a class="button" href="' . esc_url( (string) $link['editor_url'] ) . '">Open design</a>';
			}
			echo '<button class="button button-primary" name="choice" value="approve">Approve and publish</button>';
			echo '<button class="button" name="choice" value="decline">Keep current design</button></form>';
		}
		echo '</section>';
	}

	public static function abilities(): void {
		$meta = static function ( bool $readonly ): array {
			return array(
				'show_in_rest' => true,
				'acrossai'     => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp'          => array( 'public' => false, 'type' => 'tool' ),
				'annotations'  => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => $readonly ),
			);
		};
		$perm = static function (): bool { return self::can_decide(); };
		$key_schema = array( 'type' => 'object', 'properties' => array( 'key' => array( 'type' => 'string', 'maxLength' => 100 ) ), 'required' => array( 'key' ), 'additionalProperties' => false );
		$out = array( 'type' => 'object', 'additionalProperties' => true );

		wp_register_ability( 'hvacb-email-design/list-pending-revisions', array(
			'label' => 'List changed email designs waiting for owner approval',
			'description' => 'Read-only. The first design for an email publishes immediately; later changes wait here. Returns the emails, when each change was detected and how to approve. Nothing is published or sent.',
			'category' => 'hvacb-email-design', 'permission_callback' => $perm,
			'execute_callback' => static function ( array $input = array() ): array {
				$list = array();
				foreach ( self::pending() as $key => $row ) {
					$list[] = array( 'key' => $key, 'campaign_id' => (int) $row['campaign_id'], 'detected_at_utc' => (string) $row['detected_at'] );
				}
				return array( 'success' => true, 'mode' => self::mode(), 'pending' => $list );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => $out, 'meta' => $meta( true ),
		) );
		wp_register_ability( 'hvacb-email-design/approve-revision', array(
			'label' => 'Approve a changed email design (owner decision)',
			'description' => 'Publishes the exact waiting revision of one email. Call only after the business owner has clearly said in this chat that the change is approved. Never approve your own revision on your own initiative. Sends no email.',
			'category' => 'hvacb-email-design', 'permission_callback' => $perm,
			'execute_callback' => static function ( array $input ): array { return self::approve( sanitize_text_field( (string) ( $input['key'] ?? '' ) ) ); },
			'input_schema' => $key_schema, 'output_schema' => $out, 'meta' => $meta( false ),
		) );
		wp_register_ability( 'hvacb-email-design/decline-revision', array(
			'label' => 'Keep the current email design (decline a change)',
			'description' => 'Keeps the live design for one email and stops asking about the waiting revision. Use when the owner says to keep the current design.',
			'category' => 'hvacb-email-design', 'permission_callback' => $perm,
			'execute_callback' => static function ( array $input ): array { return self::decline( sanitize_text_field( (string) ( $input['key'] ?? '' ) ) ); },
			'input_schema' => $key_schema, 'output_schema' => $out, 'meta' => $meta( false ),
		) );
	}
}
