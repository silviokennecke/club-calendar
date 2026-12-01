<?php

declare(strict_types=1);

namespace App\Permission;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Derives the role model from the legacy data (club_user.role, calendar_member and resource.visibility while they exist).
 * Idempotent; plain SQL so the migration can run it without entities.
 */
class RoleBackfill
{
    private const int NAME_MAX = 60;
    private const string CALENDAR_ROLE_PREFIX = 'Bearbeiter: ';

    /** Editor scopes of the old per-calendar permission, granted on that calendar only. */
    private const array CALENDAR_SCOPES = [
        Scope::CalendarRead,
        Scope::CalendarDraftsRead,
        Scope::CalendarEventsWrite,
        Scope::CalendarEventsPublish,
        Scope::CalendarTemplatesManage,
        Scope::CalendarPropertiesManage,
        Scope::CalendarFeaturesManage,
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function run(): void
    {
        new SystemRoleSeeder($this->connection)->seed();
        $this->backfillClubRoles();
        $this->backfillCalendarMembers();
        $this->backfillResourceVisibility();
    }

    /** Assigns the admin/editor/viewer rows for members that lack them; a no-op once club_user.role is gone. */
    public function backfillClubRoles(): void
    {
        if (!$this->connection->createSchemaManager()->introspectTable('club_user')->hasColumn('role')) {
            return;
        }
        foreach ([SystemRole::Admin, SystemRole::Editor, SystemRole::Viewer] as $role) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT cu.club_id, cu.user_id FROM club_user cu
                 WHERE cu.role = ?
                   AND NOT EXISTS (SELECT 1 FROM club_user_role r WHERE r.club_id = cu.club_id AND r.user_id = cu.user_id AND r.role_id = ?)',
                [$role->value, $role->id()],
            );
            foreach ($rows as $row) {
                $this->assign($row['club_id'], $row['user_id'], $role->id());
            }
        }
    }

    /** Creates the calendar roles for legacy calendar_member rows; a no-op once the table is gone. */
    public function backfillCalendarMembers(): void
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['calendar_member'])) {
            return;
        }
        $calendars = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.club_id, c.name FROM calendar c
             WHERE EXISTS (SELECT 1 FROM calendar_member m WHERE m.calendar_id = c.id)
             ORDER BY c.id',
        );
        foreach ($calendars as $calendar) {
            $roleId = $this->findCalendarRole($calendar['club_id'], $calendar['id'])
                ?? $this->createCalendarRole($calendar['club_id'], $calendar['id'], $calendar['name']);

            $users = $this->connection->fetchFirstColumn(
                'SELECT m.user_id FROM calendar_member m
                 JOIN club_user cu ON cu.club_id = ? AND cu.user_id = m.user_id
                 WHERE m.calendar_id = ?
                   AND NOT EXISTS (SELECT 1 FROM club_user_role r WHERE r.club_id = cu.club_id AND r.user_id = cu.user_id AND r.role_id = ?)',
                [$calendar['club_id'], $calendar['id'], $roleId],
            );
            foreach ($users as $userId) {
                $this->assign($calendar['club_id'], $userId, $roleId);
            }
        }
    }

    private function findCalendarRole(string $clubId, string $calendarId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT r.id FROM role r JOIN role_scope s ON s.role_id = r.id
             WHERE r.club_id = ? AND r.name LIKE ? AND s.scope = ? AND s.entity_id = ?
             ORDER BY r.created_at LIMIT 1',
            [$clubId, self::CALENDAR_ROLE_PREFIX.'%', Scope::CalendarEventsPublish->value, $calendarId],
        );

        return false === $id ? null : (string) $id;
    }

    private function createCalendarRole(string $clubId, string $calendarId, string $calendarName): string
    {
        $name = $this->uniqueName($clubId, self::CALENDAR_ROLE_PREFIX.trim($calendarName));
        $id = Uuid::v7()->toRfc4122();
        $now = gmdate('Y-m-d H:i:s');
        $this->connection->executeStatement(
            'INSERT INTO role (id, club_id, name, system_key, created_at, updated_at, updated_by_id) VALUES (?, ?, ?, NULL, ?, ?, NULL)',
            [$id, $clubId, $name, $now, $now],
        );
        foreach (self::CALENDAR_SCOPES as $scope) {
            $this->addScope($id, $scope, $calendarId);
        }
        $this->addScope($id, Scope::ClubMcpAccess, null);

        return $id;
    }

    private function uniqueName(string $clubId, string $base): string
    {
        $base = mb_substr($base, 0, self::NAME_MAX);
        $candidate = $base;
        for ($n = 2; $this->nameTaken($clubId, $candidate); ++$n) {
            $suffix = " ($n)";
            $candidate = mb_substr($base, 0, self::NAME_MAX - mb_strlen($suffix)).$suffix;
        }

        return $candidate;
    }

    private function nameTaken(string $clubId, string $name): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM role WHERE club_id = ? AND name = ?', [$clubId, $name]);
    }

    /** Gives the Member role resource.calendar.read on every resource with visibility `members`; a no-op once the column is gone. */
    public function backfillResourceVisibility(): void
    {
        if (!$this->connection->createSchemaManager()->introspectTable('resource')->hasColumn('visibility')) {
            return;
        }
        $resources = $this->connection->fetchFirstColumn("SELECT id FROM resource WHERE visibility = 'members'");
        foreach ($resources as $resourceId) {
            $exists = $this->connection->fetchOne(
                'SELECT 1 FROM role_scope WHERE role_id = ? AND scope = ? AND entity_id = ?',
                [SystemRole::Member->id(), Scope::ResourceCalendarRead->value, $resourceId],
            );
            if (false === $exists) {
                $this->addScope(SystemRole::Member->id(), Scope::ResourceCalendarRead, $resourceId);
            }
        }
    }

    private function addScope(string $roleId, Scope $scope, ?string $entityId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO role_scope (id, role_id, scope, entity_id) VALUES (?, ?, ?, ?)',
            [Uuid::v7()->toRfc4122(), $roleId, $scope->value, $entityId],
        );
    }

    private function assign(string $clubId, string $userId, string $roleId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO club_user_role (id, club_id, user_id, role_id) VALUES (?, ?, ?, ?)',
            [Uuid::v7()->toRfc4122(), $clubId, $userId, $roleId],
        );
    }
}
