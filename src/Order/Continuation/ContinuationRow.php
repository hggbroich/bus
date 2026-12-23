<?php

namespace App\Order\Continuation;

use App\Entity\Order;

readonly class ContinuationRow {

    public function __construct(
        public Order $previousOrder,
        public Order|null $newOrder,
        public ContinuationResult $result
    ) { }
}
