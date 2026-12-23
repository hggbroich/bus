<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\ApiValues;
use App\Api\StudentChanger;
use App\ApiResource\StudentCreation;
use App\Doctrine\LockingTransaction;
use App\Entity\Student;
use App\Repository\StudentRepositoryInterface;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Checks the values as a change does. A student who exists already is reported instead of changed, so the school notices
 * if it sends the same student twice.
 *
 * @implements ProcessorInterface<StudentCreation, Response>
 */
readonly class StudentCreationProcessor implements ProcessorInterface {

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private StudentRepositoryInterface $studentRepository,
        private StudentChanger $studentChanger,
        private SerializerInterface $serializer
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        try {
            $student = $this->transaction->run(function() use($data): Student {
                $externalId = StringUtil::trim($data->externalId);

                if($this->studentRepository->findOneByExternalId($externalId) !== null) {
                    throw new ConflictHttpException('Diesen Schüler gibt es schon.');
                }

                // The import stores a missing house number as empty as well.
                $student = new Student()->setExternalId($externalId)->setHouseNumber('');

                $violations = ApiValues::missingFields($data, StudentCreation::RequiredFields);
                $violations->addAll($this->studentChanger->apply($data, $student));

                if(count($violations) > 0) {
                    throw new ValidationException($violations);
                }

                $this->em->persist($student);
                $this->em->flush();

                return $student;
            });
        } catch(UniqueConstraintViolationException) {
            throw new ConflictHttpException('Diesen Schüler oder seine E-Mail-Adresse gibt es inzwischen schon.');
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Der Schüler wird gerade bearbeitet. Bitte erneut versuchen.');
        }

        // Encoded as the reading API does it.
        return new JsonResponse($this->serializer->serialize($student, 'json', [ 'json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS ]), Response::HTTP_CREATED, json: true);
    }
}
