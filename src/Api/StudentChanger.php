<?php

namespace App\Api;

use App\ApiResource\StudentCreation;
use App\ApiResource\StudentUpdate;
use App\Entity\Gender;
use App\Entity\PaymentInterval;
use App\Entity\Student;
use App\Import\Students\StudentStatus;
use App\Repository\FareLevelRepositoryInterface;
use App\Repository\StudentRepositoryInterface;
use App\Settings\OrderSettings;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Takes the fields sent onto the student and checks them as the portal does. Only fields sent are checked, so data the
 * school leaves alone never stops its change.
 */
readonly class StudentChanger {

    private const array TextFields = [ 'status', 'firstname', 'lastname', 'street', 'city' ];

    private const array OptionalTextFields = [ 'email', 'grade', 'busCompanyCustomerId' ];

    private const array DateFields = [ 'birthday', 'entranceDate', 'leaveDate' ];

    private const array PlainFields = [
        'plz', 'sgb12', 'distanceToSchool', 'distanceToPublicSchool', 'confirmedDistanceToSchool', 'confirmedDistanceToPublicSchool'
    ];

    private const array ApiFields = [
        'stop' => 'stopExternalId',
        'publicSchool' => 'publicSchoolNumber',
        'paymentInterval' => 'paymentIntervalId'
    ];

    public function __construct(
        private ReferenceResolver $resolver,
        private StudentRepositoryInterface $studentRepository,
        private FareLevelRepositoryInterface $fareLevelRepository,
        private OrderSettings $orderSettings,
        private PropertyAccessorInterface $propertyAccessor,
        private ValidatorInterface $validator
    ) {

    }

    public function apply(StudentUpdate|StudentCreation $update, Student $student): ConstraintViolationListInterface {
        $violations = new ConstraintViolationList();
        $changed = [ ];
        $city = $student->getCity();
        $status = $student->getId() === null ? null : $student->getStatus();
        $publicSchool = $student->getPublicSchool();

        foreach(self::TextFields as $field) {
            if(ApiValues::isSent($update, $field)) {
                $this->propertyAccessor->setValue($student, $field, StringUtil::trim($update->$field));
                $changed[] = $field;
            }
        }

        // An empty value clears these, as the reading API shows a missing one as null.
        foreach(self::OptionalTextFields as $field) {
            if(ApiValues::isSent($update, $field)) {
                $value = $update->$field === null ? '' : StringUtil::trim($update->$field);
                $this->propertyAccessor->setValue($student, $field, $value === '' ? null : $value);
                $changed[] = $field;
            }
        }

        foreach(self::DateFields as $field) {
            if(!ApiValues::isSent($update, $field)) {
                continue;
            }

            // Only the leave date may be null, the types of the other fields reject it.
            $date = $update->$field === null ? null : ApiValues::parseDate($update->$field);

            if($update->$field !== null && $date === null) {
                $violations->add(ApiValues::violation('Bitte ein Datum im Format JJJJ-MM-TT angeben.', $field, Date::INVALID_FORMAT_ERROR));
            } else {
                $this->propertyAccessor->setValue($student, $field, $date);
                $changed[] = $field;
            }
        }

        foreach(self::PlainFields as $field) {
            if(!ApiValues::isSent($update, $field)) {
                continue;
            }

            // JSON allows numbers too large for the database, which turn into an infinite float.
            if(is_float($update->$field) && !is_finite($update->$field)) {
                $violations->add(ApiValues::violation('Bitte eine endliche Zahl angeben.', $field, Range::NOT_IN_RANGE_ERROR));
                continue;
            }

            $this->propertyAccessor->setValue($student, $field, $update->$field);
            $changed[] = $field;
        }

        // The import stores a missing house number as empty, and reading shows it so. The school may send it back.
        if(isset($update->houseNumber)) {
            $student->setHouseNumber(StringUtil::trim($update->houseNumber));

            if($student->getHouseNumber() !== '') {
                $changed[] = 'houseNumber';
            }
        }

        if(ApiValues::isSent($update, 'gender')) {
            $gender = Gender::tryFrom($update->gender);

            if($gender === null) {
                $violations->add(ApiValues::violation('Bitte m, f, d oder o angeben.', 'gender', Choice::NO_SUCH_CHOICE_ERROR));
            } else {
                $student->setGender($gender);
            }
        }

        $references = [
            'stopExternalId' => fn(string $externalId) => $this->resolver->stop($externalId, 'stopExternalId', $violations),
            'publicSchoolNumber' => fn(int $schoolNumber) => $this->resolver->school($schoolNumber, 'publicSchoolNumber', $violations),
            'paymentIntervalId' => fn(int $id) => $this->resolver->byId(PaymentInterval::class, $id, 'Diese Zahlweise kennt das Portal nicht.', 'paymentIntervalId', $violations)
        ];

        foreach($references as $apiField => $find) {
            if(!ApiValues::isSent($update, $apiField)) {
                continue;
            }

            // A reference sent as null clears it, a key the portal does not know is reported by the resolver.
            $key = $update->$apiField;
            $value = $key === null ? null : $find($key);

            if($key === null || $value !== null) {
                $this->propertyAccessor->setValue($student, array_search($apiField, self::ApiFields, true), $value);
            }
        }

        foreach($changed as $field) {
            foreach($this->validator->validateProperty($student, $field) as $violation) {
                $violations->add(ApiValues::violation((string)$violation->getMessage(), $field, $violation->getCode()));
            }
        }

        if(ApiValues::isSent($update, 'status') && !in_array($student->getStatus(), [ '', $status ], true) && !$this->isStatusKnown($student->getStatus())) {
            $violations->add(ApiValues::violation('Diesen Status kennt das Portal nicht.', 'status', Choice::NO_SUCH_CHOICE_ERROR));
        }

        // A confirmed distance belongs to the public school it was measured to. Without one sent along, the distance to
        // another school is not confirmed yet.
        if($student->getPublicSchool() !== $publicSchool && !ApiValues::isSent($update, 'confirmedDistanceToPublicSchool')) {
            $student->setConfirmedDistanceToPublicSchool(0.0);
        }

        // A new order and its continuation take over the city and need a fare level for it. The import accepts any city, so
        // one the student has already may be sent back unchanged.
        if($student->getCity() !== $city && $student->getCity() !== '' && $this->fareLevelRepository->findOneByCity($student->getCity()) === null) {
            $violations->add(ApiValues::violation('Für diesen Ort gibt es keine Preisstufe.', 'city', OrderChanger::CITY_WITHOUT_FARE_LEVEL_ERROR));
        }

        if(in_array('email', $changed, true) && !$this->isEmailFree($student)) {
            $violations->add(ApiValues::violation('Diese E-Mail-Adresse hat schon ein anderer Schüler.', 'email', UniqueEntity::NOT_UNIQUE_ERROR));
        }

        return $violations;
    }

    /**
     * Only students with a status chosen in the settings may order, so a misspelled one would exclude the student without
     * notice. The settings may name a status the import does not know.
     */
    private function isStatusKnown(string $status): bool {
        return in_array($status, [ ...StudentStatus::Names, StudentStatus::Unknown, ...$this->orderSettings->requiredStatusForOrder ], true);
    }

    /**
     * The address is unique in the database. A duplicate is reported, as it would fail as a server error otherwise. The
     * database compares the address, so it also finds one that differs only in case.
     */
    private function isEmailFree(Student $student): bool {
        if($student->getEmail() === null) {
            return true;
        }

        $other = $this->studentRepository->findOneByEmail($student->getEmail());

        return $other === null || $other === $student;
    }
}
