<?php

namespace App\Api;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Settings\OrderSettings;
use DateTime;

/**
 * Lets the API refuse changes based on data that changed since the school read it. The checksum covers what the school
 * may change and what tells it whether to change something, but not the result of the portal's checks or timestamps,
 * as those change without anyone editing the data. Siblings count, as changing them leaves the order row untouched.
 */
readonly class Checksum {

    public function forOrder(Order $order): string {
        $siblings = $order->getSiblings()->toArray();
        usort($siblings, fn(StudentSibling $a, StudentSibling $b): int => $a->getId() <=> $b->getId());

        return $this->hash([
            'schoolYear' => $order->getSchoolYear(),
            'excludedFromContinuation' => $order->isExcludedFromContinuation(),
            'firstname' => $order->getFirstname(),
            'lastname' => $order->getLastname(),
            'birthday' => $this->date($order->getBirthday()),
            'gender' => $order->getGender()->value,
            'street' => $order->getStreet(),
            'houseNumber' => $order->getHouseNumber(),
            'plz' => $order->getPlz(),
            'city' => $order->getCity(),
            'busCompanyCustomerId' => $order->getBusCompanyCustomerId(),
            'paymentInterval' => $order->getPaymentInterval()?->getId(),
            'sgb12' => $order->isSgb12(),
            'stop' => $order->getStop()?->getId(),
            'publicSchool' => $order->getPublicSchool()?->getId(),
            'confirmedDistanceToPublicSchool' => $order->getConfirmedDistanceToPublicSchool(),
            'confirmedDistanceToSchool' => $order->getConfirmedDistanceToSchool(),
            'encryptedIban' => $order->getEncryptedIban(),
            'depositorFirstname' => $order->getDepositorFirstname(),
            'depositorLastname' => $order->getDepositorLastname(),
            'depositorBirthday' => $this->date($order->getDepositorBirthday()),
            'depositorStreet' => $order->getDepositorStreet(),
            'depositorHouseNumber' => $order->getDepositorHouseNumber(),
            'depositorPlz' => $order->getDepositorPlz(),
            'depositorCity' => $order->getDepositorCity(),
            'depositorCountry' => $order->getDepositorCountry()?->getId(),
            'depositorPhoneNumber' => $order->getDepositorPhoneNumber(),
            'depositorEmail' => $order->getDepositorEmail(),
            'ticket' => $order->getTicket()?->getId(),
            'fareLevel' => $order->getFareLevel()->getId(),
            'accountChangedAt' => $order->getAccountChangedAt()?->format('Y-m-d H:i:s'),
            'accountChangedVia' => $order->getAccountChangedVia(),
            'accountChangedBy' => $order->getAccountChangedBy(),
            'siblings' => array_map(fn(StudentSibling $sibling): array => [
                'id' => $sibling->getId(),
                'studentAtSchool' => $sibling->getStudentAtSchool()?->getId(),
                'firstname' => $sibling->getFirstname(),
                'lastname' => $sibling->getLastname(),
                'birthday' => $this->date($sibling->getBirthday()),
                'school' => $sibling->getSchool()?->getId()
            ], $siblings)
        ]);
    }

    public function forStudent(Student $student): string {
        return $this->hash([
            'externalId' => $student->getExternalId(),
            'status' => $student->getStatus(),
            'firstname' => $student->getFirstname(),
            'lastname' => $student->getLastname(),
            'email' => $student->getEmail(),
            'grade' => $student->getGrade(),
            'birthday' => $this->date($student->getBirthday()),
            'gender' => $student->getGender()->value,
            'street' => $student->getStreet(),
            'houseNumber' => $student->getHouseNumber(),
            'plz' => $student->getPlz(),
            'city' => $student->getCity(),
            'entranceDate' => $this->date($student->getEntranceDate()),
            'leaveDate' => $this->date($student->getLeaveDate()),
            'busCompanyCustomerId' => $student->getBusCompanyCustomerId(),
            'paymentInterval' => $student->getPaymentInterval()?->getId(),
            'sgb12' => $student->isSgb12(),
            'stop' => $student->getStop()?->getId(),
            'publicSchool' => $student->getPublicSchool()?->getId(),
            'distanceToPublicSchool' => $student->getDistanceToPublicSchool(),
            'confirmedDistanceToPublicSchool' => $student->getConfirmedDistanceToPublicSchool(),
            'distanceToSchool' => $student->getDistanceToSchool(),
            'confirmedDistanceToSchool' => $student->getConfirmedDistanceToSchool()
        ]);
    }

    /**
     * Covers what the API can change. Other settings do not matter to whoever sends the checksum.
     */
    public function forOrderSettings(OrderSettings $settings): string {
        return $this->hash([
            'schoolYear' => $settings->schoolYear,
            'windowStart' => $this->date($settings->windowStart),
            'windowEnd' => $this->date($settings->windowEnd),
            'checkWindowStart' => $this->date($settings->checkWindowStart),
            'checkWindowEnd' => $this->date($settings->checkWindowEnd),
            'effectiveDate' => $this->date($settings->effectiveDate),
            'minimumDistanceSekI' => $settings->minimumDistanceSekI,
            'minimumDistanceSekII' => $settings->minimumDistanceSekII
        ]);
    }

    private function date(DateTime|null $date): string|null {
        return $date?->format('Y-m-d');
    }

    private function hash(array $values): string {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
