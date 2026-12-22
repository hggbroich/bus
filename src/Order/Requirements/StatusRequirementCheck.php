<?php

namespace App\Order\Requirements;

use App\Entity\Student;
use App\Settings\OrderSettings;
use Override;

/**
 * Students who left the school may still be assigned to their parents. Without a configured status everyone can order.
 */
readonly class StatusRequirementCheck implements CheckInterface {

    public function __construct(
        private OrderSettings $orderSettings
    ) {

    }

    #[Override]
    public function check(Student $student): array {
        if(count($this->orderSettings->requiredStatusForOrder) === 0 || in_array($student->getStatus(), $this->orderSettings->requiredStatusForOrder, true)) {
            return [ ];
        }

        return [
            new Violation('orders.requirements.checks.status')
        ];
    }
}
