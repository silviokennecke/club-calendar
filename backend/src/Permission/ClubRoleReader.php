<?php

declare(strict_types=1);

namespace App\Permission;

use App\Entity\Club;
use App\Entity\User;
use App\Enum\ClubRole;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Reads the highest system role of members straight from club_user/club_user_role (never stale). */
class ClubRoleReader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** Null = not a member of the club. */
    public function role(Club|string $club, User|string $user): ?ClubRole
    {
        $value = $this->connection->fetchOne(
            'SELECT '.ClubRoleSql::expr().' FROM club_user cu WHERE cu.club_id = ? AND cu.user_id = ?',
            [$club instanceof Club ? $club->getId() : $club, $user instanceof User ? $user->getId() : $user],
        );

        return false === $value ? null : ClubRole::from((string) $value);
    }

    /** @return array<string, ClubRole> club id => role */
    public function rolesOfUser(User|string $user): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT cu.club_id, '.ClubRoleSql::expr().' FROM club_user cu WHERE cu.user_id = ?',
            [$user instanceof User ? $user->getId() : $user],
        );

        return array_map(static fn ($v) => ClubRole::from((string) $v), $rows);
    }

    /**
     * @param list<string> $userIds
     *
     * @return array<string, ClubRole> user id => role
     */
    public function rolesInClub(Club|string $club, array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT cu.user_id, '.ClubRoleSql::expr().' FROM club_user cu WHERE cu.club_id = ? AND cu.user_id IN (?)',
            [$club instanceof Club ? $club->getId() : $club, $userIds],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );

        return array_map(static fn ($v) => ClubRole::from((string) $v), $rows);
    }

    /**
     * System roles held through club_user_role (admin|editor|viewer); the implicit member role is not listed.
     *
     * @return list<string>
     */
    public function systemRoles(Club|string $club, User|string $user): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT role_id FROM club_user_role WHERE club_id = ? AND user_id = ?',
            [$club instanceof Club ? $club->getId() : $club, $user instanceof User ? $user->getId() : $user],
        );
        $out = [];
        foreach (SystemRole::cases() as $role) {
            if (SystemRole::Member !== $role && \in_array($role->id(), $ids, true)) {
                $out[] = $role->value;
            }
        }

        return $out;
    }

    public function countAdmins(Club|string $club): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM club_user_role WHERE club_id = ? AND role_id = ?',
            [$club instanceof Club ? $club->getId() : $club, SystemRole::Admin->id()],
        );
    }
}
