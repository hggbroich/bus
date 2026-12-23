<?php

namespace App\Order\Continuation;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\User;
use App\Order\OrderFiller;
use App\Order\Requirements\DistanceRequirementCheck;
use App\Order\Requirements\ProfileCompletedCheck;
use App\Order\Requirements\RequirementsChecker;
use App\Order\Requirements\Violation;
use App\Repository\FareLevelRepositoryInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Decides whether an order is continued. The preview asks here as well, so it never promises something else than the
 * continuation does.
 */
readonly class ContinuationChecker {

    public function __construct(
        private RequirementsChecker $requirementsChecker,
        private DistanceRequirementCheck $distanceRequirementCheck,
        private FareLevelRepositoryInterface $fareLevelRepository,
        private OrderFiller $orderFiller,
        private RoleHierarchyInterface $roleHierarchy
    ) { }

    /**
     * @param User|null $user Whoever placed the previous order. Orders of the school are continued without the user as
     * well, as employees leave and tokens are replaced.
     * @param Order|null $newOrder The order the student has for the new school year already.
     * @param string[] $excludeGrades
     */
    public function check(Order $previousOrder, User|null $user, Order|null $newOrder, array $excludeGrades): ContinuationResult {
        if($newOrder !== null) {
            return new ContinuationResult(ContinuationState::Ordered);
        }

        if($previousOrder->getContinuedAt() !== null) {
            return new ContinuationResult(ContinuationState::Done);
        }

        if($previousOrder->isExcludedFromContinuation()) {
            return new ContinuationResult(ContinuationState::Excluded, [ new Violation('orders.continuation.reasons.order_excluded') ]);
        }

        if($this->isGradeExcluded($previousOrder->getStudent(), $excludeGrades)) {
            return new ContinuationResult(ContinuationState::Excluded, [
                new Violation('orders.continuation.reasons.grade_excluded', [ '%grade%' => $previousOrder->getStudent()->getGrade() ])
            ]);
        }

        $obstacles = $this->findObstacles($previousOrder, $user);

        return new ContinuationResult(count($obstacles) === 0 ? ContinuationState::Possible : ContinuationState::Impossible, $obstacles);
    }

    /**
     * @param string[] $excludeGrades
     */
    public function isGradeExcluded(Student $student, array $excludeGrades): bool {
        return $student->getGrade() !== null && in_array($student->getGrade(), $excludeGrades, true);
    }

    /**
     * The fare level sets the price, so without one there is no order.
     */
    public function hasFareLevel(Student $student): bool {
        return $this->fareLevelRepository->findOneByCity($student->getCity()) !== null;
    }

    /**
     * An order of the API belongs to the school, even if the user of the token has children at the school.
     */
    public function isPlacedByParents(Order $order, User|null $user): bool {
        return !$order->isPlacedThroughApi() && $user?->getAssociatedStudents()->contains($order->getStudent()) === true;
    }

    /**
     * @return Violation[]
     */
    private function findObstacles(Order $previousOrder, User|null $user): array {
        if($user === null && !$previousOrder->isPlacedBySchool()) {
            return [ new Violation('orders.continuation.reasons.account_missing') ];
        }

        $obstacles = [ ];
        $student = $previousOrder->getStudent();

        if($this->isPlacedByParents($previousOrder, $user)) {
            $obstacles = $this->requirementsChecker->check($student)->violations;
        } else if($previousOrder->isPlacedBySchool() || $this->isSchoolOffice($user)) {
            $obstacles = $this->findObstaclesOfSchool($previousOrder, $student);
        } else {
            $obstacles[] = new Violation('orders.continuation.reasons.not_assigned');
        }

        if(!$this->hasFareLevel($student)) {
            $obstacles[] = new Violation('orders.continuation.reasons.no_fare_level', [ '%city%' => $student->getCity() ]);
        }

        return $obstacles;
    }

    /**
     * The school office orders for parents who do not use the portal, so nobody of them completes the profile. The other
     * requirements apply to every student. They are checked with the data the new order gets, as the school may have
     * entered the distance or the public school in the previous order only.
     *
     * @return Violation[]
     */
    private function findObstaclesOfSchool(Order $previousOrder, Student $student): array {
        $order = $this->orderFiller->copyProfileToOrder(new Order(), $student);
        $this->orderFiller->completeFromOtherOrder($order, $previousOrder);

        $obstacles = [
            ...$this->requirementsChecker->check($student, [ ProfileCompletedCheck::class, DistanceRequirementCheck::class ])->violations,
            ...$this->distanceRequirementCheck->checkDistance($student, $order->getConfirmedDistanceToSchool())
        ];

        if($order->getPublicSchool()?->isKnownToBeNoPublicGymnasium() === true) {
            $obstacles[] = new Violation('orders.continuation.reasons.public_school_no_gymnasium');
        }

        return $obstacles;
    }

    private function isSchoolOffice(User $user): bool {
        return in_array('ROLE_ORDER_ADMIN', $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }
}
