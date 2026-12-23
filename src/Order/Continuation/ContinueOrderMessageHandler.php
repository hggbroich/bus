<?php

namespace App\Order\Continuation;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Entity\User;
use App\Order\OrderFiller;
use App\Order\OrderWindow;
use App\Repository\OrderRepositoryInterface;
use App\Repository\UserRepositoryInterface;
use App\Security\Voter\OrderVoter;
use App\Settings\OrderSettings;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

#[AsMessageHandler]
readonly class ContinueOrderMessageHandler {

    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private UserRepositoryInterface $userRepository,
        private AccessDecisionManagerInterface $accessDecisionManager,
        private ContinuationChecker $checker,
        private OrderWindow $orderWindow,
        private OrderSettings $orderSettings,
        private OrderFiller $orderFiller,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private EntityManagerInterface $em
    ) { }

    public function __invoke(ContinueOrderMessage $message): void {
        // Ticket and fare level are calculated with the current settings, which must therefore belong to the school year
        // of the new order.
        if($this->orderSettings->schoolYear !== $message->schoolYear) {
            $this->logger->warning('Order {order} is not continued, as the settings no longer belong to the school year {schoolYear}.', [
                'order' => $message->orderId,
                'schoolYear' => $message->schoolYear
            ]);
            return;
        }

        // Runs of the continuation may overlap. The lock on the old order makes a second run wait for the mark of the
        // first.
        $this->em->wrapInTransaction(fn() => $this->continueOrder($message));
    }

    private function continueOrder(ContinueOrderMessage $message): void {
        $oldOrder = $this->orderRepository->findOneByIdForUpdate($message->orderId);

        if($oldOrder === null) { // Old order was (somehow) removed
            return;
        }

        if($oldOrder->getStudent() === null) { // fatal error...
            return;
        }

        if($oldOrder->getSchoolYear() !== $message->schoolYear - 1) { // The school year was corrected after the continuation started
            return;
        }

        $user = $this->userRepository->findOneByUsername($oldOrder->getCreatedBy());
        $existingOrder = $this->orderRepository->findForStudentInSchoolYear($oldOrder->getStudent(), $message->schoolYear);
        $state = $this->checker->check($oldOrder, $user, $existingOrder, $message->ignoreGrades)->state;

        // Parents may delete an order they placed themselves as well, so the old order is done with.
        if($state === ContinuationState::Ordered && $oldOrder->getContinuedAt() === null) {
            $this->orderRepository->markAsContinued($oldOrder, DateTime::createFromImmutable($this->clock->now()));
        }

        if($state !== ContinuationState::Possible || !$this->orderWindow->isOpen()) {
            return;
        }

        $isPlacedByParents = $this->checker->isPlacedByParents($oldOrder, $user);

        $newOrder = new Order();
        $newOrder->setStudent($oldOrder->getStudent());
        $newOrder->setSchoolYear($message->schoolYear);
        $this->orderFiller->copyProfileToOrder($newOrder, $oldOrder->getStudent());
        $this->addSiblingsListingStudent($newOrder, $isPlacedByParents ? $user : null);
        $this->orderFiller->applyFromOtherOrder($newOrder, $oldOrder);
        $this->orderFiller->completeCustomerData($newOrder, $oldOrder);

        if(!$isPlacedByParents) {
            $this->orderFiller->completeFromOtherOrder($newOrder, $oldOrder);
        }

        // Nobody changes the account here, so its last change stays the one of the old order.
        $newOrder->takeAccountChangeFrom($oldOrder);
        $newOrder->setConfirmations($oldOrder->getConfirmations());

        // Parents may list only siblings assigned to them, and only siblings with a ticket count. A sibling with an order
        // of its own has one already, others must still be able to get one. In orders of the school office, that takes a
        // previous order, as nobody else is known to order for the sibling.
        $toDelete = [ ];
        foreach($newOrder->getSiblings() as $sibling) {
            if($sibling->getStudentAtSchool() === null) {
                continue;
            }

            if($isPlacedByParents && !$user->getAssociatedStudents()->contains($sibling->getStudentAtSchool())) {
                $toDelete[] = $sibling;
                continue;
            }

            $siblingOrder = $this->orderRepository->findForStudentInSchoolYear($sibling->getStudentAtSchool(), $message->schoolYear);

            if($siblingOrder === null && !$this->canGetOrder($user, $sibling->getStudentAtSchool(), $message)) {
                $toDelete[] = $sibling;
            }
        }

        foreach($toDelete as $item) {
            $newOrder->removeSibling($item);
        }

        $newOrder->setCreatedBy($user?->getUserIdentifier() ?? $oldOrder->getCreatedBy());
        $newOrder->takeOriginFrom($oldOrder);
        // Both orders are stored at once, so a failed run leaves the old order to be continued again.
        $this->orderRepository->markAsContinued($oldOrder, DateTime::createFromImmutable($this->clock->now()));
        $this->orderRepository->persist($newOrder);
    }

    /**
     * There may be an order for another child already, for example for one who is new at this school. As that order
     * lists the student, the new order must list the child as well. The school office may list every student, parents
     * only those assigned to them.
     */
    private function addSiblingsListingStudent(Order $newOrder, User|null $parent): void {
        foreach($this->orderRepository->findAllReferringTo($newOrder->getStudent(), $newOrder->getSchoolYear()) as $siblingOrder) {
            $sibling = $siblingOrder->getStudent();

            if($sibling === null || ($parent !== null && !$parent->getAssociatedStudents()->contains($sibling))) {
                continue;
            }

            $newOrder->addSibling(
                new StudentSibling()
                    ->setStudentAtSchool($sibling)
                    ->setFirstname($sibling->getFirstname())
                    ->setLastname($sibling->getLastname())
                    ->setBirthday($sibling->getBirthday())
            );
        }
    }

    /**
     * The continuation places no order for an ignored grade or without a fare level, nor from an order the school
     * excluded, nor from an order it is done with, as the parents deleted the one placed before. The previous order of a
     * sibling may belong to another account, such as the school office.
     */
    private function canGetOrder(User|null $user, Student $student, ContinueOrderMessage $message): bool {
        $oldOrder = $this->orderRepository->findForStudentInSchoolYear($student, $message->schoolYear - 1);

        if($this->checker->isGradeExcluded($student, $message->ignoreGrades)
            || !$this->checker->hasFareLevel($student)
            || $oldOrder?->getContinuedAt() !== null
            || $oldOrder?->isExcludedFromContinuation() === true) {
            return false;
        }

        if($user !== null && $this->accessDecisionManager->decide($this->createToken($user), [ OrderVoter::PLACE ], $student) === true) {
            return true;
        }

        if($oldOrder === null) {
            return false;
        }

        $owner = $this->userRepository->findOneByUsername($oldOrder->getCreatedBy());

        return $this->checker->check($oldOrder, $owner, null, $message->ignoreGrades)->state === ContinuationState::Possible;
    }

    private function createToken(User $user): TokenInterface {
        return new UsernamePasswordToken($user, 'secured', $user->getRoles());
    }
}
