<?php
/**
 * The storefront frame: desktop sidebar, page body, phone tab bar, More and Refer panels, and the cart bar with the booking sheet.
 *
 * @var array  $brand @var array $menu @var array $more @var array $side @var string $body @var string $cart
 */
defined( 'ABSPATH' ) || exit;
use HVACB\Storefront\Icons;
use HVACB\Storefront\Rewards;

$current = (string) apply_filters( 'hvacb_storefront_current', 'home' );
$tag_of  = static function ( array $i ) { return ! empty( $i['url'] ) ? 'a' : 'button'; };
$attrs   = static function ( array $i, string $tag ) {
	return ( 'a' === $tag ? ' href="' . esc_url( $i['url'] ) . '"' : ' type="button"' ) . ( ! empty( $i['action'] ) ? ' data-hvx-action="' . esc_attr( $i['action'] ) . '"' : '' );
};
?>
<div class="hvx" id="hvx-root" data-hvx-current="<?php echo esc_attr( $current ); ?>">
	<aside class="hvx-side" aria-label="<?php esc_attr_e( 'Main menu', 'hvacb' ); ?>">
		<a class="hvx-brand" href="<?php echo esc_url( home_url( '/' ) ); ?>">
			<?php if ( $brand['logo'] ) : ?><img class="hvx-logo" src="<?php echo esc_url( $brand['logo'] ); ?>" alt="" width="40" height="40"><?php else : ?><span class="hvx-mark"><?php echo esc_html( $brand['initial'] ); ?></span><?php endif; ?>
			<span class="hvx-brand-name"><?php echo esc_html( $brand['name'] ); ?></span>
		</a>
		<nav class="hvx-nav" aria-label="<?php esc_attr_e( 'Menu', 'hvacb' ); ?>">
			<p class="hvx-nav-group"><?php esc_html_e( 'MENU', 'hvacb' ); ?></p>
			<?php foreach ( $menu as $item ) :
				$is_cur = $item['key'] === $current;
				$ico    = Icons::svg( $item['key'] );
				if ( 'more' === ( $item['action'] ?? '' ) ) : ?>
				<div class="hvx-nav-more" data-hvx-nav-more>
					<button type="button" class="hvx-nav-item" data-hvx-action="toggle-subnav" aria-expanded="false">
						<span class="hvx-nav-ico"><?php echo $ico; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
						<span><?php echo esc_html( $item['label'] ); ?></span>
						<span class="hvx-nav-chev"><?php echo Icons::svg( 'right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					</button>
					<div class="hvx-nav-subs">
					<?php foreach ( $more as $l ) : if ( 'logout' === $l['key'] ) { continue; } /* the sidebar has its own Log out button */ $tag = $tag_of( $l ); ?>
						<<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> class="hvx-nav-sub"<?php echo $attrs( $l, $tag ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
							<span><?php echo esc_html( $l['label'] ); ?></span>
						</<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<?php endforeach; ?>
					</div>
				</div>
				<?php continue; endif;
				$tag = $tag_of( $item ); ?>
				<<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> class="hvx-nav-item<?php echo $is_cur ? ' is-current' : ''; ?>"<?php echo $attrs( $item, $tag ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo $is_cur ? ' aria-current="page"' : ''; ?>>
					<span class="hvx-nav-ico"><?php echo $ico; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<span><?php echo esc_html( $item['label'] ); ?></span>
				</<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php endforeach; ?>
		</nav>
		<div class="hvx-side-cards">
			<a class="hvx-scard hvx-scard--pts" data-hvx-side-points href="<?php echo esc_url( $side['rewards'] ? $side['rewards'] : '#' ); ?>" hidden></a>
			<div class="hvx-side-plans" data-hvx-member></div>
			<?php if ( ! empty( $side['guest'] ) ) : $g = $side['guest']; ?>
			<a class="hvx-scard hvx-scard--guest" data-hvx-side-guest href="<?php echo esc_url( $side['rewards'] ? $side['rewards'] : $side['signin'] ); ?>">
				<span class="hvx-scard-k"><?php esc_html_e( 'GET CASHBACK', 'hvacb' ); ?></span>
				<strong class="hvx-scard-h"><?php echo esc_html( $g['head'] ); ?></strong>
				<?php if ( $g['next'] ) : ?><span class="hvx-sbar"><i style="width:<?php echo (int) $g['percent']; ?>%"></i></span><span class="hvx-scard-n"><?php echo esc_html( $g['next'] ); ?></span><?php endif; ?>
			</a>
			<?php endif; ?>
		</div>
		<div class="hvx-side-foot">
			<?php if ( ! empty( $side['hours']['known'] ) || $brand['phone'] || $brand['map_url'] ) : ?>
			<div class="hvx-scard hvx-scard--open<?php echo ! empty( $side['hours']['open'] ) ? ' is-open' : ''; ?>">
				<span class="hvx-dot"></span>
				<span class="hvx-open-txt">
					<b><?php echo esc_html( ! empty( $side['hours']['known'] ) ? ( $side['hours']['open'] ? __( 'Open now', 'hvacb' ) : __( 'Closed', 'hvacb' ) ) : $brand['name'] ); ?></b>
					<?php if ( $brand['area'] ) : ?><small><?php echo esc_html( $brand['area'] ); ?></small><?php elseif ( ! empty( $side['hours']['known'] ) ) : ?><small><?php echo esc_html( preg_replace( '/^(Open now|Closed)\s*·\s*/u', '', $side['hours']['text'] ) ); ?></small><?php endif; ?>
				</span>
				<?php if ( $brand['phone'] ) : ?><a class="hvx-sico" href="tel:<?php echo esc_attr( preg_replace( '/[^0-9+]/', '', $brand['phone'] ) ); ?>" aria-label="<?php esc_attr_e( 'Call', 'hvacb' ); ?>"><?php echo Icons::svg( 'phone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a><?php endif; ?>
				<?php if ( $brand['map_url'] ) : ?><a class="hvx-sico" href="<?php echo esc_url( $brand['map_url'] ); ?>" target="_blank" rel="noopener" aria-label="<?php esc_attr_e( 'Location', 'hvacb' ); ?>"><?php echo Icons::svg( 'pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a><?php endif; ?>
			</div>
			<?php endif; ?>
			<?php if ( ! is_user_logged_in() ) : ?>
			<div class="hvx-scard hvx-scard--welcome" data-hvx-side-signin>
				<strong><?php esc_html_e( 'Welcome', 'hvacb' ); ?></strong>
				<small><?php
					$bw = strtolower( \HVACB\Core\TerminologyRegistry::plural( 'booking' ) );
					echo esc_html( ! empty( $side['guest'] )
						? sprintf( /* translators: 1: points word, 2: bookings word */ __( 'Sign in to earn %1$s and track your %2$s.', 'hvacb' ), Rewards::pointword(), $bw )
						: sprintf( /* translators: %s: bookings word */ __( 'Sign in to see your %s and plans.', 'hvacb' ), $bw ) );
				?></small>
				<span class="hvx-welcome-act">
					<a class="hvx-sbtn hvx-sbtn--accent" href="<?php echo esc_url( $side['signin'] ); ?>"><?php esc_html_e( 'Sign in', 'hvacb' ); ?></a>
				</span>
			</div>
			<?php endif; ?>
			<div class="hvx-scard hvx-scard--user" data-hvx-side-user hidden></div>
			<?php if ( is_user_logged_in() ) : ?>
			<a class="hvx-sbtn hvx-logout" href="<?php echo esc_url( wp_logout_url( \HVACB\Storefront\Shell::home_url() ) ); ?>"><?php esc_html_e( 'Log out', 'hvacb' ); ?></a>
			<?php endif; ?>
		</div>
	</aside>

	<main class="hvx-main" id="hvx-main">
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sections escape at source. ?>
	</main>

	<nav class="hvx-tabbar" aria-label="<?php esc_attr_e( 'Main menu', 'hvacb' ); ?>">
		<?php foreach ( $menu as $item ) :
			$is_cur = $item['key'] === $current;
			$tag    = $tag_of( $item ); ?>
			<<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> class="hvx-tab<?php echo $is_cur ? ' is-current' : ''; ?>"<?php echo $attrs( $item, $tag ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo $is_cur ? ' aria-current="page"' : ''; ?>>
				<span class="hvx-tab-ico"><?php echo Icons::svg( $item['key'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<span><?php echo esc_html( $item['label'] ); ?></span>
			</<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php endforeach; ?>
	</nav>

	<div class="hvx-more" id="hvx-more" hidden>
		<div class="hvx-more-scrim" data-hvx-action="close-more"></div>
		<div class="hvx-more-panel" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'More', 'hvacb' ); ?>">
			<?php foreach ( $more as $l ) : $tag = $tag_of( $l ); ?>
				<<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> class="hvx-more-item"<?php echo $attrs( $l, $tag ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php echo esc_html( $l['label'] ); ?></<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php endforeach; ?>
			<div class="hvx-more-item" data-hvacb-customer-inbox style="display:block;padding:12px 16px"><strong><?php esc_html_e( 'Your updates', 'hvacb' ); ?></strong><p data-hvacb-inbox-status aria-live="polite"><?php echo esc_html( is_user_logged_in() ? __( 'Your private updates show here.', 'hvacb' ) : __( 'Sign in to view your private updates.', 'hvacb' ) ); ?></p><div data-hvacb-inbox-items></div></div>
			<div class="hvx-more-item" style="display:block;padding:12px 16px">
				<strong><?php esc_html_e( 'My notification preferences', 'hvacb' ); ?></strong>
				<div data-hvacb-notification-preferences></div>
			</div>
			<div class="hvx-more-item" data-hvacb-push-card style="display:block;padding:12px 16px">
				<strong><?php esc_html_e( 'Home-screen app', 'hvacb' ); ?></strong>
				<p data-push-status aria-live="polite"><?php esc_html_e( 'Keep your bookings and rewards accessible on your phone.', 'hvacb' ); ?></p>
				<p><button type="button" class="hvx-sbtn" data-push-install><?php esc_html_e( 'Add to Home Screen', 'hvacb' ); ?></button>
				<button type="button" class="hvx-sbtn" data-push-enable><?php esc_html_e( 'Enable notifications', 'hvacb' ); ?></button>
				<button type="button" class="hvx-sbtn" data-push-disable><?php esc_html_e( 'Disable on this device', 'hvacb' ); ?></button></p>
			</div>
		</div>
	</div>
	<div class="hvx-refer" id="hvx-refer" hidden>
		<div class="hvx-more-scrim" data-hvx-action="close-refer"></div>
		<div class="hvx-refer-panel" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'Refer us', 'hvacb' ); ?>">
			<button type="button" class="hvx-x" data-hvx-action="close-refer" aria-label="<?php esc_attr_e( 'Close', 'hvacb' ); ?>">&times;</button>
			<div class="hvx-kicker"><i></i><?php esc_html_e( 'REFER US', 'hvacb' ); ?></div>
			<h2 class="hvx-h2"><?php echo esc_html( sprintf( /* translators: %s: business name */ __( 'Tell a friend about %s', 'hvacb' ), $brand['name'] ) ); ?></h2>
			<?php $referral_rewards_enabled = \HVACB\Growth\ReferralAttribution::settings()['referral_enabled'] && \HVACB\Growth\RewardsService::enabled(); ?>
			<?php if ( $referral_rewards_enabled ) : ?>
				<p class="hvx-sec-sub"><?php esc_html_e( 'Earn a thank-you reward when a friend completes and pays for their first eligible booking.', 'hvacb' ); ?></p>
				<div data-hvx-personal-referral aria-live="polite">
					<?php if ( ! is_user_logged_in() ) : ?>
					<p class="hvx-sec-sub"><?php esc_html_e( 'Sign in to see your personal referral link and reward progress.', 'hvacb' ); ?></p>
					<a class="hvx-btn hvx-btn--accent" href="<?php echo esc_url( \HVACB\Storefront\Shell::signin_url() ); ?>"><?php esc_html_e( 'Sign in', 'hvacb' ); ?></a>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<p class="hvx-sec-sub"><?php esc_html_e( 'Share our page with someone who would love it.', 'hvacb' ); ?></p>
			<?php endif; ?>
			<?php
			$share_url = home_url( '/' );
			/* translators: 1: business name, 2: web address */
			$share_msg = sprintf( __( 'Take a look at %1$s: %2$s', 'hvacb' ), $brand['name'], $share_url );
			?>
			<?php if ( ! $referral_rewards_enabled ) : ?>
			<div class="hvx-actions">
				<button type="button" class="hvx-btn hvx-btn--accent" data-hvx-action="share" data-title="<?php echo esc_attr( $brand['name'] ); ?>" data-url="<?php echo esc_url( $share_url ); ?>" data-text="<?php echo esc_attr( $share_msg ); ?>"><?php esc_html_e( 'Share', 'hvacb' ); ?></button>
				<a class="hvx-btn hvx-btn--ghost" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $share_msg ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'WhatsApp', 'hvacb' ); ?></a>
				<button type="button" class="hvx-btn hvx-btn--ghost" data-hvx-action="copy-link" data-url="<?php echo esc_url( $share_url ); ?>"><?php esc_html_e( 'Copy link', 'hvacb' ); ?></button>
			</div>
			<?php endif; ?>
			<p class="hvx-sec-sub" id="hvx-refer-msg" role="status" hidden></p>
		</div>
	</div>
	<?php echo $cart; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by BookingForm::sheet(). ?>
</div>
