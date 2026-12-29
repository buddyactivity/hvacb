<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: puts a customer message (booking, payment, reminder, plan, reward) inside the one branded layout: coloured
 * header with logo and name, the content, and a contact footer. It has no unsubscribe link on purpose: these messages
 * are about the customer's own booking and never wait on marketing consent.
 *
 * The content normally arrives as an EmailKit fragment (headline, details, button). A fragment from an older builder
 * is accepted too: it gets a headline from the subject and is set in the same type.
 *
 * The content sits between two comments so an approved design that only adds an introduction can find it again
 * (see EmailRecordMerge).
 */
final class TransactionalLayout {

	const RECORD_OPEN  = '<!--hvk:record-->';
	const RECORD_CLOSE = '<!--/hvk:record-->';

	/** @param array $brand name, logo, phone, address, website, color. @param array $o eyebrow @return string full HTML */
	public static function wrap( array $brand, string $subject, string $body_html, array $o = array() ): string {
		EmailRecordMerge::ensure();
		$brand += array( 'website' => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '' );
		$p      = EmailKit::palette( (string) ( $brand['color'] ?? '' ) );
		if ( false === strpos( $body_html, EmailKit::MARK ) ) {
			$body_html = EmailKit::legacy_fragment( $subject, $body_html, $brand );
		}
		$eyebrow = EmailKit::note( $body_html, 'eyebrow' );
		if ( '' === $eyebrow ) {
			$eyebrow = (string) ( $o['eyebrow'] ?? '' );
		}
		$pre  = EmailKit::note( $body_html, 'pre' );
		$pre  = function_exists( 'mb_substr' ) ? mb_substr( $pre, 0, 120 ) : substr( $pre, 0, 120 );
		$rows = EmailKit::rows_html( array( EmailKit::header_section( $brand, $p, $eyebrow ) ) )
			. '<tr><td style="padding:0">' . self::RECORD_OPEN . $body_html . self::RECORD_CLOSE . '</td></tr>'
			. EmailKit::rows_html( array( EmailKit::footer_section( $brand, $p ) ) );
		return EmailKit::document( $rows, $subject, $pre, $p['page'] );
	}

	/** The owner's own wording for a message: placeholders filled, blank-line separated paragraphs. @return string[] */
	public static function custom_lines( string $template, array $v ): array {
		$map = array( '{name}' => (string) ( $v['name'] ?? '' ), '{reference}' => (string) ( $v['reference'] ?? '' ), '{when}' => (string) ( $v['when'] ?? '' ), '{service}' => (string) ( $v['services'] ?? '' ), '{business}' => (string) ( $v['business'] ?? '' ) );
		foreach ( $v as $k => $val ) {
			if ( is_scalar( $val ) && 'custom' !== $k && ! isset( $map[ '{' . $k . '}' ] ) ) {
				$map[ '{' . $k . '}' ] = (string) $val; // every plain value is a placeholder, e.g. {plan} {left} {ends}
			}
		}
		$t = strtr( str_replace( "\r", '', trim( $template ) ), $map );
		if ( '' === $t ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', preg_split( "/\n{2,}/", $t ) ), static function ( $p ) { return '' !== $p; } ) );
	}
}
