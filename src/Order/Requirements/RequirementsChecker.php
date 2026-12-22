<?php

namespace App\Order\Requirements;

use App\Entity\Student;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

readonly class RequirementsChecker {

    /**
     * @param CheckInterface[] $checks
     */
    public function __construct(
        #[AutowireIterator(CheckInterface::AUTOCONFIGURE_TAG)] private iterable $checks
    ) { }

    /**
     * @param class-string<CheckInterface>[] $except Checks that do not apply.
     */
    public function check(Student $student, array $except = [ ]): ViolationList {
        $violations = [ ];

        foreach($this->checks as $check) {
            if(in_array($check::class, $except, true)) {
                continue;
            }

            $violations = array_merge(
                $violations,
                $check->check($student)
            );
        }

        return new ViolationList($violations);
    }
}
