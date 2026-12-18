<?php

namespace App\Tests\Functional\Audit;

use App\Command\AuditLogCleanupCommand;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use SchulIT\CommonBundle\Helper\DateHelper;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

class AuditLogCleanupTest extends FunctionalTestCase {

    public function testEntriesOlderThanRetentionAreRemoved(): void {
        [ $old, $recent ] = $this->createEntries();

        $this->cleanup(30);

        $this->assertSame([ $recent ], $this->fetchStudentAuditIds([ $old, $recent ]));
    }

    public function testRetentionOfZeroDaysKeepsAllEntries(): void {
        [ $old, $recent ] = $this->createEntries();

        $this->cleanup(0);

        $this->assertSame([ $old, $recent ], $this->fetchStudentAuditIds([ $old, $recent ]));
    }

    public function testNegativeRetentionIsRejected(): void {
        [ $old, $recent ] = $this->createEntries();

        $this->assertSame(Command::FAILURE, $this->cleanup(-1));
        $this->assertSame([ $old, $recent ], $this->fetchStudentAuditIds([ $old, $recent ]));
    }

    /**
     * @return int[] an entry of last year and one of yesterday
     */
    private function createEntries(): array {
        $connection = $this->em()->getConnection();
        $ids = [ ];

        foreach([ '-1 year', '-1 day' ] as $createdAt) {
            $connection->insert('student_audit', [
                'type' => 'update',
                'object_id' => '1',
                'diffs' => '{}',
                'created_at' => new DateTime($createdAt)->format('Y-m-d H:i:s')
            ]);
            $ids[] = (int)$connection->lastInsertId();
        }

        return $ids;
    }

    private function cleanup(int $retentionDays): int {
        $command = new AuditLogCleanupCommand($retentionDays, self::getContainer()->get(EntityManagerInterface::class), self::getContainer()->get(DateHelper::class));
        return $command(new SymfonyStyle(new ArrayInput([ ]), new BufferedOutput()));
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    private function fetchStudentAuditIds(array $ids): array {
        return array_map('intval', $this->em()->getConnection()->fetchFirstColumn(
            sprintf('SELECT id FROM student_audit WHERE id IN (%s) ORDER BY id', implode(',', $ids))
        ));
    }
}
