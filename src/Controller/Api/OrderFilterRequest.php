<?php

namespace App\Controller\Api;

use DateTime;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Orders are read either by the time they were placed or by their school year. Orders for the next school year are
 * placed while others still come in for the current one, so a range of time cannot tell them apart.
 */
readonly class OrderFilterRequest {
    public function __construct(
        #[Assert\When('this.schoolYear === null', constraints: [ new Assert\NotNull() ], otherwise: [ new Assert\IsNull() ])]
        public DateTime|null $start = null,

        #[Assert\When('this.schoolYear === null', constraints: [ new Assert\NotNull() ], otherwise: [ new Assert\IsNull() ])]
        #[Assert\GreaterThanOrEqual(propertyPath: 'start')]
        public DateTime|null $end = null,

        /**
         * The first year of the school year, so 2026 stands for 2026/27.
         */
        #[Assert\Range(min: 2000, max: 2099)]
        public int|null $schoolYear = null
    ) { }
}
