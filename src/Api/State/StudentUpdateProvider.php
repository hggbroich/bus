<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\StudentUpdate;
use App\Repository\StudentRepositoryInterface;
use Override;

/**
 * Starts without any value of the student, so a request without a checksum fails instead of passing with the current
 * one.
 *
 * @implements ProviderInterface<StudentUpdate>
 */
readonly class StudentUpdateProvider implements ProviderInterface {

    public function __construct(
        private StudentRepositoryInterface $studentRepository
    ) {

    }

    #[Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): StudentUpdate|null {
        $externalId = (string)$uriVariables['externalId'];

        if($this->studentRepository->findOneByExternalId($externalId) === null) {
            return null;
        }

        return new StudentUpdate($externalId);
    }
}
