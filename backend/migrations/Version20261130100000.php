<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Permission\RoleBackfill;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Roles and scopes: role, role_scope, club_user_role tables with backfill of system roles, calendar editors and resource visibility';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE role (id VARCHAR(36) NOT NULL, name VARCHAR(60) NOT NULL, system_key VARCHAR(10) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, club_id VARCHAR(36) DEFAULT NULL, updated_by_id VARCHAR(36) DEFAULT NULL, INDEX IDX_57698A6A61190A32 (club_id), INDEX IDX_57698A6A896DBBDE (updated_by_id), UNIQUE INDEX uq_role_club_name (club_id, name), UNIQUE INDEX uq_role_system_key (system_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE role_scope (id VARCHAR(36) NOT NULL, scope VARCHAR(40) NOT NULL, entity_id VARCHAR(36) DEFAULT NULL, role_id VARCHAR(36) NOT NULL, INDEX IDX_F773BDFCD60322AC (role_id), UNIQUE INDEX uq_role_scope (role_id, scope, entity_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE club_user_role (id VARCHAR(36) NOT NULL, club_id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, role_id VARCHAR(36) NOT NULL, INDEX IDX_82E1664561190A32A76ED395 (club_id, user_id), INDEX idx_club_user_role_role (role_id), UNIQUE INDEX uq_club_user_role (club_id, user_id, role_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE role ADD CONSTRAINT FK_57698A6A61190A32 FOREIGN KEY (club_id) REFERENCES club (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE role ADD CONSTRAINT FK_57698A6A896DBBDE FOREIGN KEY (updated_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE role_scope ADD CONSTRAINT FK_F773BDFCD60322AC FOREIGN KEY (role_id) REFERENCES role (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE club_user_role ADD CONSTRAINT FK_82E1664561190A32A76ED395 FOREIGN KEY (club_id, user_id) REFERENCES club_user (club_id, user_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE club_user_role ADD CONSTRAINT FK_82E16645D60322AC FOREIGN KEY (role_id) REFERENCES role (id) ON DELETE CASCADE');
    }

    public function postUp(Schema $schema): void
    {
        new RoleBackfill($this->connection)->run();
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE club_user_role');
        $this->addSql('DROP TABLE role_scope');
        $this->addSql('DROP TABLE role');
    }
}
