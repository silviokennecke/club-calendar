<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Permission\RoleBackfill;
use App\Permission\Scope;
use App\Permission\SystemRole;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop resource.visibility: reading a resource is the scope resource.calendar.read';
    }

    public function preUp(Schema $schema): void
    {
        new RoleBackfill($this->connection)->backfillResourceVisibility();
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE resource DROP visibility');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE resource ADD visibility VARCHAR(20) NOT NULL DEFAULT 'staff'");
        $this->addSql(
            "UPDATE resource SET visibility = 'members' WHERE EXISTS (SELECT 1 FROM role_scope s WHERE s.role_id = ? AND s.scope = ? AND s.entity_id = resource.id)",
            [SystemRole::Member->id(), Scope::ResourceCalendarRead->value],
        );
        $this->addSql('ALTER TABLE resource ALTER visibility DROP DEFAULT');
    }
}
