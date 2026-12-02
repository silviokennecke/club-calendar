<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditAction;
use App\Audit\AuditRecorder;
use App\Entity\Club;
use App\Entity\ClubUserRole;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Exception\ApiProblemException;
use App\Permission\Scope;
use App\Permission\ScopeLevel;
use App\Permission\ScopeResolver;
use App\Permission\SystemRole;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/** Roles of a club: system roles (only entity additions editable) and custom roles with their explicit scopes. */
readonly class RoleService
{
    public const string ROLE_NOT_FOUND_CODE = 'role_not_found';
    public const string SYSTEM_ROLE_IMMUTABLE_CODE = 'system_role_immutable';
    public const string INVALID_SCOPE_CODE = 'invalid_scope';
    public const int MAX_ENTRIES = 1000;
    public const int NAME_MAX_LENGTH = 60;

    public function __construct(
        private EntityManagerInterface $em,
        private Quota $quota,
        private ScopeResolver $resolver,
        private UniqueNames $uniqueNames,
        private AuditRecorder $audit,
    ) {
    }

    /** Static registry for the clients: scopes with direct dependencies and the resolved system role sets. */
    public function registry(): array
    {
        $scopes = array_map(static fn (Scope $s) => [
            'scope' => $s->value,
            'level' => $s->level()->value,
            'requires' => array_map(static fn (Scope $r) => $r->value, $s->requires()),
            'impliedCalendarScopes' => array_map(static fn (Scope $r) => $r->value, $s->impliedCalendarScopes()),
        ], Scope::cases());
        $roles = array_map(fn (SystemRole $r) => [
            'id' => $r->id(),
            'systemKey' => $r->value,
            'scopes' => $this->values($this->withImplied($r->scopes())),
            'canDeleteClub' => $r->canDeleteClub(),
        ], [SystemRole::Admin, SystemRole::Editor, SystemRole::Viewer, SystemRole::Member]);

        return ['scopes' => $scopes, 'systemRoles' => $roles];
    }

    /** @return list<array<string, mixed>> */
    public function list(Club $club): array
    {
        $roles = $this->loadRoles($club);

        return $this->serialize($club, $roles);
    }

    public function create(Club $club, array $data): array
    {
        $name = $this->name($data);
        $entries = array_key_exists('scopes', $data) ? $this->parseEntries($club, $data['scopes'], 'scopes') : [];

        return $this->em->wrapInTransaction(function () use ($club, $name, $entries): array {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
            $this->quota->assertRoom(Quota::ROLES_PER_CLUB, $club);
            $this->assertNameFree($club, $name, null);
            $role = new Role($club, $name);
            $this->em->persist($role);
            foreach ($entries as $e) {
                $this->em->persist(new RoleScope($role, $e['scope'], $e['entityId']));
            }
            $this->em->flush();
            $this->audit->record(AuditAction::RoleCreated, 'role', $role->getId(), $club->getId(), null, [
                'name' => $name, 'scopes' => $this->entryList($entries),
            ]);

            return $this->serialize($club, [$role])[0];
        });
    }

    public function rename(Club $club, string $roleId, array $data): array
    {
        $name = $this->name($data);

        return $this->em->wrapInTransaction(function () use ($club, $roleId, $name): array {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
            $role = $this->customRole($club, $roleId);
            $this->assertNameFree($club, $name, $role->getId());
            $old = $role->getName();
            $role->setName($name);
            $this->em->flush();
            if ($old !== $role->getName()) {
                $this->audit->record(AuditAction::RoleUpdated, 'role', $role->getId(), $club->getId(), null, ['oldName' => $old, 'newName' => $role->getName()]);
            }

            return $this->serialize($club, [$role])[0];
        });
    }

    /** Replaces all entries of the role (system roles: only the entries with an entity id of this club). */
    public function replaceScopes(Club $club, string $roleId, array $data): array
    {
        if (!array_key_exists('entries', $data)) {
            throw Input::invalid('entries', 'entries is required');
        }
        $entries = $this->parseEntries($club, $data['entries'], 'entries');

        return $this->em->wrapInTransaction(function () use ($club, $roleId, $entries): array {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
            $role = $this->findRole($club, $roleId);
            if ($role->isSystem()) {
                foreach ($entries as $e) {
                    if (null === $e['entityId']) {
                        throw new ApiProblemException(422, 'System roles only accept additions for a single calendar or resource', self::SYSTEM_ROLE_IMMUTABLE_CODE, 'entries');
                    }
                }
            }
            $existing = $this->storedEntries($club, $role);
            $wantedKeys = [];
            foreach ($entries as $e) {
                $wantedKeys[self::key($e['scope'], $e['entityId'])] = $e;
            }
            $removed = [];
            foreach ($existing as $key => $row) {
                if (!isset($wantedKeys[$key])) {
                    $this->em->remove($row);
                    $removed[] = ['scope' => $row->getScope(), 'entityId' => $row->getEntityId()];
                }
            }
            $added = [];
            foreach ($wantedKeys as $key => $e) {
                if (!isset($existing[$key])) {
                    $this->em->persist(new RoleScope($role, $e['scope'], $e['entityId']));
                    $added[] = $e;
                }
            }
            $this->em->flush();
            if ($added || $removed) {
                $this->audit->record(AuditAction::RoleScopesChanged, 'role', $role->getId(), $club->getId(), null, [
                    'added' => $this->entryList($added), 'removed' => $this->entryList($removed),
                ]);
            }

            return $this->serialize($club, [$role])[0];
        });
    }

    public function delete(Club $club, string $roleId): void
    {
        $this->em->wrapInTransaction(function () use ($club, $roleId): void {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
            $role = $this->customRole($club, $roleId);
            $snapshot = ['name' => $role->getName(), 'scopes' => $this->entryList(array_map(
                static fn (RoleScope $r) => ['scope' => $r->getScope(), 'entityId' => $r->getEntityId()],
                array_values($this->storedEntries($club, $role)),
            ))];
            $this->em->createQuery('DELETE FROM '.ClubUserRole::class.' a WHERE a.role = :r')->setParameter('r', $role)->execute();
            $this->em->createQuery('DELETE FROM '.RoleScope::class.' s WHERE s.role = :r')->setParameter('r', $role)->execute();
            $id = $role->getId();
            $this->em->remove($role);
            $this->em->flush();
            $this->audit->record(AuditAction::RoleDeleted, 'role', $id, $club->getId(), null, $snapshot);
        });
    }

    /** @return list<Role> system roles by rank, then the club's roles by name */
    private function loadRoles(Club $club): array
    {
        /** @var list<Role> $rows */
        $rows = $this->em->createQuery('SELECT r FROM '.Role::class.' r WHERE r.club IS NULL OR r.club = :club')->setParameter('club', $club)->getResult();
        $order = ['admin' => 0, 'editor' => 1, 'viewer' => 2, 'member' => 3];
        usort($rows, static fn (Role $a, Role $b) => [$a->isSystem() ? 0 : 1, $order[$a->getSystemKey()?->value ?? ''] ?? 0, mb_strtolower($a->getName())]
            <=> [$b->isSystem() ? 0 : 1, $order[$b->getSystemKey()?->value ?? ''] ?? 0, mb_strtolower($b->getName())]);

        return $rows;
    }

    private function findRole(Club $club, string $roleId): Role
    {
        $role = $this->em->getRepository(Role::class)->find($roleId);
        if (null === $role || (null !== $role->getClub() && $role->getClub()->getId() !== $club->getId())) {
            throw new ApiProblemException(404, 'Role not found', self::ROLE_NOT_FOUND_CODE);
        }

        return $role;
    }

    private function customRole(Club $club, string $roleId): Role
    {
        $role = $this->findRole($club, $roleId);
        if ($role->isSystem()) {
            throw new ApiProblemException(422, 'System roles cannot be changed or deleted', self::SYSTEM_ROLE_IMMUTABLE_CODE);
        }

        return $role;
    }

    private function name(array $data): string
    {
        return trim(Input::string($data, 'name', self::NAME_MAX_LENGTH));
    }

    private function assertNameFree(Club $club, string $name, ?string $exceptId): void
    {
        $this->uniqueNames->assertUnique(Role::class, $club, $name, $exceptId);
        $wanted = UniqueNames::normalize($name);
        foreach (SystemRole::cases() as $system) {
            if (UniqueNames::normalize($system->value) === $wanted) {
                throw new ApiProblemException(422, sprintf('name: "%s" is reserved for a system role', $name), UniqueNames::CODE, 'name');
            }
        }
        $names = $this->em->getConnection()->fetchFirstColumn('SELECT name FROM role WHERE club_id IS NULL');
        foreach ($names as $systemName) {
            if (UniqueNames::normalize((string) $systemName) === $wanted) {
                throw new ApiProblemException(422, sprintf('name: "%s" is reserved for a system role', $name), UniqueNames::CODE, 'name');
            }
        }
    }

    /**
     * @return list<array{scope: Scope, entityId: ?string}>
     *
     * @throws ApiProblemException 400 malformed, 422 `invalid_scope`, 422 `unknown_reference`
     */
    private function parseEntries(Club $club, mixed $raw, string $field): array
    {
        if (!\is_array($raw) || !array_is_list($raw)) {
            throw Input::invalid($field, sprintf('%s must be a list', $field));
        }
        if (\count($raw) > self::MAX_ENTRIES) {
            throw Input::invalid($field, sprintf('%s must not have more than %d entries', $field, self::MAX_ENTRIES));
        }
        $calendarIds = $resourceIds = null;
        $out = [];
        foreach ($raw as $item) {
            if (\is_string($item)) {
                $item = ['scope' => $item];
            }
            if (!\is_array($item) || !\is_string($item['scope'] ?? null)) {
                throw Input::invalid($field, sprintf('%s entries need a scope', $field));
            }
            $entityId = $item['entityId'] ?? null;
            if (null !== $entityId && (!\is_string($entityId) || '' === $entityId)) {
                throw Input::invalid($field, 'entityId must be a string or null');
            }
            $scope = Scope::tryFrom($item['scope']);
            if (null === $scope) {
                throw new ApiProblemException(422, sprintf('%s: unknown scope', $field), self::INVALID_SCOPE_CODE, $field);
            }
            if (null !== $entityId) {
                if (ScopeLevel::Club === $scope->level()) {
                    throw new ApiProblemException(422, sprintf('%s: club scopes cannot be limited to an entity', $field), self::INVALID_SCOPE_CODE, $field);
                }
                $known = ScopeLevel::Calendar === $scope->level()
                    ? ($calendarIds ??= $this->clubIds('calendar', $club))
                    : ($resourceIds ??= $this->clubIds('resource', $club));
                if (!isset($known[$entityId])) {
                    throw new ApiProblemException(422, sprintf('%s: unknown calendar or resource', $field), 'unknown_reference', $field);
                }
            }
            $out[self::key($scope, $entityId)] = ['scope' => $scope, 'entityId' => $entityId];
        }

        return array_values($out);
    }

    /** @return array<string, true> */
    private function clubIds(string $table, Club $club): array
    {
        return array_fill_keys(array_map('strval', $this->em->getConnection()->fetchFirstColumn(
            sprintf('SELECT id FROM %s WHERE club_id = ?', $table),
            [$club->getId()],
        )), true);
    }

    /**
     * Stored entries of the role that belong to this club (system roles are shared: entries of other clubs stay out).
     *
     * @return array<string, RoleScope> by key
     */
    private function storedEntries(Club $club, Role $role): array
    {
        $out = [];
        $calendars = $this->clubIds('calendar', $club);
        $resources = $this->clubIds('resource', $club);
        foreach ($this->em->getRepository(RoleScope::class)->findBy(['role' => $role]) as $row) {
            $id = $row->getEntityId();
            if ($role->isSystem() && null === $id) {
                continue;
            }
            if (null !== $id && !isset($calendars[$id]) && !isset($resources[$id])) {
                continue;
            }
            $out[self::key($row->getScope(), $id)] = $row;
        }

        return $out;
    }

    /**
     * @param list<Role> $roles
     *
     * @return list<array<string, mixed>>
     */
    private function serialize(Club $club, array $roles): array
    {
        $conn = $this->em->getConnection();
        $ids = array_map(static fn (Role $r) => $r->getId(), $roles);
        $counts = $conn->fetchAllKeyValue(
            'SELECT role_id, COUNT(*) FROM club_user_role WHERE club_id = ? AND role_id IN (?) GROUP BY role_id',
            [$club->getId(), $ids],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
        $memberCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM club_user WHERE club_id = ?', [$club->getId()]);

        $out = [];
        foreach ($roles as $role) {
            $entries = [];
            foreach ($this->storedEntries($club, $role) as $row) {
                $entries[] = ['scope' => $row->getScope(), 'entityId' => $row->getEntityId()];
            }
            $global = $role->isSystem() ? $role->getSystemKey()->scopes() : [];
            $byEntity = [];
            foreach ($entries as $e) {
                if (null === $e['entityId']) {
                    $global[] = $e['scope'];
                } else {
                    $byEntity[$e['entityId']][] = $e['scope'];
                }
            }
            $out[] = [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'system' => $role->isSystem(),
                'systemKey' => $role->getSystemKey()?->value,
                'userCount' => SystemRole::Member === $role->getSystemKey() ? $memberCount : (int) ($counts[$role->getId()] ?? 0),
                'scopes' => $this->entryList($entries),
                'resolved' => $this->values($this->withImplied($this->resolver->resolve($global))),
                'resolvedByEntity' => (object) array_map(fn (array $s) => $this->values($this->resolver->resolve($s)), $byEntity),
            ];
        }

        return $out;
    }

    /**
     * Closure plus the calendar scopes that club scopes grant on every calendar.
     *
     * @param list<Scope> $resolved
     *
     * @return list<Scope>
     */
    private function withImplied(array $resolved): array
    {
        $all = $resolved;
        foreach ($resolved as $scope) {
            array_push($all, ...$scope->impliedCalendarScopes());
        }

        return $this->resolver->resolve($all);
    }

    /**
     * @param list<Scope> $scopes
     *
     * @return list<string>
     */
    private function values(array $scopes): array
    {
        return array_map(static fn (Scope $s) => $s->value, $scopes);
    }

    /**
     * @param list<array{scope: Scope, entityId: ?string}> $entries
     *
     * @return list<array{scope: string, entityId: ?string}>
     */
    private function entryList(array $entries): array
    {
        $list = array_map(static fn (array $e) => ['scope' => $e['scope']->value, 'entityId' => $e['entityId']], $entries);
        usort($list, static fn (array $a, array $b) => [$a['scope'], $a['entityId'] ?? ''] <=> [$b['scope'], $b['entityId'] ?? '']);

        return $list;
    }

    private static function key(Scope $scope, ?string $entityId): string
    {
        return $scope->value.'|'.($entityId ?? '');
    }
}
