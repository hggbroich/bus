<?php

namespace App\Order\Continuation;

use App\Entity\User;
use App\Repository\OrderRepositoryInterface;
use App\Repository\UserRepositoryInterface;

/**
 * Shows for each order what the continuation would do with it, and afterwards what became of it.
 */
readonly class ContinuationOverview {

    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private UserRepositoryInterface $userRepository,
        private ContinuationChecker $checker
    ) { }

    /**
     * @param int $schoolYear The school year of the new orders.
     * @param string[] $excludeGrades
     * @return ContinuationRow[]
     */
    public function create(int $schoolYear, array $excludeGrades = [ ]): array {
        $previousOrders = $this->orderRepository->findAllInSchoolYear($schoolYear - 1);
        $newOrders = [ ];

        foreach($this->orderRepository->findAllInSchoolYear($schoolYear) as $order) {
            $newOrders[$order->getStudent()->getId()] = $order;
        }

        $users = $this->findUsers(array_map(fn($order): string => $order->getCreatedBy(), $previousOrders));
        $rows = [ ];

        foreach($previousOrders as $order) {
            $newOrder = $newOrders[$order->getStudent()->getId()] ?? null;
            $user = $users[mb_strtolower($order->getCreatedBy())] ?? null;
            $rows[] = new ContinuationRow($order, $newOrder, $this->checker->check($order, $user, $newOrder, $excludeGrades));
        }

        return $rows;
    }

    /**
     * @param string[] $usernames
     * @return array<string, User> The database ignores case in user names, so the keys are in lower case.
     */
    private function findUsers(array $usernames): array {
        $users = [ ];

        foreach($this->userRepository->findAllByUsernames(array_values(array_unique($usernames))) as $user) {
            $users[mb_strtolower($user->getUserIdentifier())] = $user;
        }

        return $users;
    }
}
