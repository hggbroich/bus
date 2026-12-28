<?php

namespace App\Repository;

use App\Entity\Student;

interface StudentRepositoryInterface extends TransactionalRepositoryInterface {

    public function findOneByUuid(string $uuid): ?Student;

    public function findOneByExternalId(string $externalId): ?Student;

    /**
     * @return Student[]
     */
    public function findAll(): array;

    /**
     * @param string $status
     * @return Student[]
     */
    public function findAllByStatus(string $status): array;

    /**
     * @param string[] $emailsOrIds
     * @return Student[]
     */
    public function findAllByEmailOrId(array $emailsOrIds): array;

    /**
     * @return string[]
     */
    public function findAllCities(): array;

    /**
     * @return int[] IDs of all students who have an order or are listed as sibling in one.
     */
    public function findIdsInOrders(): array;

    public function persist(Student $student): void;

    public function remove(Student $student): void;

    /**
     * Locks the student until the transaction ends and reloads it, so nobody changes it in between. Needs an open
     * transaction.
     */
    public function findOneByExternalIdForUpdate(string $externalId): ?Student;

    public function findOneByEmail(string $email): ?Student;
}
