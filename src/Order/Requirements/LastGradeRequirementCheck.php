<?php

namespace App\Order\Requirements;

use App\Entity\Student;
use App\Grade\Followup\FollowupGradeResolver;
use Override;

/**
 * Tickets are ordered for the next school year, in which students of the last grade have left the school.
 */
readonly class LastGradeRequirementCheck implements CheckInterface {

    public function __construct(
        private FollowupGradeResolver $followUpGradeResolver
    ) {

    }

    #[Override]
    public function check(Student $student): array {
        if($student->getGrade() === null || $this->followUpGradeResolver->resolveFollowupGrade($student->getGrade()) !== null) {
            return [ ];
        }

        return [
            new Violation('orders.requirements.checks.last_grade', [
                '%grade%' => $student->getGrade()
            ])
        ];
    }
}
