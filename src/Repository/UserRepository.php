<?php

namespace App\Repository;

use App\Entity\User;
use Override;

class UserRepository extends AbstractRepository implements UserRepositoryInterface {

    public function findOneByUsername(string $username): ?User {
        return $this->em->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    #[Override]
    public function findAllByUsernames(array $usernames): array {
        return $this->em->createQueryBuilder()
            ->select([ 'u', 's' ])
            ->from(User::class, 'u')
            ->leftJoin('u.associatedStudents', 's')
            ->where('u.username IN (:usernames)')
            ->setParameter('usernames', $usernames)
            ->getQuery()
            ->getResult();
    }

    public function persist(User $user): void {
        $this->em->persist($user);
        $this->em->flush();
    }

    public function remove(User $user): void {
        $this->em->remove($user);
        $this->em->flush();
    }
}
