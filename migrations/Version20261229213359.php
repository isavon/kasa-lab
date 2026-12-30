<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229213359 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add positive amount check to payment';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT chk_payment_amount_positive CHECK (amount > 0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment DROP CONSTRAINT chk_payment_amount_positive');
    }
}
