<?php

namespace App\Order\Continuation;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * The continuation runs in the background. Whoever waits for its result needs to know whether orders are still to come,
 * and whether some failed. The transport itself hides messages a worker handles right now and those waiting for another
 * try, so the table is read directly.
 */
readonly class ContinuationQueue {

    public function __construct(
        private Connection $connection,
        #[Autowire(service: 'messenger.default_serializer')] private SerializerInterface $serializer
    ) { }

    public function countWaiting(int $schoolYear): int {
        return $this->count('default', $schoolYear);
    }

    public function countFailed(int $schoolYear): int {
        return $this->count('failed', $schoolYear);
    }

    private function count(string $queueName, int $schoolYear): int {
        $bodies = $this->connection->iterateColumn('SELECT body FROM messenger_messages WHERE queue_name = ?', [ $queueName ]);
        $count = 0;

        foreach($bodies as $body) {
            $message = $this->serializer->decode([ 'body' => $body ])->getMessage();

            if($message instanceof ContinueOrderMessage && $message->schoolYear === $schoolYear) {
                $count++;
            }
        }

        return $count;
    }
}
