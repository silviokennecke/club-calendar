<?php

declare(strict_types=1);

namespace App\Permission;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\Resource;
use App\Entity\User;
use App\Enum\ClubRole;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Computes the effective scopes of a user in a club: union over the implicit Member role, assigned system and
 * custom roles and the legacy bridge (additive only). Cached per (user, club) until reset().
 */
final class ScopeChecker implements ResetInterface
{
    /** @var array<string, EffectiveScopes> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly ScopeResolver $resolver,
    ) {
    }

    public function effective(User|string $user, Club|string $club): EffectiveScopes
    {
        $userId = $user instanceof User ? $user->getId() : $user;
        $clubId = $club instanceof Club ? $club->getId() : $club;

        return $this->cache[$userId.'|'.$clubId] ??= $this->compute($userId, $clubId);
    }

    public function hasClubScope(User|string $user, Club|string $club, Scope $scope): bool
    {
        return $this->effective($user, $club)->hasClub($scope);
    }

    public function canDeleteClub(User|string $user, Club|string $club): bool
    {
        return $this->effective($user, $club)->canDeleteClub();
    }

    public function hasCalendarScope(User|string $user, Calendar $calendar, Scope $scope): bool
    {
        return $this->effective($user, $calendar->getClub())->hasCalendar($calendar->getId(), $scope);
    }

    public function hasResourceScope(User|string $user, Resource $resource, Scope $scope): bool
    {
        return $this->effective($user, $resource->getClub())->hasResource($resource->getId(), $scope);
    }

    public function invalidate(string $userId, string $clubId): void
    {
        unset($this->cache[$userId.'|'.$clubId]);
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    private function compute(string $userId, string $clubId): EffectiveScopes
    {
        $legacyRole = $this->connection->fetchOne(
            'SELECT role FROM club_user WHERE club_id = ? AND user_id = ?',
            [$clubId, $userId],
        );
        $none = static fn (): array => [];
        if (false === $legacyRole) {
            return new EffectiveScopes(false, [], [], [], [], [], $none, $none);
        }

        // [level][entityId|''] => list<Scope>
        $grants = [];
        $add = static function (Scope $scope, ?string $entityId) use (&$grants): void {
            $grants[$scope->level()->value][$entityId ?? ''][] = $scope;
        };
        $canDelete = false;
        $addSystem = static function (SystemRole $role) use ($add, &$canDelete): void {
            $canDelete = $canDelete || $role->canDeleteClub();
            foreach ($role->scopes() as $scope) {
                $add($scope, null);
            }
        };

        $addSystem(SystemRole::Member);
        $bridged = ClubRole::tryFrom((string) $legacyRole);
        if (null !== $bridged && null !== ($system = LegacyAccessBridge::systemRole($bridged))) {
            $addSystem($system);
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.club_id AS role_club, r.system_key, rs.scope, rs.entity_id
             FROM role r
             LEFT JOIN role_scope rs ON rs.role_id = r.id
             WHERE r.id = ? OR r.id IN (SELECT role_id FROM club_user_role WHERE club_id = ? AND user_id = ?)',
            [SystemRole::Member->id(), $clubId, $userId],
        );
        foreach ($rows as $row) {
            if (null === $row['role_club']) {
                if (null !== $row['system_key'] && SystemRole::Member->value !== $row['system_key']) {
                    $role = SystemRole::tryFrom((string) $row['system_key']);
                    if (null !== $role) {
                        $addSystem($role);
                    }
                }
            } elseif ($row['role_club'] !== $clubId) {
                continue;
            }
            $scope = null === $row['scope'] ? null : Scope::tryFrom((string) $row['scope']);
            if (null === $scope) {
                continue;
            }
            $entityId = null === $row['entity_id'] ? null : (string) $row['entity_id'];
            if (null !== $entityId && ScopeLevel::Club === $scope->level()) {
                continue;
            }
            $add($scope, $entityId);
        }

        $calendarIds = $this->connection->fetchFirstColumn(
            'SELECT cm.calendar_id FROM calendar_member cm JOIN calendar c ON c.id = cm.calendar_id
             WHERE cm.user_id = ? AND c.club_id = ?',
            [$userId, $clubId],
        );
        foreach ($calendarIds as $calendarId) {
            foreach (LegacyAccessBridge::calendarScopes() as $scope) {
                $add($scope, (string) $calendarId);
            }
        }
        if ($calendarIds) {
            foreach (LegacyAccessBridge::clubScopesForCalendarMember() as $scope) {
                $add($scope, null);
            }
        }

        $club = $this->resolver->resolve($grants['club'][''] ?? []);
        $calendarGlobal = $grants['calendar'][''] ?? [];
        foreach ($club as $scope) {
            array_push($calendarGlobal, ...$scope->impliedCalendarScopes());
        }

        $connection = $this->connection;

        return new EffectiveScopes(
            true,
            $this->toSet($club),
            $this->toSet($this->resolver->resolve($calendarGlobal)),
            $this->perEntity($grants['calendar'] ?? []),
            $this->toSet($this->resolver->resolve($grants['resource'][''] ?? [])),
            $this->perEntity($grants['resource'] ?? []),
            static fn (): array => array_map('strval', $connection->fetchFirstColumn('SELECT id FROM calendar WHERE club_id = ?', [$clubId])),
            static fn (): array => array_map('strval', $connection->fetchFirstColumn('SELECT id FROM resource WHERE club_id = ?', [$clubId])),
            $canDelete,
        );
    }

    /**
     * @param array<string, list<Scope>> $byEntity
     *
     * @return array<string, array<string, true>>
     */
    private function perEntity(array $byEntity): array
    {
        $out = [];
        foreach ($byEntity as $entityId => $scopes) {
            if ('' !== $entityId) {
                $out[$entityId] = $this->toSet($this->resolver->resolve($scopes));
            }
        }

        return $out;
    }

    /**
     * @param list<Scope> $scopes
     *
     * @return array<string, true>
     */
    private function toSet(array $scopes): array
    {
        $set = [];
        foreach ($scopes as $scope) {
            $set[$scope->value] = true;
        }

        return $set;
    }
}
