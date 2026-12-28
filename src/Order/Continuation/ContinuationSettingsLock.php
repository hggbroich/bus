<?php

namespace App\Order\Continuation;

use App\Settings\OrderSettings;

/**
 * The continuation reads the settings for each order anew. If they changed meanwhile, a part of the orders would be
 * continued with the old values and the rest with the new ones.
 */
readonly class ContinuationSettingsLock {

    private const array Fields = [
        'schoolYear', 'windowStart', 'windowEnd', 'effectiveDate', 'requiredStatusForOrder', 'minimumDistanceSekI',
        'minimumDistanceSekII', 'sekIIGrades', 'followUpStrategy', 'assignmentStrategy'
    ];

    public function __construct(
        private ContinuationQueue $continuationQueue
    ) { }

    public function forbids(OrderSettings $current, OrderSettings $changed): bool {
        return $current->schoolYear !== null
            && $this->readFields($current) != $this->readFields($changed)
            && $this->continuationQueue->countWaiting($current->schoolYear) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function readFields(OrderSettings $settings): array {
        return array_map(fn(string $field): mixed => $settings->$field, self::Fields);
    }
}
