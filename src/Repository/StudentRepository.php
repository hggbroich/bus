<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Override;

class StudentRepository extends AbstractTransactionalRepository implements StudentRepositoryInterface {

    #[Override]
    public function findOneByUuid(string $uuid): ?Student {
        return $this->em->getRepository(Student::class)->findOneBy(['uuid' => $uuid]);
    }

    #[Override]
    public function findOneByExternalId(string $externalId): ?Student {
        return $this->em->getRepository(Student::class)->findOneBy(['externalId' => $externalId]);
    }

    #[Override]
    public function findAll(): array {
        return $this->em->getRepository(Student::class)->findAll();
    }

    #[Override]
    public function findAllByStatus(string $status): array {
        return $this->em->getRepository(Student::class)->findBy(['status' => $status]);
    }

    #[Override]
    public function persist(Student $student): void {
        $this->em->persist($student);
        $this->flushIfNotInTransaction();
    }

    #[Override]
    public function remove(Student $student): void {
        $this->em->remove($student);
        $this->flushIfNotInTransaction();
    }

    #[Override]
    public function findAllByEmailOrId(array $emailsOrIds): array {
        $qb = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Student::class, 's');

        $qb
            ->where($qb->expr()->in('s.email', ':emailsOrIds'))
            ->orWhere($qb->expr()->in('s.externalId', ':emailsOrIds'))
            ->setParameter(':emailsOrIds', $emailsOrIds);

        return $qb->getQuery()->getResult();
    }

    #[Override]
    public function findAllCities(): array {
        return $this->em->createQueryBuilder()
            ->select('DISTINCT s.city')
            ->from(Student::class, 's')
            ->getQuery()
            ->getSingleColumnResult();
    }

    #[Override]
    public function findIdsInOrders(): array {
        $students = $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(o.student)')
            ->from(Order::class, 'o')
            ->getQuery()
            ->getSingleColumnResult();

        $siblings = $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(s.studentAtSchool)')
            ->from(StudentSibling::class, 's')
            ->where('s.studentAtSchool IS NOT NULL')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), array_values(array_unique([...$students, ...$siblings])));
    }

    #[Override]
    public function findOneByEmail(string $email): ?Student {
        return $this->em->getRepository(Student::class)->findOneBy(['email' => $email]);
    }

    #[Override]
    public function findOneByExternalIdForUpdate(string $externalId): ?Student {
        return $this->em->createQueryBuilder()
            ->select('s')
            ->from(Student::class, 's')
            ->where('s.externalId = :externalId')
            ->setParameter('externalId', $externalId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
