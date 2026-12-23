<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\ApiValues;
use App\Api\Checksum;
use App\Api\ConflictResponse;
use App\Api\OrderChanger;
use App\Api\OrderSerializationContext;
use App\ApiResource\OrderUpdate;
use App\Doctrine\LockingTransaction;
use App\Entity\Order;
use App\Repository\OrderRepositoryInterface;
use App\Security\Voter\ApiWriteVoter;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Compares the checksum and saves in one transaction while the order is locked, so no change slips in between. If the
 * lock cannot be had in time, the school may simply try again. The response shows the order as reading does, so the
 * school can keep the new checksum.
 *
 * @implements ProcessorInterface<OrderUpdate, Response>
 */
readonly class OrderUpdateProcessor implements ProcessorInterface {

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private OrderRepositoryInterface $orderRepository,
        private Checksum $checksum,
        private OrderChanger $orderChanger,
        private SerializerInterface $serializer,
        private AuthorizationCheckerInterface $authorizationChecker
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        try {
            $result = $this->transaction->run(function() use($data): Order|array {
                $order = $this->orderRepository->findOneByIdForUpdate($data->id);

                if($order === null) {
                    throw new NotFoundHttpException();
                }

                if(!hash_equals($this->checksum->forOrder($order), $data->checksum)) {
                    throw new PreconditionFailedHttpException('Die Bestellung wurde inzwischen geändert. Bitte neu abrufen.');
                }

                $siblingOrders = $this->findOrdersPreventingOtherSchoolYear($data, $order);

                if(count($siblingOrders) > 0) {
                    return $siblingOrders;
                }

                $violations = $this->orderChanger->apply($data, $order);
                $this->changeSchoolYear($data, $order, $violations);

                if(count($violations) > 0) {
                    throw new ValidationException($violations);
                }

                $this->em->flush();

                return $order;
            });
        } catch(UniqueConstraintViolationException) {
            throw new ConflictHttpException('Der Schüler hat für dieses Schuljahr inzwischen eine andere Bestellung.');
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Die Bestellung wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        if(is_array($result)) {
            return ConflictResponse::create(
                'Bestellungen von Geschwistern im bisherigen Schuljahr führen den Schüler noch auf. Bitte erst dort entfernen.',
                [ 'orderIds' => array_map(fn(Order $order): int => $order->getId(), $result) ]
            );
        }

        return new JsonResponse($this->serializer->serialize($result, 'json', OrderSerializationContext::create()), json: true);
    }

    /**
     * The order disappears from one school year and appears in another, which amounts to deleting and creating it. So the
     * same right is needed, and orders of siblings stand in the way as they do for deleting.
     *
     * @return Order[]
     */
    private function findOrdersPreventingOtherSchoolYear(OrderUpdate $update, Order $order): array {
        if(!$this->isOtherSchoolYear($update, $order)) {
            return [ ];
        }

        if(!$this->authorizationChecker->isGranted(ApiWriteVoter::CREATE_AND_DELETE)) {
            throw new AccessDeniedHttpException('Dieses Token darf das Schuljahr nicht ändern.');
        }

        return $this->orderRepository->findAllReferringTo($order->getStudent(), $order->getSchoolYear());
    }

    private function isOtherSchoolYear(OrderUpdate $update, Order $order): bool {
        return ApiValues::isSent($update, 'schoolYear') && $update->schoolYear !== $order->getSchoolYear();
    }

    private function changeSchoolYear(OrderUpdate $update, Order $order, ConstraintViolationListInterface $violations): void {
        if(!$this->isOtherSchoolYear($update, $order)) {
            return;
        }

        if($this->orderRepository->findForStudentInSchoolYear($order->getStudent(), $update->schoolYear) !== null) {
            $violations->add(ApiValues::violation('Der Schüler hat für dieses Schuljahr schon eine Bestellung.', 'schoolYear', UniqueEntity::NOT_UNIQUE_ERROR));
            return;
        }

        $order->setSchoolYear($update->schoolYear);
    }
}
