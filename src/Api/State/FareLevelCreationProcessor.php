<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\FareLevelCreation;
use App\Entity\FareLevel;
use App\Repository\FareLevelRepositoryInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Override;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @implements ProcessorInterface<FareLevelCreation, Response>
 */
readonly class FareLevelCreationProcessor implements ProcessorInterface {

    public function __construct(
        private FareLevelRepositoryInterface $fareLevelRepository,
        private SerializerInterface $serializer
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        $city = StringUtil::trim($data->city);
        $name = StringUtil::trim($data->name ?? '');

        if($this->fareLevelRepository->findOneByCity($city) !== null) {
            throw new ConflictHttpException('Für diesen Ort gibt es schon eine Preisstufe.');
        }

        $fareLevel = new FareLevel()
            ->setCity($city)
            ->setName($name === '' ? $city : $name)
            ->setLevel(StringUtil::trim($data->level));

        try {
            $this->fareLevelRepository->persist($fareLevel);
        } catch(UniqueConstraintViolationException) {
            throw new ConflictHttpException('Für diesen Ort gibt es schon eine Preisstufe.');
        }

        // Encoded as the reading API does it.
        return new JsonResponse($this->serializer->serialize($fareLevel, 'json', [ 'json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS ]), Response::HTTP_CREATED, json: true);
    }
}
