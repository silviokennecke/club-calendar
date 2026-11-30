<?php

declare(strict_types=1);

namespace App\Permission;

use Doctrine\DBAL\Connection;

/** Creates the four system role rows with their fixed ids (idempotent, raw SQL so migrations can use it). */
class SystemRoleSeeder
{
    private const array NAMES = [
        'admin' => 'Admin',
        'editor' => 'Editor',
        'viewer' => 'Viewer',
        'member' => 'Member',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function seed(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        foreach (SystemRole::cases() as $role) {
            $this->connection->executeStatement(
                'INSERT IGNORE INTO role (id, club_id, name, system_key, created_at, updated_at, updated_by_id) VALUES (?, NULL, ?, ?, ?, ?, NULL)',
                [$role->id(), self::NAMES[$role->value], $role->value, $now, $now],
            );
        }
    }
}
