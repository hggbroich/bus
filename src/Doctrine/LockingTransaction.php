<?php

namespace App\Doctrine;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Two changes may block each other, and the database then ends one of them. As it drops the savepoint of the flush with
 * the transaction, rolling back fails and hides the reason. Whoever saves needs the reason to try again.
 */
readonly class LockingTransaction {

    public function __construct(
        private EntityManagerInterface $em
    ) { }

    /**
     * Does not flush, so a change which turns out to be invalid stays unsaved.
     *
     * @template T
     * @param callable(): T $change
     * @return T
     * @throws RetryableException if the change may succeed when tried again
     */
    public function run(callable $change): mixed {
        $this->em->beginTransaction();

        try {
            $result = $change();
            $this->em->commit();

            return $result;
        } catch(Throwable $e) {
            $this->rollback();

            throw $this->findRetryable($e) ?? $e;
        }
    }

    private function rollback(): void {
        $this->em->close(); // the entities may contain changes which must not be saved later

        try {
            $this->em->rollback();
        } catch(Exception) {
            $this->em->getConnection()->close();
        }
    }

    private function findRetryable(Throwable $e): RetryableException|null {
        for($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if($cause instanceof RetryableException) {
                return $cause;
            }
        }

        return null;
    }
}
