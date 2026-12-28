<?php

namespace App\Profile\Checks;

use App\Entity\Student;
use App\Profile\ProfileCheckerInterface;
use App\Profile\Violation;
use Override;

readonly class DistanceToSchoolChecker implements ProfileCheckerInterface {

    public const string MessageKey = 'profile.checks.distance_school';

    #[Override]
    public function check(Student $student): Violation|null {
        // Parents need not enter a distance the school knows already
        if($student->getDistanceToSchool() > 0 || $student->isDistanceToSchoolConfirmed()) {
            return null;
        }

        return new Violation(self::MessageKey);
    }
}
