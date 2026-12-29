<?php
namespace HVACB\Admin;

use HVACB\Core\RegionProfile;
use HVACB\Support\Currency;

defined('ABSPATH') || exit;

/** A transparent starting estimate that never needs any historical bookings. */
final class LoyaltyPresetEstimate {
    public static function suggest(array $services): array {
        $prices = array();
        foreach ($services as $service) {
            $stored = (int) ($service['price'] ?? 0);
            if ($stored > 0) { $prices[] = $stored / (10 ** Currency::decimals());
            }
        }
        if ($prices) {
            sort($prices, SORT_NUMERIC);
            $count = count($prices);
            $middle = intdiv($count, 2);
            $median = $count % 2 ? $prices[$middle] : ($prices[$middle-1] + $prices[$middle]) / 2;
            return array(
                'amount' => max(1, min(10000000, round($median, 2))),
                'source' => 'catalogue',
                'hint' => 'Starting estimate based on the median price of your published one-time products/services, not customer bookings. Adjust for your usual order size.'
            );
        }
        return array(
            'amount' => max(1, min(10000000, round(RegionProfile::scale_money(3000, 1), 2))),
            'source' => 'example',
            'hint' => 'Illustrative starting amount for a new business with no published one-time products/services. Enter the typical booking value you expect; no booking history is required.'
        );
    }
}
