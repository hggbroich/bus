<?php

namespace App\Security\Voter;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\User;
use App\Order\OrderFiller;
use App\Order\Requirements\DistanceRequirementCheck;
use App\Order\Requirements\ProfileCompletedCheck;
use App\Order\Requirements\RequirementsChecker;
use App\Repository\OrderRepositoryInterface;
use App\Settings\OrderSettings;
use LogicException;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

class OrderVoter extends Voter {

    public const string ANY = 'any-order';

    public const string PLACE = 'place-order';
    public const string CONTINUE = 'continue-order';
    public const string EDIT = 'edit';
    public const string SHOW = 'show';
    public const string REMOVE = 'remove';

    public function __construct(
        private readonly OrderSettings $orderSettings,
        private readonly ClockInterface $clock,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RequirementsChecker $requirementsChecker,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly OrderFiller $orderFiller,
        private readonly DistanceRequirementCheck $distanceRequirementCheck
    ) {

    }

    #[Override]
    protected function supports(string $attribute, mixed $subject): bool {
        return ($attribute === self::PLACE && $subject instanceof Student)
            || $attribute === self::ANY
            || (in_array($attribute, [ self::EDIT, self::SHOW, self::REMOVE, self::CONTINUE ]) && $subject instanceof Order);
    }

    #[Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, Vote|null $vote = null): bool {
        switch($attribute) {
            case self::ANY:
                return $this->canViewOrders($token);

            case self::PLACE:
                return $this->canPlace($subject, $token);

            case self::CONTINUE:
                return $this->canContinue($subject, $token);

            case self::SHOW:
                return $this->canView($subject, $token);

            case self::EDIT:
                return $this->canEdit($subject, $token);

            case self::REMOVE:
                return $this->canRemove($subject, $token);
        }

        throw new LogicException('This code should not be reached!');
    }

    private function canViewOrders(TokenInterface $token): bool {
        $user = $token->getUser();

        if(!$user instanceof User) {
            return false;
        }

        return $user->getAssociatedStudents()->count() > 0;
    }

    private function canPlace(Student $student, TokenInterface $token): bool {
        if(!$this->canViewOrders($token)) {
            return false;
        }

        $user = $token->getUser();

        if(!$user instanceof User) {
            return false;
        }

        if(!$this->isOrderingPossible()) {
            return false;
        }

        if($this->requirementsChecker->check($student)->hasViolations()) {
            return false;
        }

        foreach($user->getAssociatedStudents() as $associatedStudent) {
            if($associatedStudent->getId() === $student->getId()) {
                return $this->orderRepository->findForStudentInSchoolYear($associatedStudent, $this->orderSettings->schoolYear) === null;
            }
        }

        return false;
    }

    /**
     * The school office orders for parents who do not use the portal, so nobody of them completes the profile. The other
     * requirements apply to every student. They are checked with the data the new order gets, as the school may have
     * entered the distance or the public school in the previous order only.
     */
    private function canContinue(Order $previousOrder, TokenInterface $token): bool {
        $student = $previousOrder->getStudent();

        if($this->canPlace($student, $token)) {
            return true;
        }

        $user = $token->getUser();

        if(!$user instanceof User) {
            return false;
        }

        // An order of the API belongs to the school, whatever its token may do otherwise. Parents must complete the
        // profile, even if they work at the school office.
        if(!$previousOrder->isPlacedThroughApi()
            && ($user->getAssociatedStudents()->contains($student) || !in_array('ROLE_ORDER_ADMIN', $this->roleHierarchy->getReachableRoleNames($token->getRoleNames()), true))) {
            return false;
        }

        $order = $this->orderFiller->copyProfileToOrder(new Order(), $student);
        $this->orderFiller->completeFromOtherOrder($order, $previousOrder);

        return $this->isOrderingPossible()
            && !$this->requirementsChecker->check($student, [ ProfileCompletedCheck::class, DistanceRequirementCheck::class ])->hasViolations()
            && count($this->distanceRequirementCheck->checkDistance($student, $order->getConfirmedDistanceToSchool())) === 0
            && $order->getPublicSchool()?->isKnownToBeNoPublicGymnasium() !== true
            && $this->orderRepository->findForStudentInSchoolYear($student, $this->orderSettings->schoolYear) === null;
    }

    private function isOrderingPossible(): bool {
        if($this->orderSettings->windowStart === null || $this->orderSettings->windowEnd === null || $this->orderSettings->schoolYear === null) {
            return false;
        }

        $now = $this->clock->now();

        return $this->orderSettings->windowStart <= $now && $now <= $this->orderSettings->windowEnd;
    }

    private function canView(Order $order, TokenInterface $token): bool {
        $user = $token->getUser();

        if(!$user instanceof User) {
            return false;
        }

        foreach($user->getAssociatedStudents() as $student) {
            if($order->getStudent()->getId() === $student->getId()) {
                return true;
            }
        }

        return false;
    }

    private function canEdit(Order $order, TokenInterface $token): bool {
        if(!$this->canView($order, $token)) {
            return false;
        }

        if($this->orderSettings->windowStart === null || $this->orderSettings->windowEnd === null) {
            return false;
        }

        $now = $this->clock->now();
        if(!($this->orderSettings->windowStart <= $now && $now <= $this->orderSettings->windowEnd)) {
            return false;
        }

        // Orders of other school years must stay as they are, even if they were placed while the window is open.
        return $order->getSchoolYear() === $this->orderSettings->schoolYear;
    }

    private function canRemove(Order $order, TokenInterface $token): bool {
        return $this->canEdit($order, $token);
    }
}
