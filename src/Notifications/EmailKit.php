<?php
/**
 * The one email layout every customer email is made from.
 *
 * Pure: no WordPress state, no sending. A "spec" (headline, copy, facts, one button...) goes in; a MailerPress
 * block tree and the matching compiled HTML come out of the same source, so the editor and the sent email
 * cannot disagree. Every colour is derived from the business's brand colour at build time; nothing is fixed to
 * one client's palette.
 *
 * Spec keys (all optional except headline):
 *   eyebrow   string   small caps label, e.g. "BOOKING UPDATE"
 *   pill      array    label, tone (success|info|warning|danger|neutral)
 *   headline  string   under 8 words
 *   greeting  string   "Hello Priya,"
 *   paras     string[] short paragraphs (plain text, escaped here)
 *   highlight array    label, value  (the one thing that matters: a time, an amount)
 *   facts     array    title, rows [[label, value], ...]
 *   table     array    head [a, b], rows [[a, b]], totals [[label, value, strong]]
 *   list      array    title, items [string]
 *   notice    array    tone, title, text
 *   slots     array    [[label, url], ...]  secondary buttons (visit offer times)
 *   button    array    label, url           the one primary button
 *   ghost     array    [[label, url], ...]  outlined secondary buttons under the primary one
 *   help      array    title, text, phone, whatsapp (url), wa_text   "Need to change something? Call us on ..."
 *   sign      string   closing line; added automatically when there is body text
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

use HVACB\Marketing\EmailBrand;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class EmailKit {

	const SANS = "'Helvetica Neue', Helvetica, Arial, sans-serif";

	/** Marks a fragment the kit made, so the shell does not wrap it a second time. */
	const MARK = 'data-hvk="1"';

	private static $n = 0;

	private static function id(): string {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : md5( 'kit' . ( ++self::$n ) . microtime( true ) );
	}

	public static function e( $s ): string {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	private static function url( string $u ): string {
		$u = trim( $u );
		return function_exists( 'esc_url' ) ? (string) esc_url( $u ) : self::e( $u );
	}

	/* ---------------------------------------------------------------- colour */

	private static function rgb( string $hex ): array {
		return array( hexdec( substr( $hex, 1, 2 ) ), hexdec( substr( $hex, 3, 2 ) ), hexdec( substr( $hex, 5, 2 ) ) );
	}

	/** $a mixed with $b; $t is how much of $b (0..1). */
	public static function mix( string $a, string $b, float $t ): string {
		$x = self::rgb( $a );
		$y = self::rgb( $b );
		$o = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$o .= str_pad( dechex( (int) round( $x[ $i ] + ( $y[ $i ] - $x[ $i ] ) * $t ) ), 2, '0', STR_PAD_LEFT );
		}
		return $o;
	}

	/** WCAG contrast ratio of two #rrggbb colours. */
	public static function contrast( string $a, string $b ): float {
		$l = static function ( string $hex ): float {
			$c = array();
			foreach ( array( 1, 3, 5 ) as $i ) {
				$v   = hexdec( substr( $hex, $i, 2 ) ) / 255;
				$c[] = $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
			}
			return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
		};
		$p = $l( $a ) + 0.05;
		$q = $l( $b ) + 0.05;
		return $p > $q ? $p / $q : $q / $p;
	}

	/** Everything the layout needs, from one brand colour. */
	public static function palette( string $brand_hex ): array {
		$b  = EmailBrand::hex( $brand_hex ) ?: EmailBrand::FALLBACK;
		$on = EmailBrand::on_color( $b );
		// A button must read: if the brand colour is too light for white text and too dark for dark text, nudge it.
		$btn = $b;
		for ( $i = 0; $i < 6 && self::contrast( $btn, $on ) < 4.5; $i++ ) {
			$btn = self::mix( $btn, '#ffffff' === $on ? '#000000' : '#ffffff', 0.12 );
		}
		$deep = self::contrast( $b, '#ffffff' ) >= 7 ? $b : self::mix( $b, '#0b1220', 0.55 );
		return array(
			'brand'  => $b,
			'on'     => $on,
			'button' => $btn,
			'button_on' => EmailBrand::on_color( $btn ),
			'deep'   => $deep,
			'tint'   => self::mix( $b, '#ffffff', 0.91 ),
			'line'   => self::mix( $b, '#ffffff', 0.78 ),
			'page'   => self::mix( $b, '#eef1f5', 0.93 ),
			'ink'    => '#1b2433',
			'body'   => '#3a4658',
			'muted'  => '#677286',
			'rule'   => '#e6eaf0',
			'soft'   => '#f6f8fa',
		);
	}

	public static function tone( string $tone, array $p ): array {
		switch ( $tone ) {
			case 'success':
				return array( 'bg' => '#e8f5ec', 'fg' => '#14532d', 'line' => '#bfe3c9' );
			case 'warning':
				return array( 'bg' => '#fff5e0', 'fg' => '#7a4300', 'line' => '#f3d49b' );
			case 'danger':
				return array( 'bg' => '#fdecec', 'fg' => '#8f1d1d', 'line' => '#f3bcbc' );
			case 'neutral':
				return array( 'bg' => '#f1f4f8', 'fg' => '#334155', 'line' => '#dbe3ec' );
		}
		return array( 'bg' => $p['tint'], 'fg' => $p['deep'], 'line' => $p['line'] );
	}

	/* ------------------------------------------------------------ primitives */

	private static function pad( $t = 0, $r = 0, $b = 0, $l = 0 ): array {
		return array( 'padding-top' => $t . 'px', 'padding-right' => $r . 'px', 'padding-bottom' => $b . 'px', 'padding-left' => $l . 'px' );
	}

	private static function column( array $blocks, string $width = '100%', string $valign = 'top', array $pad = array( 0, 0, 0, 0 ) ): array {
		return array( 'type' => 'column', 'data' => array( 'border-style' => 'solid' ), 'attributes' => array( 'width' => $width, 'vertical-align' => $valign ) + self::pad( $pad[0], $pad[1], $pad[2], $pad[3] ), 'children' => $blocks, 'clientId' => self::id() );
	}

	/** @param array[] $columns column nodes */
	private static function section( array $columns, string $bg, array $pad, array $extra = array() ): array {
		return array(
			'type' => 'section', 'data' => array( 'columnCount' => count( $columns ), 'border-style' => 'solid', 'size' => 'full' ),
			'attributes' => array( 'background-color' => $bg ) + self::pad( $pad[0], $pad[1], $pad[2], $pad[3] ) + $extra,
			'children' => $columns, 'clientId' => self::id(),
		);
	}

	private static function wrapper( array $sections, string $bg, array $pad ): array {
		return array( 'type' => 'wrapper', 'data' => array( 'border-style' => 'solid' ), 'attributes' => array( 'background-color' => $bg ) + self::pad( $pad[0], $pad[1], $pad[2], $pad[3] ), 'children' => $sections, 'clientId' => self::id() );
	}

	public static function text( string $html, array $o = array() ): array {
		$o += array( 'size' => 17, 'color' => '#3a4658', 'weight' => 400, 'align' => 'left', 'lh' => 1.65, 'bottom' => 0, 'top' => 0, 'ls' => '0px', 'tt' => 'none' );
		return array(
			'type' => 'text', 'data' => array( 'content' => $html ),
			'attributes' => array( 'font-size' => $o['size'] . 'px', 'color' => $o['color'], 'font-family' => self::SANS, 'font-weight' => (string) $o['weight'], 'line-height' => (string) $o['lh'], 'align' => $o['align'], 'letter-spacing' => $o['ls'], 'text-transform' => $o['tt'] ) + self::pad( $o['top'], 0, $o['bottom'], 0 ),
			'children' => array(), 'clientId' => self::id(),
		);
	}

	public static function heading( string $content, array $o = array() ): array {
		$o += array( 'size' => 32, 'color' => '#1b2433', 'align' => 'left', 'level' => 1, 'bottom' => 14, 'lh' => 1.18 );
		return array(
			'type' => 'heading', 'data' => array( 'content' => $content, 'level' => $o['level'] ),
			'attributes' => array( 'font-size' => $o['size'] . 'px', 'color' => $o['color'], 'font-family' => self::SANS, 'font-weight' => '700', 'line-height' => (string) $o['lh'], 'align' => $o['align'] ) + self::pad( 0, 0, $o['bottom'], 0 ),
			'children' => array(), 'clientId' => self::id(),
		);
	}

	public static function button( string $label, string $href, string $bg, string $fg, array $o = array() ): array {
		$o += array( 'top' => 0, 'bottom' => 0, 'align' => 'center', 'inner' => '18px 48px', 'size' => 17, 'border' => '' );
		return array(
			'type' => 'button', 'data' => array( 'content' => $label, 'border-style' => 'solid' ),
			'attributes' => array( 'href' => $href, 'align' => $o['align'], 'background-color' => $bg, 'color' => $fg, 'border-radius' => '10px', 'font-size' => $o['size'] . 'px', 'font-family' => self::SANS, 'font-weight' => '700', 'inner-padding' => $o['inner'], 'line-height' => '1.3', 'border' => $o['border'] ) + self::pad( $o['top'], 0, $o['bottom'], 0 ),
			'children' => array(), 'clientId' => self::id(),
		);
	}

	public static function image( string $src, string $alt, int $width, string $align = 'left' ): array {
		return array(
			'type' => 'image', 'data' => array( 'width' => $width, 'size' => 'full', 'images' => null ),
			'attributes' => array( 'src' => $src, 'alt' => $alt, 'width' => $width . 'px', 'align' => $align, 'fluid-on-mobile' => true ) + self::pad( 0, 0, 0, 0 ),
			'children' => array(), 'clientId' => self::id(),
		);
	}

	public static function spacer( int $h ): array {
		return array( 'type' => 'spacer', 'data' => array(), 'attributes' => array( 'height' => $h . 'px' ), 'children' => array(), 'clientId' => self::id() );
	}

	/* ---------------------------------------------------------------- pieces */

	private static function pill( array $pill, array $p ): array {
		$t = self::tone( (string) ( $pill['tone'] ?? 'info' ), $p );
		$html = '<span style="display:inline-block;padding:6px 14px;background:' . $t['bg'] . ';border:1px solid ' . $t['line'] . ';border-radius:999px;color:' . $t['fg'] . ';font-size:13px;font-weight:700;line-height:1.3">' . self::e( $pill['label'] ?? '' ) . '</span>';
		return self::text( $html, array( 'size' => 13, 'color' => $t['fg'], 'weight' => 700, 'bottom' => 18 ) );
	}

	private static function facts_html( array $rows, array $p ): string {
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse">';
		$last = count( $rows ) - 1;
		foreach ( array_values( $rows ) as $i => $r ) {
			$bd   = $i < $last ? 'border-bottom:1px solid ' . $p['rule'] . ';' : '';
			$out .= '<tr><td valign="top" width="38%" style="padding:11px 12px 11px 0;' . $bd . 'font-size:14px;line-height:1.5;color:' . $p['muted'] . '">' . self::e( $r[0] ) . '</td>'
				. '<td valign="top" style="padding:11px 0;' . $bd . 'font-size:15px;line-height:1.5;color:' . $p['ink'] . ';font-weight:700">' . self::e( $r[1] ) . '</td></tr>';
		}
		return $out . '</table>';
	}

	private static function table_html( array $t, array $p ): string {
		$td  = 'padding:10px 0;font-size:15px;line-height:1.45;color:' . $p['body'] . ';';
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse">';
		if ( ! empty( $t['head'] ) ) {
			$out .= '<tr><td style="padding:0 0 8px;border-bottom:2px solid ' . $p['rule'] . ';font-size:12px;letter-spacing:.8px;text-transform:uppercase;color:' . $p['muted'] . ';font-weight:700">' . self::e( $t['head'][0] ) . '</td>'
				. '<td align="right" style="padding:0 0 8px;border-bottom:2px solid ' . $p['rule'] . ';font-size:12px;letter-spacing:.8px;text-transform:uppercase;color:' . $p['muted'] . ';font-weight:700">' . self::e( $t['head'][1] ) . '</td></tr>';
		}
		foreach ( (array) ( $t['rows'] ?? array() ) as $r ) {
			$out .= '<tr><td style="' . $td . 'border-bottom:1px solid ' . $p['rule'] . '">' . self::e( $r[0] ) . '</td><td align="right" style="' . $td . 'border-bottom:1px solid ' . $p['rule'] . ';white-space:nowrap">' . self::e( $r[1] ) . '</td></tr>';
		}
		foreach ( (array) ( $t['totals'] ?? array() ) as $r ) {
			$strong = ! empty( $r[2] );
			$st     = $strong ? 'font-size:17px;font-weight:700;color:' . $p['ink'] . ';padding:12px 0 4px;' : $td . 'color:' . $p['muted'] . ';';
			$out   .= '<tr><td style="' . $st . '">' . self::e( $r[0] ) . '</td><td align="right" style="' . $st . 'white-space:nowrap">' . self::e( $r[1] ) . '</td></tr>';
		}
		return $out . '</table>';
	}

	private static function list_html( array $items, array $p ): string {
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
		foreach ( $items as $i ) {
			$out .= '<tr><td valign="top" width="24" style="padding:5px 0;font-size:15px;line-height:1.5;color:' . $p['brand'] . ';font-weight:700">&#10003;</td><td style="padding:5px 0;font-size:15px;line-height:1.5;color:' . $p['body'] . '">' . self::e( $i ) . '</td></tr>';
		}
		return $out . '</table>';
	}

	/** The content sections for a spec, between header and footer. @return array[] */
	public static function sections( array $s, array $p ): array {
		$out  = array();
		$main = array();
		if ( ! empty( $s['pill'] ) ) {
			$main[] = self::pill( (array) $s['pill'], $p );
		}
		if ( '' !== trim( (string) ( $s['headline'] ?? '' ) ) ) {
			$main[] = self::heading( (string) $s['headline'], array( 'color' => $p['ink'], 'bottom' => 16 ) );
		}
		if ( ! empty( $s['greeting'] ) ) {
			$main[] = self::text( self::e( $s['greeting'] ), array( 'color' => $p['ink'], 'weight' => 700, 'size' => 18, 'bottom' => 10 ) );
		}
		$paras = array_values( array_filter( (array) ( $s['paras'] ?? array() ), 'strlen' ) );
		foreach ( $paras as $i => $para ) {
			$main[] = self::text( self::e( $para ), array( 'color' => $p['body'], 'bottom' => $i < count( $paras ) - 1 ? 10 : 0 ) );
		}
		if ( $main ) {
			$out[] = self::wrapper( array( self::section( array( self::column( $main ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 30, 40, 26, 40 ) );
		}

		if ( ! empty( $s['highlight'] ) ) {
			$h     = (array) $s['highlight'];
			$out[] = self::wrapper( array( self::section( array( self::column( array(
				self::text( self::e( $h['label'] ?? '' ), array( 'size' => 12, 'color' => $p['deep'], 'weight' => 700, 'ls' => '1px', 'tt' => 'uppercase', 'bottom' => 6 ) ),
				self::text( self::e( $h['value'] ?? '' ), array( 'size' => 24, 'color' => $p['ink'], 'weight' => 700, 'lh' => 1.25 ) ),
			) ) ), $p['tint'], array( 20, 22, 20, 22 ), array( 'border' => '1px solid ' . $p['line'], 'border-radius' => '12px' ) ) ), '#ffffff', array( 0, 40, 26, 40 ) );
		}
		if ( ! empty( $s['facts']['rows'] ) ) {
			$f      = (array) $s['facts'];
			$blocks = array();
			if ( ! empty( $f['title'] ) ) {
				$blocks[] = self::text( self::e( $f['title'] ), array( 'size' => 12, 'color' => $p['muted'], 'weight' => 700, 'ls' => '1px', 'tt' => 'uppercase', 'bottom' => 4 ) );
			}
			$blocks[] = self::text( self::facts_html( (array) $f['rows'], $p ), array( 'size' => 15 ) );
			$out[]    = self::wrapper( array( self::section( array( self::column( $blocks ) ), '#ffffff', array( 16, 22, 6, 22 ), array( 'border' => '1px solid ' . $p['rule'], 'border-radius' => '12px' ) ) ), '#ffffff', array( 0, 40, 26, 40 ) );
		}
		if ( ! empty( $s['table']['rows'] ) ) {
			$out[] = self::wrapper( array( self::section( array( self::column( array( self::text( self::table_html( (array) $s['table'], $p ), array( 'size' => 15 ) ) ) ) ), '#ffffff', array( 18, 22, 14, 22 ), array( 'border' => '1px solid ' . $p['rule'], 'border-radius' => '12px' ) ) ), '#ffffff', array( 0, 40, 26, 40 ) );
		}
		if ( ! empty( $s['list']['items'] ) ) {
			$l      = (array) $s['list'];
			$blocks = array();
			if ( ! empty( $l['title'] ) ) {
				$blocks[] = self::text( self::e( $l['title'] ), array( 'size' => 16, 'color' => $p['ink'], 'weight' => 700, 'bottom' => 6 ) );
			}
			$blocks[] = self::text( self::list_html( (array) $l['items'], $p ), array( 'size' => 15 ) );
			$out[]    = self::wrapper( array( self::section( array( self::column( $blocks ) ), $p['soft'], array( 18, 22, 14, 22 ), array( 'border-radius' => '12px' ) ) ), '#ffffff', array( 0, 40, 26, 40 ) );
		}
		if ( ! empty( $s['codes']['rows'] ) ) {
			$c      = (array) $s['codes'];
			$blocks = array( self::text( self::e( $c['title'] ?? '' ), array( 'size' => 16, 'color' => $p['ink'], 'weight' => 700, 'bottom' => 4 ) ) );
			if ( ! empty( $c['text'] ) ) {
				$blocks[] = self::text( self::e( $c['text'] ), array( 'size' => 14, 'color' => $p['body'], 'bottom' => 12 ) );
			}
			$cells = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
			foreach ( (array) $c['rows'] as $r ) {
				$cells .= '<tr><td style="padding:6px 0;font-size:14px;color:' . $p['muted'] . '">' . self::e( $r[0] ) . '</td><td align="right" style="padding:6px 0;font-size:20px;letter-spacing:3px;font-weight:700;color:' . $p['ink'] . '">' . self::e( $r[1] ) . '</td></tr>';
			}
			$blocks[] = self::text( $cells . '</table>', array( 'size' => 15 ) );
			$out[]    = self::wrapper( array( self::section( array( self::column( $blocks ) ), $p['soft'], array( 18, 22, 14, 22 ), array( 'border' => '1px dashed ' . $p['line'], 'border-radius' => '12px' ) ) ), '#ffffff', array( 0, 40, 26, 40 ) );
		}
		if ( ! empty( $s['notice'] ) ) {
			$n      = (array) $s['notice'];
			$t      = self::tone( (string) ( $n['tone'] ?? 'info' ), $p );
			$blocks = array();
			if ( ! empty( $n['title'] ) ) {
				$blocks[] = self::text( self::e( $n['title'] ), array( 'size' => 16, 'color' => $t['fg'], 'weight' => 700, 'bottom' => 4 ) );
			}
			if ( '' !== trim( (string) ( $n['text'] ?? '' ) ) ) {
				$blocks[] = self::text( self::e( $n['text'] ), array( 'size' => 15, 'color' => $t['fg'] ) );
			}
			$out[]    = self::wrapper( array( self::section( array( self::column( $blocks ) ), $t['bg'], array( 16, 20, 16, 20 ), array( 'border' => '1px solid ' . $t['line'], 'border-radius' => '12px' ) ) ), '#ffffff', array( 0, 40, 26, 40 ) );
		}
		if ( ! empty( $s['slots'] ) ) {
			$blocks = array();
			foreach ( (array) $s['slots'] as $slot ) {
				$blocks[] = self::button( (string) $slot[0], (string) $slot[1], $p['tint'], $p['deep'], array( 'bottom' => 10, 'inner' => '13px 28px', 'size' => 15 ) );
			}
			$out[] = self::wrapper( array( self::section( array( self::column( $blocks ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 0, 40, 14, 40 ) );
		}
		if ( ! empty( $s['button']['url'] ) ) {
			$out[] = self::wrapper( array( self::section( array( self::column( array(
				self::button( (string) $s['button']['label'], (string) $s['button']['url'], $p['button'], $p['button_on'] ),
			) ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 6, 40, 34, 40 ) );
		}
		if ( ! empty( $s['ghost'] ) ) {
			$blocks = array();
			foreach ( (array) $s['ghost'] as $g ) {
				$blocks[] = self::button( (string) $g[0], (string) $g[1], '#ffffff', $p['deep'], array( 'bottom' => 10, 'inner' => '14px 36px', 'size' => 16, 'border' => '2px solid ' . $p['brand'] ) );
			}
			$out[] = self::wrapper( array( self::section( array( self::column( $blocks ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 0, 40, 20, 40 ) );
		}
		if ( ! empty( $s['help'] ) ) {
			$hp     = (array) $s['help'];
			$phone  = trim( (string) ( $hp['phone'] ?? '' ) );
			$line   = self::e( $hp['text'] ?? '' );
			if ( '' !== $phone ) {
				$tel   = preg_replace( '/[^0-9+]/', '', $phone );
				$line .= ' <a href="tel:' . self::e( $tel ) . '" style="color:' . $p['deep'] . ';font-weight:700;text-decoration:none">' . self::e( $phone ) . '</a>';
			}
			if ( ! empty( $hp['whatsapp'] ) ) {
				$line .= ' ' . self::e( $hp['wa_text'] ?? '' ) . ' <a href="' . self::url( (string) $hp['whatsapp'] ) . '" style="color:' . $p['deep'] . ';font-weight:700;text-decoration:none">WhatsApp</a>';
			}
			$out[] = self::wrapper( array( self::section( array( self::column( array(
				self::text( self::e( $hp['title'] ?? '' ), array( 'size' => 15, 'color' => $p['ink'], 'weight' => 700, 'bottom' => 2, 'align' => 'center' ) ),
				self::text( $line, array( 'size' => 15, 'color' => $p['body'], 'align' => 'center' ) ),
			) ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 0, 40, 30, 40 ) );
		}
		if ( ! empty( $s['sign'] ) && $out ) {
			$out[] = self::wrapper( array( self::section( array( self::column( array( self::text( self::e( $s['sign'] ), array( 'color' => $p['muted'], 'size' => 15, 'align' => 'center' ) ) ) ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 0, 40, 34, 40 ) );
		}
		return $out;
	}

	/** A thin brand-colour bar, then the logo centred on white. Without a logo, the business name stands in for it. */
	public static function header_section( array $brand, array $p, string $eyebrow = '' ): array {
		$name = (string) ( $brand['name'] ?? '' );
		$logo = trim( (string) ( $brand['logo'] ?? '' ) );
		if ( '' !== $logo ) {
			// A wide wordmark needs far more width than a square icon to be readable.
			$ratio = (float) ( $brand['logo_ratio'] ?? 1 );
			$lw    = $ratio >= 2.5 ? 210 : ( $ratio >= 1.6 ? 170 : ( $ratio >= 1.2 ? 110 : 64 ) );
			$mark  = self::image( $logo, $name, $lw, 'center' );
		} else {
			$mark = self::text( self::e( $name ), array( 'size' => 22, 'color' => $p['deep'], 'weight' => 700, 'align' => 'center', 'lh' => 1.25 ) );
		}
		$bar  = self::section( array( self::column( array( self::spacer( 6 ) ) ) ), $p['brand'], array( 0, 0, 0, 0 ) );
		$head = self::section( array( self::column( array( self::spacer( 30 ), $mark, self::spacer( 14 ) ) ) ), '#ffffff', array( 0, 0, 0, 0 ) );
		$w = self::wrapper( array( $bar, $head ), '#ffffff', array( 0, 0, 0, 0 ) );
		$w['attributes']['css-class'] = 'hvk-header';
		return $w;
	}

	public static function footer_section( array $brand, array $p ): array {
		$name  = (string) ( $brand['name'] ?? '' );
		$lines = array();
		foreach ( array( 'phone', 'address' ) as $k ) {
			if ( '' !== trim( (string) ( $brand[ $k ] ?? '' ) ) ) {
				$lines[] = self::e( $brand[ $k ] );
			}
		}
		$site = trim( (string) ( $brand['website'] ?? '' ) );
		if ( '' !== $site ) {
			$lines[] = '<a href="' . self::url( $site ) . '" style="color:' . $p['deep'] . ';text-decoration:none;font-weight:700">' . self::e( preg_replace( '#^https?://(www\.)?#i', '', rtrim( $site, '/' ) ) ) . '</a>';
		}
		$blocks = array(
			self::text( self::e( $name ), array( 'size' => 14, 'color' => $p['ink'], 'weight' => 700, 'bottom' => 4, 'align' => 'center' ) ),
			self::text( implode( '<br>', $lines ), array( 'size' => 13, 'color' => $p['muted'], 'lh' => 1.7, 'align' => 'center' ) ),
		);
		return self::section( array( self::column( $blocks ) ), $p['soft'], array( 26, 36, 28, 36 ), array( 'css-class' => 'hvk-footer' ) );
	}

	/** The whole email as a MailerPress block tree. @param array $o eyebrow, hero (image url + alt) */
	public static function tree( array $s, array $brand, array $o = array() ): array {
		$s        = self::signed( $s, $brand );
		$p        = self::palette( (string) ( $brand['color'] ?? '' ) );
		$sections = array( self::header_section( $brand, $p, (string) ( $o['eyebrow'] ?? $s['eyebrow'] ?? '' ) ) );
		if ( ! empty( $o['hero'] ) ) {
			$sections[] = self::section( array( self::column( array( self::image( (string) $o['hero'][0], (string) ( $o['hero'][1] ?? '' ), 600, 'center' ) ) ) ), '#ffffff', array( 0, 0, 0, 0 ) );
		}
		$sections = array_merge( $sections, self::sections( $s, $p ) );
		if ( empty( $o['intro'] ) ) {
			$sections[] = self::footer_section( $brand, $p );
		}
		return array( 'type' => 'page', 'data' => array( 'lock' => true ), 'attributes' => array( 'width' => '600px', 'background-color' => $p['page'] ), 'children' => $sections, 'clientId' => self::id(), 'current' => new \stdClass() );
	}

	/* ------------------------------------------------------------- rendering */

	private static function box( array $a ): string {
		$g = static function ( $k ) use ( $a ) { return $a[ $k ] ?? '0px'; };
		return $g( 'padding-top' ) . ' ' . $g( 'padding-right' ) . ' ' . $g( 'padding-bottom' ) . ' ' . $g( 'padding-left' );
	}

	private static function block_html( array $b ): string {
		$a = isset( $b['attributes'] ) && is_array( $b['attributes'] ) ? $b['attributes'] : array();
		$d = isset( $b['data'] ) && is_array( $b['data'] ) ? $b['data'] : array();
		switch ( (string) ( $b['type'] ?? '' ) ) {
			case 'heading':
			case 'text':
				$tag = 'heading' === $b['type'] ? 'h' . max( 1, min( 6, (int) ( $d['level'] ?? 1 ) ) ) : 'div';
				$css = 'margin:0;font-family:' . ( $a['font-family'] ?? self::SANS ) . ';font-size:' . ( $a['font-size'] ?? '16px' ) . ';line-height:' . ( $a['line-height'] ?? '1.6' ) . ';color:' . ( $a['color'] ?? '#3a4658' ) . ';font-weight:' . ( $a['font-weight'] ?? '400' ) . ';text-align:' . ( $a['align'] ?? 'left' )
					. ( isset( $a['letter-spacing'] ) && '0px' !== $a['letter-spacing'] ? ';letter-spacing:' . $a['letter-spacing'] : '' )
					. ( isset( $a['text-transform'] ) && 'none' !== $a['text-transform'] ? ';text-transform:' . $a['text-transform'] : '' );
				$cls = 'heading' === $b['type'] ? ' class="hvk-h"' : '';
				$content = 'heading' === $b['type'] ? self::e( $d['content'] ?? '' ) : (string) ( $d['content'] ?? '' );
				return '<tr><td style="padding:' . self::e( self::box( $a ) ) . '"><' . $tag . $cls . ' style="' . self::e( $css ) . '">' . $content . '</' . $tag . '></td></tr>';
			case 'button':
				$bg  = (string) ( $a['background-color'] ?? '#2271b1' );
				$rad = (string) ( $a['border-radius'] ?? '10px' );
				$bd  = ! empty( $a['border'] ) ? ';border:' . $a['border'] : '';
				$css = 'display:inline-block;padding:' . ( $a['inner-padding'] ?? '16px 40px' ) . ';font-family:' . ( $a['font-family'] ?? self::SANS ) . ';font-size:' . ( $a['font-size'] ?? '16px' ) . ';font-weight:' . ( $a['font-weight'] ?? '700' ) . ';line-height:' . ( $a['line-height'] ?? '1.3' ) . ';color:' . ( $a['color'] ?? '#ffffff' ) . ';text-decoration:none;border-radius:' . $rad . $bd;
				return '<tr><td align="' . self::e( $a['align'] ?? 'center' ) . '" style="padding:' . self::e( self::box( $a ) ) . '"><table role="presentation" cellpadding="0" cellspacing="0" border="0" style="display:inline-table;border-collapse:separate"><tr><td bgcolor="' . self::e( $bg ) . '" style="background:' . self::e( $bg ) . ';border-radius:' . self::e( $rad ) . '"><a class="hvk-btn" href="' . self::url( (string) ( $a['href'] ?? '#' ) ) . '" style="' . self::e( $css ) . '">' . self::e( $d['content'] ?? '' ) . '</a></td></tr></table></td></tr>';
			case 'image':
				if ( empty( $a['src'] ) ) {
					return '';
				}
				$w = (int) ( $d['width'] ?? 120 );
				return '<tr><td align="' . self::e( $a['align'] ?? 'center' ) . '" style="padding:' . self::e( self::box( $a ) ) . '"><img src="' . self::url( (string) $a['src'] ) . '" alt="' . self::e( $a['alt'] ?? '' ) . '" width="' . $w . '" style="display:inline-block;width:' . $w . 'px;max-width:100%;height:auto;border:0;border-radius:8px"></td></tr>';
			case 'spacer':
				$h = (int) ( $a['height'] ?? 10 );
				return '<tr><td style="height:' . $h . 'px;line-height:' . $h . 'px;font-size:1px">&nbsp;</td></tr>';
		}
		return '';
	}

	private static function columns_html( array $sec ): string {
		$cols = (array) ( $sec['children'] ?? array() );
		if ( 1 === count( $cols ) ) {
			$blocks = '';
			foreach ( (array) ( $cols[0]['children'] ?? array() ) as $b ) {
				$blocks .= self::block_html( (array) $b );
			}
			return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $blocks . '</table>';
		}
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>';
		foreach ( $cols as $c ) {
			$ca     = (array) ( $c['attributes'] ?? array() );
			$blocks = '';
			foreach ( (array) ( $c['children'] ?? array() ) as $b ) {
				$blocks .= self::block_html( (array) $b );
			}
			$out .= '<td width="' . self::e( $ca['width'] ?? '50%' ) . '" valign="' . self::e( $ca['vertical-align'] ?? 'top' ) . '" style="padding:' . self::e( self::box( $ca ) ) . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $blocks . '</table></td>';
		}
		return $out . '</tr></table>';
	}

	private static function section_css( array $a ): string {
		$css = 'background:' . ( $a['background-color'] ?? '#ffffff' ) . ';padding:' . self::box( $a );
		if ( ! empty( $a['border'] ) ) {
			$css .= ';border:' . $a['border'];
		}
		if ( ! empty( $a['border-radius'] ) ) {
			$css .= ';border-radius:' . $a['border-radius'];
		}
		return $css;
	}

	/** The rows for a list of top-level nodes (section or wrapper). */
	public static function rows_html( array $nodes ): string {
		$rows = '';
		foreach ( $nodes as $node ) {
			$a   = isset( $node['attributes'] ) && is_array( $node['attributes'] ) ? $node['attributes'] : array();
			$cls = ! empty( $a['css-class'] ) ? ' ' . self::e( $a['css-class'] ) : '';
			if ( 'wrapper' === ( $node['type'] ?? '' ) ) {
				$inner = '';
				foreach ( (array) ( $node['children'] ?? array() ) as $sec ) {
					$sa     = (array) ( $sec['attributes'] ?? array() );
					$plain  = empty( $sa['border'] ) && empty( $sa['border-radius'] ) && '#ffffff' === ( $sa['background-color'] ?? '' );
					$inner .= '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate' . ( $plain ? '' : ';' . self::e( self::section_css( array( 'padding-top' => '0px', 'padding-right' => '0px', 'padding-bottom' => '0px', 'padding-left' => '0px' ) + $sa ) ) ) . '"><tr><td style="padding:' . ( $plain ? '0' : self::e( self::box( $sa ) ) ) . '">' . self::columns_html( (array) $sec ) . '</td></tr></table></td></tr>';
				}
				$rows .= '<tr><td class="hvk-pad' . $cls . '" style="background:' . self::e( $a['background-color'] ?? '#ffffff' ) . ';padding:' . self::e( self::box( $a ) ) . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $inner . '</table></td></tr>';
			} else {
				$rows .= '<tr><td class="hvk-pad' . $cls . '" style="' . self::e( self::section_css( $a ) ) . '">' . self::columns_html( (array) $node ) . '</td></tr>';
			}
		}
		return $rows;
	}

	public static function css(): string {
		return '@media only screen and (max-width:620px){.hvk-pad{padding-left:22px!important;padding-right:22px!important}.hvk-h{font-size:25px!important}.hvk-btn{display:block!important;text-align:center!important}}';
	}

	/** The page around rows: preheader, background, the 600px container. */
	public static function document( string $rows, string $title, string $preheader, string $bg, int $w = 600, bool $open = false ): string {
		$pre = '' !== $preheader ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;font-size:1px;line-height:1px">' . self::e( $preheader ) . str_repeat( '&nbsp;&zwnj;', 24 ) . '</div>' : '';
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="x-apple-disable-message-reformatting"><meta name="color-scheme" content="light"><title>' . self::e( $title ) . '</title><style>' . self::css() . '</style></head>'
			. '<body style="margin:0;padding:0;background:' . self::e( $bg ) . ';-webkit-text-size-adjust:100%">' . $pre
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . self::e( $bg ) . '"><tr><td align="center" style="padding:28px 12px ' . ( $open ? '0' : '36px' ) . '">'
			. '<table role="presentation" width="' . $w . '" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:' . $w . 'px;border-collapse:separate">' . $rows . '</table>'
			. '</td></tr></table></body></html>';
	}

	/** The full compiled email for a tree built by tree(). */
	public static function html( array $page, string $title, string $preheader = '', bool $open = false ): string {
		$pa = isset( $page['attributes'] ) && is_array( $page['attributes'] ) ? $page['attributes'] : array();
		return self::document( self::rows_html( (array) ( $page['children'] ?? array() ) ), $title, $preheader, (string) ( $pa['background-color'] ?? '#eef1f5' ), (int) ( $pa['width'] ?? 600 ), $open );
	}

	/**
	 * The content part of a spec as an HTML fragment (no header, no footer). The shell puts it between its own
	 * header and footer. It carries a marker so nothing wraps it twice, and so a design can find the record.
	 */
	public static function fragment( array $s, array $brand ): string {
		$s   = self::signed( $s, $brand );
		$p   = self::palette( (string) ( $brand['color'] ?? '' ) );
		$pre = isset( $s['preheader'] ) ? (string) $s['preheader'] : ( ! empty( $s['paras'][0] ) ? (string) $s['paras'][0] : '' );
		return '<!--hvk:eyebrow:' . self::safe_comment( (string) ( $s['eyebrow'] ?? '' ) ) . '--><!--hvk:pre:' . self::safe_comment( $pre ) . '-->'
			. '<table role="presentation" ' . self::MARK . ' width="100%" cellpadding="0" cellspacing="0" border="0">' . self::rows_html( self::sections( $s, $p ) ) . '</table>';
	}

	/** A short sign-off from the team, on emails that have body text. */
	private static function signed( array $s, array $brand ): array {
		if ( ! isset( $s['sign'] ) && ! empty( $s['paras'] ) && '' !== trim( (string) ( $brand['name'] ?? '' ) ) ) {
			$s['sign'] = sprintf( __( 'Warm regards, the %s team', 'hvacb' ), (string) $brand['name'] );
		}
		return $s;
	}

	private static function safe_comment( string $t ): string {
		return trim( str_replace( array( '--', '>', '<', "\n", "\r" ), ' ', $t ) );
	}

	/** A comment the kit left in a fragment: 'eyebrow' or 'pre'. */
	public static function note( string $fragment, string $name ): string {
		return preg_match( '/<!--hvk:' . preg_quote( $name, '/' ) . ':(.*?)-->/s', $fragment, $m ) ? trim( $m[1] ) : '';
	}

	/** A fragment from an older builder that only has HTML: headline from the subject, body set in the same type. */
	public static function legacy_fragment( string $headline, string $html, array $brand ): string {
		$p = self::palette( (string) ( $brand['color'] ?? '' ) );
		$tree = array( self::wrapper( array( self::section( array( self::column( array(
			self::heading( $headline, array( 'color' => $p['ink'], 'bottom' => 18 ) ),
			self::text( $html, array( 'color' => $p['body'], 'size' => 16 ) ),
		) ) ), '#ffffff', array( 0, 0, 0, 0 ) ) ), '#ffffff', array( 34, 36, 30, 36 ) ) );
		return '<table role="presentation" ' . self::MARK . ' width="100%" cellpadding="0" cellspacing="0" border="0">' . self::rows_html( $tree ) . '</table>';
	}

	/**
	 * Fragment rows placed in their own centred 600px container with the card's white background and a footer, for
	 * attaching beneath a design that was built without one (the design is the top, this is the record and the footer).
	 */
	public static function standalone( string $inner, array $brand, bool $with_footer = true ): string {
		$p      = self::palette( (string) ( $brand['color'] ?? '' ) );
		$footer = $with_footer ? self::rows_html( array( self::footer_section( $brand, $p ) ) ) : '';
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $p['page'] . '"><tr><td align="center" style="padding:0 12px 36px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;border-collapse:separate"><tr><td style="background:#ffffff;padding:0">' . $inner . '</td></tr>' . $footer . '</table></td></tr></table>';
	}

	/**
	 * A plain-text version of a finished email, for mail apps that cannot show HTML and for spam filters that like
	 * to see one. Links keep their address. Pure.
	 */
	public static function plain( string $html ): string {
		$t = preg_replace( '#<(head|style|script)\b.*?</\1>#is', '', $html );
		$t = preg_replace( '#<div style="display:none.*?</div>#is', '', (string) $t );
		$t = preg_replace( '#<!--.*?-->#s', '', (string) $t );
		$t = preg_replace_callback( '#<a\b[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', static function ( $m ) {
			$label = trim( html_entity_decode( strip_tags( $m[2] ), ENT_QUOTES, 'UTF-8' ) );
			$href  = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
			if ( '' === $label || 0 === strpos( $href, 'tel:' ) || $label === $href ) {
				return '' === $label ? $href : $label;
			}
			return $label . ' (' . $href . ')';
		}, (string) $t );
		$t = preg_replace( '#</(tr|h[1-6]|div|p|table)>#i', "\n", (string) $t );
		$t = preg_replace( '#</td>#i', '  ', (string) $t );
		$t = preg_replace( '#<br\s*/?>#i', "\n", (string) $t );
		$t = html_entity_decode( strip_tags( (string) $t ), ENT_QUOTES, 'UTF-8' );
		$t = str_replace( "\xC2\xA0", ' ', $t );
		$t = preg_replace( '/[ \t]+\n/', "\n", $t );
		$t = preg_replace( '/[ \t]{2,}/', '  ', (string) $t );
		$t = preg_replace( "/\n{3,}/", "\n\n", (string) $t );
		return trim( (string) $t ) . "\n";
	}

	/** A full email from a spec: header, content, footer. */
	public static function email( array $s, array $brand, string $subject, string $eyebrow = '' ): string {
		$page = self::tree( $s, $brand, array( 'eyebrow' => $eyebrow ) );
		return self::html( $page, $subject, (string) ( $s['preheader'] ?? '' ) );
	}
}
