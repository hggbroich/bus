<?php

namespace App\Order;

use App\Entity\Order;
use App\Entity\Student;
use App\Repository\OrderRepositoryInterface;

/**
 * Siblings must list each other, as their tickets depend on the number of siblings. The orders may belong to different
 * accounts, such as the school office and the parents, so nothing links them automatically.
 */
readonly class MissingSiblingFinder {

    public function __construct(
        private OrderRepositoryInterface $orderRepository
    ) { }

    /**
     * @return MissingSibling[]
     */
    public function find(Order $order): array {
        $missingSiblings = [ ];

        foreach($order->getSiblings() as $sibling) {
            $siblingOrder = $this->orderRepository->findForSiblingInSchoolYear($sibling, $order->getSchoolYear());

            if($siblingOrder !== null && !$this->lists($siblingOrder, $order->getStudent())) {
                $missingSiblings[] = new MissingSibling($siblingOrder, $order->getStudent());
            }
        }

        foreach($this->orderRepository->findAllReferringTo($order->getStudent(), $order->getSchoolYear()) as $siblingOrder) {
            if(!$this->lists($order, $siblingOrder->getStudent())) {
                $missingSiblings[] = new MissingSibling($order, $siblingOrder->getStudent());
            }
        }

        return $missingSiblings;
    }

    private function lists(Order $order, Student $student): bool {
        foreach($order->getSiblings() as $sibling) {
            if($sibling->refersTo($student)) {
                return true;
            }
        }

        return false;
    }
}
