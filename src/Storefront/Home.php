<?php
namespace HVACB\Storefront;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The home page body: header, rewards banner, Offers and bundles, Featured products, Combo offers,
 * Service plans and the Services by category. Every section prints nothing when it has nothing to show.
 * All text that is not business data is plain interface wording; business words come from the terminology
 * registry. This class only prints: every figure it shows is prepared by Data and Rewards. Prices are minor units.
 */
final class Home {
    public static function boot() {
        add_filter( 'hvacb_storefront_body', array( __CLASS__, 'body' ), 10, 2 );
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_design' ), 30 );
    }

    /**
     * The section design layer. It loads after the base storefront stylesheet and uses only the --hvx-* palette
     * roles (Storefront > Colours), so every colour stays configurable from the back-end. Figtree and Sora are loaded here.
     */
    public static function enqueue_design() {
        if ( ! wp_style_is( 'hvacb-storefront', 'enqueued' ) ) { return;
        }
        wp_enqueue_style( 'hvacb-storefront-fonts', 'https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700;800&family=Sora:wght@500;600;700;800&display=swap', array(), null );
        $file = HVACB_PATH . 'assets/css/storefront-design.css';
        $ver  = file_exists( $file ) ? (string) filemtime( $file ) : ( defined( 'HVACB_VERSION' ) ? HVACB_VERSION : '1' );
        wp_enqueue_style( 'hvacb-storefront-design', \HVACB\Support\Assets::url( 'assets/css/storefront-design.css' ), array( 'hvacb-storefront' ), $ver );
        $js = HVACB_PATH . 'assets/js/storefront-design.js';
        wp_enqueue_script( 'hvacb-storefront-design', \HVACB\Support\Assets::url( 'assets/js/storefront-design.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : $ver, true );
    }

    private static function e( $s ) { return esc_html( $s ); }

    /** Page body. The cart bar and booking sheet are printed by the shell, so they survive moving between pages. */
    public static function body( $html, $atts ) {
        if ( 'home' !== Pages::view( $atts ) ) { return $html;
        }
        $d = Data::get();
        $inner  = self::header( $d );
        $inner .= self::rewards( $d );
        $inner .= self::offers( $d );
        $inner .= self::featured( $d );
        $inner .= self::custom_sections( $d );
        $inner .= self::combos( $d );
        $inner .= self::plans( $d );
        $inner .= self::subscriptions( $d );
        $inner .= self::services( $d );
        $inner .= '<p class="hvx-empty" id="hvx-noresult" hidden>' . self::e( __( 'Nothing matches your search.', 'hvacb' ) ) . '</p>';
        return '<div class="hvx-home" id="hvx-home">' . $inner . '</div>' . self::scrim();
    }

    private static function scrim() { return '<div class="hvx-scrim" id="hvx-scrim" hidden></div>'; }

    // ---- header -----------------------------------------------------------------------------------

    private static function header( array $d ) {
        $b = $d['brand'];
        ob_start(); ?>
        <header class="hvx-head">
            <div class="hvx-mbar">
                <span class="hvx-mbrand">
                    <?php if ( $b['logo'] ) : ?><img class="hvx-logo" src="<?php echo esc_url( $b['logo'] ); ?>" alt="" width="44" height="44"><?php else : ?><span class="hvx-mark"><?php echo self::e( $b['initial'] ); ?></span><?php endif; ?>
                    <span><strong><?php echo self::e( $b['name'] ); ?></strong></span>
                </span>
                <span class="hvx-mact">
                    <?php if ( $b['map_url'] ) : ?><a class="hvx-ibtn" href="<?php echo esc_url( $b['map_url'] ); ?>" target="_blank" rel="noopener" aria-label="<?php esc_attr_e( 'Location', 'hvacb' ); ?>"><?php echo Icons::svg( 'pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a><?php endif; ?>
                    <?php if ( $b['phone'] ) : ?><a class="hvx-ibtn" href="tel:<?php echo esc_attr( preg_replace( '/[^0-9+]/', '', $b['phone'] ) ); ?>" aria-label="<?php esc_attr_e( 'Call', 'hvacb' ); ?>"><?php echo Icons::svg( 'phone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a><?php endif; ?>
                </span>
            </div>
            <h1 class="hvx-sr"><?php echo self::e( sprintf( /* translators: %s: business name */ __( 'Welcome to %s', 'hvacb' ), $b['name'] ) ); ?></h1>
            <label class="hvx-search">
                <?php echo Icons::svg( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                <input type="search" id="hvx-search" placeholder="<?php echo esc_attr( sprintf( /* translators: %s: the word for services */ __( 'Search %s and offers', 'hvacb' ), strtolower( $d['terms']['services'] ) ) ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search', 'hvacb' ); ?>">
            </label>
            <?php if ( $b['instagram_url'] || $b['review_url'] ) : ?>
            <div class="hvx-follow">
                <?php if ( $b['instagram_url'] ) : ?>
                <a class="hvx-fcard hvx-fcard--ig" href="<?php echo esc_url( $b['instagram_url'] ); ?>" target="_blank" rel="noopener">
                    <span class="hvx-fico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="5.5"/><circle cx="12" cy="12" r="4.2"/><circle cx="17.3" cy="6.7" r="1" fill="currentColor" stroke="none"/></svg></span>
                    <span class="hvx-ftxt"><b><?php esc_html_e( 'Follow on Instagram', 'hvacb' ); ?></b><small><?php esc_html_e( 'Offers and tips, first', 'hvacb' ); ?></small></span>
                    <span class="hvx-fgo" aria-hidden="true">&rarr;</span>
                </a>
                <?php endif; ?>
                <?php if ( $b['review_url'] ) : ?>
                <a class="hvx-fcard hvx-fcard--g" href="<?php echo esc_url( $b['review_url'] ); ?>" target="_blank" rel="noopener">
                    <span class="hvx-fico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.8l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 16.8 6.6 19.7l1-6.1L3.2 9.3l6.1-.9L12 2.8z"/></svg></span>
                    <span class="hvx-ftxt"><b><?php esc_html_e( 'Rate us on Google', 'hvacb' ); ?></b><small><?php esc_html_e( 'Your review helps others', 'hvacb' ); ?></small></span>
                    <span class="hvx-fgo" aria-hidden="true">&rarr;</span>
                </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </header>
        <?php
        return (string) ob_get_clean();
    }

    // ---- section heading ----------------------------------------------------------------------------

    /** Section heading. `$link` (optional) is a label for the "All ..." control that expands the section. */
    private static function heading( $kicker, $title, $sub, $link = '', $extra = '' ) {
        $act = '';
        if ( $link ) { $act = '<button type="button" class="hvx-link hvx-link--sec" data-hvx-action="expand" data-more="' . esc_attr( $link ) . '" data-less="' . esc_attr__( 'Show less', 'hvacb' ) . '">' . self::e( $link ) . '</button>';
        }
        $acts = $act . $extra;
        return '<div class="hvx-sechead"><div><div class="hvx-kicker"><i></i>' . self::e( $kicker ) . '</div><h2 class="hvx-h2">' . self::e( $title ) . '</h2>' . ( $sub ? '<p class="hvx-sec-sub">' . self::e( $sub ) . '</p>' : '' ) . '</div>' . ( $acts ? '<div class="hvx-sechead-act">' . $acts . '</div>' : '' ) . '</div>';
    }


    // ---- rewards ------------------------------------------------------------------------------------

    /**
     * Rewards slider, as approved: one blue glass slab with glossy accent elements, arrows and dots.
     * Every slide comes from the saved loyalty rules (RewardSlides): earning, visit milestones, Order Booster,
     * spending points and the free first-booking service. A signed-in customer gets a points slide in front (storefront.js).
     */
    private static function rewards( array $d ) {
        if ( ! Settings::section_enabled( 'rewards' ) || empty( $d['reward_slides'] ) ) { return '';
        }
        $slides = $d['reward_slides'];
        $url    = Settings::page_url( 'rewards' );
        $sym    = Currency::symbol();
        $star   = '<path d="M0 -11L2.6 -2.6L11 0L2.6 2.6L0 11L-2.6 2.6L-11 0L-2.6 -2.6Z"/>';
        ob_start(); ?>
        <section class="hvx-rw" data-hvx-rw data-hvx-rewards-url="<?php echo esc_url( $url ); ?>" aria-roledescription="carousel" aria-label="<?php esc_attr_e( 'Rewards', 'hvacb' ); ?>">
            <div class="hvx-rw-gloss"></div><div class="hvx-rw-sheen"></div>
            <span class="hvx-rw-bub" style="width:20px;height:20px;right:318px;top:24px"></span>
            <span class="hvx-rw-bub" style="width:12px;height:12px;right:292px;bottom:30px"></span>
            <span class="hvx-rw-bub" style="width:14px;height:14px;right:236px;top:22px"></span>
            <span class="hvx-rw-bub hvx-rw-pe" style="width:16px;height:16px;right:18px;bottom:112px"></span>
            <svg class="hvx-rw-sp" style="right:296px;top:66px" width="20" height="20" viewBox="-12 -12 24 24" aria-hidden="true"><?php echo $star; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></svg>
            <svg class="hvx-rw-sp hvx-rw-sp2" style="right:150px;top:16px" width="15" height="15" viewBox="-12 -12 24 24" aria-hidden="true"><?php echo $star; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></svg>
            <svg class="hvx-rw-sp hvx-rw-sp3" style="right:22px;bottom:126px" width="17" height="17" viewBox="-12 -12 24 24" aria-hidden="true"><?php echo $star; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></svg>
            <div class="hvx-rw-coinbox" aria-hidden="true">
                <svg viewBox="0 0 250 160">
                    <defs>
                        <radialGradient id="hvxrwpeach" cx=".35" cy=".3" r=".85"><stop offset="0" style="stop-color:var(--hvx-accent-top)"/><stop offset=".35" style="stop-color:var(--hvx-accent-top)"/><stop offset=".7" style="stop-color:var(--hvx-accent)"/><stop offset="1" style="stop-color:var(--hvx-accent-bot)"/></radialGradient>
                        <radialGradient id="hvxrwcaustic" cx=".5" cy="1" r=".9"><stop offset="0" stop-color="#fff" stop-opacity=".9"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></radialGradient>
                        <g id="hvxrwcoin">
                            <circle cy="8" r="40" style="fill:var(--hvx-brown)"/>
                            <circle r="40" fill="url(#hvxrwpeach)" stroke="#fff" stroke-opacity=".9" stroke-width="3"/>
                            <circle r="31" fill="none" stroke-opacity=".35" stroke-width="2" style="stroke:var(--hvx-brown)"/>
                            <text x="1" y="14" text-anchor="middle" font-size="36" font-weight="800" fill="#fff" fill-opacity=".75" font-family="Figtree,sans-serif"><?php echo esc_html( $sym ); ?></text>
                            <text y="12" text-anchor="middle" font-size="36" font-weight="800" font-family="Figtree,sans-serif" style="fill:var(--hvx-brown)"><?php echo esc_html( $sym ); ?></text>
                            <path d="M-30 -14A33 33 0 0 1 10 -31" fill="none" stroke="#fff" stroke-opacity=".95" stroke-width="5" stroke-linecap="round"/>
                            <ellipse cx="6" cy="31" rx="22" ry="7" fill="url(#hvxrwcaustic)"/>
                        </g>
                    </defs>
                    <ellipse cx="125" cy="152" rx="100" ry="7" fill="#000" fill-opacity=".28"/>
                    <use href="#hvxrwcoin" x="132" y="68"/><use href="#hvxrwcoin" x="68" y="98"/><use href="#hvxrwcoin" x="186" y="106"/>
                </svg>
            </div>
            <?php if ( count( $slides ) > 1 ) : ?>
            <div class="hvx-rw-arrows">
                <button type="button" class="hvx-rw-arrow" data-hvx-action="slide-prev" aria-label="<?php esc_attr_e( 'Previous reward', 'hvacb' ); ?>"><?php echo Icons::svg( 'left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
                <button type="button" class="hvx-rw-arrow" data-hvx-action="slide-next" aria-label="<?php esc_attr_e( 'Next reward', 'hvacb' ); ?>"><?php echo Icons::svg( 'right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
            </div>
            <?php endif; ?>
            <div class="hvx-rw-body" aria-live="polite">
            <?php foreach ( $slides as $i => $s ) :
                $on = 0 === $i ? ' is-on' : ''; ?>
                <?php if ( 'earn' === $s['type'] ) : ?>
                <div class="hvx-rw-slide hvx-rw-s-earn<?php echo $on; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" data-hvx-slidebody="<?php echo (int) $i; ?>" aria-hidden="<?php echo $on ? 'false' : 'true'; ?>">
                    <div class="hvx-rw-freerow hvx-rw-big-row">
                        <span class="hvx-rw-plate"><?php echo self::e( $s['big'] ); ?></span>
                        <div class="hvx-rw-col"><p class="hvx-rw-lead"><?php echo self::e( $s['lead'] ); ?></p><?php if ( $s['chip'] ) : ?><span class="hvx-rw-chip hvx-rw-chip-w"><?php echo self::e( $s['chip'] ); ?></span><?php endif; ?></div>
                    </div>
                </div>
                <?php elseif ( 'visits' === $s['type'] ) : $last = count( $s['nodes'] ) - 1; ?>
                <div class="hvx-rw-slide hvx-rw-s-two<?php echo $on; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" data-hvx-slidebody="<?php echo (int) $i; ?>" aria-hidden="<?php echo $on ? 'false' : 'true'; ?>">
                    <h2 class="hvx-rw-h"><?php echo self::e( $s['title'] ); ?><span class="hvx-rw-br"><br></span> <?php echo self::e( $s['title2'] ); ?></h2>
                    <div class="hvx-rw-vis"><div class="hvx-rw-track">
                        <div class="hvx-rw-line"></div>
                        <?php foreach ( $s['nodes'] as $k => $n ) : ?>
                        <div class="hvx-rw-n"><?php if ( $k === $last ) : ?><span class="hvx-rw-node hvx-rw-goal"><?php echo Icons::svg( 'rewards' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php else : ?><span class="hvx-rw-node hvx-rw-off"><?php echo (int) $n['n']; ?></span><?php endif; ?><span class="hvx-rw-nl"><?php echo self::e( $n['label'] ); ?></span><span class="hvx-rw-nr"><?php echo self::e( trim( $n['gain'] . ' ' . ( $n['what'] ?? '' ) ) ); ?></span></div>
                        <?php endforeach; ?>
                    </div></div>
                </div>
                <?php elseif ( 'boost' === $s['type'] ) : ?>
                <div class="hvx-rw-slide hvx-rw-s-two<?php echo $on; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" data-hvx-slidebody="<?php echo (int) $i; ?>" aria-hidden="<?php echo $on ? 'false' : 'true'; ?>">
                    <h2 class="hvx-rw-h"><?php echo self::e( $s['title'] ); ?><span class="hvx-rw-br"><br></span> <?php echo self::e( $s['title2'] ); ?></h2>
                    <div class="hvx-rw-vis"><div class="hvx-rw-tickets">
                        <?php foreach ( $s['tiers'] as $t ) : ?><div class="hvx-rw-ticket"><span class="hvx-rw-tb"><?php echo self::e( $t['top'] ); ?></span><span class="hvx-rw-ts"><?php echo self::e( $t['sub'] ); ?></span></div><?php endforeach; ?>
                    </div></div>
                </div>
                <?php elseif ( 'spend' === $s['type'] ) : ?>
                <div class="hvx-rw-slide hvx-rw-s-earn<?php echo $on; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" data-hvx-slidebody="<?php echo (int) $i; ?>" aria-hidden="<?php echo $on ? 'false' : 'true'; ?>">
                    <div>
                        <h2 class="hvx-rw-h"><?php echo self::e( $s['title'] ); ?></h2>
                        <p class="hvx-rw-sm"><?php echo self::e( $s['text'] ); ?></p>
                        <div class="hvx-rw-chips"><?php foreach ( $s['chips'] as $c ) : ?><span class="hvx-rw-chip hvx-rw-chip-p"><?php echo self::e( $c ); ?></span><?php endforeach; ?></div>
                    </div>
                </div>
                <?php else : ?>
                <div class="hvx-rw-slide hvx-rw-s-earn<?php echo $on; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" data-hvx-slidebody="<?php echo (int) $i; ?>" aria-hidden="<?php echo $on ? 'false' : 'true'; ?>">
                    <div class="hvx-rw-freerow">
                        <span class="hvx-rw-plate hvx-rw-plate-s"><?php esc_html_e( 'FREE', 'hvacb' ); ?></span>
                        <div><h2 class="hvx-rw-h"><?php echo self::e( $s['title'] ); ?></h2><p class="hvx-rw-sm"><?php echo self::e( $s['text'] ); ?></p></div>
                    </div>
                </div>
                <?php endif; ?>
            <?php endforeach; ?>
            </div>
            <?php if ( count( $slides ) > 1 ) : ?>
            <div class="hvx-rw-dots">
                <?php foreach ( $slides as $i => $s ) : ?><button type="button" class="hvx-rw-dotb<?php echo 0 === $i ? ' is-on' : ''; ?>" data-hvx-slide="<?php echo (int) $i; ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: number, 2: total */ __( 'Show reward %1$d of %2$d', 'hvacb' ), $i + 1, count( $slides ) ) ); ?>"><span></span></button><?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    // ---- shared card pieces ----------------------------------------------------------------------------

    private static function img( array $p, $class ) {
        if ( empty( $p['image'] ) ) { return '<span class="' . esc_attr( $class ) . ' hvx-ph" aria-hidden="true"></span>';
        }
        return '<img class="' . esc_attr( $class ) . '" src="' . esc_url( $p['image'] ) . '" alt="" loading="lazy" width="320" height="240">';
    }

    private static function price( array $p, $from = false ) {
        if ( 'subscription' === (string) ( $p['pricing_mode'] ?? '' ) ) {
            $variant = (array) ( $p['variants'][0] ?? array() );
            $interval = (string) ( $variant['interval'] ?? 'yearly' );
            $units = array( 'daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year' );
            return '<span class="hvx-price"><small>' . esc_html( $from ? __( 'Recurring plans from', 'hvacb' ) : __( 'Recurring', 'hvacb' ) ) . ' </small>'
                . esc_html( Currency::show( $p['price'] ) ) .
                ( $from ? '<small> ' . esc_html__( '— choose billing option', 'hvacb' ) . '</small>' : '<small> / ' . esc_html( $units[ $interval ] ?? $interval ) . '</small>' ) . '</span>';
        }
        $is_estimate = 'estimate' === (string) ( $p['pricing_mode'] ?? 'fixed' );
        $prefix = $is_estimate ? ( $from ? __( 'Estimated from', 'hvacb' ) : __( 'Estimated', 'hvacb' ) ) : ( $from ? __( 'From', 'hvacb' ) : '' );
        $h = '<span class="hvx-price">' . ( $prefix ? '<small>' . self::e( $prefix ) . ' </small>' : '' ) . self::e( Currency::show( $p['price'] ) ) . '</span>';
        if ( ! $is_estimate && (float) $p['original'] > (float) $p['price'] ) { $h .= ' <del class="hvx-was">' . self::e( Currency::show( $p['original'] ) ) . '</del>';
        }
        return $h;
    }

    private static function earn( array $p ) {
        if ( in_array( (string) ( $p['pricing_mode'] ?? 'fixed' ), array( 'estimate', 'subscription' ), true ) ||
            empty( $p['bookable'] ) ) { return '';
        }
        $pts = Rewards::earn_for( $p['price'] );
        return $pts ? '<span class="hvx-earn">+' . (int) $pts . ' ' . self::e( Rewards::pointword() ) . '</span>' : '';
    }

    /** The data attributes the booking script reads from a card. */
    private static function card_attrs( array $p ) {
        return ' data-id="' . esc_attr( $p['id'] ) . '" data-product-id="' . esc_attr( $p['product_id'] ) . '" data-variant-id="' . esc_attr( $p['variant_id'] ) . '" data-combo="' . ( 'combo' === $p['type'] ? '1' : '0' ) . '" data-hvx-name="' . esc_attr( strtolower( $p['name'] ) ) . '"';
    }

    /** Picker dialog for plan rows; the same option sheet every product uses. */
    private static function picker( $title, array $rows ) {
        return OptionPicker::for_rows( $title, $rows );
    }

    private static function variant_rows( array $p ) {
        $rows = array();
        foreach ( $p['variants'] as $v ) { if ( empty( $v['bookable'] ) ) { continue;
        } $rows[] = array( 'attr_id' => $v['cart_id'], 'product_id' => $p['product_id'], 'variant_id' => $v['id'], 'label' => $v['title'], 'price' => $v['price'], 'original' => $v['original'], 'duration' => $v['duration'], 'pricing_mode' => $v['pricing_mode'],
                'interval' => $v['interval'] ?? 'yearly', 'trial_days' => $v['trial_days'] ?? 0,
                'times' => $v['times'] ?? 0, 'signup_fee' => $v['signup_fee'] ?? 0 ); }
        return $rows;
    }

    /**
     * Native commerce actions stay on StoreFront. HVACB only creates booking
     * cart lines when the product's one-time variation is explicitly bookable.
     * Retail/cart and subscription/checkout actions use FluentCart's OWN
     * shortcodes and checkout security, never the legacy booking cart.
     */
    private static function native_action( array $variant, string $class = '' ) {
        $classes = trim( 'hvx-native-commerce ' . $class );
        $id = absint( $variant['id'] ?? 0 );
        if ( ! $id || empty( $variant['in_stock'] ) ) {
            return '<span class="hvx-native-unavailable">' .
                esc_html__( 'Currently unavailable', 'hvacb' ) . '</span>';
        }
        $mode = (string) ( $variant['pricing_mode'] ?? 'fixed' );
        if ( 'estimate' === $mode ) {
            // Never sell an indicative estimate at its display price.
            return '<a class="' . esc_attr( $classes ) . ' hvx-native-quote" href="' .
                esc_url( Pages::contact_url() ) . '">' .
                esc_html__( 'Request estimate', 'hvacb' ) . '</a>';
        }
        if ( 'subscription' === $mode ) {
            // An unbookable recurring variation must not redirect to a
            // second FluentCart storefront checkout.
            return '<span class="hvx-native-unavailable">' .
                esc_html__( 'Subscription booking unavailable', 'hvacb' ) . '</span>';
        }
        if ( 'fixed' !== $mode || ! shortcode_exists( 'fluent_cart_add_to_cart_button' ) ) {
            return '<span class="hvx-native-unavailable">' .
                esc_html__( 'Currently unavailable', 'hvacb' ) . '</span>';
        }
        $shortcode = '[fluent_cart_add_to_cart_button variation_id="' . $id .
            '" button_text="Add to cart"]';
            $button = do_shortcode( $shortcode );
            if ( '' === trim( (string) $button ) ) {
                return '<span class="hvx-native-unavailable">' .
                    esc_html__( 'Currently unavailable', 'hvacb' ) . '</span>';
            }
            return '<div class="' . esc_attr( $classes ) . '">' . $button . '</div>';
    }

    /** Native/booking mixed variations can be chosen inline, no product page. */
    private static function mixed_picker( array $p ) {
        $native = static function ( $v ) { return self::native_action( $v, 'hvx-native-small' ); };
        return OptionPicker::for_product( $p, $native );
    }

    /** Single CTA or variation picker, without links to single product pages. */
    private static function add_control( array $p, $label = '', $class = '' ) {
        $class = trim( 'hvx-addbtn ' . $class );
        $variants = (array) ( $p['variants'] ?? array() );
        $has_variants = count( $variants ) > 1;
        if ( ! empty( $p['bookable'] ) ) {
            if ( ! $has_variants ) {
                return '<button type="button" class="sc-add-btn ' . esc_attr( $class ) .
                    '" data-action="add">' .
                    self::e( 'subscription' === (string) ( $p['pricing_mode'] ?? '' ) ? __( 'Subscribe', 'hvacb' ) : ( $label ? $label : __( 'Add', 'hvacb' ) ) ) . '</button>';
            }
            return '<button type="button" class="hvx-choose ' . esc_attr( $class ) .
                '" data-hvx-action="choose" aria-haspopup="dialog">' .
                self::e( __( 'Choose option', 'hvacb' ) ) . '</button>' .
                self::mixed_picker( $p );
        }
        if ( 'combo' === (string) ( $p['type'] ?? '' ) &&
             empty( $p['bundle_enabled'] ) ) {
            return '<span class="hvx-native-unavailable">' .
                esc_html__( 'Currently unavailable', 'hvacb' ) . '</span>';
        }
        if ( ! $has_variants && $variants ) {
            return self::native_action( $variants[0], $class );
        }
        if ( $has_variants ) {
            return '<button type="button" class="hvx-choose ' . esc_attr( $class ) .
                '" data-hvx-action="choose" aria-haspopup="dialog">' .
                self::e( __( 'Choose option', 'hvacb' ) ) . '</button>' .
                self::mixed_picker( $p );
        }
        return '<span class="hvx-native-unavailable">' .
            esc_html__( 'Currently unavailable', 'hvacb' ) . '</span>';
    }

    /** Purchase rows of a plan: each selling catalogue item, or each of its pricing options. */
    private static function plan_rows( array $options ) {
        $rows = array();
        foreach ( $options as $o ) {
            if ( ! empty( $o['has_variants'] ) ) {
                foreach ( self::variant_rows( $o ) as $r ) { if ( count( $options ) > 1 ) { $r['label'] = $o['name'] . ' · ' . $r['label'];
                } $rows[] = $r; }
            } else {
                $rows[] = array( 'attr_id' => $o['id'], 'product_id' => $o['product_id'], 'variant_id' => $o['variant_id'], 'label' => $o['name'], 'price' => $o['price'], 'original' => $o['original'], 'duration' => $o['duration'] );
            }
        }
        return $rows;
    }

    /** A card wrapper element: a real booking card for a plain item, a plain element when it has options. */
    private static function open_card( array $p, $class, $extra = '' ) {
        if ( ! empty( $p['has_variants'] ) ) { return '<article class="' . esc_attr( $class ) . ' hvx-has-opts"' . $extra . ' data-hvx-name="' . esc_attr( strtolower( $p['name'] ) ) . '">';
        }
        return '<article class="sc-card ' . esc_attr( $class ) . '"' . $extra . self::card_attrs( $p ) . '>';
    }

    // ---- offers (Popular Products) -----------------------------------------------------------------------

    private static function offers( array $d ) {
        if ( ! Settings::section_enabled( 'offers' ) || empty( $d['offers'] ) ) { return '';
        }
        $saved = (string) ( $d['names']['offers'] ?? '' );
        $words = '\HVACB\Core\TerminologyRegistry';
        ob_start(); ?>
        <section class="hvx-sec hvx-offers" id="hvx-offers" data-hvx-sec>
            <?php echo self::heading( $words::specials_text( 'specials_label' ), $words::specials_text( 'specials_heading', $saved ), $words::specials_text( 'specials_line' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <div class="hvx-sp-grid">
            <?php foreach ( $d['offers'] as $p ) :
                $save = in_array( (string) ( $p['pricing_mode'] ?? 'fixed' ), array( 'estimate', 'subscription' ), true ) ? 0 : (float) $p['original'] - (float) $p['price'];
                echo self::open_card( $p, 'hvx-sp' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <div class="hvx-sp-img"><?php echo self::img( $p, 'hvx-sp-photo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                    <div class="hvx-sp-body">
                        <h3 class="hvx-sp-t"><?php echo self::e( $p['name'] ); ?></h3>
                        <p class="hvx-sp-d"><?php echo self::e( $p['description'] ? wp_trim_words( $p['description'], 14 ) : '' ); ?></p>
                        <div class="hvx-sp-pr"><span class="hvx-priceline"><?php echo self::price( $p, ! empty( $p['has_variants'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php if ( $save > 0 ) : ?><span class="hvx-save"><?php echo self::e( sprintf( /* translators: %s: amount saved */ __( 'Save %s', 'hvacb' ), Currency::show( $save ) ) ); ?></span><?php endif; ?></div>
                        <?php echo self::add_control( $p, __( 'Book now', 'hvacb' ), 'hvx-addbtn--arrow' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    // ---- featured (Featured Products) -----------------------------------------------------------------------

    private static function featured( array $d ) {
        if ( ! Settings::section_enabled( 'featured' ) || empty( $d['featured'] ) || empty( $d['hero'] ) ) { return '';
        }
        $name = (string) ( $d['names']['featured'] ?? __( 'Featured products', 'hvacb' ) );
        $hero  = $d['hero'];
        $tiles = array_values( array_filter( $d['featured'], static function ( $p ) use ( $hero ) { return (int) $p['product_id'] !== (int) $hero['product_id']; } ) );
        $shown = min( 3, count( $tiles ) );
        ob_start(); ?>
        <section class="hvx-sec hvx-sec--tint hvx-featured hvx-feat-n<?php echo (int) $shown; ?>" id="hvx-featured" data-hvx-sec>
            <?php echo self::heading( __( 'HAND-PICKED', 'hvacb' ), $name, __( 'Selected products, services and plans.', 'hvacb' ), count( $tiles ) > 3 ? __( 'All products', 'hvacb' ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <div class="hvx-fp-grid">
                <?php echo self::open_card( $hero, 'hvx-fp-hero' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <?php echo self::img( $hero, 'hvx-fp-photo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <span class="hvx-badge"><?php esc_html_e( 'BEST SELLER', 'hvacb' ); ?></span>
                    <div class="hvx-fp-glass">
                        <h3 class="hvx-fp-ht"><?php echo self::e( $hero['name'] ); ?></h3>
                        <?php if ( $hero['description'] ) : ?><p class="hvx-fp-hd"><?php echo self::e( wp_trim_words( $hero['description'], 24 ) ); ?></p><?php endif; ?>
                        <div class="hvx-fp-hrow"><div class="hvx-priceline"><?php echo self::price( $hero, ! empty( $hero['has_variants'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php echo self::earn( $hero ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                        <?php echo self::add_control( $hero, __( 'Add to cart', 'hvacb' ), 'hvx-addbtn--arrow' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    </div>
                </article>
                <?php if ( $tiles ) : ?>
                <div class="hvx-fp-col">
                <?php foreach ( $tiles as $n => $p ) : echo self::open_card( $p, 'hvx-fp-row', $n >= 3 ? ' data-hvx-extra="1"' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <div class="hvx-fp-img"><?php echo self::img( $p, 'hvx-fp-photo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                    <div class="hvx-fp-info">
                        <div class="hvx-fp-top"><h3 class="hvx-fp-t"><?php echo self::e( $p['name'] ); ?></h3><?php echo self::earn( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                        <?php if ( $p['description'] ) : ?><p class="hvx-fp-d"><?php echo self::e( wp_trim_words( $p['description'], 12 ) ); ?></p><?php endif; ?>
                        <div class="hvx-fp-bot"><div class="hvx-priceline"><?php echo self::price( $p, ! empty( $p['has_variants'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php echo self::add_control( $p, __( '+ Add to cart', 'hvacb' ), 'hvx-addbtn--sm' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                    </div>
                </article>
                <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    // ---- combos ---------------------------------------------------------------------------------------------

    private static function combos( array $d ) {
        if ( ! Settings::section_enabled( 'combos' ) ) { return '';
        }
        // Only combos with at least one valid, bookable option are offered; unmapped options are hidden.
        $combos = array();
        foreach ( (array) ( $d['combos'] ?? array() ) as $p ) {
            $options = array_values( array_filter( (array) ( $p['variants'] ?? array() ), static function ( $v ) {
                return ! empty( $v['bookable'] );
            } ) );
            if ( ! $options ) { continue;
            }
            $p['variants']     = $options;
            $p['has_variants'] = count( $options ) > 1;
            $combos[] = $p;
        }
        if ( ! $combos ) { return '';
        }
        ob_start(); ?>
        <section class="hvx-sec hvx-combos" id="hvx-combos" data-hvx-sec>
            <?php echo self::heading( __( 'BUNDLE AND SAVE', 'hvacb' ), __( 'Combo offers', 'hvacb' ), sprintf( /* translators: %s: the word for services */ __( 'Pay less when you book %s together.', 'hvacb' ), strtolower( $d['terms']['services'] ) ), count( $combos ) > 2 ? __( 'All combos', 'hvacb' ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <div class="hvx-rail hvx-rail--combos">
            <?php foreach ( $combos as $p ) :
                $multi  = ! empty( $p['has_variants'] );
                $saves  = array_map( static function ( $v ) { return max( 0, (float) $v['original'] - (float) $v['price'] ); }, $p['variants'] );
                $save   = $saves ? max( $saves ) : 0;
                $varies = $multi && min( $saves ) !== max( $saves );
                // The card shows what the first option includes; "Choose option" lists every option in full.
                $members = array_values( array_unique( (array) ( $p['variants'][0]['bundle_items'] ?? array() ) ) ); ?>
                <article class="sc-card hvx-combo"<?php echo self::card_attrs( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                    <div class="hvx-combo-save">
                        <svg class="hvx-combo-arc" viewBox="0 0 100 240" preserveAspectRatio="none" aria-hidden="true"><path d="M-4 214 C 24 190, 62 218, 104 170" fill="none" stroke="#fff" stroke-opacity=".7" stroke-width="1.4" vector-effect="non-scaling-stroke"/><path d="M-4 232 C 30 210, 66 236, 104 196" fill="none" stroke="#fff" stroke-opacity=".28" stroke-width="1" vector-effect="non-scaling-stroke"/></svg>
                        <?php if ( $save > 0 ) : ?><small><?php echo $varies ? esc_html__( 'SAVE UP TO', 'hvacb' ) : esc_html__( 'SAVE', 'hvacb' ); ?></small><b><?php echo self::e( Currency::show( $save ) ); ?></b><?php else : ?><b><?php esc_html_e( 'COMBO', 'hvacb' ); ?></b><?php endif; ?>
                    </div>
                    <div class="hvx-combo-body">
                        <div class="hvx-combo-top"><h3 class="hvx-card-title"><?php echo self::e( $p['name'] ); ?></h3><?php echo self::earn( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                        <?php if ( $members ) : ?><div class="hvx-chips"><?php foreach ( array_slice( $members, 0, 2 ) as $name ) { echo '<span class="hvx-chip">' . self::e( $name ) . '</span>';} if ( count( $members ) > 2 ) { echo '<span class="hvx-chip hvx-chip--more">' . self::e( sprintf( /* translators: %d: number of further included services */ __( '+%d more', 'hvacb' ), count( $members ) - 2 ) ) . '</span>';} // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php endif; ?>
                        <div class="hvx-combo-foot"><div class="hvx-priceline"><?php echo self::price( $p, $multi ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                        <?php if ( $multi ) : ?><button type="button" class="hvx-choose hvx-addbtn hvx-addbtn--navy" data-hvx-action="choose" aria-haspopup="dialog"><?php esc_html_e( 'Choose option', 'hvacb' ); ?></button><?php echo OptionPicker::for_combo( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        <?php else : ?><button type="button" class="sc-add-btn hvx-addbtn hvx-addbtn--navy" data-action="add"><?php esc_html_e( 'Add combo', 'hvacb' ); ?></button><?php endif; ?></div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Render sections defined by the owner, using the same native product cards
     * as the rest of the HVACB StoreFront. No duplicate commerce catalogue.
     */
    private static function custom_sections( array $d ) {
        $sections = (array) ( $d['custom'] ?? array() );
        if ( ! $sections ) { return '';
        }
        ob_start();
        foreach ( $sections as $section ) {
            $items = (array) ( $section['products'] ?? array() );
            if ( ! $items ) { continue;
            }
            echo '<section class="hvx-sec hvx-custom-section" data-hvx-sec>';
            echo self::heading( __( 'COLLECTION', 'hvacb' ), (string) $section['name'], '' );
            echo '<div class="hvx-grid">';
            foreach ( $items as $p ) {
                echo self::open_card( $p, 'hvx-svc' );
                echo '<div class="hvx-svc-media">' . self::img( $p, 'hvx-svc-img' ) . '</div>';
                echo '<h4 class="hvx-svc-title">' . self::e( $p['name'] ) . '</h4>';
                echo '<div class="hvx-svc-foot"><div class="hvx-priceline">' .
                    self::price( $p, ! empty( $p['has_variants'] ) ) . '</div>' .
                    self::add_control( $p, __( 'Add to cart', 'hvacb' ), 'hvx-addbtn--block' ) . '</div>';
                echo '</article>';
            }
            echo '</div></section>';
        }
        return (string) ob_get_clean();
    }

    // ---- plans ------------------------------------------------------------------------------------------------

    /** "5 visits" / "1 visit": the quantity with the plan's own unit word. */
    private static function plan_quantity( array $pl ) {
        return (int) $pl['quantity'] . ' ' . ( 1 === (int) $pl['quantity'] ? $pl['unit'] : $pl['unit_plural'] );
    }


    private static function plans( array $d ) {
        if ( ! Settings::section_enabled( 'plans' ) || empty( $d['plans'] ) ) { return '';
        }
        // As approved, one plan stands out. The owner chooses it in the plan editor (Storefront card > Most Popular);
        // until one is chosen, the first plan is shown as the highlighted one.
        $flagged = false;
        foreach ( $d['plans'] as $pl ) { if ( ! empty( $pl['tag'] ) ) { $flagged = true; break; } }
        if ( ! $flagged && count( $d['plans'] ) > 1 ) { $d['plans'][0]['tag'] = __( 'Most Popular', 'hvacb' ); }
        $compare = count( $d['plans'] ) > 1 ? self::compare_dialog( $d ) : '';
        $svg_cal   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>';
        $svg_shield = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8.2-7 10-4-1.8-7-5.5-7-10V6l7-3z"/><path d="M9 12l2.2 2.2L15.5 10"/></svg>';
        ob_start(); ?>
        <section class="hvx-sec hvx-plans" id="hvx-plans" data-hvx-sec>
            <?php echo self::heading( __( 'CARE PLANS', 'hvacb' ), $d['terms']['plans'], __( 'Prepay once, save on every visit.', 'hvacb' ), '', $compare ? '<button type="button" class="hvx-link hvx-link--sec" data-hvx-action="compare">' . self::e( sprintf( /* translators: %s: the word for plans */ __( 'Compare %s', 'hvacb' ), strtolower( $d['terms']['plans'] ) ) ) . '</button>' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <?php echo $compare; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <div class="hvx-pc-grid">
            <?php foreach ( $d['plans'] as $pl ) :
                $rows   = self::plan_rows( $pl['options'] );
                $one    = 1 === count( $rows ) ? $rows[0] : null;
                $prices = array_map( static function ( $r ) { return (float) $r['price']; }, $rows );
                $price  = $prices ? min( $prices ) : null;
                $from   = count( $prices ) > 1 && min( $prices ) !== max( $prices );
                $each   = ( null !== $price && (int) $pl['quantity'] > 1 ) ? Currency::show( (int) round( $price / (int) $pl['quantity'] ) ) : '';
                $attrs  = $one ? ' data-id="' . esc_attr( $one['attr_id'] ) . '" data-product-id="' . esc_attr( $one['product_id'] ) . '" data-variant-id="' . esc_attr( $one['variant_id'] ) . '" data-offer="0" data-combo="0"' : ''; ?>
                <article class="hvx-pc<?php echo $pl['tag'] ? ' is-pop' : ''; ?><?php echo $one ? ' sc-card' : ''; ?>"<?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                    <div class="hvx-pc-ph"><?php if ( ! empty( $pl['image'] ) ) : ?><img src="<?php echo esc_url( $pl['image'] ); ?>" alt="" loading="lazy" width="320" height="320"><?php else : ?><span class="hvx-ph" aria-hidden="true"><?php echo $svg_shield; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php endif; ?></div>
                    <div class="hvx-pc-in">
                        <h3 class="hvx-pc-tp"><span><?php echo self::e( $pl['name'] ); ?></span><?php if ( $pl['tag'] ) : ?><span class="hvx-pc-star">&#9733; <?php echo self::e( $pl['tag'] ); ?></span><?php endif; ?></h3>
                        <?php if ( $rows && null !== $price ) : ?>
                        <div class="hvx-pc-pr">
                            <span class="hvx-pc-p"><?php if ( $from ) { echo '<small>' . self::e( __( 'From', 'hvacb' ) ) . ' </small>';} echo self::e( Currency::show( $price ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                            <?php if ( $each ) : ?><span class="hvx-pc-vd" aria-hidden="true"></span><span class="hvx-pc-pv"><?php echo self::e( $each ); ?><br><?php echo self::e( sprintf( /* translators: %s: unit word, e.g. visit */ __( 'per %s', 'hvacb' ), $pl['unit'] ) ); ?></span><?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <hr class="hvx-pc-hr">
                        <ul class="hvx-pc-rows">
                            <li class="hvx-pc-row"><?php echo $svg_cal; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo self::e( self::plan_quantity( $pl ) ); ?></li>
                            <?php if ( $pl['validity'] ) : ?><li class="hvx-pc-row"><?php echo $svg_shield; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo self::e( sprintf( /* translators: %s: how long the plan lasts, e.g. 6 months */ __( 'Valid for %s', 'hvacb' ), $pl['validity'] ) ); ?></li><?php endif; ?>
                        </ul>
                        <div class="hvx-pc-ft">
                            <?php if ( null !== $price ) { echo self::earn( array( 'price' => $price, 'bookable' => true ) ); } else { echo '<span></span>';} // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <?php if ( $one ) : ?><button type="button" class="sc-add-btn hvx-addbtn hvx-addbtn--arrow" data-action="add"><?php esc_html_e( 'Add to cart', 'hvacb' ); ?></button>
                            <?php elseif ( $rows ) : ?><button type="button" class="hvx-choose hvx-addbtn hvx-addbtn--arrow" data-hvx-action="choose" aria-haspopup="dialog"><?php esc_html_e( 'Choose option', 'hvacb' ); ?></button><?php echo self::picker( $pl['name'], $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <?php else : ?><span class="hvx-native-unavailable"><?php esc_html_e( 'Currently unavailable', 'hvacb' ); ?></span><?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    /** Side-by-side table of the plans (one column each), opened by "Compare plans". Reads the same figures as the cards. */
    private static function compare_dialog( array $d ) {
        $title = sprintf( /* translators: %s: the word for plans */ __( 'Compare %s', 'hvacb' ), strtolower( $d['terms']['plans'] ) );
        $out = '<div class="hvx-picker hvx-compare" id="hvx-compare" role="dialog" aria-modal="true" aria-label="' . esc_attr( $title ) . '" hidden><div class="hvx-picker-head"><strong>' . self::e( $title ) . '</strong><button type="button" class="hvx-x" data-hvx-action="close-picker" aria-label="' . esc_attr__( 'Close', 'hvacb' ) . '">&times;</button></div><div class="hvx-compare-scroll"><table><thead><tr><th></th>';
        foreach ( $d['plans'] as $pl ) { $out .= '<th>' . self::e( $pl['name'] ) . ( $pl['tag'] ? '<small>' . self::e( $pl['tag'] ) . '</small>' : '' ) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        $rows = array(
            array( self::e( __( 'Includes', 'hvacb' ) ), static function ( $pl ) { return self::e( self::plan_quantity( $pl ) ); } ),
            array( self::e( __( 'Valid for', 'hvacb' ) ), static function ( $pl ) { return $pl['validity'] ? self::e( $pl['validity'] ) : '&ndash;'; } ),
            array( self::e( __( 'Price', 'hvacb' ) ), static function ( $pl ) { return null !== $pl['price'] ? self::e( ( $pl['from'] ? __( 'From', 'hvacb' ) . ' ' : '' ) . Currency::show( $pl['price'] ) ) : '&ndash;'; } ),
            array( self::e( __( 'Price each', 'hvacb' ) ), static function ( $pl ) { return ( null !== $pl['price'] && (int) $pl['quantity'] > 1 ) ? self::e( Currency::show( (int) round( $pl['price'] / (int) $pl['quantity'] ) ) ) : '&ndash;'; } ),
        );
        foreach ( $rows as $r ) { $out .= '<tr><th scope="row">' . $r[0] . '</th>'; foreach ( $d['plans'] as $pl ) { $out .= '<td>' . call_user_func( $r[1], $pl ) . '</td>';
        } $out .= '</tr>'; }
        return $out . '</tbody></table></div></div>';
    }

    // ---- subscriptions ----------------------------------------------------------------------------------------

    /** Products sold only as a recurring subscription, in a section of their own below Service plans. */
    private static function subscriptions( array $d ) {
        if ( ! Settings::section_enabled( 'services' ) || empty( $d['subs'] ) ) { return '';
        }
        $units = array( 'daily' => array( __( 'day', 'hvacb' ), __( 'Billed daily', 'hvacb' ) ), 'weekly' => array( __( 'week', 'hvacb' ), __( 'Billed weekly', 'hvacb' ) ), 'monthly' => array( __( 'month', 'hvacb' ), __( 'Billed monthly', 'hvacb' ) ), 'yearly' => array( __( 'year', 'hvacb' ), __( 'Billed yearly', 'hvacb' ) ) );
        $tick  = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
        ob_start(); ?>
        <section class="hvx-sec hvx-subs" id="hvx-subs" data-hvx-sec data-hvx-find>
            <?php echo self::heading( __( 'RECURRING', 'hvacb' ), __( 'Subscriptions', 'hvacb' ), __( 'Subscribe once. We take care of the rest.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            <div class="hvx-sub-grid">
            <?php foreach ( $d['subs'] as $p ) :
                $v       = (array) ( $p['variants'][0] ?? array() );
                $multi   = ! empty( $p['has_variants'] );
                $iv      = (string) ( $v['interval'] ?? 'yearly' );
                $unit    = $units[ $iv ] ?? array( $iv, ucfirst( $iv ) );
                $prices  = array_map( static function ( $o ) { return (float) ( $o['price'] ?? 0 ); }, (array) $p['variants'] );
                $price   = $prices ? min( $prices ) : (float) $p['price'];
                $trial   = (int) ( $v['trial_days'] ?? 0 );
                $setup   = (int) ( $v['signup_fee'] ?? 0 );
                $times   = (int) ( $v['times'] ?? 0 );
                echo self::open_card( $p, 'hvx-sub' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <div class="hvx-sub-media"><?php echo self::img( $p, 'hvx-sub-img' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><span class="hvx-badge hvx-badge--abs"><?php esc_html_e( 'SUBSCRIPTION', 'hvacb' ); ?></span></div>
                    <div class="hvx-sub-body">
                        <h3 class="hvx-sub-t"><?php echo self::e( $p['name'] ); ?></h3>
                        <?php if ( $p['description'] ) : ?><p class="hvx-sub-d"><?php echo self::e( wp_trim_words( $p['description'], 16 ) ); ?></p><?php endif; ?>
                        <div class="hvx-sub-pr"><span class="hvx-sub-p"><?php if ( $multi ) { echo '<small>' . self::e( __( 'From', 'hvacb' ) ) . ' </small>';} echo self::e( Currency::show( $price ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><small> / <?php echo self::e( $unit[0] ); ?></small></span></div>
                        <ul class="hvx-sub-facts">
                            <li><?php echo $tick; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo self::e( $unit[1] ); ?></li>
                            <?php if ( $trial > 0 ) : ?><li><?php echo $tick; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo self::e( sprintf( /* translators: %d: days */ _n( '%d-day free trial', '%d-day free trial', $trial, 'hvacb' ), $trial ) ); ?></li><?php endif; ?>
                            <?php if ( $setup > 0 ) : ?><li><?php echo $tick; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo self::e( sprintf( /* translators: %s: setup fee */ __( 'One-time setup %s', 'hvacb' ), Currency::show( $setup ) ) ); ?></li><?php endif; ?>
                            <?php if ( $times > 0 ) : ?><li><?php echo $tick; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo self::e( sprintf( /* translators: %d: number of payments */ _n( '%d payment', '%d payments', $times, 'hvacb' ), $times ) ); ?></li><?php endif; ?>
                        </ul>
                        <div class="hvx-sub-ft"><?php echo self::add_control( $p, __( 'Subscribe', 'hvacb' ), 'hvx-addbtn--arrow' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    // ---- services by category ----------------------------------------------------------------------------------

    private static function services( array $d ) {
        if ( ! Settings::section_enabled( 'services' ) || empty( $d['services'] ) ) { return '';
        }
        $by = array();
        foreach ( $d['services'] as $p ) { $by[ $p['category_slug'] ][] = $p;
        }
        $cats = array();
        foreach ( $d['categories'] as $c ) { if ( isset( $by[ $c['slug'] ] ) ) { $cats[] = $c; unset( $by[ $c['slug'] ] ); }
        }
        foreach ( $by as $slug => $items ) { $cats[] = array( 'slug' => $slug, 'name' => $items[0]['category'], 'image' => '', 'count' => count( $items ), 'id' => 0 ); // items in a category not listed above
        }
        $by = array();
        foreach ( $d['services'] as $p ) { $by[ $p['category_slug'] ][] = $p;
        }
        $limit    = 4;   // cards shown per category before "See all"
        $chips    = 8;   // category chips in the rail before "More"
        $blocks   = 3;   // category blocks shown before "Browse more categories"
        $n_cats   = count( $cats );
        $more_n   = max( 0, $n_cats - $chips );
        $late_n   = max( 0, $n_cats - $blocks );
        $ico      = array();
        foreach ( $cats as $ci => $c ) { $ico[ $c['slug'] ] = Icons::for_category( $c['name'], $ci );
        }
        $az       = $cats;
        usort( $az, static function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
        ob_start(); ?>
        <section class="hvx-sec hvx-services" id="hvx-services" data-hvx-sec>
            <div class="hvx-services-head"><?php echo self::heading( sprintf( /* translators: %s: the word for services, upper case */ __( 'OUR %s', 'hvacb' ), strtoupper( $d['terms']['services'] ) ), sprintf( /* translators: %s: the word for services */ __( '%s · all categories', 'hvacb' ), $d['terms']['services'] ), '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
            <div class="hvx-railbar"><div class="hvx-rail-chips" role="tablist">
                <button type="button" class="hvx-chipbtn is-on" data-hvx-cat="all"><span class="hvx-chipico"><?php echo Icons::svg( 'grid' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php esc_html_e( 'All', 'hvacb' ); ?></button>
                <?php foreach ( array_slice( $cats, 0, $chips ) as $c ) : ?>
                    <button type="button" class="hvx-chipbtn" data-hvx-cat="<?php echo esc_attr( $c['slug'] ); ?>"><span class="hvx-chipico"><?php if ( $c['image'] ) : ?><img src="<?php echo esc_url( $c['image'] ); ?>" alt="" width="32" height="32" loading="lazy"><?php else : echo $ico[ $c['slug'] ]; endif; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><?php echo self::e( $c['name'] ); ?></button>
                <?php endforeach; ?>
                <?php if ( $more_n > 0 ) : ?><button type="button" class="hvx-chipbtn hvx-chipbtn--more" data-hvx-action="cats" aria-expanded="false" data-more="<?php echo esc_attr( sprintf( /* translators: %d: number of further categories */ __( 'More · %d', 'hvacb' ), $more_n ) ); ?>" data-less="<?php esc_attr_e( 'Less', 'hvacb' ); ?>"><span class="hvx-chipico"><?php echo Icons::svg( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><span data-hvx-label><?php echo self::e( sprintf( __( 'More · %d', 'hvacb' ), $more_n ) ); ?></span></button><?php endif; ?>
            </div></div>
            <?php if ( $more_n > 0 ) : ?>
            <div class="hvx-catpanel" id="hvx-catpanel" hidden>
                <div class="hvx-catpanel-head"><div><strong><?php esc_html_e( 'Find a category', 'hvacb' ); ?></strong><small><?php esc_html_e( 'Sorted A to Z · scroll for more', 'hvacb' ); ?></small></div><button type="button" class="hvx-x" data-hvx-action="cats" aria-label="<?php esc_attr_e( 'Close', 'hvacb' ); ?>">&times;</button></div>
                <div class="hvx-catpanel-list">
                <?php foreach ( $az as $c ) : ?>
                    <button type="button" class="hvx-catitem" data-hvx-cat="<?php echo esc_attr( $c['slug'] ); ?>"><span class="hvx-chipico"><?php if ( $c['image'] ) : ?><img src="<?php echo esc_url( $c['image'] ); ?>" alt="" width="32" height="32" loading="lazy"><?php else : echo $ico[ $c['slug'] ]; endif; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><span class="hvx-catname"><?php echo self::e( $c['name'] ); ?></span><span class="hvx-catcount"><?php echo (int) $c['count']; ?></span></button>
                <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <div class="hvx-blocks">
            <?php $bi = 0; foreach ( $cats as $c ) : $items = $by[ $c['slug'] ] ?? array(); if ( ! $items ) { continue;} $late = $bi++ >= $blocks; ?>
                <div class="hvx-block"<?php echo $late ? ' data-hvx-late="1" hidden' : ''; ?> data-hvx-block="<?php echo esc_attr( $c['slug'] ); ?>">
                    <div class="hvx-block-head"><span class="hvx-block-ico"><?php echo $ico[ $c['slug'] ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span><h3 class="hvx-block-title"><?php echo self::e( $c['name'] ); ?></h3><span class="hvx-count"><?php echo self::e( sprintf( /* translators: %d: number of items */ _n( '%d item', '%d items', count( $items ), 'hvacb' ), count( $items ) ) ); ?></span>
                        <?php if ( count( $items ) > $limit ) : ?><button type="button" class="hvx-link" data-hvx-action="see-all" data-less="<?php esc_attr_e( 'Show less', 'hvacb' ); ?>"><?php echo self::e( sprintf( /* translators: %d: number of items */ __( 'See all %d', 'hvacb' ), count( $items ) ) ); ?></button><?php endif; ?></div>
                    <div class="hvx-grid">
                    <?php foreach ( $items as $n => $p ) :
                        $badge = ! empty( $p['featured'] ) ? __( 'FEATURED', 'hvacb' ) : ( 'fixed' === (string) $p['pricing_mode'] && $p['original'] > $p['price'] ? __( 'OFFER', 'hvacb' ) : '' );
                        echo self::open_card( $p, 'hvx-svc', $n >= $limit ? ' data-hvx-extra="1"' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        <div class="hvx-svc-media"><?php echo self::img( $p, 'hvx-svc-img' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php if ( $badge ) : ?><span class="hvx-badge hvx-badge--abs"><?php echo self::e( $badge ); ?></span><?php endif; ?></div>
                        <h4 class="hvx-svc-title"><?php echo self::e( $p['name'] ); ?></h4>
                        <?php if ( $p['description'] ) : ?><p class="hvx-svc-desc"><?php echo self::e( wp_trim_words( $p['description'], 12 ) ); ?></p><?php endif; ?>
                        <div class="hvx-svc-foot"><div class="hvx-priceline"><?php echo self::price( $p, ! empty( $p['has_variants'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><?php echo self::earn( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                        <?php echo self::add_control( $p, __( 'Add to cart', 'hvacb' ), 'hvx-addbtn--block hvx-addbtn--plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    </article>
                    <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if ( $late_n > 0 ) : ?><button type="button" class="hvx-browse" data-hvx-action="browse-cats"><?php echo self::e( sprintf( /* translators: %d: number of further categories */ _n( 'Browse %d more category', 'Browse %d more categories', $late_n, 'hvacb' ), $late_n ) ); ?></button><?php endif; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }
}
