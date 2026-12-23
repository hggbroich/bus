<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Orders placed before the bus company assigned the data lack it. Orders of earlier school years are done.
 */
final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fills missing customer IDs and payment intervals of orders from 2026/27 on';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE `order` o JOIN student s ON s.id = o.student_id SET o.bus_company_customer_id = COALESCE(NULLIF(o.bus_company_customer_id, \'\'), s.bus_company_customer_id), o.payment_interval_id = COALESCE(o.payment_interval_id, s.payment_interval_id) WHERE o.school_year >= 2026');
    }

    public function down(Schema $schema): void
    {
    }
}
