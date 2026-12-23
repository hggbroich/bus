<?php

namespace App\Repository;

use App\Entity\User;

interface UserRepositoryInterface {

    public function findOneByUsername(string $username): ?User;

    /**
     * @param string[] $usernames
     * @return User[] The users with their students.
     */
    public function findAllByUsernames(array $usernames): array;

    public function persist(User $user): void;

    public function remove(User $user): void;
}
