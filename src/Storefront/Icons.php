<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || exit;

/** A small inline stroke-icon set, so no icon font or image request is needed. */
final class Icons {
	private const PATHS = array(
		'home'     => '<path d="M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
		'about'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
		'rate'     => '<path d="M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1z"/>',
		'rewards'  => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M19 12v9H5v-9M7.5 8a2.5 2.5 0 1 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 1 1 0 5"/>',
		'more'     => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
		'search'   => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
		'pin'      => '<path d="M12 22s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/>',
		'phone'    => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
		'cart'     => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>',
		'left'     => '<path d="M15 18l-6-6 6-6"/>',
		'right'    => '<path d="M9 18l6-6-6-6"/>',
		'grid'     => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
		'tag'      => '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><circle cx="7" cy="7" r="1.2"/>',
		'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
		'share'    => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"/>',
		'close'    => '<path d="M18 6L6 18M6 6l12 12"/>',
		'calendar' => '<path d="M4 5h16v15H4zM4 10h16M8 3v4M16 3v4"/>',
		'check'    => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
		'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
		'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
		'list'     => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
		'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'plus'     => '<path d="M12 5v14M5 12h14"/>',
		// Category icons (generic, chosen by the category's name).
		'sparkle'  => '<path d="M11 3l1.9 5.1L18 10l-5.1 1.9L11 17l-1.9-5.1L4 10l5.1-1.9z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
		'wrench'   => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
		'building' => '<path d="M4 21V5a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v16"/><path d="M14 9h5a1 1 0 0 1 1 1v11M3 21h18M8 8h2M8 12h2M8 16h2M17 13h1M17 17h1"/>',
		'gear'     => '<circle cx="12" cy="12" r="3"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3M5.3 5.3l2.1 2.1M16.6 16.6l2.1 2.1M5.3 18.7l2.1-2.1M16.6 7.4l2.1-2.1"/>',
		'wind'     => '<path d="M3 8h11a3 3 0 1 0-3-3M3 12h16a3 3 0 1 1-3 3M3 16h7a2.5 2.5 0 1 1-2.5 2.5"/>',
		'shield'   => '<path d="M12 3l7 3v5c0 4.5-3 8.2-7 10-4-1.8-7-5.5-7-10V6l7-3z"/><path d="M9 12l2.2 2.2L15.5 10"/>',
		'package'  => '<path d="M21 8l-9-5-9 5v8l9 5 9-5V8z"/><path d="M3.3 7.5L12 12.5l8.7-5M12 12.5V21"/>',
		'snow'     => '<path d="M12 2v20M4.9 7l14.2 10M4.9 17L19.1 7"/>',
		'thermo'   => '<path d="M14 14.8V5a2 2 0 1 0-4 0v9.8a4 4 0 1 0 4 0z"/>',
		'flame'    => '<path d="M12 3c1 3.5 5 5.5 5 10a5 5 0 0 1-10 0c0-2 1-3.2 2-4.2.3 1.4 1 2 1.6 2.3C10.2 8.5 10.8 5.5 12 3z"/>',
		'layers'   => '<path d="M12 3l9 5-9 5-9-5 9-5z"/><path d="M3 13l9 5 9-5M3 17.5l9 5 9-5"/>',
		'repeat'   => '<path d="M17 2l4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14M7 22l-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/>',
	);

	public static function svg( $name ): string {
		$p = self::PATHS[ $name ] ?? self::PATHS['more'];
		return '<svg class="hvx-i" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
	}

	/** A generic icon for a category, picked from its name; unknown names cycle through a small set so neighbours differ. */
	public static function for_category( $name, int $i = 0 ): string {
		$n     = strtolower( html_entity_decode( (string) $name ) );
		$rules = array(
			'shield'   => array( 'plan', 'warranty', 'protect' ),
			'package'  => array( 'package', 'bundle', 'combo', 'pack' ),
			'sparkle'  => array( 'clean', 'wash', 'hygiene' ),
			'wrench'   => array( 'install', 'repair', 'fault', 'fix' ),
			'building' => array( 'commercial', 'industrial', 'office', 'building' ),
			'gear'     => array( 'equipment', 'part', 'accessor', 'kit', 'tool' ),
			'wind'     => array( 'air', 'ventil', 'purif', 'duct', 'filter' ),
			'snow'     => array( 'refriger', 'cool', 'chill', 'freez' ),
			'thermo'   => array( 'smart', 'thermostat', 'control', 'sensor' ),
			'flame'    => array( 'heat', 'furnace', 'boiler' ),
			'repeat'   => array( 'subscri', 'recurring', 'member' ),
		);
		foreach ( $rules as $icon => $words ) {
			foreach ( $words as $w ) {
				if ( false !== strpos( $n, $w ) ) {
					return self::svg( $icon );
				}
			}
		}
		$cycle = array( 'layers', 'tag', 'grid', 'gear', 'sparkle', 'package' );
		return self::svg( $cycle[ $i % count( $cycle ) ] );
	}
}
