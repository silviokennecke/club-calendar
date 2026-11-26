<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'resource_favorite: personal favourite resources';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE resource_favorite (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, user_id VARCHAR(36) NOT NULL, resource_id VARCHAR(36) NOT NULL, INDEX IDX_C6494474A76ED395 (user_id), INDEX idx_resource_favorite_resource (resource_id), UNIQUE INDEX uq_resource_favorite_user_resource (user_id, resource_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE resource_favorite ADD CONSTRAINT FK_C6494474A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE resource_favorite ADD CONSTRAINT FK_C649447489329D25 FOREIGN KEY (resource_id) REFERENCES resource (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE resource_favorite');
    }
}
