<?php

namespace App\Order;

use App\Settings\OrderSettings;
use Symfony\Component\Clock\ClockInterface;

/**
 * Orders for the school year in the settings can be placed and continued in this time only.
 */
readonly class OrderWindow {

    public function __construct(
        private OrderSettings $orderSettings,
        private ClockInterface $clock
    ) { }

    public function isOpen(): bool {
        if($this->orderSettings->windowStart === null || $this->orderSettings->windowEnd === null || $this->orderSettings->schoolYear === null) {
            return false;
        }

        $now = $this->clock->now();

        return $this->orderSettings->windowStart <= $now && $now <= $this->orderSettings->windowEnd;
    }
}
