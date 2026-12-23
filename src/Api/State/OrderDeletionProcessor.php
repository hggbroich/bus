<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Checksum;
use App\Api\ChecksumHeader;
use App\Api\ConflictResponse;
use App\ApiResource\OrderUpdate;
use App\Doctrine\LockingTransaction;
use App\Entity\Order;
use App\Repository\OrderRepositoryInterface;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The tickets of siblings depend on this order. The school calculates them itself, so it first removes the student from
 * the orders of the siblings. Otherwise they would keep a ticket which is no longer theirs.
 *
 * @implements ProcessorInterface<OrderUpdate, Response>
 */
readonly class OrderDeletionProcessor implements ProcessorInterface {

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private OrderRepositoryInterface $orderRepository,
        private Checksum $checksum
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        $checksum = ChecksumHeader::read($context['request']);

        try {
            $siblingOrders = $this->transaction->run(function() use($data, $checksum): array {
                $order = $this->orderRepository->findOneByIdForUpdate($data->id) ?? throw new NotFoundHttpException();

                if(!hash_equals($this->checksum->forOrder($order), $checksum)) {
                    throw new PreconditionFailedHttpException('Die Bestellung wurde inzwischen geändert. Bitte neu abrufen.');
                }

                $siblingOrders = $this->orderRepository->findAllReferringTo($order->getStudent(), $order->getSchoolYear());

                if(count($siblingOrders) === 0) {
                    $this->em->remove($order);
                    $this->em->flush();
                }

                return $siblingOrders;
            });
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Die Bestellung wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        if(count($siblingOrders) > 0) {
            return ConflictResponse::create(
                'Bestellungen von Geschwistern führen den Schüler noch auf. Bitte erst dort entfernen.',
                [ 'orderIds' => array_map(fn(Order $order): int => $order->getId(), $siblingOrders) ]
            );
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
