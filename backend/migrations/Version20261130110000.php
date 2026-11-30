<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Audit log: audit_entry table (append-only, actor cleared on account deletion)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE audit_entry (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, club_id VARCHAR(36) DEFAULT NULL, calendar_id VARCHAR(36) DEFAULT NULL, entity_type VARCHAR(40) NOT NULL, entity_id VARCHAR(36) NOT NULL, action VARCHAR(60) NOT NULL, actor_type VARCHAR(10) NOT NULL, batch_id VARCHAR(36) DEFAULT NULL, source VARCHAR(10) NOT NULL, context JSON DEFAULT NULL, schema_version SMALLINT UNSIGNED NOT NULL, actor_id VARCHAR(36) DEFAULT NULL, INDEX IDX_2C6AF98710DAF24A (actor_id), INDEX idx_audit_club_occurred (club_id, occurred_at), INDEX idx_audit_calendar (calendar_id), INDEX idx_audit_entity (entity_type, entity_id), INDEX idx_audit_occurred (occurred_at), INDEX idx_audit_batch (batch_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE audit_entry ADD CONSTRAINT FK_2C6AF98710DAF24A FOREIGN KEY (actor_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE audit_entry');
    }
}
