<?php

namespace App\Order;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Repository\OrderRepositoryInterface;
use App\Settings\OrderSettings;

/**
 * Parents confirm each sibling listed in an order, which links the children. The orders of these siblings must list
 * the student as well, as their ticket depends on the number of siblings. Removing a sibling or the order unlinks the
 * children on both sides, so that a removed sibling does not come back. Only siblings listed in the order count, not
 * children at the same address, and orders placed by other accounts stay unchanged.
 */
readonly class SiblingOrderUpdater {

    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private OrderSettings $orderSettings
    ) { }

    /**
     * @return Student[]
     */
    public function getSiblingsAtSchool(Order $order): array {
        $students = [ ];

        foreach($order->getSiblings() as $sibling) {
            if($sibling->getStudentAtSchool() !== null) {
                $students[] = $sibling->getStudentAtSchool();
            }
        }

        return $students;
    }

    /**
     * @param string $createdBy Account which placed the order.
     * @param Student[] $previousSiblings Siblings at school the order listed before the parents changed it.
     * @return Order[] The changed orders of siblings.
     */
    public function updateOrdersOfSiblings(Order $order, string $createdBy, array $previousSiblings): array {
        $currentSiblings = $this->getSiblingsAtSchool($order);
        $changedOrders = [ ];

        foreach($currentSiblings as $sibling) {
            // The school may have removed the student from the order of a sibling, which must last when parents change
            // something else, such as the IBAN
            if($order->getId() !== null && $this->contains($previousSiblings, $sibling)) {
                continue;
            }

            $siblingOrder = $this->findOrderOfSibling($sibling, $createdBy);

            if($siblingOrder !== null && $this->addSibling($siblingOrder, $order->getStudent())) {
                $changedOrders[] = $siblingOrder;
            }
        }

        foreach($previousSiblings as $sibling) {
            if($this->contains($currentSiblings, $sibling)) {
                continue;
            }

            $siblingOrder = $this->findOrderOfSibling($sibling, $createdBy);

            if($siblingOrder !== null && $this->removeSibling($siblingOrder, $order->getStudent())) {
                $changedOrders[] = $siblingOrder;
            }
        }

        return $changedOrders;
    }

    /**
     * The school may list siblings in one order only, so the orders which list the student count here.
     *
     * @return Order[] The changed orders of siblings.
     */
    public function removeFromOrdersOfSiblings(Order $order): array {
        $changedOrders = [ ];

        if(!$this->isInWindow($order)) {
            return $changedOrders;
        }

        foreach($this->orderRepository->findAllListingSibling($order->getStudent()) as $siblingOrder) {
            if($siblingOrder->getCreatedBy() === $order->getCreatedBy() && $this->isInWindow($siblingOrder) && $this->removeSibling($siblingOrder, $order->getStudent())) {
                $changedOrders[] = $siblingOrder;
            }
        }

        return $changedOrders;
    }

    private function isInWindow(Order $order): bool {
        return $this->orderSettings->windowStart !== null && $this->orderSettings->windowEnd !== null
            && $order->getCreatedAt() >= $this->orderSettings->windowStart && $order->getCreatedAt() <= $this->orderSettings->windowEnd;
    }

    private function findOrderOfSibling(Student $sibling, string $createdBy): Order|null {
        if($this->orderSettings->windowStart === null || $this->orderSettings->windowEnd === null) {
            return null;
        }

        $siblingOrder = $this->orderRepository->findForStudentInRange(
            $sibling,
            $this->orderSettings->windowStart,
            $this->orderSettings->windowEnd
        );

        if($siblingOrder === null || $siblingOrder->getCreatedBy() !== $createdBy) {
            return null;
        }

        return $siblingOrder;
    }

    /**
     * @param Student[] $students
     */
    private function contains(array $students, Student $student): bool {
        foreach($students as $candidate) {
            if($candidate->getId() === $student->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * An entry from the former school of the student is replaced, so that the student counts once.
     */
    private function addSibling(Order $order, Student $student): bool {
        $formerEntries = [ ];

        foreach($order->getSiblings() as $sibling) {
            if(!$sibling->refersTo($student)) {
                continue;
            }

            if($sibling->getStudentAtSchool() !== null) {
                return false;
            }

            $formerEntries[] = $sibling;
        }

        foreach($formerEntries as $sibling) {
            $order->removeSibling($sibling);
        }

        $order->addSibling(
            new StudentSibling()
                ->setStudentAtSchool($student)
                ->setFirstname($student->getFirstname())
                ->setLastname($student->getLastname())
                ->setBirthday($student->getBirthday())
                ->setSchool(null)
        );

        return true;
    }

    private function removeSibling(Order $order, Student $student): bool {
        $isRemoved = false;

        foreach($order->getSiblings()->toArray() as $sibling) {
            if($sibling->getStudentAtSchool() !== null && $sibling->refersTo($student)) {
                $order->removeSibling($sibling);
                $isRemoved = true;
            }
        }

        return $isRemoved;
    }
}
