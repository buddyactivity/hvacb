<?php
namespace HVACB\Profiles;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Industry presets for service profiles. Only industries listed here have profiles; every other industry has none.
 * Field flags: capture = may be asked at booking, map = can be set per service in the settings.
 */
final class ProfileTypes {

	/**
	 * The preset types with the owner's own wording applied. Wording (Business > Wording) renames the unit
	 * and every field of the active industry's type; the stored keys never change, so data is unaffected.
	 *
	 * @return array<string,array> industry => profile type
	 */
	public static function all(): array {
		$types = self::base();
		if ( ! function_exists( 'wp_cache_get' ) ) {
			return $types; // outside WordPress (unit tests): the starting words
		}
		$industry = \HVACB\Core\BusinessContext::type();
		if ( ! isset( $types[ $industry ] ) ) {
			return $types;
		}
		$words = \HVACB\Core\TerminologyRegistry::resolved();
		$type  = $types[ $industry ];
		$unit  = $words[ self::term( $type, 'unit' ) ] ?? array();
		if ( ! empty( $unit['singular'] ) ) {
			$type['noun']   = (string) $unit['singular'];
			$type['plural'] = (string) ( $unit['plural'] ?? $unit['singular'] );
		}
		foreach ( $type['fields'] as $key => $field ) {
			$label = trim( (string) ( $words[ self::term( $type, $key ) ]['value'] ?? '' ) );
			if ( '' !== $label ) {
				$type['fields'][ $key ]['label'] = $label;
			}
		}
		$types[ $industry ] = $type;
		return $types;
	}

	/** The Wording key of the unit ("unit") or of one field. Namespaced by type so switching industry never leaks a label. */
	public static function term( array $type, string $field ): string {
		return 'pf_' . $type['key'] . '_' . $field;
	}

	/**
	 * What Wording may rename for one industry, with the starting words. Empty when the industry has no profile type.
	 *
	 * @return array<string,array> wording key => label, default (noun terms carry singular and plural)
	 */
	public static function wording( string $industry ): array {
		$type = self::base()[ $industry ] ?? null;
		if ( ! $type ) {
			return array();
		}
		$out = array( self::term( $type, 'unit' ) => array( 'label' => __( 'The unit itself', 'hvacb' ), 'noun' => true, 'default' => array( 'singular' => $type['noun'], 'plural' => $type['plural'] ) ) );
		foreach ( $type['fields'] as $key => $field ) {
			$out[ self::term( $type, $key ) ] = array( 'label' => $field['label'], 'noun' => false, 'default' => array( 'value' => $field['label'] ) );
		}
		return $out;
	}

