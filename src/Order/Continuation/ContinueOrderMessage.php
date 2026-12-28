<?php

namespace App\Order\Continuation;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage('async')]
readonly class ContinueOrderMessage {

    /**
     * @param int $orderId
     * @param string[] $ignoreGrades
     * @param int $schoolYear school year of the new order, fixed when the continuation starts
     */
    public function __construct(
        public int $orderId,
        public array $ignoreGrades,
        public int $schoolYear
    ) { }
}
