<?php

namespace App\Api;

use App\ApiResource\SiblingUpdate;
use App\Entity\Order;
use App\Entity\StudentSibling;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\Unique;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Replaces the siblings of an order by the list sent. An entry that stays keeps its id, so the history of the entry stays
 * with it. Each entry is checked as the portal checks siblings, and errors name the position in the list sent.
 */
readonly class SiblingsChanger {

    private const array ApiFields = [
        'studentAtSchool' => 'studentAtSchoolExternalId',
        'school' => 'schoolNumber'
    ];

    public function __construct(
        private ReferenceResolver $resolver,
        private ValidatorInterface $validator
    ) {

    }

    /**
     * @param SiblingUpdate[] $updates
     */
    public function apply(array $updates, Order $order): ConstraintViolationListInterface {
        $violations = new ConstraintViolationList();
        $existing = [ ];

        foreach($order->getSiblings() as $sibling) {
            $existing[$sibling->getId()] = $sibling;
        }

        /** @var array<int, StudentSibling> $listed */
        $listed = [ ];
        $faulty = [ ];

        foreach(array_values($updates) as $index => $update) {
            $path = sprintf('siblings[%d]', $index);
            $sibling = new StudentSibling();

            if($update->id !== null) {
                $sibling = $existing[$update->id] ?? null;

                if($sibling === null) {
                    $violations->add(ApiValues::violation('Diesen Eintrag gibt es in dieser Bestellung nicht.', $path . '.id', Choice::NO_SUCH_CHOICE_ERROR));
                    continue;
                }

                if(in_array($sibling, $listed, true)) {
                    $violations->add(ApiValues::violation('Dieser Eintrag steht mehrfach in der Liste.', $path . '.id', Unique::IS_NOT_UNIQUE));
                    continue;
                }
            }

            if(!$this->fill($sibling, $update, $path, $violations)) {
                $faulty[$index] = true;
            }

            $listed[$index] = $sibling;
        }

        foreach($order->getSiblings()->toArray() as $sibling) {
            if(!in_array($sibling, $listed, true)) {
                $order->removeSibling($sibling);
            }
        }

        foreach($listed as $sibling) {
            if($sibling->getOrder() === null) {
                $order->addSibling($sibling);
            }
        }

        foreach($listed as $index => $sibling) {
            if(!isset($faulty[$index])) {
                $this->validateSibling($sibling, sprintf('siblings[%d]', $index), $violations);
            }
        }

        if(count($violations) === 0) {
            $this->validateList($order, $listed, $violations);
        }

        return $violations;
    }

    /**
     * Each entry is sent whole, so a field missing in it is cleared.
     */
    private function fill(StudentSibling $sibling, SiblingUpdate $update, string $path, ConstraintViolationList $violations): bool {
        $complete = true;

        $sibling->setFirstname($update->firstname === null ? null : StringUtil::trim($update->firstname));
        $sibling->setLastname($update->lastname === null ? null : StringUtil::trim($update->lastname));
        $sibling->setBirthday(null);

        if($update->birthday !== null) {
            $birthday = ApiValues::parseDate($update->birthday);

            if($birthday === null) {
                $violations->add(ApiValues::violation('Bitte ein Datum im Format JJJJ-MM-TT angeben.', $path . '.birthday', Date::INVALID_FORMAT_ERROR));
                $complete = false;
            }

            $sibling->setBirthday($birthday);
        }

        $student = null;
        if($update->studentAtSchoolExternalId !== null) {
            $student = $this->resolver->student($update->studentAtSchoolExternalId, $path . '.studentAtSchoolExternalId', $violations);
            $complete = $complete && $student !== null;
        }

        $school = null;
        if($update->schoolNumber !== null) {
            $school = $this->resolver->school($update->schoolNumber, $path . '.schoolNumber', $violations);
            $complete = $complete && $school !== null;
        }

        $sibling->setStudentAtSchool($student);
        $sibling->setSchool($school);

        return $complete;
    }

    /**
     * Checks the entry as the portal does, but without its callback, which would drop the codes of the violations.
     */
    private function validateSibling(StudentSibling $sibling, string $path, ConstraintViolationList $violations): void {
        $group = $sibling->getStudentAtSchool() === null ? StudentSibling::STUDENT_NOT_AT_SCHOOL_VALIDATION_GROUP : StudentSibling::STUDENT_AT_SCHOOL_VALIDATION_GROUP;

        $found = [
            ...$this->validator->validateProperty($sibling, 'firstname'),
            ...$this->validator->validateProperty($sibling, 'lastname'),
            ...$this->validator->validateProperty($sibling, 'birthday'),
            ...$this->validator->validate($sibling, null, [ $group ])
        ];

        foreach($found as $violation) {
            $field = $violation->getPropertyPath();
            $violations->add(ApiValues::violation((string)$violation->getMessage(), sprintf('%s.%s', $path, self::ApiFields[$field] ?? $field), $violation->getCode()));
        }
    }

    /**
     * Neither the student nor a sibling listed twice may count for the ticket. The order reports these by the keys of its
     * collection, so they are turned into positions in the list sent.
     *
     * @param array<int, StudentSibling> $listed
     */
    private function validateList(Order $order, array $listed, ConstraintViolationList $violations): void {
        $positions = [ ];

        foreach($order->getSiblings() as $key => $sibling) {
            $positions[$key] = array_search($sibling, $listed, true);
        }

        $found = $this->validator->validate($order, new Callback(function(Order $order, ExecutionContextInterface $context): void {
            $order->validateSiblings($context);
        }));

        foreach($found as $violation) {
            $path = $violation->getPropertyPath();

            if(preg_match('/^siblings\[(\d+)\]\.(\w+)$/', $path, $match) === 1) {
                $path = sprintf('siblings[%d].%s', $positions[(int)$match[1]], self::ApiFields[$match[2]] ?? $match[2]);
            }

            $violations->add(ApiValues::violation((string)$violation->getMessage(), $path, $violation->getCode()));
        }
    }
}
