<?php

namespace App\Utils;

class DistanceUtils {

    /**
     * The software of the school calculates with one decimal place, so both come to the same result at a minimum
     * distance. 0 means that no distance is known or confirmed, so a very short one must not become 0.
     */
    public static function round(float $distance): float {
        return $distance > 0 ? max(0.1, round($distance, 1)) : $distance;
    }
}
