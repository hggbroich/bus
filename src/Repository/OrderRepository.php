<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use DateTime;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Override;

class OrderRepository extends AbstractRepository implements OrderRepositoryInterface {

    #[Override]
    public function findAllForStudentsPaginated(array $students, PaginationQuery $paginationQuery): PaginatedResult {
        $qb = $this->em->createQueryBuilder()
            ->select(['o', 's'])
            ->from(Order::class, 'o')
            ->join('o.student', 's')
            ->where('s.id IN (:students)')
            ->setParameter('students', $students)
            ->orderBy('o.createdAt', 'DESC');

        return PaginatedResult::fromQueryBuilder($qb, $paginationQuery);
    }

    #[Override]
    public function findForStudentInSchoolYear(Student $student, int $schoolYear): ?Order {
        return $this->em->createQueryBuilder()
            ->select(['o', 's'])
            ->from(Order::class, 'o')
            ->join('o.student', 's')
            ->where('s.id = :student')
            ->andWhere('o.schoolYear = :schoolYear')
            ->setParameter('student', $student)
            ->setParameter('schoolYear', $schoolYear)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    #[Override]
    public function findForSiblingInSchoolYear(StudentSibling $sibling, int $schoolYear): ?Order {
        if($sibling->getStudentAtSchool() !== null) {
            return $this->findForStudentInSchoolYear($sibling->getStudentAtSchool(), $schoolYear);
        }

        $orders = $this->em->createQueryBuilder()
            ->select(['o', 's'])
            ->from(Order::class, 'o')
            ->join('o.student', 's')
            ->where('s.birthday = :birthday')
            ->andWhere('o.schoolYear = :schoolYear')
            ->setParameter('birthday', $sibling->getBirthday(), Types::DATE_MUTABLE)
            ->setParameter('schoolYear', $schoolYear)
            ->getQuery()
            ->getResult();

        return array_find($orders, fn(Order $order): bool => $sibling->refersTo($order->getStudent()));
    }

    #[Override]
    public function persist(Order $order): void {
        $this->em->persist($order);
        $this->em->flush();
    }

    #[Override]
    public function markAsContinued(Order $order, DateTime $continuedAt): void {
        $this->em->createQueryBuilder()
            ->update(Order::class, 'o')
            ->set('o.continuedAt', ':continuedAt')
            ->where('o.id = :id')
            ->setParameter('continuedAt', $continuedAt)
            ->setParameter('id', $order->getId())
            ->getQuery()
            ->execute();
    }

    #[Override]
    public function updateCheckResult(Order $order, bool $isIncorrect, DateTime $checkedAt): void {
        $this->em->createQueryBuilder()
            ->update(Order::class, 'o')
            ->set('o.isIncorrect', ':isIncorrect')
            ->set('o.lastCheckedAt', ':checkedAt')
            ->where('o.id = :id')
            ->setParameter('isIncorrect', $isIncorrect)
            ->setParameter('checkedAt', $checkedAt)
            ->setParameter('id', $order->getId())
            ->getQuery()
            ->execute();
    }

    #[Override]
    public function remove(Order $order): void {
        $this->em->remove($order);
        $this->em->flush();
    }


    #[Override]
    public function findMostRecentForStudent(Student $student): ?Order {
        return $this->em->createQueryBuilder()
            ->select(['o', 's'])
            ->from(Order::class, 'o')
            ->join('o.student', 's')
            ->where('s.id = :student')
            ->setParameter('student', $student)
            ->setMaxResults(1)
            ->orderBy('o.createdAt', 'DESC')
            ->getQuery()
            ->getOneOrNullResult();
    }

    #[Override]
    public function findAllListingSibling(Student $student): array {
        // The siblings are not selected, as the orders would hold only the one found otherwise.
        return $this->em->createQueryBuilder()
            ->select('o')
            ->from(Order::class, 'o')
            ->join('o.siblings', 's')
            ->where('s.studentAtSchool = :student')
            ->setParameter('student', $student)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function findAllReferringTo(Student $student, int $schoolYear): array {
        $orders = $this->em->createQueryBuilder()
            ->select('o')
            ->distinct()
            ->from(Order::class, 'o')
            ->join('o.siblings', 's')
            ->where('o.schoolYear = :schoolYear')
            ->andWhere('s.studentAtSchool = :student OR (s.studentAtSchool IS NULL AND s.birthday = :birthday)')
            ->setParameter('schoolYear', $schoolYear)
            ->setParameter('student', $student)
            ->setParameter('birthday', $student->getBirthday(), Types::DATE_MUTABLE)
            ->getQuery()
            ->getResult();

        return array_values(array_filter(
            $orders,
            fn(Order $order): bool => $order->getSiblings()->exists(fn(int $key, StudentSibling $sibling): bool => $sibling->refersTo($student))
        ));
    }

    #[Override]
    public function findAllRange(DateTime $start, DateTime $end): array {
        return $this->em->createQueryBuilder()
            ->select(['o', 's', 't', 'l', 'c'])
            ->from(Order::class, 'o')
            ->leftJoin('o.student', 's')
            ->leftJoin('o.ticket', 't')
            ->leftJoin('o.fareLevel', 'l')
            ->leftJoin('o.depositorCountry', 'c')
            ->where('o.createdAt BETWEEN :start AND :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function findAllInSchoolYear(int $schoolYear): array {
        return $this->em->createQueryBuilder()
            ->select(['o', 's'])
            ->from(Order::class, 'o')
            ->leftJoin('o.student', 's')
            ->where('o.schoolYear = :schoolYear')
            ->setParameter('schoolYear', $schoolYear)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function findAllFromSchoolYear(int $schoolYear): array {
        return $this->em->createQueryBuilder()
            ->select(['o', 's', 'sibling', 'studentAtSchool'])
            ->from(Order::class, 'o')
            ->join('o.student', 's')
            ->leftJoin('o.siblings', 'sibling')
            ->leftJoin('sibling.studentAtSchool', 'studentAtSchool')
            ->where('o.schoolYear >= :schoolYear')
            ->setParameter('schoolYear', $schoolYear)
            ->orderBy('o.lastname')
            ->addOrderBy('o.firstname')
            ->addOrderBy('o.schoolYear')
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function findOneById(int $id): ?Order {
        return $this->em->createQueryBuilder()
            ->select(['o', 's'])
            ->from(Order::class, 'o')
            ->join('o.student', 's')
            ->where('o.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    #[Override]
    public function findOneByIdForUpdate(int $id): ?Order {
        return $this->em->createQueryBuilder()
            ->select(['o', 'sibling'])
            ->from(Order::class, 'o')
            ->leftJoin('o.siblings', 'sibling')
            ->where('o.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
