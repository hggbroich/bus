<?php

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use SchulIT\CommonBundle\Helper\DateHelper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * The log contains personal data, so it is kept only as long as configured. A retention of 0 days keeps all entries.
 * A negative retention is rejected, as it would delete the entries of today as well.
 */
#[AsCommand('app:audit:cleanup', description: 'Löscht Einträge aus dem Protokoll, die älter als AUDIT_RETENTION_DAYS Tage sind')]
#[AsCronTask('@daily')]
readonly class AuditLogCleanupCommand {

    public function __construct(
        #[Autowire('%env(int:AUDIT_RETENTION_DAYS)%')] private int $retentionDays,
        private EntityManagerInterface $em,
        private DateHelper $dateHelper
    ) { }

    public function __invoke(SymfonyStyle $style): int {
        if($this->retentionDays < 0) {
            $style->error('AUDIT_RETENTION_DAYS darf nicht negativ sein. Es wurden keine Einträge gelöscht.');
            return Command::FAILURE;
        }

        if($this->retentionDays === 0) {
            $style->success('Die Aufbewahrung ist auf 0 Tage gesetzt, alle Einträge bleiben erhalten.');
            return Command::SUCCESS;
        }

        $connection = $this->em->getConnection();
        $threshold = $this->dateHelper->getToday()->modify(sprintf('-%d days', $this->retentionDays));

        foreach($connection->fetchFirstColumn("SHOW TABLES LIKE '%\\_audit'") as $table) {
            $count = $connection->executeStatement(sprintf('DELETE FROM `%s` WHERE created_at < ?', $table), [ $threshold->format('Y-m-d') ]);
            $style->writeln(sprintf('%s: %d Einträge gelöscht', $table, $count));
        }

        $style->success('Protokoll aufgeräumt');

        return Command::SUCCESS;
    }
}
