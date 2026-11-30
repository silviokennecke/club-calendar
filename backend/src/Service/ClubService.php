<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Enum\FeedSignup;
use App\Exception\ApiProblemException;
use App\Permission\ClubRoleReader;
use App\Permission\ClubRoleSql;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

readonly class ClubService
{
    public const string MEMBER_NOT_FOUND_CODE = 'member_not_found';
    public const string LAST_MEMBER_CODE = 'last_member';
    public const string LAST_MEMBER_OF_CLUB_CODE = 'last_member_of_club';
    public const string LAST_ADMIN_CODE = 'last_admin';
    public const string LAST_ADMIN_OF_CLUB_CODE = 'last_admin_of_club';
    public const string CREATION_RESTRICTED_CODE = 'club_creation_restricted';
    public const string FORBIDDEN_CODE = 'forbidden';
    public const string INVALID_ROLE_CODE = 'invalid_role';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UsageCounts $counts,
        private readonly Quota $quota,
        private readonly ClubCreationPolicy $creationPolicy,
        private readonly FeedMemberService $feedMembers,
        private readonly MemberSubscriptionService $subscriptions,
        private readonly ResourceFavoriteService $resourceFavorites,
        private readonly CalendarMemberService $calendarMembers,
        private readonly ClubRoleReader $roleReader,
    ) {
    }

    /**
     * The user's clubs with calendar and member counters (one grouped query per counter).
     */
    public function listClubs(User $user, bool $staffOnly = false): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('c', 'cal.id AS lastCalendarId')
            ->from(Club::class, 'c')
            ->join(ClubUser::class, 'cu', 'ON', 'cu.club = c')
            // The remembered calendar counts only while it exists and still belongs to this club.
            ->leftJoin(Calendar::class, 'cal', 'ON', 'cal.id = cu.lastCalendarId AND cal.club = c')
            ->where('cu.user = :user')
            ->setParameter('user', $user);
        /** @var list<array{0: Club, lastCalendarId: ?string}> $rows */
        $rows = $qb->getQuery()->getResult();
        $allRoles = $this->roleReader->rolesOfUser($user);
        if ($staffOnly) {
            $rows = array_values(array_filter($rows, fn (array $row) => ClubRole::MEMBER !== ($allRoles[$row[0]->getId()] ?? ClubRole::MEMBER)));
        }
        $clubs = array_map(fn (array $row) => $row[0], $rows);
        $lastCalendars = [];
        $roles = [];
        foreach ($rows as $row) {
            $lastCalendars[$row[0]->getId()] = $row['lastCalendarId'];
            $roles[$row[0]->getId()] = $allRoles[$row[0]->getId()] ?? ClubRole::MEMBER;
        }

        $ids = array_map(fn (Club $c) => $c->getId(), $clubs);
        $calendars = $this->counts->calendarsByClub($ids);
        $members = $this->counts->membersByClub($ids);
        $plainIds = array_keys(array_filter($roles, fn (ClubRole $r) => ClubRole::MEMBER === $r));
        $accessible = $this->calendarMembers->calendarsByClub($user, array_values($plainIds));

        return array_map(function (Club $club) use ($calendars, $members, $lastCalendars, $roles, $accessible) {
            if (ClubRole::MEMBER === $roles[$club->getId()]) {
                return $this->serializeClub($club) + ['role' => ClubRole::MEMBER->value, 'calendars' => $accessible[$club->getId()] ?? []];
            }
            $cals = $calendars[$club->getId()] ?? ['active' => 0, 'archived' => 0];

            return [
                'id' => $club->getId(),
                'name' => $club->getName(),
                'timezone' => $club->getTimezone(),
                'calendarCount' => $cals['active'],
                'archivedCalendarCount' => $cals['archived'],
                'memberCount' => $members[$club->getId()] ?? 0,
                'feedSignup' => $club->getFeedSignup()->value,
                'role' => $roles[$club->getId()]->value,
                'lastCalendarId' => $lastCalendars[$club->getId()] ?? null,
                '_count' => ['calendars' => $cals['active'] + $cals['archived']],
            ];
        }, $clubs);
    }

    /**
     * @param bool $operator console path: skips RESTRICT_CLUB_CREATION
     */
    public function createClub(User $user, string $name, string $timezone = 'Europe/Berlin', bool $operator = false): array
    {
        if ($operator || !$this->creationPolicy->isRestricted()) {
            return $this->persistClub($user, $name, $timezone);
        }

        // The bootstrap check (no club yet) has no row to lock, so serialise it with a server-wide named lock.
        $conn = $this->em->getConnection();
        $lock = 'club_creation_bootstrap_'.md5($conn->getDatabase() ?? '');
        if (1 !== (int) $conn->fetchOne('SELECT GET_LOCK(?, 10)', [$lock])) {
            throw new ApiProblemException(429, 'Club creation is busy, try again', 'rate_limited', null, ['Retry-After' => '1']);
        }
        try {
            if (!$this->creationPolicy->isCreationAllowed()) {
                throw new ApiProblemException(403, 'Creating clubs is restricted to operators', self::CREATION_RESTRICTED_CODE);
            }

            return $this->persistClub($user, $name, $timezone);
        } finally {
            $conn->executeQuery('SELECT RELEASE_LOCK(?)', [$lock])->free();
        }
    }

    private function persistClub(User $user, string $name, string $timezone): array
    {
        $this->quota->assertRoom(Quota::CLUBS_PER_USER, $user);
        $club = new Club();
        $club->setName($name);
        $club->setTimezone($timezone);
        $this->em->persist($club);

        $cu = new ClubUser();
        $cu->setClub($club);
        $cu->setUser($user);
        $cu->setRole(ClubRole::ADMIN);
        $this->em->persist($cu);
        $this->em->flush();

        return $this->serializeClub($club) + ['feedSignup' => $club->getFeedSignup()->value, 'role' => ClubRole::ADMIN->value];
    }

    /**
     * One club with its counters; `eventCount` and `feedCount` sum up all calendars (also archived
     * ones), i.e. what deleting the club removes.
     */
    public function getClub(Club $club, User $viewer): array
    {
        $id = $club->getId();
        $role = $this->roleReader->role($club, $viewer);
        if (ClubRole::MEMBER === $role) {
            return $this->serializeClub($club) + [
                'role' => ClubRole::MEMBER->value,
                'calendars' => $this->calendarMembers->calendarsByClub($viewer, [$id])[$id] ?? [],
            ];
        }
        $cals = $this->counts->calendarsByClub([$id])[$id] ?? ['active' => 0, 'archived' => 0];

        return $this->serializeClub($club) + [
            'feedSignup' => $club->getFeedSignup()->value,
            'role' => $role?->value,
            'calendarCount' => $cals['active'],
            'archivedCalendarCount' => $cals['archived'],
            'memberCount' => $this->counts->membersByClub([$id])[$id] ?? 0,
            'eventCount' => $this->counts->eventsByClub([$id])[$id] ?? 0,
            'feedCount' => $this->counts->feedsByClub([$id])[$id] ?? 0,
        ];
    }

    public function updateClub(Club $club, array $data): array
    {
        if (isset($data['name'])) {
            $club->setName(Input::string($data, 'name'));
        }
        if (isset($data['timezone'])) {
            $club->setTimezone((string) Input::timezone($data, 'timezone', false));
        }
        if (array_key_exists('feedSignup', $data)) {
            $signup = is_string($data['feedSignup']) ? FeedSignup::tryFrom($data['feedSignup']) : null;
            if (null === $signup) {
                throw Input::invalid('feedSignup', 'feedSignup must be one of '.implode(', ', FeedSignup::values()));
            }
            $club->setFeedSignup($signup);
        }
        $this->em->flush();

        return $this->serializeClub($club) + ['feedSignup' => $club->getFeedSignup()->value];
    }

    public function deleteClub(Club $club): void
    {
        $this->em->remove($club);
        $this->em->flush();
    }

    public const MEMBERS_MAX_PER_PAGE = 100;
    public const MEMBERS_DEFAULT_PER_PAGE = 10;

    /**
     * One page of members, ordered by name then id. `$search` matches name or e-mail (case-insensitive, LIKE
     * wildcards escaped), `$role` filters exactly.
     *
     * @return array{items: list<array{id: string, name: string, email: string, role: string}>, total: int}
     */
    public function listMembers(Club $club, int $page = 1, int $perPage = self::MEMBERS_DEFAULT_PER_PAGE, ?string $search = null, ?ClubRole $role = null): array
    {
        $conn = $this->em->getConnection();
        $roleExpr = ClubRoleSql::expr('cu');
        $where = 'cu.club_id = :club';
        $params = ['club' => $club->getId()];
        if (null !== $role) {
            $where .= ' AND ('.$roleExpr.') = :role';
            $params['role'] = $role->value;
        }
        if (null !== $search && '' !== $search) {
            $where .= ' AND (LOWER(u.name) LIKE :q OR LOWER(u.email) LIKE :q)';
            $params['q'] = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
        }
        $from = 'FROM club_user cu JOIN user u ON u.id = cu.user_id WHERE '.$where;

        $total = (int) $conn->fetchOne('SELECT COUNT(*) '.$from, $params);
        $rows = $conn->fetchAllAssociative(
            'SELECT u.id AS id, u.name AS name, u.email AS email, '.$roleExpr.' AS role '.$from.' ORDER BY u.name ASC, u.id ASC LIMIT '.(int) $perPage.' OFFSET '.(int) (($page - 1) * $perPage),
            $params,
        );

        return [
            'items' => array_map(static fn (array $r) => [
                'id' => $r['id'],
                'name' => $r['name'],
                'email' => $r['email'],
                'role' => (string) $r['role'],
            ], $rows),
            'total' => $total,
        ];
    }

    /**
     * Removes a member, or lets the actor leave (`$memberId` = the actor). Leaving is open to every role; removing
     * somebody else needs an admin (403 `forbidden`). A user id that is no member of the club, unknown or not a user
     * id at all, is the same 404 `member_not_found`: the answer never tells whether an account exists. The last member
     * can neither be removed nor leave (422 `last_member`), and neither can the last admin while others remain
     * (422 `last_admin`): a club never has zero members or zero admins. The club row is locked for the checks, so
     * two concurrent removals cannot empty the club.
     */
    public function removeMember(Club $club, string $memberId, User $actor): void
    {
        $this->em->wrapInTransaction(function () use ($club, $memberId, $actor): void {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
            if ($actor->getId() !== $memberId) {
                $this->assertAdmin($club, $actor);
            }
            $cu = $this->findMembership($club, $memberId);
            if ($this->countMembers($club) <= 1) {
                throw new ApiProblemException(422, 'The last member cannot be removed from a club', self::LAST_MEMBER_CODE);
            }
            if (ClubRole::ADMIN === $this->roleReader->role($club, $memberId) && $this->countAdmins($club) <= 1) {
                throw new ApiProblemException(422, 'The last admin cannot be removed from a club', self::LAST_ADMIN_CODE);
            }
            $this->feedMembers->removeAllOfUserInClub($club, $cu->getUser());
            $this->subscriptions->removeAllOfUserInClub($club, $cu->getUser());
            $this->resourceFavorites->removeAllOfUserInClub($club, $cu->getUser());
            $this->calendarMembers->removeAllOfUserInClub($club, $cu->getUser());
            $this->em->remove($cu);
            $this->em->flush();
        });
    }

    /**
     * Changes the role of a member (admins only, 403 `forbidden` otherwise; a member can change their own role only
     * as an admin, e.g. to step down). The last admin cannot be demoted (422 `last_admin`). Returns the member as in
     * a list item of {@see listMembers()}.
     */
    public function changeRole(Club $club, string $memberId, ClubRole $role, User $actor): array
    {
        return $this->em->wrapInTransaction(function () use ($club, $memberId, $role, $actor): array {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
            $this->assertAdmin($club, $actor);
            $cu = $this->findMembership($club, $memberId);
            if (ClubRole::ADMIN === $this->roleReader->role($club, $memberId) && ClubRole::ADMIN !== $role && $this->countAdmins($club) <= 1) {
                throw new ApiProblemException(422, 'The last admin cannot be demoted', self::LAST_ADMIN_CODE);
            }
            $cu->setRole($role);
            $this->em->flush();

            return [
                'id' => $cu->getUser()->getId(),
                'name' => $cu->getUser()->getName(),
                'email' => $cu->getUser()->getEmail(),
                'role' => $role->value,
            ];
        });
    }

    /** Re-checked under the club lock: the role the voter saw may have changed in the meantime. */
    private function assertAdmin(Club $club, User $actor): void
    {
        $cu = $this->em->getRepository(ClubUser::class)->findOneBy(['club' => $club, 'user' => $actor]);
        if (null === $cu) {
            throw new ApiProblemException(403, 'Not a member of this club', self::FORBIDDEN_CODE);
        }
        if (ClubRole::ADMIN !== $this->roleReader->role($club, $actor)) {
            throw new ApiProblemException(403, 'Only club admins can do this', self::FORBIDDEN_CODE);
        }
    }

    private function findMembership(Club $club, string $memberId): ClubUser
    {
        $cu = $this->em->getRepository(ClubUser::class)->findOneBy(['club' => $club, 'user' => $memberId]);
        if (!$cu) {
            throw new ApiProblemException(404, 'Member not found', self::MEMBER_NOT_FOUND_CODE);
        }

        return $cu;
    }

    /**
     * Locks the clubs of the user (in id order, so concurrent calls cannot deadlock) and fails with 422
     * `last_member_of_club` if the user is the only member of one of them. Must run inside a transaction
     * that also removes the memberships (account deletion).
     */
    public function assertNotLastMemberAnywhere(User $user): void
    {
        $clubs = $this->em->createQueryBuilder()
            ->select('c')
            ->from(Club::class, 'c')
            ->join(ClubUser::class, 'cu', 'ON', 'cu.club = c')
            ->where('cu.user = :user')
            ->orderBy('c.id', 'ASC')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
        foreach ($clubs as $club) {
            $this->em->lock($club, LockMode::PESSIMISTIC_WRITE);
        }
        foreach ($clubs as $club) {
            if ($this->countMembers($club) <= 1) {
                throw new ApiProblemException(422, 'You are the last member of a club; delete the club first', self::LAST_MEMBER_OF_CLUB_CODE);
            }
        }
        foreach ($clubs as $club) {
            if (ClubRole::ADMIN === $this->roleReader->role($club, $user) && $this->countAdmins($club) <= 1) {
                throw new ApiProblemException(422, 'You are the last admin of a club; promote another member or delete the club first', self::LAST_ADMIN_OF_CLUB_CODE);
            }
        }
    }

    private function countMembers(Club $club): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(cu.user) FROM '.ClubUser::class.' cu WHERE cu.club = :club')
            ->setParameter('club', $club)
            ->getSingleScalarResult();
    }

    private function countAdmins(Club $club): int
    {
        return $this->roleReader->countAdmins($club);
    }

    private function serializeClub(Club $club): array
    {
        return [
            'id' => $club->getId(),
            'name' => $club->getName(),
            'timezone' => $club->getTimezone(),
        ];
    }
}
