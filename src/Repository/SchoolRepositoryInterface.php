<?php

namespace App\Repository;

use App\Entity\School;

interface SchoolRepositoryInterface extends TransactionalRepositoryInterface {

    /**
     * @return School[]
     */
    public function findAll(): array;

    public function findById(int $id): ?School;

    /**
     * The school number is not unique in the portal, so more than one school may come back.
     *
     * @return School[]
     */
    public function findAllBySchoolNumber(int $schoolNumber): array;

    public function persist(School $school): void;

    public function remove(School $school): void;
}
