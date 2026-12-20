<?php

namespace App\Order\Continuation;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Entity\User;
use App\Order\OrderFiller;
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

        // Parents who deleted the order of an earlier run do not want it back.
        if($oldOrder->getContinuedAt() !== null) {
            return;
        }

        $existingOrder = $this->orderRepository->findForStudentInSchoolYear($oldOrder->getStudent(), $message->schoolYear);

        // Parents may delete an order they placed themselves as well, so the old order is done with.
        if($existingOrder !== null) {
            $this->orderRepository->markAsContinued($oldOrder, DateTime::createFromImmutable($this->clock->now()));
            return;
        }

        if($this->isIgnored($oldOrder->getStudent(), $message)) {
            return;
        }

        $user = $this->userRepository->findOneByUsername($oldOrder->getCreatedBy());

        if($user === null) { // The user who created the old order is no longer available
            return;
        }

        $token = new UsernamePasswordToken($user, 'secured', $user->getRoles());
        if($this->accessDecisionManager->decide($token, [ OrderVoter::PLACE ], $oldOrder->getStudent()) !== true) { // Check if user is allowed to place an order for the given student
            return;
        }

        $newOrder = new Order();
        $newOrder->setStudent($oldOrder->getStudent());
        $newOrder->setSchoolYear($message->schoolYear);
        $this->orderFiller->copyProfileToOrder($newOrder, $oldOrder->getStudent());
        $this->addSiblingsListingStudent($newOrder, $user);
        $this->orderFiller->applyFromOtherOrder($newOrder, $oldOrder);
        // Nobody changes the account here, so its last change stays the one of the old order.
        $newOrder->takeAccountChangeFrom($oldOrder);
        $newOrder->setConfirmations($oldOrder->getConfirmations());

        // Only siblings assigned to the user may be listed, and only siblings with a ticket count. A sibling with an order
        // of its own has one already, others must still be able to get one.
        $toDelete = [ ];
        foreach($newOrder->getSiblings() as $sibling) {
            if($sibling->getStudentAtSchool() === null) {
                continue;
            }

            if(!$user->getAssociatedStudents()->contains($sibling->getStudentAtSchool())) {
                $toDelete[] = $sibling;
                continue;
            }

            $siblingOrder = $this->orderRepository->findForStudentInSchoolYear($sibling->getStudentAtSchool(), $message->schoolYear);

            if($siblingOrder === null && !$this->canGetOrder($token, $sibling->getStudentAtSchool(), $message)) {
                $toDelete[] = $sibling;
            }
        }

        foreach($toDelete as $item) {
            $newOrder->removeSibling($item);
        }

        $newOrder->setCreatedBy($user->getUserIdentifier());
        // Both orders are stored at once, so a failed run leaves the old order to be continued again.
        $this->orderRepository->markAsContinued($oldOrder, DateTime::createFromImmutable($this->clock->now()));
        $this->orderRepository->persist($newOrder);
    }

    /**
     * Parents may have ordered for another child already, for example for one who is new at this school. As that order
     * lists the student, the new order must list the child as well.
     */
    private function addSiblingsListingStudent(Order $newOrder, User $user): void {
        foreach($user->getAssociatedStudents() as $sibling) {
            $siblingOrder = $this->orderRepository->findForStudentInSchoolYear($sibling, $newOrder->getSchoolYear());

            if($siblingOrder === null || !$siblingOrder->getSiblings()->exists(fn(int $key, StudentSibling $listed): bool => $listed->refersTo($newOrder->getStudent()))) {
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

    private function isIgnored(Student $student, ContinueOrderMessage $message): bool {
        return $student->getGrade() !== null && in_array($student->getGrade(), $message->ignoreGrades);
    }

    /**
     * The continuation places no order for an ignored grade, nor from an order it is done with, as the parents deleted
     * the one placed before.
     */
    private function canGetOrder(TokenInterface $token, Student $student, ContinueOrderMessage $message): bool {
        if($this->isIgnored($student, $message) || $this->orderRepository->findForStudentInSchoolYear($student, $message->schoolYear - 1)?->getContinuedAt() !== null) {
            return false;
        }

        return $this->accessDecisionManager->decide($token, [ OrderVoter::PLACE ], $student) === true;
    }
}
