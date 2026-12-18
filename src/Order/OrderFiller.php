<?php

namespace App\Order;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Repository\SchoolRepositoryInterface;
use App\Settings\OrderSettings;

readonly class OrderFiller {

    public function __construct(
        private OrderSettings $orderSettings,
        private SchoolRepositoryInterface $schoolRepository
    ) { }

    public function copyProfileToOrder(Order $order, Student $student): Order{
        $order->setFirstname($student->getFirstname());
        $order->setLastname($student->getLastname());
        $order->setBirthday($student->getBirthday());
        $order->setGender($student->getGender());
        $order->setStreet($student->getStreet());
        $order->setHouseNumber($student->getHouseNumber());
        $order->setPlz($student->getPlz());
        $order->setCity($student->getCity());
        $order->setSgb12($student->isSgb12());
        $order->setStop($student->getStop());
        $order->setPublicSchool($student->getPublicSchool());
        $order->setConfirmedDistanceToPublicSchool($student->getConfirmedDistanceToPublicSchool());
        $order->setConfirmedDistanceToSchool($student->getConfirmedDistanceToSchool());
        $order->setPaymentInterval($student->getPaymentInterval());
        $order->setBusCompanyCustomerId($student->getBusCompanyCustomerId());

        return $order;
    }

    public function applyFromOtherOrder(Order $order, Order $recent): void {
        $order->setDepositorFirstname($recent->getDepositorFirstname());
        $order->setDepositorLastname($recent->getDepositorLastname());
        $order->setDepositorBirthday($recent->getDepositorBirthday());
        $order->setDepositorStreet($recent->getDepositorStreet());
        $order->setDepositorHouseNumber($recent->getDepositorHouseNumber());
        $order->setDepositorPlz($recent->getDepositorPlz());
        $order->setDepositorCity($recent->getDepositorCity());
        $order->setDepositorCountry($recent->getDepositorCountry());
        $order->setDepositorPhoneNumber($recent->getDepositorPhoneNumber());
        $order->setDepositorEmail($recent->getDepositorEmail());
        $order->setIban($recent->getIban());
        $order->setEncryptedIban($recent->getEncryptedIban());
        $order->setPreventEncryptionValue($recent->getIban());

        // Refresh school so ORM knows about it
        $ownSchool = null;
        if($this->orderSettings->school !== null) {
            $ownSchool = $this->schoolRepository->findById($this->orderSettings->school->getId());
        }

        // Siblings
        foreach($recent->getSiblings() as $sibling) {
            if(!$sibling->refersTo($order->getStudent()) && !$this->hasSibling($order, $sibling)) {
                $order->addSibling(
                    new StudentSibling()
                        ->setFirstname($sibling->getFirstname())
                        ->setLastname($sibling->getLastname())
                        ->setBirthday($sibling->getBirthday())
                        ->setStudentAtSchool($sibling->getStudentAtSchool())
                        ->setSchool($sibling->getStudentAtSchool() ? $ownSchool : $sibling->getSchool())
                );
            }
        }
    }

    /**
     * Siblings at the school may have been added from the assigned students already. The ticket depends on the number
     * of siblings, so they must not be added twice, even if the other order lists them from their former school.
     */
    private function hasSibling(Order $order, StudentSibling $sibling): bool {
        foreach($order->getSiblings() as $existingSibling) {
            if($existingSibling->getStudentAtSchool() !== null && $sibling->refersTo($existingSibling->getStudentAtSchool())) {
                return true;
            }
        }

        return false;
    }

    public function copyConfirmations(Order $order): void {
        $order->setConfirmations($this->orderSettings->confirmations);
    }
}
