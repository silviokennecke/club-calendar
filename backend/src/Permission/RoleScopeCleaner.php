<?php

declare(strict_types=1);

namespace App\Permission;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Removes role entries that point at a calendar or resource which is being deleted (no FK: entity_id is polymorphic). */
final class RoleScopeCleaner
{
    public function __construct(private readonly Connection $connection, private readonly ScopeChecker $scopes)
    {
    }

    /** @param list<string> $entityIds */
    public function forEntities(array $entityIds): void
    {
        if ([] === $entityIds) {
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM role_scope WHERE entity_id IN (?)',
            [$entityIds],
            [ArrayParameterType::STRING],
        );
        $this->scopes->reset();
    }

    public function forClub(string $clubId): void
    {
        $ids = [];
        foreach (['calendar', 'resource'] as $table) {
            $ids = [...$ids, ...array_map('strval', $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE club_id = ?', $table), [$clubId]))];
        }
        $this->forEntities($ids);
    }
}
