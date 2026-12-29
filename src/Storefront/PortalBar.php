<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * The phone tab bar (Home, About us, Rate Us, Rewards, More) on the Client Portal sign-in screens.
 *
 * The Client Portal is a separate screen that does not carry the storefront frame, so a visitor who opens it from the
 * home-screen app had no way back. This adds the same bar, for signed-out visitors only: a signed-in customer's account
 * area is never touched, and neither is any storefront page. It is plain HTML added to the finished page, so it needs
 * nothing from the portal itself, and it only appears on phones.
 */
final class PortalBar {
	/** @var string Markup prepared before output buffering starts. */
	private static $html = '';

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'start' ), 1 );
	}

	/** Is this a plain page request for the Client Portal from a signed-out visitor? */
	private static function wanted(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( 'GET' !== $method || false === stripos( $accept, 'text/html' ) || false === stripos( $path, 'bit-crm/portal' ) || false !== stripos( $path, 'wp-json' ) ) {
			return false;
		}
		return ! is_user_logged_in();
	}

	public static function start(): void {
		if ( ! self::wanted() ) {
			return;
		}
		try {
			self::$html = self::markup();
		} catch ( \Throwable $e ) {
			self::$html = '';
		}
		if ( '' !== self::$html ) {
			ob_start( array( __CLASS__, 'inject' ) );
		}
	}

	private static function css(): string {
		return <<<'CSS'
.hvacb-pb,.hvacb-pb-panel{display:none}
@media (max-width:900px){
body.hvacb-pb-on{padding-bottom:calc(72px + env(safe-area-inset-bottom))}
.hvacb-pb:not([hidden]){display:flex;position:fixed;left:0;right:0;bottom:0;z-index:99999;background:#fff;border-top:1px solid #e3e6ee;box-shadow:0 -4px 14px rgba(16,24,40,.08);padding:6px 4px calc(6px + env(safe-area-inset-bottom))}
.hvacb-pb a,.hvacb-pb button{flex:1 1 0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:3px;min-height:52px;padding:0 2px;font:600 12px/1.2 system-ui,-apple-system,sans-serif;color:#1f2a44;background:none;border:0;text-decoration:none;cursor:pointer}
.hvacb-pb svg{width:22px;height:22px}
.hvacb-pb-panel:not([hidden]){display:block;position:fixed;left:0;right:0;bottom:calc(64px + env(safe-area-inset-bottom));z-index:99998;background:#fff;border-top:1px solid #e3e6ee;box-shadow:0 -8px 24px rgba(16,24,40,.12);padding:6px 0}
.hvacb-pb-panel a{display:block;padding:14px 22px;font:600 16px/1.3 system-ui,-apple-system,sans-serif;color:#1f2a44;text-decoration:none}
}
CSS;
	}

	private static function js(): string {
		return <<<'JS'
(function(){var b=document.querySelector(".hvacb-pb"),p=document.querySelector(".hvacb-pb-panel");if(!b)return;
var re=/forgot password|create account|welcome back|reset password|verify your email|sign in to your/i;
function sync(){var t="";try{t=document.body.innerText||"";}catch(e){}var on=!!document.querySelector("input[type=password]")||re.test(t.slice(0,4000));b.hidden=!on;document.body.classList.toggle("hvacb-pb-on",on);if(!on&&p){p.hidden=true;}}
sync();setInterval(sync,800);
var m=b.querySelector("[data-hvacb-pb-more]");if(m&&p){m.addEventListener("click",function(){p.hidden=!p.hidden;m.setAttribute("aria-expanded",p.hidden?"false":"true");});}})();
JS;
	}

	private static function markup(): string {
		$tabs = '';
		$more = '';
		foreach ( Shell::more_links() as $l ) {
			if ( ! empty( $l['url'] ) ) {
				$more .= '<a href="' . esc_url( $l['url'] ) . '">' . esc_html( $l['label'] ) . '</a>';
			}
		}
		foreach ( Shell::menu() as $i ) {
			$inner = '<span>' . Icons::svg( $i['key'] ) . '</span><span>' . esc_html( $i['label'] ) . '</span>';
			if ( ! empty( $i['url'] ) ) {
				$tabs .= '<a href="' . esc_url( $i['url'] ) . '">' . $inner . '</a>';
			} elseif ( 'more' === ( $i['action'] ?? '' ) && '' !== $more ) {
				$tabs .= '<button type="button" data-hvacb-pb-more aria-expanded="false">' . $inner . '</button>';
			}
		}
		if ( '' === $tabs ) {
			return '';
		}
		return '<style id="hvacb-pb-css">' . self::css() . '</style>'
			. '<nav class="hvacb-pb" hidden aria-label="' . esc_attr__( 'Main menu', 'hvacb' ) . '">' . $tabs . '</nav>'
			. '<div class="hvacb-pb-panel" hidden>' . $more . '</div>'
			. '<script>' . self::js() . '</script>';
	}

	/** Output callback: add the bar before the last </body>. Never throws, never calls WordPress. */
	public static function inject( $html ) {
		if ( ! is_string( $html ) || '' === self::$html || false !== strpos( $html, 'class="hvacb-pb"' ) ) {
			return $html;
		}
		$pos = strripos( $html, '</body>' );
		return false === $pos ? $html : substr( $html, 0, $pos ) . self::$html . substr( $html, $pos );
	}
}
