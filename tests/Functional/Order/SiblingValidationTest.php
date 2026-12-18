<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Entity\StudentSibling;
use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Each sibling counts for the ticket, so an order lists neither the student nor a sibling twice.
 */
class SiblingValidationTest extends FunctionalTestCase {

    public function testListedSiblingsAreValid(): void {
        $this->assertSame([ ], $this->siblingViolations($this->createOrder('90001', '90002')));
    }

    public function testStudentListedAsOwnSiblingIsReported(): void {
        $order = $this->createOrder('90001', '90001');

        $this->assertSame([ 'siblings[0].studentAtSchool' => 'The student cannot be listed as their own sibling.' ], $this->siblingViolations($order));
    }

    public function testStudentListedFromOtherSchoolAsOwnSiblingIsReported(): void {
        $order = $this->createOrder('90001', null);
        $order->addSibling($this->siblingAtOtherSchool('90001'));

        $this->assertSame([ 'siblings[0].firstname' => 'The student cannot be listed as their own sibling.' ], $this->siblingViolations($order));
    }

    public function testSiblingListedTwiceIsReported(): void {
        $order = $this->createOrder('90001', '90002');
        $sibling = $this->findStudent('90002');
        $order->addSibling(
            new StudentSibling()
                ->setStudentAtSchool($sibling)
                ->setFirstname($sibling->getFirstname())
                ->setLastname($sibling->getLastname())
                ->setBirthday($sibling->getBirthday())
        );

        $this->assertSame([ 'siblings[1].studentAtSchool' => 'The sibling is listed more than once.' ], $this->siblingViolations($order));
    }

    public function testSiblingListedAlsoFromOtherSchoolIsReported(): void {
        $order = $this->createOrder('90001', '90002');
        $order->addSibling($this->siblingAtOtherSchool('90002'));

        $this->assertSame([ 'siblings[1].firstname' => 'The sibling is listed more than once.' ], $this->siblingViolations($order));
    }

    private function siblingAtOtherSchool(string $externalId): StudentSibling {
        $student = $this->findStudent($externalId);

        return new StudentSibling()
            ->setFirstname(strtoupper($student->getFirstname()))
            ->setLastname($student->getLastname())
            ->setBirthday($student->getBirthday());
    }

    /**
     * @return array<string, string>
     */
    private function siblingViolations(Order $order): array {
        $violations = [ ];

        foreach(self::getContainer()->get(ValidatorInterface::class)->validate($order) as $violation) {
            if(str_starts_with($violation->getPropertyPath(), 'siblings[') && $violation->getMessageTemplate() !== null && str_contains($violation->getMessageTemplate(), 'sibling')) {
                $violations[$violation->getPropertyPath()] = $violation->getMessageTemplate();
            }
        }

        return $violations;
    }
}
