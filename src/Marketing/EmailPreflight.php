<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the Email Campaign Build Checklist as code. REQUIRED items block "Turn on"; ADVICE items are shown
 * to the owner but never block.
 */
final class EmailPreflight {

	/**
	 * Per-send details HVACB itself hands to a one-off campaign when it fires it (the chosen service,
	 * the occasion). MailerPress fills these as plain tags, so they are the only plain tags allowed.
	 */
	const SEND_TAGS = array( 'service_name', 'service_note', 'occasion_name', 'occasion_greeting' );

	/**
	 * @param string $html     the email HTML
	 * @param array  $brand    name, phone, address, logo, color_source
	 * @param bool   $marketing marketing emails must carry unsubscribe and manage links
	 * @return array{required:array[],advice:array[],ok:bool} each item: [label, ok(bool), hint]
	 */
	public static function check( string $html, array $brand, bool $marketing = true ): array {
		$req = array();
		if ( $marketing ) {
			$req[] = array( 'Unsubscribe link', false !== strpos( $html, '%UNSUB_LINK%' ), 'Marketing emails must carry the unsubscribe link.' );
			$req[] = array( 'Manage preferences link', false !== strpos( $html, '%MANAGE_SUB_LINK%' ), 'Marketing emails must carry the manage link.' );
			$req[] = array( 'Footer section', false !== strpos( $html, 'footer-email' ), 'The footer needs the standard footer class.' );
		}
		$req[] = array( 'No broken manage link', false === strpos( $html, '{{MANAGE_SUB_LINK}}' ) && false === strpos( $html, '{{UNSUB_LINK}}' ), 'Use %MANAGE_SUB_LINK% and %UNSUB_LINK%, not the double-brace form (it sends an empty link).' );
		$bad = array();
		if ( preg_match_all( '/\{\{\s*([^}]*?)\s*\}\}/', $html, $m ) ) {
			foreach ( $m[1] as $tag ) {
				if ( in_array( $tag, self::SEND_TAGS, true ) ) {
					continue;
				}
				if ( ! preg_match( '/^(contact|custom_data)\.[a-z0-9_]+(\s+default="[^"]*")?$/i', $tag ) ) {
					$bad[] = $tag;
				}
			}
		}
		$req[] = array( 'Merge tags allowed', ! $bad, $bad ? 'Not allowed (sent blank): ' . implode( ', ', array_unique( $bad ) ) : '' );
		$req[] = array( 'Business name', '' !== trim( (string) ( $brand['name'] ?? '' ) ), 'Add your business name in the store settings.' );
		$req[] = array( 'Real phone number', ! EmailBrand::placeholder_phone( $brand['phone'] ?? '' ), 'The phone number looks like a placeholder.' );

		$adv = array();
		$adv[] = array( 'Logo', '' !== trim( (string) ( $brand['logo'] ?? '' ) ), 'No logo found, so the business name is shown instead.' );
		$adv[] = array( 'Phone number', '' !== trim( (string) ( $brand['phone'] ?? '' ) ), 'Add a phone number so customers can reach you.' );
		$adv[] = array( 'Address', '' !== trim( (string) ( $brand['address'] ?? '' ) ), 'Add your address in the store settings.' );
		$adv[] = array( 'Brand colour', 'fallback' !== ( $brand['color_source'] ?? 'fallback' ), 'No colour was chosen, so a default purple is used. Pick your colours in Storefront.' );
		$ok = true;
		foreach ( $req as $r ) {
			$ok = $ok && $r[1];
		}
		return array( 'required' => $req, 'advice' => array_values( array_filter( $adv, static function ( $a ) { return ! $a[1]; } ) ), 'ok' => $ok );
	}
}
