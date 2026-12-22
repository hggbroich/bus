<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\Student;
use DateTime;

interface OrderRepositoryInterface {

    /**
     * @param Student[] $students
     * @param PaginationQuery $paginationQuery
     * @return PaginatedResult<Order>
     */
    public function findAllForStudentsPaginated(array $students, PaginationQuery $paginationQuery): PaginatedResult;

    public function findForStudentInSchoolYear(Student $student, int $schoolYear): ?Order;

    public function findMostRecentForStudent(Student $student): ?Order;

    /**
     * @return Order[]
     */
    public function findAllListingSibling(Student $student): array;

    /**
     * @param DateTime $start
     * @param DateTime $end
     * @return Order[]
     */
    public function findAllRange(DateTime $start, DateTime $end): array;

    /**
     * @return Order[]
     */
    public function findAllInSchoolYear(int $schoolYear): array;

    /**
     * @return Order[] Orders of this and all later school years.
     */
    public function findAllFromSchoolYear(int $schoolYear): array;

    /**
     * @param int $id
     * @return Order|null
     */
    public function findOneById(int $id): ?Order;

    public function persist(Order $order): void;

    /**
     * Stores only the result of a check. A check does not change the order, so its timestamps and ticket must stay.
     */
    public function updateCheckResult(Order $order, bool $isIncorrect, DateTime $checkedAt): void;

    public function remove(Order $order): void;
}
