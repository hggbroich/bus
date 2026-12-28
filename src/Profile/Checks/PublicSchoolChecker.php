<?php

namespace App\Profile\Checks;

use App\Entity\Student;
use App\Profile\ProfileCheckerInterface;
use App\Profile\Violation;
use Override;

readonly class PublicSchoolChecker implements ProfileCheckerInterface {

    public const string MessageKey = 'profile.checks.public_school';
    public const string NoPublicGymnasiumMessageKey = 'profile.checks.public_school_no_gymnasium';

    #[Override]
    public function check(Student $student): Violation|null {
        if($student->getPublicSchool() === null) {
            return new Violation(self::MessageKey);
        }

        if($student->getPublicSchool()->isKnownToBeNoPublicGymnasium()) {
            return new Violation(self::NoPublicGymnasiumMessageKey);
        }

        return null;
    }
}
