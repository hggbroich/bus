<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\ApiValues;
use App\Api\ConflictResponse;
use App\Api\OrderChanger;
use App\Api\OrderSerializationContext;
use App\Api\ReferenceResolver;
use App\ApiResource\OrderCreation;
use App\Doctrine\LockingTransaction;
use App\Entity\Order;
use App\Entity\StudentSibling;
use App\Order\OrderFiller;
use App\Repository\OrderRepositoryInterface;
use App\Repository\StudentRepositoryInterface;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Creates an order as the admin area does, so the window for orders and the requirements do not apply. The student stays
 * locked, so neither parents nor a second request can place another order in between. An order which exists already is
 * named, as the school must compare it with its own.
 *
 * @implements ProcessorInterface<OrderCreation, Response>
 */
readonly class OrderCreationProcessor implements ProcessorInterface {

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private StudentRepositoryInterface $studentRepository,
        private OrderRepositoryInterface $orderRepository,
        private ReferenceResolver $resolver,
        private OrderFiller $orderFiller,
        private OrderChanger $orderChanger,
        private SerializerInterface $serializer
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        $this->throwIfViolated($this->findMissingFields($data));

        try {
            $result = $this->transaction->run(function() use($data): Order|int {
                $violations = new ConstraintViolationList();
                $student = $this->studentRepository->findOneByExternalIdForUpdate($data->studentExternalId);

                if($student === null) {
                    $violations->add(ApiValues::violation('Diesen Schüler kennt das Portal nicht.', 'studentExternalId', Choice::NO_SUCH_CHOICE_ERROR));
                    $this->throwIfViolated($violations);
                }

                $existingOrder = $this->orderRepository->findForStudentInSchoolYear($student, $data->schoolYear);

                if($existingOrder !== null) {
                    return $existingOrder->getId();
                }

                $order = new Order();
                $order->setStudent($student);
                $order->setSchoolYear($data->schoolYear);
                $this->orderFiller->copyProfileToOrder($order, $student);
                $violations->addAll($this->orderChanger->apply($data, $order));

                if(ApiValues::isSent($data, 'accountFromOrderId')) {
                    $this->takeAccount($order, $data->accountFromOrderId, $violations);
                }

                $this->throwIfViolated($violations);
                $this->em->persist($order);
                $this->em->flush();

                return $order;
            });
        } catch(UniqueConstraintViolationException) {
            throw new ConflictHttpException('Der Schüler hat für dieses Schuljahr inzwischen eine andere Bestellung.');
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Der Schüler wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        if(!$result instanceof Order) {
            return ConflictResponse::create('Der Schüler hat für dieses Schuljahr schon eine Bestellung.', [ 'orderId' => $result ]);
        }

        return new JsonResponse($this->serializer->serialize($result, 'json', OrderSerializationContext::create()), Response::HTTP_CREATED, json: true);
    }

    private function findMissingFields(OrderCreation $creation): ConstraintViolationList {
        $violations = ApiValues::missingFields($creation, OrderCreation::RequiredFields);

        if(!ApiValues::isSent($creation, 'accountFromOrderId')) {
            $violations->addAll(ApiValues::missingFields($creation, OrderCreation::AccountFields));
            return $violations;
        }

        foreach(OrderCreation::AccountFields as $field) {
            if(ApiValues::isSent($creation, $field)) {
                $violations->add(ApiValues::violation('Das Konto kommt schon aus einer anderen Bestellung.', $field, Collection::NO_SUCH_FIELD_ERROR));
            }
        }

        return $violations;
    }

    /**
     * A mistyped ID must not take the account of a stranger, so only orders of the student and the siblings count.
     */
    private function takeAccount(Order $order, int $sourceId, ConstraintViolationList $violations): void {
        $source = $this->resolver->byId(Order::class, $sourceId, 'Diese Bestellung kennt das Portal nicht.', 'accountFromOrderId', $violations);

        if($source === null) {
            return;
        }

        $students = [ $order->getStudent(), ...$order->getSiblings()->map(fn(StudentSibling $sibling) => $sibling->getStudentAtSchool())->toArray() ];

        if(!in_array($source->getStudent(), $students, true)) {
            $violations->add(ApiValues::violation('Diese Bestellung gehört weder dem Schüler noch einem Geschwisterkind.', 'accountFromOrderId', Choice::NO_SUCH_CHOICE_ERROR));
            return;
        }

        $this->orderFiller->copyAccount($order, $source);
        $order->takeAccountChangeFrom($source);
    }

    private function throwIfViolated(ConstraintViolationList $violations): void {
        if(count($violations) > 0) {
            throw new ValidationException($violations);
        }
    }
}
