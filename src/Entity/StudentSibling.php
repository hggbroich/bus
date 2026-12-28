<?php

namespace App\Entity;

use DateTime;
use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Override;
use Stringable;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextFactoryInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[Auditable]
#[ORM\Entity]
class StudentSibling implements Stringable {

    public const string STUDENT_AT_SCHOOL_VALIDATION_GROUP = 'student_at_school';
    public const string STUDENT_NOT_AT_SCHOOL_VALIDATION_GROUP = 'student_not_at_school';


    use IdTrait;

    #[ORM\ManyToOne(targetEntity: Order::class, cascade: ['persist'], inversedBy: 'siblings')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private Order|null $order = null;

    #[ORM\ManyToOne(targetEntity: Student::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    #[Assert\NotNull(groups: [ self::STUDENT_AT_SCHOOL_VALIDATION_GROUP])]
    #[Assert\IsNull(groups: [ self::STUDENT_NOT_AT_SCHOOL_VALIDATION_GROUP ])]
    private Student|null $studentAtSchool = null;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string|null $firstname = null;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string|null $lastname = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    #[Assert\NotNull]
    private DateTime|null $birthday = null;

    #[ORM\ManyToOne(targetEntity: School::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Assert\IsNull(groups: [ self::STUDENT_AT_SCHOOL_VALIDATION_GROUP])]
    #[Assert\NotNull(groups: [ self::STUDENT_NOT_AT_SCHOOL_VALIDATION_GROUP ])]
    private School|null $school = null;

    public function getOrder(): ?Order {
        return $this->order;
    }

    public function setOrder(?Order $order): StudentSibling {
        $this->order = $order;
        return $this;
    }

    public function getStudentAtSchool(): ?Student {
        return $this->studentAtSchool;
    }

    public function setStudentAtSchool(?Student $studentAtSchool): StudentSibling {
        $this->studentAtSchool = $studentAtSchool;
        return $this;
    }

    public function getFirstname(): ?string {
        if($this->firstname === null && $this->studentAtSchool !== null) {
            $this->setFirstname($this->studentAtSchool->getFirstname());
        }

        return $this->firstname;
    }

    public function setFirstname(string|null $firstname): StudentSibling {
        $this->firstname = $firstname;
        return $this;
    }

    public function getLastname(): ?string {
        if($this->lastname === null && $this->studentAtSchool !== null) {
            $this->setLastname($this->studentAtSchool->getLastname());
        }

        return $this->lastname;
    }

    public function setLastname(string|null $lastname): StudentSibling {
        $this->lastname = $lastname;
        return $this;
    }

    public function getBirthday(): ?DateTime {
        if($this->birthday === null && $this->studentAtSchool !== null) {
            $this->setBirthday($this->studentAtSchool->getBirthday());
        }

        return $this->birthday;
    }

    public function setBirthday(?DateTime $birthday): StudentSibling {
        $this->birthday = $birthday;
        return $this;
    }

    public function getSchool(): ?School {
        return $this->school;
    }

    public function setSchool(?School $school): StudentSibling {
        $this->school = $school;
        return $this;
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context, mixed $payload): void {
        $groups = [
            $this->getStudentAtSchool() === null ? self::STUDENT_NOT_AT_SCHOOL_VALIDATION_GROUP : self::STUDENT_AT_SCHOOL_VALIDATION_GROUP
        ];

        $validator = $context->getValidator();
        $violations = $validator->validate($this, null, $groups);

        foreach($violations as $violation) {
            $context
                ->buildViolation($violation->getMessage(), $violation->getParameters())
                ->atPath($violation->getPropertyPath())
                ->addViolation();
        }

    }

    /**
     * A sibling who moves from another school to this one is still listed by name and birthday in earlier orders, so
     * these identify the student as well.
     */
    public function refersTo(Student $student): bool {
        if($this->studentAtSchool !== null) {
            return $this->studentAtSchool->getId() === $student->getId();
        }

        return $this->hasNameAndBirthday($student->getFirstname(), $student->getLastname(), $student->getBirthday());
    }

    public function isSameChildAs(StudentSibling $other): bool {
        if($other->studentAtSchool !== null) {
            return $this->refersTo($other->studentAtSchool);
        }

        if($this->studentAtSchool !== null) {
            return $other->refersTo($this->studentAtSchool);
        }

        return $this->hasNameAndBirthday($other->firstname, $other->lastname, $other->birthday);
    }

    private function hasNameAndBirthday(string|null $firstname, string|null $lastname, DateTime|null $birthday): bool {
        return mb_strtolower(trim((string)$this->firstname)) === mb_strtolower(trim((string)$firstname))
            && mb_strtolower(trim((string)$this->lastname)) === mb_strtolower(trim((string)$lastname))
            && $this->birthday?->format('Y-m-d') === $birthday?->format('Y-m-d');
    }

    #[Override]
    public function __toString(): string {
        return sprintf('%s, %s (%s) [%s]', $this->getLastname(), $this->getFirstname(), $this->getBirthday()?->format('d.m.Y'), $this->getSchool());
    }
}
