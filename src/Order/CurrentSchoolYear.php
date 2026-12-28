<?php

namespace App\Order;

use Symfony\Component\Clock\ClockInterface;

/**
 * The settings contain the school year parents order for, which is the next one from spring on. Whether an order is
 * still in use depends on the date.
 */
readonly class CurrentSchoolYear {

    private const int FirstMonth = 8;

    public function __construct(
        private ClockInterface $clock
    ) { }

    /**
     * @return int The first year of the school year, so 2026 stands for 2026/27.
     */
    public function get(): int {
        $now = $this->clock->now();
        $year = (int)$now->format('Y');

        return (int)$now->format('n') >= self::FirstMonth ? $year : $year - 1;
    }
}
