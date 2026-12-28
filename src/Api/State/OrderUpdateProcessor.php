<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\Checksum;
use App\Api\OrderChanger;
use App\Api\OrderSerializationContext;
use App\ApiResource\OrderUpdate;
use App\Doctrine\LockingTransaction;
use App\Entity\Order;
use App\Repository\OrderRepositoryInterface;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Serializer\SerializerInterface;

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
        private SerializerInterface $serializer
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        try {
            $order = $this->transaction->run(function() use($data): Order {
                $order = $this->orderRepository->findOneByIdForUpdate($data->id);

                if($order === null) {
                    throw new NotFoundHttpException();
                }

                if(!hash_equals($this->checksum->forOrder($order), $data->checksum)) {
                    throw new PreconditionFailedHttpException('Die Bestellung wurde inzwischen geändert. Bitte neu abrufen.');
                }

                $violations = $this->orderChanger->apply($data, $order);

                if(count($violations) > 0) {
                    throw new ValidationException($violations);
                }

                $this->em->flush();

                return $order;
            });
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Die Bestellung wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        return new JsonResponse($this->serializer->serialize($order, 'json', OrderSerializationContext::create()), json: true);
    }
}
