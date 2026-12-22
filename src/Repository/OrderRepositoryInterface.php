<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use DateTime;

interface OrderRepositoryInterface {

    /**
     * @param Student[] $students
     * @param PaginationQuery $paginationQuery
     * @return PaginatedResult<Order>
     */
    public function findAllForStudentsPaginated(array $students, PaginationQuery $paginationQuery): PaginatedResult;

    public function findForStudentInSchoolYear(Student $student, int $schoolYear): ?Order;

    /**
     * Also finds the order of a student who is still listed with their former school.
     */
    public function findForSiblingInSchoolYear(StudentSibling $sibling, int $schoolYear): ?Order;

    public function findMostRecentForStudent(Student $student): ?Order;

    /**
     * @return Order[]
     */
    public function findAllListingSibling(Student $student): array;

    /**
     * Also finds orders which list the student from the time before they moved to this school.
     *
     * @return Order[]
     */
    public function findAllReferringTo(Student $student, int $schoolYear): array;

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

    /**
     * Locks the order and its siblings until the transaction ends and reloads both, so nobody changes them in between.
     * The lock on the siblings also blocks adding new ones. Needs an open transaction.
     */
    public function findOneByIdForUpdate(int $id): ?Order;

    public function persist(Order $order): void;

    /**
     * The continuation is no change of the order, so the time and the author of the last change stay.
     */
    public function markAsContinued(Order $order, DateTime $continuedAt): void;

    /**
     * Stores only the result of a check. A check does not change the order, so its timestamps and ticket must stay.
     */
    public function updateCheckResult(Order $order, bool $isIncorrect, DateTime $checkedAt): void;

    public function remove(Order $order): void;
}