	/** @return array<string,array> industry => profile type, in the starting words */
	public static function base(): array {
		$types = array(
			'hvac'         => array(
				'key' => 'ac', 'noun' => __( 'AC', 'hvacb' ), 'plural' => __( 'ACs', 'hvacb' ),
				'fields' => array(
					'ac_type'  => array( 'label' => __( 'AC type', 'hvacb' ), 'type' => 'choice', 'capture' => true, 'map' => 'product', 'match' => true,
						'options' => array( 'split' => __( 'Split', 'hvacb' ), 'window' => __( 'Window', 'hvacb' ), 'cassette' => __( 'Cassette', 'hvacb' ), 'other' => __( 'Other', 'hvacb' ) ) ),
					'capacity' => array( 'label' => __( 'Capacity', 'hvacb' ), 'type' => 'text', 'capture' => true, 'map' => 'variant' ),
					'brand'    => array( 'label' => __( 'Brand', 'hvacb' ), 'type' => 'text' ),
					'model'    => array( 'label' => __( 'Model', 'hvacb' ), 'type' => 'text' ),
					'serial'   => array( 'label' => __( 'Serial number', 'hvacb' ), 'type' => 'text' ),
					'maker_warranty' => array( 'label' => __( "Maker's warranty ends", 'hvacb' ), 'type' => 'date' ),
					'note'     => array( 'label' => __( 'Staff note', 'hvacb' ), 'type' => 'text', 'private' => true ),
				),
				'title' => array( 'ac_type', 'capacity' ),
			),
			'automotive'   => array(
				'key' => 'vehicle', 'noun' => __( 'vehicle', 'hvacb' ), 'plural' => __( 'Vehicles', 'hvacb' ),
				'fields' => array(
					'registration' => array( 'label' => __( 'Registration number', 'hvacb' ), 'type' => 'text', 'capture' => true ),
					'make_model'   => array( 'label' => __( 'Make and model', 'hvacb' ), 'type' => 'text', 'capture' => true ),
					'year'         => array( 'label' => __( 'Year', 'hvacb' ), 'type' => 'number' ),
					'fuel'         => array( 'label' => __( 'Fuel type', 'hvacb' ), 'type' => 'choice', 'map' => 'product',
						'options' => array( 'petrol' => __( 'Petrol / gasoline', 'hvacb' ), 'diesel' => __( 'Diesel', 'hvacb' ), 'electric' => __( 'Electric', 'hvacb' ), 'hybrid' => __( 'Hybrid', 'hvacb' ), 'other' => __( 'Other', 'hvacb' ) ) ),
					'insurance_expiry' => array( 'label' => __( 'Insurance valid until', 'hvacb' ), 'type' => 'date' ),
					'emission_expiry'  => array( 'label' => __( 'Emissions test valid until', 'hvacb' ), 'type' => 'date' ),
					'note'         => array( 'label' => __( 'Staff note', 'hvacb' ), 'type' => 'text', 'private' => true ),
				),
				'title' => array( 'make_model', 'registration' ),
			),
			'pet-services' => array(
				'key' => 'pet', 'noun' => __( 'pet', 'hvacb' ), 'plural' => __( 'Pets', 'hvacb' ),
				'fields' => array(
					'name'        => array( 'label' => __( 'Pet name', 'hvacb' ), 'type' => 'text', 'capture' => true ),
					'species'     => array( 'label' => __( 'Species', 'hvacb' ), 'type' => 'choice', 'capture' => true, 'map' => 'product', 'match' => true,
						'options' => array( 'dog' => __( 'Dog', 'hvacb' ), 'cat' => __( 'Cat', 'hvacb' ), 'other' => __( 'Other', 'hvacb' ) ) ),
					'allergies'   => array( 'label' => __( 'Allergies', 'hvacb' ), 'type' => 'text', 'capture' => true ),
					'breed'       => array( 'label' => __( 'Breed', 'hvacb' ), 'type' => 'text' ),
					'vaccination_due' => array( 'label' => __( 'Vaccination due', 'hvacb' ), 'type' => 'date' ),
					'temperament' => array( 'label' => __( 'Temperament', 'hvacb' ), 'type' => 'text', 'private' => true ),
					'vaccinated'  => array( 'label' => __( 'Vaccinated', 'hvacb' ), 'type' => 'choice', 'options' => array( 'yes' => __( 'Yes', 'hvacb' ), 'no' => __( 'No', 'hvacb' ), 'unknown' => __( 'Not known', 'hvacb' ) ) ),
				),
				'title' => array( 'name', 'species' ),
			),
			// Pest control: a customer may have a home and a shop, each treated and followed up on its own.
			'pest-control' => array(
				'key' => 'property', 'noun' => __( 'property', 'hvacb' ), 'plural' => __( 'Properties', 'hvacb' ),
				'fields' => array(
					'property_type' => array( 'label' => __( 'Property type', 'hvacb' ), 'type' => 'choice', 'capture' => true, 'match' => true,
						'options' => array( 'home' => __( 'Home', 'hvacb' ), 'apartment' => __( 'Apartment', 'hvacb' ), 'shop' => __( 'Shop', 'hvacb' ), 'office' => __( 'Office', 'hvacb' ), 'warehouse' => __( 'Warehouse', 'hvacb' ), 'other' => __( 'Other', 'hvacb' ) ) ),
					'size'          => array( 'label' => __( 'Size', 'hvacb' ), 'type' => 'text', 'capture' => true, 'map' => 'variant' ),
					'access_note'   => array( 'label' => __( 'Access note', 'hvacb' ), 'type' => 'text', 'private' => true ),
				),
				'title' => array( 'property_type', 'size' ),
			),
		);
		$types['pet-clinic'] = $types['pet-services']; // same pet profile; no clinical records are kept
		return $types;
	}

	public static function for_industry( string $industry ): ?array {
		return self::all()[ $industry ] ?? null;
	}

	public static function by_key( string $key ): ?array {
		foreach ( self::all() as $type ) {
			if ( $type['key'] === $key ) {
				return $type;
			}
		}
		return null;
	}
}
