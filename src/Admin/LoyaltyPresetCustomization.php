<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Edit a generated loyalty preset BEFORE applying it.
 * A preset fixes the earning event/award type by strategy, but the owner controls
 * points policy, reward amounts, thresholds, names, frequencies and validity.
 * This function is pure: it never saves, enables, or issues a benefit.
 */
final class LoyaltyPresetCustomization {
    private static function number( $raw, float $min, float $max, string $label ) {
        if ( ! is_scalar( $raw ) || ! is_numeric( (string) $raw ) ) {
            return new \WP_Error( 'preset_custom_invalid', $label . ' must be a valid number.' );
        }
        $value = (float) $raw;
        if ( ! is_finite( $value ) || $value < $min || $value > $max ) {
            return new \WP_Error( 'preset_custom_invalid', $label . ' is outside the allowed range.' );
        }
        return $value;
    }

    private static function integer( $raw, int $min, int $max, string $label ) {
        if ( ! is_scalar( $raw ) || ! preg_match( '/^\d+$/D', trim( (string) $raw ) ) ) {
            return new \WP_Error( 'preset_custom_invalid', $label . ' must be a whole number.' );
        }
        $value = (int) $raw;
        if ( $value < $min || $value > $max ) {
            return new \WP_Error( 'preset_custom_invalid', $label . ' is outside the allowed range.' );
        }
        return $value;
    }

    /** @return array|\WP_Error full, server-approved preview; unknown fields ignored. */
    public static function customize( array $preview, array $input ) {
        $program = $preview['program'];
        foreach ( array(
            'preset_rate' => array( 'earning_percentage', 0, 100, 'Points earning percentage' ),
        ) as $name => $spec ) {
            if ( ! array_key_exists( $name, $input ) ) { continue;
            }
            $val = self::number( $input[ $name ], $spec[1], $spec[2], $spec[3] );
            if ( is_wp_error( $val ) ) { return $val;
            }
            $program[ $spec[0] ] = $val;
        }
        foreach ( array(
            'preset_redeem_percent' => array( 'redeem_percentage', 0, 100, 'Points redemption limit' ),
            'preset_points_expiry' => array( 'points_expiry_days', 0, 3650, 'Points expiry' ),
        ) as $name => $spec ) {
            if ( ! array_key_exists( $name, $input ) ) { continue;
            }
            $val = self::integer( $input[ $name ], $spec[1], $spec[2], $spec[3] );
            if ( is_wp_error( $val ) ) { return $val;
            }
            $program[ $spec[0] ] = $val;
        }
        $preview['program'] = $program;

        if ( ! array_key_exists( 'preset_offer', $input ) ) { return $preview;
        }
        if ( ! is_array( $input['preset_offer'] ) ||
            count( $input['preset_offer'] ) !== count( $preview['offers'] ) ) {
            return new \WP_Error( 'preset_custom_invalid', 'The offer editor was changed. Refresh the preset and try again.' );
        }

        foreach ( $preview['offers'] as $index => &$offer ) {
            $changed = $input['preset_offer'][ $index ] ?? null;
            if ( ! is_array( $changed ) ) {
                return new \WP_Error( 'preset_custom_invalid', 'A reward is missing from the editor.' );
            }
            if ( array_key_exists( 'title', $changed ) ) {
                if ( ! is_scalar( $changed['title'] ) ) {
                    return new \WP_Error( 'preset_custom_invalid', 'Reward title is invalid.' );
                }
                $title = sanitize_text_field( (string) $changed['title'] );
                if ( '' === $title || strlen( $title ) > 120 ) {
                    return new \WP_Error( 'preset_custom_invalid', 'Reward title must contain 1–120 characters.' );
                }
                $offer['title'] = $title;
            }
            $fields = array();
            switch ( $offer['kind'] ) {
                case 'amount':
                    $fields['amount'] = array( 'float', 0.01, 10000000 );
                    break;
                case 'points':
                    $fields['points'] = array( 'int', 1, 100000 );
                    break;
                case 'percentage':
                    $fields['percent'] = array( 'float', 0.1, 100 );
                    $fields['max_discount'] = array( 'float', 0.01, 10000000 );
                    break;
            }
            if ( in_array( $offer['trigger'], array( 'spend', 'first_booking' ), true ) ) {
                $fields['min_amount'] = array( 'float', 0.01, 10000000 );
            }
            if ( in_array( $offer['trigger'], array( 'visit', 'service_visits' ), true ) ) {
                $fields['visit'] = array( 'int', 1, 1000 );
                $fields['every'] = array( 'int', 0, 1000 );
            }
            if ( 'first_booking' !== $offer['trigger'] ) {
                $fields['max_per_customer'] = array( 'int', 0, 500 );
            }
            if ( 'points' !== $offer['kind'] && 'first_booking' !== $offer['trigger'] ) {
                $fields['valid_days'] = array( 'int', 0, 3650 );
            }
            foreach ( $fields as $field => $spec ) {
                if ( ! array_key_exists( $field, $changed ) ) { continue;
                }
                $label = $offer['title'] . ' — ' . $field;
                $value = 'float' === $spec[0]
                    ? self::number( $changed[$field], $spec[1], $spec[2], $label )
                    : self::integer( $changed[$field], $spec[1], $spec[2], $label );
                if ( is_wp_error( $value ) ) { return $value;
                }
                $offer[$field] = $value;
            }
            if ( 'first_booking' === $offer['trigger'] ) {
                $offer['max_per_customer'] = 1;
                $offer['valid_days'] = 0;
            }
            $offer['activate_now'] = 0;
        }
        unset( $offer );

        // Spending tiers must remain meaningful and exclusive after editing.
        $last = -1.0;
        $last_award = -1.0;
        foreach ( $preview['offers'] as $offer ) {
            if ( empty( $offer['tier_group'] ) ) { continue;
            }
            if ( (float) $offer['min_amount'] <= $last ) {
                return new \WP_Error( 'preset_custom_invalid',
                    'Spending-tier thresholds must increase from the first tier to the last.' );
            }
            if ( 'amount' === $offer['kind'] && (float) $offer['amount'] <= $last_award ) {
                return new \WP_Error( 'preset_custom_invalid',
                    'Order Value Booster must offer a larger reward at each higher spending tier.' );
            }
            $last_award = 'amount' === $offer['kind'] ? (float) $offer['amount'] : $last_award;
            $last = (float) $offer['min_amount'];
        }
        return $preview;
    }
}
