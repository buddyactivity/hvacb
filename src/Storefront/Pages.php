<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Bodies of the secondary storefront pages (About us, Rewards, Contact). They are real WordPress pages
 * carrying [hvacb_storefront view="..."] and use the same shell, colours and booking sheet as Home.
 */
final class Pages {
	const VIEWS = array( 'home', 'about', 'rewards', 'plans', 'contact' );

	private static $view = 'home';

	public static function boot(): void {
		add_filter( 'hvacb_storefront_body', array( __CLASS__, 'body' ), 10, 2 );
		add_filter( 'hvacb_storefront_current', array( __CLASS__, 'current' ) );
	}

	public static function view( $atts ): string {
		$v = is_array( $atts ) && isset( $atts['view'] ) ? sanitize_key( $atts['view'] ) : 'home';
		return in_array( $v, self::VIEWS, true ) ? $v : 'home';
	}

	public static function current( $c ): string {
		return self::$view;
	}

	/** Contact page link, or the home page when none has been set up. */
	public static function contact_url(): string {
		$u = Settings::page_url( 'contact' );
		return $u ? $u : home_url( '/' );
	}

	public static function body( $html, $atts ) {
		$view       = self::view( $atts );
		self::$view = $view;
		if ( 'home' === $view ) {
			return $html; // Home::body handles it
		}
		$d = Data::get();
		switch ( $view ) {
			case 'about':
				$inner = self::about( $d );
				break;
			case 'rewards':
				$inner = self::rewards( $d );
				break;
			case 'plans':
				$inner = self::plans();
				break;
			default:
				$inner = self::contact( $d );
		}
		return '<div class="hvx-home hvx-page">' . $inner . '</div><div class="hvx-scrim" id="hvx-scrim" hidden></div>';
	}

	private static function e( $s ) {
		return esc_html( $s );
	}

	private static function title( $kicker, $title, $sub = '' ): string {
		return '<header class="hvx-pagehead"><div class="hvx-kicker"><i></i>' . self::e( $kicker ) . '</div><h1 class="hvx-h1">' . self::e( $title ) . '</h1>' . ( $sub ? '<p class="hvx-sub">' . self::e( $sub ) . '</p>' : '' ) . '</header>';
	}

	// ---- About us --------------------------------------------------------------------------------

