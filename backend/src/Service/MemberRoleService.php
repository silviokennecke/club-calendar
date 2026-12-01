<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditAction;
use App\Audit\AuditRecorder;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Role;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Exception\ApiProblemException;
use App\Permission\ClubRoleReader;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use App\Permission\SystemRole;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Role assignments of club members. Every mutation runs in one transaction under the club row lock, re-checks the
 * actor's permissions against the current database state and writes the audit entries with the change.
 */
readonly class MemberRoleService
{
    public function __construct(
        private EntityManagerInterface $em,
        private Quota $quota,
        private ScopeChecker $scopes,
        private ClubRoleReader $roleReader,
        private AuditRecorder $audit,
    ) {
    }

    /**
     * Stored roles (the implicit Member role is not listed) per user, system roles first by rank, then by name.
     *
     * @param list<string> $userIds
     *
     * @return array<string, list<array{id: string, name: string, system: bool}>>
     */
    public function rolesByUser(Club|string $club, array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT cur.user_id, r.id, r.name, r.system_key FROM club_user_role cur JOIN role r ON r.id = cur.role_id
             WHERE cur.club_id = ? AND cur.user_id IN (?)',
            [$club instanceof Club ? $club->getId() : $club, $userIds],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['user_id']][] = ['id' => $r['id'], 'name' => $r['name'], 'system' => null !== $r['system_key'], 'rank' => self::rank($r['system_key'])];
        }
        foreach ($out as $userId => $roles) {
            usort($roles, static fn (array $a, array $b) => [$b['rank'], mb_strtolower($a['name'])] <=> [$a['rank'], mb_strtolower($b['name'])]);
            $out[$userId] = array_map(static fn (array $r) => ['id' => $r['id'], 'name' => $r['name'], 'system' => $r['system']], $roles);
        }

        return $out;
    }

    /** @return list<array{id: string, name: string, system: bool}> */
    public function rolesOf(Club|string $club, string $userId): array
    {
        return $this->rolesByUser($club, [$userId])[$userId] ?? [];
    }

    /** Fresh check against the database (the cached decision of the request may be stale under the lock). */
    public function assertCanManage(Club $club, User $actor): void
    {
        $this->scopes->invalidate($actor->getId(), $club->getId());
        if (!$this->scopes->hasClubScope($actor, $club, Scope::ClubPermissionsManage)) {
            throw new ApiProblemException(403, 'Only members with the permission to manage roles can do this', ClubService::FORBIDDEN_CODE);
        }
    }

    /**
     * Replaces the stored roles of a member. The implicit Member role may be listed and is ignored.
     *
     * @return array{id: string, name: string, email: string, role: string, roles: list<array{id: string, name: string, system: bool}>}
     */
    public function setRoles(Club $club, string $memberId, mixed $rawRoleIds, User $actor): array
    {
        if (!\is_array($rawRoleIds) || !array_is_list($rawRoleIds)) {
            throw Input::invalid('roleIds', 'roleIds must be a list of role ids');
        }
        foreach ($rawRoleIds as $id) {
            if (!\is_string($id)) {
                throw Input::invalid('roleIds', 'roleIds must be a list of role ids');
            }
        }
        $wanted = array_values(array_unique($rawRoleIds));
        if (\count($wanted) > Input::MAX_IDS) {
            throw Input::invalid('roleIds', sprintf('roleIds must not have more than %d distinct ids', Input::MAX_IDS));
        }

        return $this->em->wrapInTransaction(fn (): array => $this->apply($club, $memberId, $actor, static fn () => $wanted, true));
    }

    /**
     * Replaces only the system role (admin/editor/viewer; member = none), other assigned roles stay.
     *
     * @return array{id: string, name: string, email: string, role: string, roles: list<array{id: string, name: string, system: bool}>}
     */
    public function setSystemRole(Club $club, string $memberId, ClubRole $role, User $actor): array
    {
        return $this->em->wrapInTransaction(fn (): array => $this->apply($club, $memberId, $actor, function (array $current) use ($role): array {
            $systemIds = [SystemRole::Admin->id(), SystemRole::Editor->id(), SystemRole::Viewer->id()];
            $keep = array_values(array_diff($current, $systemIds));
            if (ClubRole::MEMBER !== $role) {
                $keep[] = $role->systemRole()->id();
            }

            return $keep;
        }, false));
    }

    /**
     * @param \Closure(list<string>): list<string> $target   current stored role ids => wanted role ids
     * @param bool                                 $validate wanted ids come from the client and must exist
     */
    private function apply(Club $club, string $memberId, User $actor, \Closure $target, bool $validate): array
    {
        $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
        $this->assertCanManage($club, $actor);
        $cu = $this->em->getRepository(ClubUser::class)->findOneBy(['club' => $club, 'user' => $memberId]);
        if (!$cu) {
            throw new ApiProblemException(404, 'Member not found', ClubService::MEMBER_NOT_FOUND_CODE);
        }

        $current = array_map('strval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT role_id FROM club_user_role WHERE club_id = ? AND user_id = ?',
            [$club->getId(), $memberId],
        ));
        $wanted = array_values(array_diff($target($current), [SystemRole::Member->id()]));
        $roles = $this->loadRoles($club, $wanted, $current);
        if ($validate) {
            foreach ($wanted as $id) {
                if (!isset($roles[$id])) {
                    throw new ApiProblemException(422, 'roleIds: unknown role', 'unknown_reference', 'roleIds');
                }
            }
        }
        $added = array_values(array_diff($wanted, $current));
        $removed = array_values(array_diff($current, $wanted));

        $adminId = SystemRole::Admin->id();
        if (\in_array($adminId, $added, true) && ClubRole::ADMIN !== $this->roleReader->role($club, $actor)) {
            throw new ApiProblemException(403, 'Only admins can grant the Admin role', ClubService::FORBIDDEN_CODE);
        }
        if (\in_array($adminId, $removed, true) && $this->roleReader->countAdmins($club) <= 1) {
            throw new ApiProblemException(422, 'The last admin cannot be demoted', ClubService::LAST_ADMIN_CODE);
        }
        $this->quota->assertTotalAtMost(Quota::ROLES_PER_USER_AND_CLUB, \count($wanted));

        foreach ($cu->getRoleAssignments()->toArray() as $assignment) {
            if (\in_array($assignment->getRole()->getId(), $removed, true)) {
                $cu->getRoleAssignments()->removeElement($assignment);
            }
        }
        foreach ($added as $id) {
            $row = new ClubUserRole($cu, $roles[$id]);
            $cu->getRoleAssignments()->add($row);
            $this->em->persist($row);
        }
        $this->em->flush();

        foreach ($removed as $id) {
            $this->recordAssignment(AuditAction::MemberRoleUnassigned, $club, $memberId, $id, isset($roles[$id]) ? $roles[$id]->getName() : '');
        }
        foreach ($added as $id) {
            $this->recordAssignment(AuditAction::MemberRoleAssigned, $club, $memberId, $id, $roles[$id]->getName());
        }
        $this->scopes->invalidate($memberId, $club->getId());

        $user = $cu->getUser();

        return [
            'id' => $user->getId(),
            'name' => $user->getName(),
            'email' => $user->getEmail(),
            'role' => ($this->roleReader->role($club, $memberId) ?? ClubRole::MEMBER)->value,
            'roles' => $this->rolesOf($club, $memberId),
        ];
    }

    /**
     * Roles that exist for the club (system or its own), by id.
     *
     * @param list<string> $wanted
     * @param list<string> $alsoLoad
     *
     * @return array<string, Role>
     */
    private function loadRoles(Club $club, array $wanted, array $alsoLoad): array
    {
        $ids = array_values(array_unique([...$wanted, ...$alsoLoad]));
        if ([] === $ids) {
            return [];
        }
        $found = $this->em->createQuery('SELECT r FROM '.Role::class.' r WHERE r.id IN (:ids) AND (r.club IS NULL OR r.club = :club)')
            ->setParameter('ids', $ids)
            ->setParameter('club', $club)
            ->getResult();
        $byId = [];
        foreach ($found as $role) {
            $byId[$role->getId()] = $role;
        }

        return $byId;
    }

    private function recordAssignment(AuditAction $action, Club $club, string $memberId, string $roleId, string $roleName): void
    {
        $this->audit->record($action, 'club_user', $club->getId(), $club->getId(), null, [
            'targetUserId' => $memberId, 'roleId' => $roleId, 'roleName' => $roleName,
        ]);
    }

    private static function rank(?string $systemKey): int
    {
        return match ($systemKey) {
            'admin' => 4,
            'editor' => 3,
            'viewer' => 2,
            'member' => 1,
            default => 0,
        };
    }
}
