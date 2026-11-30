<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Permission\ClubRoleSql;
use App\Permission\RoleBackfill;
use App\Permission\SystemRoleSeeder;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'System roles live only in club_user_role: back-fill missing rows, drop club_user.role';
    }

    public function preUp(Schema $schema): void
    {
        new SystemRoleSeeder($this->connection)->seed();
        new RoleBackfill($this->connection)->backfillClubRoles();
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_club_user_club_role ON club_user');
        $this->addSql('ALTER TABLE club_user DROP role');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE club_user ADD role VARCHAR(10) NOT NULL DEFAULT 'member'");
        $this->addSql('UPDATE club_user SET role = '.ClubRoleSql::expr('club_user'));
        $this->addSql('ALTER TABLE club_user ALTER role DROP DEFAULT');
        $this->addSql('CREATE INDEX idx_club_user_club_role ON club_user (club_id, role)');
    }
}
