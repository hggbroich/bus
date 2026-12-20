<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\Checksum;
use App\Api\StudentChanger;
use App\ApiResource\StudentUpdate;
use App\Doctrine\LockingTransaction;
use App\Entity\Student;
use App\Repository\StudentRepositoryInterface;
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
 * Compares the checksum and saves in one transaction while the student is locked, so no change slips in between. The
 * response shows the student as reading does, so the school can keep the new checksum.
 *
 * @implements ProcessorInterface<StudentUpdate, Response>
 */
readonly class StudentUpdateProcessor implements ProcessorInterface {

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private StudentRepositoryInterface $studentRepository,
        private Checksum $checksum,
        private StudentChanger $studentChanger,
        private SerializerInterface $serializer
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        try {
            $student = $this->transaction->run(function() use($data): Student {
                $student = $this->studentRepository->findOneByExternalIdForUpdate($data->externalId);

                if($student === null) {
                    throw new NotFoundHttpException();
                }

                if(!hash_equals($this->checksum->forStudent($student), $data->checksum)) {
                    throw new PreconditionFailedHttpException('Der Schüler wurde inzwischen geändert. Bitte neu abrufen.');
                }

                $violations = $this->studentChanger->apply($data, $student);

                if(count($violations) > 0) {
                    throw new ValidationException($violations);
                }

                $this->em->flush();

                return $student;
            });
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Der Schüler wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        // Encoded as the reading API does it.
        return new JsonResponse($this->serializer->serialize($student, 'json', [ 'json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS ]), json: true);
    }
}
