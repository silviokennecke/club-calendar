<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'calendar.simplified and calendar.default_location_id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calendar ADD simplified TINYINT(1) DEFAULT 0 NOT NULL, ADD default_location_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE calendar ADD CONSTRAINT FK_CALENDAR_DEFAULT_LOCATION FOREIGN KEY (default_location_id) REFERENCES location (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_CALENDAR_DEFAULT_LOCATION ON calendar (default_location_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calendar DROP FOREIGN KEY FK_CALENDAR_DEFAULT_LOCATION');
        $this->addSql('DROP INDEX IDX_CALENDAR_DEFAULT_LOCATION ON calendar');
        $this->addSql('ALTER TABLE calendar DROP simplified, DROP default_location_id');
    }
}
