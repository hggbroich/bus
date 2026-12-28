<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Checksum;
use App\Api\ChecksumHeader;
use App\ApiResource\StudentUpdate;
use App\Doctrine\LockingTransaction;
use App\Repository\StudentRepositoryInterface;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Removing a student removes the orders as well, which the school needs for billing. So a student in any order stays, as
 * with the import. The lock on the student also keeps parents from placing an order in between.
 *
 * @implements ProcessorInterface<StudentUpdate, Response>
 */
readonly class StudentDeletionProcessor implements ProcessorInterface {

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private StudentRepositoryInterface $studentRepository,
        private Checksum $checksum
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        $checksum = ChecksumHeader::read($context['request']);

        try {
            $this->transaction->run(function() use($data, $checksum): void {
                $student = $this->studentRepository->findOneByExternalIdForUpdate($data->externalId) ?? throw new NotFoundHttpException();

                if(!hash_equals($this->checksum->forStudent($student), $checksum)) {
                    throw new PreconditionFailedHttpException('Der Schüler wurde inzwischen geändert. Bitte neu abrufen.');
                }

                if(in_array($student->getId(), $this->studentRepository->findIdsInOrders(), true)) {
                    throw new ConflictHttpException('Der Schüler hat Bestellungen oder steht als Geschwister in einer Bestellung.');
                }

                $this->em->remove($student);
                $this->em->flush();
            });
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Der Schüler wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
