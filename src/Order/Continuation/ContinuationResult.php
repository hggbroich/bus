<?php

namespace App\Order\Continuation;

use App\Order\Requirements\Violation;

readonly class ContinuationResult {

    /**
     * @param Violation[] $reasons Why the order is not continued.
     */
    public function __construct(
        public ContinuationState $state,
        public array $reasons = [ ]
    ) { }
}
