<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Email designs as MailerPress blocks (ported from the proven build on staging).
 *
 * MailerPress keeps an email as a block tree: page > section > column > blocks (text, button, image, divider,
 * spacer), each with an "attributes" map. This class builds that tree and turns the very same tree into the
 * HTML that is sent, so what the owner sees in the MailerPress editor is what customers receive. Only blocks
 * and attributes the editor already uses are produced. Pure: no WordPress calls.
 */
final class EmailBlocks {
	const SANS = "'Helvetica Neue', Helvetica, Arial, sans-serif";

	private static $n = 0;

	private static function id(): string {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : md5( 'blk' . ( ++self::$n ) . microtime( true ) );
	}

	private static function e( $s ): string {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	private static function pad( $t = 0, $r = 0, $b = 0, $l = 0 ): array {
		return array( 'padding-top' => $t . 'px', 'padding-right' => $r . 'px', 'padding-bottom' => $b . 'px', 'padding-left' => $l . 'px' );
	}

	public static function page( array $sections, string $bg ): array {
		return array( 'type' => 'page', 'attributes' => array( 'width' => '600px', 'background-color' => $bg ), 'children' => $sections, 'data' => array( 'lock' => true ), 'clientId' => self::id(), 'current' => new \stdClass() );
	}

	/** One full-width band holding one column of blocks. */
	public static function section( array $blocks, string $bg, array $pad, string $class = '' ): array {
		$attr = array( 'background-color' => $bg ) + self::pad( $pad[0], $pad[1], $pad[2], $pad[3] );
		if ( '' !== $class ) {
			$attr['css-class'] = $class;
		}
		return array(
			'type' => 'section', 'data' => array( 'columnCount' => 1, 'border-style' => 'solid', 'size' => 'full' ), 'attributes' => $attr,
			'children' => array( array( 'type' => 'column', 'data' => array( 'border-style' => 'solid' ), 'attributes' => array( 'vertical-align' => 'top' ), 'children' => $blocks, 'clientId' => self::id() ) ),
			'clientId' => self::id(),
		);
	}

	public static function text( string $html, array $o = array() ): array {
		$o   += array( 'size' => 16, 'color' => '#3b4252', 'weight' => 400, 'align' => 'left', 'lh' => 1.7, 'font' => self::SANS, 'bottom' => 14, 'top' => 0, 'ls' => '0px', 'tt' => 'none', 'class' => '' );
		$attr = array( 'font-size' => $o['size'] . 'px', 'align' => $o['align'], 'color' => $o['color'], 'font-family' => $o['font'], 'font-weight' => (string) $o['weight'], 'line-height' => (string) $o['lh'], 'letter-spacing' => $o['ls'], 'text-transform' => $o['tt'] ) + self::pad( $o['top'], 0, $o['bottom'], 0 );
		if ( '' !== $o['class'] ) {
			$attr['css-class'] = $o['class'];
		}
		return array( 'type' => 'text', 'data' => array( 'content' => $html ), 'attributes' => $attr, 'children' => array(), 'clientId' => self::id() );
	}

	public static function button( string $label, string $href, string $bg, string $fg, int $bottom = 8 ): array {
		return array(
			'type' => 'button', 'data' => array( 'content' => $label ),
			'attributes' => array( 'href' => $href, 'align' => 'center', 'background-color' => $bg, 'color' => $fg, 'border-radius' => '12px', 'font-size' => '16px', 'font-family' => self::SANS, 'font-weight' => '700', 'inner-padding' => '16px 38px', 'line-height' => '1.3' ) + self::pad( 10, 0, $bottom, 0 ),
			'children' => array(), 'clientId' => self::id(),
		);
	}

	public static function image( string $src, string $alt, int $width, int $bottom = 0 ): array {
		return array(
			'type' => 'image', 'data' => array( 'width' => $width, 'size' => 'full', 'images' => null ),
			'attributes' => array( 'src' => $src, 'alt' => $alt, 'width' => $width . 'px', 'align' => 'center', 'fluid-on-mobile' => true ) + self::pad( 0, 0, $bottom, 0 ),
			'children' => array(), 'clientId' => self::id(),
		);
	}

	public static function divider( string $color, int $bottom = 0, int $top = 0 ): array {
		return array( 'type' => 'divider', 'data' => array(), 'attributes' => array( 'align' => 'center', 'width' => '100%', 'border-width' => '1px', 'border-color' => $color, 'border-style' => 'solid' ) + self::pad( $top, 0, $bottom, 0 ), 'children' => array(), 'clientId' => self::id() );
	}

	public static function spacer( int $h ): array {
		return array( 'type' => 'spacer', 'data' => array(), 'attributes' => array( 'height' => $h . 'px' ), 'children' => array(), 'clientId' => self::id() );
	}

	// ---- tree to HTML ---------------------------------------------------------------------------

	private static function box( array $a ): string {
		$g = static function ( $k ) use ( $a ) { return $a[ $k ] ?? '0px'; };
		return $g( 'padding-top' ) . ' ' . $g( 'padding-right' ) . ' ' . $g( 'padding-bottom' ) . ' ' . $g( 'padding-left' );
	}

	/** A normal URL, a MailerPress token such as %TRACK_CLICK%, or a {{custom_data.x}} merge tag. */
	private static function href( string $h ): string {
		$h = trim( $h );
		if ( preg_match( '/^(\{\{\s*custom_data\.[a-z0-9_]+\s*\}\}|%[A-Z_]+%)$/i', $h ) ) {
			return self::e( $h );
		}
		return function_exists( 'esc_url' ) ? esc_url( $h ) : self::e( $h );
	}

	private static function block_html( array $b ): string {
		$a = isset( $b['attributes'] ) && is_array( $b['attributes'] ) ? $b['attributes'] : array();
		$d = isset( $b['data'] ) && is_array( $b['data'] ) ? $b['data'] : array();
		switch ( (string) ( $b['type'] ?? '' ) ) {
			case 'text':
				$css = 'font-family:' . ( $a['font-family'] ?? self::SANS ) . ';font-size:' . ( $a['font-size'] ?? '16px' ) . ';line-height:' . ( $a['line-height'] ?? '1.6' ) . ';color:' . ( $a['color'] ?? '#3b4252' ) . ';font-weight:' . ( $a['font-weight'] ?? '400' ) . ';text-align:' . ( $a['align'] ?? 'left' ) . ';letter-spacing:' . ( $a['letter-spacing'] ?? '0px' ) . ';text-transform:' . ( $a['text-transform'] ?? 'none' );
				$cls = ! empty( $a['css-class'] ) ? ' class="' . self::e( $a['css-class'] ) . '"' : '';
				return '<tr><td style="padding:' . self::e( self::box( $a ) ) . '"><div' . $cls . ' style="' . self::e( $css ) . '">' . (string) ( $d['content'] ?? '' ) . '</div></td></tr>';
			case 'button':
				$bg  = $a['background-color'] ?? '#2271b1';
				$rad = $a['border-radius'] ?? '4px';
				$css = 'display:inline-block;padding:' . ( $a['inner-padding'] ?? '14px 30px' ) . ';font-family:' . ( $a['font-family'] ?? self::SANS ) . ';font-size:' . ( $a['font-size'] ?? '16px' ) . ';font-weight:' . ( $a['font-weight'] ?? '700' ) . ';line-height:' . ( $a['line-height'] ?? '1.3' ) . ';color:' . ( $a['color'] ?? '#ffffff' ) . ';text-decoration:none;border-radius:' . $rad;
				return '<tr><td align="' . self::e( $a['align'] ?? 'center' ) . '" style="padding:' . self::e( self::box( $a ) ) . '"><table role="presentation" cellpadding="0" cellspacing="0" border="0" style="display:inline-table;border-collapse:separate"><tr><td bgcolor="' . self::e( $bg ) . '" style="background:' . self::e( $bg ) . ';border-radius:' . self::e( $rad ) . '"><a href="' . self::href( (string) ( $a['href'] ?? '#' ) ) . '" style="' . self::e( $css ) . '">' . self::e( $d['content'] ?? '' ) . '</a></td></tr></table></td></tr>';
			case 'image':
				if ( empty( $a['src'] ) ) {
					return '';
				}
				$w = (int) ( $d['width'] ?? 120 );
				return '<tr><td align="' . self::e( $a['align'] ?? 'center' ) . '" style="padding:' . self::e( self::box( $a ) ) . '"><img src="' . self::href( (string) $a['src'] ) . '" alt="' . self::e( $a['alt'] ?? '' ) . '" width="' . $w . '" style="display:inline-block;width:' . $w . 'px;max-width:100%;height:auto;border:0"></td></tr>';
			case 'divider':
				return '<tr><td style="padding:' . self::e( self::box( $a ) ) . '"><div style="border-top:' . self::e( ( $a['border-width'] ?? '1px' ) . ' ' . ( $a['border-style'] ?? 'solid' ) . ' ' . ( $a['border-color'] ?? '#e5e7eb' ) ) . ';font-size:0;line-height:0;height:0">&nbsp;</div></td></tr>';
			case 'spacer':
				$h = (int) ( $a['height'] ?? 10 );
				return '<tr><td style="height:' . $h . 'px;line-height:' . $h . 'px;font-size:1px">&nbsp;</td></tr>';
		}
		return '';
	}

	/** The email HTML for a page tree. $preheader is the hidden preview line inboxes show. */
	public static function html( array $page, string $title, string $preheader = '' ): string {
		$pa   = isset( $page['attributes'] ) && is_array( $page['attributes'] ) ? $page['attributes'] : array();
		$bg   = $pa['background-color'] ?? '#f4f4f4';
		$w    = (int) ( $pa['width'] ?? 600 );
		$rows = '';
		foreach ( (array) ( $page['children'] ?? array() ) as $sec ) {
			$sa    = isset( $sec['attributes'] ) && is_array( $sec['attributes'] ) ? $sec['attributes'] : array();
			$cls   = ! empty( $sa['css-class'] ) ? ' ' . self::e( $sa['css-class'] ) : '';
			$inner = '';
			foreach ( (array) ( $sec['children'] ?? array() ) as $col ) {
				$blocks = '';
				foreach ( (array) ( $col['children'] ?? array() ) as $blk ) {
					$blocks .= self::block_html( (array) $blk );
				}
				$inner .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $blocks . '</table>';
			}
			$rows .= '<tr><td class="hv-sec' . $cls . '" style="background:' . self::e( $sa['background-color'] ?? '#ffffff' ) . ';padding:' . self::e( self::box( $sa ) ) . '">' . $inner . '</td></tr>';
		}
		$css = '@media only screen and (max-width:620px){.hv-sec{padding-left:22px!important;padding-right:22px!important}.hv-h1{font-size:26px!important;line-height:1.2!important}}';
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="x-apple-disable-message-reformatting"><title>' . self::e( $title ) . '</title><style>' . $css . '</style></head>'
			. '<body style="margin:0;padding:0;background:' . self::e( $bg ) . ';-webkit-text-size-adjust:100%">'
			. '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;font-size:1px;line-height:1px">' . self::e( $preheader ) . str_repeat( '&nbsp;&zwnj;', 24 ) . '</div>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . self::e( $bg ) . '"><tr><td align="center">'
			. '<table role="presentation" width="' . $w . '" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:' . $w . 'px">' . $rows . '</table>'
			. '</td></tr></table></body></html>';
	}
}
