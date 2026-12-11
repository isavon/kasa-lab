<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204143411 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE idempotency_key (id UUID NOT NULL, idempotency_key VARCHAR(255) NOT NULL, request_hash VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, payment_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7FD1C1477FD1C147 ON idempotency_key (idempotency_key)');
        $this->addSql('CREATE INDEX IDX_7FD1C1474C3A3BB ON idempotency_key (payment_id)');
        $this->addSql('ALTER TABLE idempotency_key ADD CONSTRAINT FK_7FD1C1474C3A3BB FOREIGN KEY (payment_id) REFERENCES payment (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE idempotency_key DROP CONSTRAINT FK_7FD1C1474C3A3BB');
        $this->addSql('DROP TABLE idempotency_key');
    }
}
