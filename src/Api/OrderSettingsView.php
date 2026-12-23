<?php

namespace App\Api;

use App\Settings\OrderSettings;
use ReflectionClass;

/**
 * The rules of the portal as the API shows them, in reading as well as after a change.
 */
readonly class OrderSettingsView {

    public function __construct(
        private Checksum $checksum
    ) { }

    /**
     * @return array<string, mixed>
     */
    public function create(OrderSettings $settings): array {
        return [
            'schoolYear' => $settings->schoolYear,
            'windowStart' => $settings->windowStart,
            'windowEnd' => $settings->windowEnd,
            'checkWindowStart' => $settings->checkWindowStart,
            'checkWindowEnd' => $settings->checkWindowEnd,
            'effectiveDate' => $settings->effectiveDate,
            'legalAge' => $settings->legalAge,
            'minimumDistanceSekI' => $settings->minimumDistanceSekI,
            'minimumDistanceSekII' => $settings->minimumDistanceSekII,
            'sekIIGrades' => array_values($settings->sekIIGrades),
            'requiredStatusForOrder' => array_values($settings->requiredStatusForOrder),
            'followUpStrategy' => new ReflectionClass($settings->followUpStrategy)->getShortName(),
            'assignmentStrategy' => new ReflectionClass($settings->assignmentStrategy)->getShortName(),
            'school' => $settings->school,
            'checksum' => $this->checksum->forOrderSettings($settings)
        ];
    }
}