	/** Who we are (the owner's own words and contact details) and the clients we have worked with (logos). */
	private static function about( array $d ): string {
		$b     = $d['brand'];
		$logos = array();
		foreach ( (array) Settings::get( 'client_logos', array() ) as $row ) {
			$url = wp_get_attachment_image_url( (int) $row['id'], 'medium' );
			if ( $url ) {
				$logos[] = array( 'url' => $url, 'name' => (string) $row['name'] );
			}
		}
		ob_start();
		echo self::title( strtoupper( __( 'About us', 'hvacb' ) ), $b['name'], '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="hvx-about">
			<section class="hvx-panel">
				<?php if ( $b['about'] ) : ?><p class="hvx-about-text"><?php echo self::e( $b['about'] ); ?></p><?php endif; ?>
				<ul class="hvx-contact-list">
					<?php if ( $b['address'] ) : ?><li><?php echo Icons::svg( 'pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span><?php echo self::e( $b['address'] ); ?></span></li><?php endif; ?>
					<?php if ( $b['phone'] ) : ?><li><?php echo Icons::svg( 'phone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><a href="tel:<?php echo esc_attr( preg_replace( '/[^0-9+]/', '', $b['phone'] ) ); ?>"><?php echo self::e( $b['phone'] ); ?></a></li><?php endif; ?>
					<?php if ( $b['email'] ) : ?><li><?php echo Icons::svg( 'mail' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><a href="mailto:<?php echo esc_attr( $b['email'] ); ?>"><?php echo self::e( $b['email'] ); ?></a></li><?php endif; ?>
				</ul>
				<div class="hvx-actions">
					<a class="hvx-btn hvx-btn--accent" href="<?php echo esc_url( Shell::home_url() ); ?>"><?php esc_html_e( 'Book now', 'hvacb' ); ?></a>
					<a class="hvx-btn hvx-btn--ghost" href="<?php echo esc_url( self::contact_url() ); ?>"><?php esc_html_e( 'Contact us', 'hvacb' ); ?></a>
					<?php if ( $b['review_url'] ) : ?><a class="hvx-btn hvx-btn--ghost" href="<?php echo esc_url( $b['review_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Review us on Google', 'hvacb' ); ?></a><?php endif; ?>
				</div>
			</section>
			<?php if ( $logos ) : ?>
			<section class="hvx-panel">
				<div class="hvx-kicker"><i></i><?php echo self::e( strtoupper( __( 'Trusted by', 'hvacb' ) ) ); ?></div>
				<h2 class="hvx-h2"><?php esc_html_e( 'Clients we have worked with', 'hvacb' ); ?></h2>
				<div class="hvx-logo-grid">
				<?php foreach ( $logos as $l ) : ?>
					<div class="hvx-logo-tile"><img src="<?php echo esc_url( $l['url'] ); ?>" alt="<?php echo esc_attr( $l['name'] ); ?>" loading="lazy"></div>
				<?php endforeach; ?>
				</div>
			</section>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ---- Rewards ---------------------------------------------------------------------------------

	private static function rewards( array $d ): string {
		$r = $d['rewards'];
		if ( empty( $r['enabled'] ) ) {
			return self::title( strtoupper( __( 'Rewards', 'hvacb' ) ), __( 'Rewards are not available right now', 'hvacb' ) );
		}
		$pts = $r['rules']['point_plural'] ?? __( 'points', 'hvacb' );
		$program = \HVACB\Growth\RewardsService::configuration();
		$points_on = 'fixed' === $program['earning_mode'] || (float) $program['earning_percentage'] > 0;
		$spend_on = ! empty( $program['balance_redeem_enabled'] );
		$subline = $points_on
			? __( 'Earn points on qualifying completed and paid bookings, plus any rewards your business offers.', 'hvacb' )
			: __( 'Unlock rewards through qualifying repeat visits and special thank-you campaigns.', 'hvacb' );
		ob_start();
		echo self::title( strtoupper( __( 'Rewards', 'hvacb' ) ), __( 'How rewards work', 'hvacb' ), $subline ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<section class="hvx-reward" data-hvx-reward>
			<div class="hvx-reward-glow"></div>
			<div class="hvx-reward-guest" data-hvx-guest-reward>
				<div class="hvx-reward-tag"><span class="hvx-gift"><?php echo Icons::svg( 'rewards' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php esc_html_e( 'YOUR REWARDS', 'hvacb' ); ?></div>
				<?php if ( is_user_logged_in() ) : ?>
				<h2 class="hvx-reward-title"><?php esc_html_e( 'Your rewards show here', 'hvacb' ); ?></h2>
				<?php else : ?>
				<h2 class="hvx-reward-title"><?php esc_html_e( 'Sign in to see your rewards', 'hvacb' ); ?></h2>
				<a class="hvx-btn hvx-btn--accent hvx-reward-cta" href="<?php echo esc_url( Shell::signin_url() ); ?>"><?php esc_html_e( 'Sign in', 'hvacb' ); ?></a>
				<?php endif; ?>
			</div>
			<div class="hvx-reward-member" data-hvx-member-reward hidden></div>
		</section>
		<div class="hvx-myrewards" data-hvx-myrewards hidden></div>
		<div class="hvx-myrewards" data-hvx-myreferral hidden></div>
		<?php $ladder = Rewards::visit_ladder(); ?>
		<?php if ( $ladder ) : ?>
			<section class="hvx-panel">
				<h2 class="hvx-h2"><?php esc_html_e( 'Visit more. Win more.', 'hvacb' ); ?></h2>
				<p class="hvx-sec-sub"><?php esc_html_e( 'Each reward is added after that visit is completed and paid.', 'hvacb' ); ?></p>
				<ul class="hvx-reward-list">
				<?php foreach ( $ladder as $step ) : ?>
					<li><span><?php echo self::e( $step['title'] ); ?></span><b><?php echo self::e( $step['gain'] ); ?></b></li>
				<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>
		<div class="hvx-rule-grid">
			<?php foreach ( Rewards::rule_cards( $r ) as $s ) : ?>
				<article class="hvx-rule"><div class="hvx-kicker"><i></i><?php echo self::e( $s['kicker'] ); ?></div><h3><?php echo self::e( $s['title'] ); ?></h3><p><?php echo self::e( $s['text'] ); ?></p></article>
			<?php endforeach; ?>
		</div>
		<?php if ( ! empty( $r['rules']['rewards'] ) ) : ?>
			<section class="hvx-panel">
				<div class="hvx-panel-head"><h2 class="hvx-h2"><?php esc_html_e( 'Rewards you can claim', 'hvacb' ); ?></h2><?php if ( ! empty( $r['point_value'] ) ) : ?><span class="hvx-pointvalue"><?php echo self::e( $r['point_value'] ); ?></span><?php endif; ?></div>
				<ul class="hvx-reward-list">
				<?php foreach ( $r['rules']['rewards'] as $rw ) : ?>
					<li><span><?php echo self::e( $rw['label'] ); ?></span><b><?php echo $spend_on ? self::e( (int) $rw['cost'] . ' ' . strtolower( $pts ) ) : self::e( __( 'Earn with loyalty rewards', 'hvacb' ) ); ?></b></li>
				<?php endforeach; ?>
				</ul>
			</section>
		<?php endif;
		return (string) ob_get_clean();
	}

	// ---- My plans --------------------------------------------------------------------------------

	/** The page is the same for everyone (so it can be cached); a signed-in customer's plans are filled in after it loads. */
	private static function plans(): string {
		$word = \HVACB\Core\TerminologyRegistry::plural( 'plan' );
		if ( ! \HVACB\Plans\PlanService::enabled() ) {
			return self::title( strtoupper( $word ), sprintf( /* translators: %s: plural plan word */ __( '%s are not available right now', 'hvacb' ), $word ) );
		}
		ob_start();
		echo self::title( strtoupper( $word ), sprintf( /* translators: %s: plural plan word */ __( 'My %s', 'hvacb' ), strtolower( $word ) ), __( 'What you have left, when it ends and what you have used.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<?php if ( ! is_user_logged_in() ) : ?>
		<section class="hvx-panel" data-hvx-myplans-guest>
			<h2 class="hvx-h2"><?php esc_html_e( 'Sign in to see yours', 'hvacb' ); ?></h2>
			<a class="hvx-btn hvx-btn--accent" href="<?php echo esc_url( Shell::signin_url() ); ?>"><?php esc_html_e( 'Sign in', 'hvacb' ); ?></a>
		</section>
		<?php endif; ?>
		<div class="hvx-myplans" data-hvx-myplans hidden></div>
		<?php
		return (string) ob_get_clean();
	}

	// ---- Contact ---------------------------------------------------------------------------------

	private static function contact( array $d ): string {
		$b     = $d['brand'];
		$maps  = Brand::directions();
		$h     = $d['hours'];
		$phone = preg_replace( '/[^0-9+]/', '', $b['phone'] );
		ob_start();
		echo self::title( strtoupper( __( 'Contact', 'hvacb' ) ), __( 'Get in touch', 'hvacb' ), sprintf( /* translators: %s: business name */ __( 'We would love to hear from you at %s.', 'hvacb' ), $b['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="hvx-contact-grid">
			<section class="hvx-panel">
				<?php if ( ! empty( $h['known'] ) ) : ?><p class="hvx-open<?php echo $h['open'] ? ' is-open' : ''; ?>"><i></i><?php echo self::e( $h['text'] ); ?></p><?php endif; ?>
				<ul class="hvx-contact-list">
					<?php if ( $b['phone'] ) : ?><li><?php echo Icons::svg( 'phone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><a href="tel:<?php echo esc_attr( $phone ); ?>"><?php echo self::e( $b['phone'] ); ?></a></li><?php endif; ?>
					<?php if ( $b['email'] ) : ?><li><?php echo Icons::svg( 'mail' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><a href="mailto:<?php echo esc_attr( $b['email'] ); ?>"><?php echo self::e( $b['email'] ); ?></a></li><?php endif; ?>
					<?php if ( $b['address'] ) : ?><li><?php echo Icons::svg( 'pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span><?php echo self::e( $b['address'] ); ?></span></li><?php endif; ?>
				</ul>
				<div class="hvx-actions">
					<?php if ( $b['phone'] ) : ?><a class="hvx-btn hvx-btn--accent" href="tel:<?php echo esc_attr( $phone ); ?>"><?php esc_html_e( 'Call', 'hvacb' ); ?></a><?php endif; ?>
					<?php if ( $b['whatsapp'] ) : ?><a class="hvx-btn hvx-btn--ghost" href="<?php echo esc_url( 'https://wa.me/' . $b['whatsapp'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'WhatsApp', 'hvacb' ); ?></a><?php endif; ?>
					<?php if ( $maps ) : ?><a class="hvx-btn hvx-btn--ghost" href="<?php echo esc_url( $maps ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Directions', 'hvacb' ); ?></a><?php endif; ?>
				</div>
			</section>
			<?php if ( ! empty( $h['week'] ) ) : ?>
			<section class="hvx-panel"><h2 class="hvx-h2"><?php esc_html_e( 'Opening hours', 'hvacb' ); ?></h2>
				<ul class="hvx-hours">
				<?php foreach ( $h['week'] as $w ) : ?>
					<li class="<?php echo $w['closed'] ? 'is-closed' : ''; ?>"><span><?php echo self::e( $w['label'] ); ?></span><b><?php echo self::e( $w['text'] ); ?></b></li>
				<?php endforeach; ?>
				</ul>
			</section>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
