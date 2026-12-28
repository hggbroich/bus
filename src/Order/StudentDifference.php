<?php

namespace App\Order;

readonly class StudentDifference {

    /**
     * @param string|null $valueOfOrder Null if only the student has a value.
     */
    public function __construct(
        public string $label,
        public string|null $valueOfOrder,
        public string $valueOfStudent
    ) { }
}
