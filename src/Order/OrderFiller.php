<?php

namespace App\Order;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Settings\OrderSettings;

readonly class OrderFiller {

    public function __construct(
        private OrderSettings $orderSettings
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

    /**
     * The bus company assigns customer ID and payment interval, so parents cannot complete them. The school may have
     * entered them in the order only.
     */
    public function completeCustomerData(Order $order, Order $recent): void {
        $order->setPaymentInterval($order->getPaymentInterval() ?? $recent->getPaymentInterval());
        $order->setBusCompanyCustomerId($order->getBusCompanyCustomerId() ?: $recent->getBusCompanyCustomerId());
    }

    /**
     * The school office may have entered data in the order only, as nobody completes the profile of the student. Stop,
     * public school and distances belong to the address, so those of a former address would be wrong.
     */
    public function completeFromOtherOrder(Order $order, Order $recent): void {
        if(!$recent->hasAddressOf($recent->getStudent())) {
            return;
        }

        $order->setHouseNumber($order->getHouseNumber() ?: $recent->getHouseNumber());
        $order->setPlz($order->getPlz() ?? $recent->getPlz());
        $order->setStop($order->getStop() ?? $recent->getStop());

        if($order->getConfirmedDistanceToSchool() <= 0) {
            $order->setConfirmedDistanceToSchool($recent->getConfirmedDistanceToSchool());
        }

        // The confirmed distance belongs to the public school it was measured to
        if($order->getPublicSchool() === null && $recent->getPublicSchool() !== null) {
            $order->setPublicSchool($recent->getPublicSchool());
            $order->setConfirmedDistanceToPublicSchool($recent->getConfirmedDistanceToPublicSchool());
        } else if($order->getConfirmedDistanceToPublicSchool() <= 0 && $order->getPublicSchool()?->getId() === $recent->getPublicSchool()?->getId()) {
            $order->setConfirmedDistanceToPublicSchool($recent->getConfirmedDistanceToPublicSchool());
        }
    }

    public function applyFromOtherOrder(Order $order, Order $recent): void {
        $this->copyAccount($order, $recent);

        // Siblings
        foreach($recent->getSiblings() as $sibling) {
            if(!$sibling->refersTo($order->getStudent()) && !$this->hasSibling($order, $sibling)) {
                $source = $sibling->getStudentAtSchool() ?? $sibling; // the school may have corrected the data of the student
                $order->addSibling(
                    new StudentSibling()
                        ->setFirstname($source->getFirstname())
                        ->setLastname($source->getLastname())
                        ->setBirthday($source->getBirthday())
                        ->setStudentAtSchool($sibling->getStudentAtSchool())
                        ->setSchool($sibling->getStudentAtSchool() !== null ? null : $sibling->getSchool()) // only siblings at other schools have one
                );
            }
        }
    }

    /**
     * The portal cannot decrypt the IBAN, so it takes the encrypted one and keeps the preview from being encrypted.
     */
    public function copyAccount(Order $order, Order $source): void {
        $order->setDepositorFirstname($source->getDepositorFirstname());
        $order->setDepositorLastname($source->getDepositorLastname());
        $order->setDepositorBirthday($source->getDepositorBirthday());
        $order->setDepositorStreet($source->getDepositorStreet());
        $order->setDepositorHouseNumber($source->getDepositorHouseNumber());
        $order->setDepositorPlz($source->getDepositorPlz());
        $order->setDepositorCity($source->getDepositorCity());
        $order->setDepositorCountry($source->getDepositorCountry());
        $order->setDepositorPhoneNumber($source->getDepositorPhoneNumber());
        $order->setDepositorEmail($source->getDepositorEmail());
        $order->setIban($source->getIban());
        $order->setEncryptedIban($source->getEncryptedIban());
        $order->setPreventEncryptionValue($source->getIban());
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
