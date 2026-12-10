<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Audit\AuditConfig;
use App\Audit\AuditContext;
use App\Audit\AuditRecorder;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use App\Permission\SystemRole;
use App\Service\AuthService;
use App\Service\MemberRoleService;
use App\Service\Quota;
use App\Service\RoleService;
use App\Service\TokenService;
use App\Service\UniqueNames;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

class RoleManagementTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private Club $club;
    private \App\Entity\Calendar $calA;
    private \App\Entity\Calendar $calB;
    private int $n = 0;

    public static function setUpBeforeClass(): void
    {
        self::$client = static::createClient();
        self::$hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::$tokens = static::getContainer()->get(TokenService::class);
    }

    protected function setUp(): void
    {
        static::getContainer()->get('doctrine')->resetManager();
        self::$em = static::getContainer()->get(EntityManagerInterface::class);
        DatabaseResetter::reset(self::$em);
        $this->admin = TestHelper::createUser(self::$em, self::$hasher, 'admin@example.com');
        $this->club = TestHelper::createClub(self::$em, $this->admin);
        $this->calA = TestHelper::createCalendar(self::$em, $this->club, 'A');
        $this->calB = TestHelper::createCalendar(self::$em, $this->club, 'B');
    }

    protected function tearDown(): void
    {
        // keep the kernel alive across tests
    }

    private function req(User $who, string $method, string $uri, array $body = []): array
    {
        $result = TestHelper::jsonRequest(self::$client, $method, $uri, $body, TestHelper::authHeader($who, self::$tokens));
        // a failed request closes the manager of the booted kernel
        static::getContainer()->get('doctrine')->resetManager();
        self::$em = static::getContainer()->get(EntityManagerInterface::class);

        return $result;
    }

    private function base(string $suffix = ''): string
    {
        return '/api/clubs/'.$this->club->getId().$suffix;
    }

    private function member(ClubRole $role = ClubRole::MEMBER): User
    {
        $user = TestHelper::createUser(self::$em, self::$hasher, 'u'.++$this->n.'@example.com');
        TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->club->getId()), $user, $role);

        return $user;
    }

    /** @param list<Scope> $scopes */
    private function customRole(array $scopes, ?string $name = null): Role
    {
        $role = new Role(self::$em->find(Club::class, $this->club->getId()), $name ?? 'Role '.++$this->n);
        self::$em->persist($role);
        foreach ($scopes as $scope) {
            self::$em->persist(new RoleScope($role, $scope, null));
        }
        self::$em->flush();

        return $role;
    }

    private function assign(User $user, Role|SystemRole $role): void
    {
        $cu = self::$em->find(ClubUser::class, ['club' => $this->club->getId(), 'user' => $user->getId()]);
        $entity = $role instanceof Role ? $role : self::$em->getReference(Role::class, $role->id());
        self::$em->persist(new ClubUserRole($cu, $entity));
        self::$em->flush();
    }

    /** Plain member plus a custom role with exactly the given scopes. */
    private function userWith(array $scopes): User
    {
        $user = $this->member();
        $this->assign($user, $this->customRole($scopes));

        return $user;
    }

    private function manager(): User
    {
        return $this->userWith([Scope::ClubPermissionsManage]);
    }

    private function audit(?string $action = null): array
    {
        $rows = self::$em->getConnection()->fetchAllAssociative('SELECT * FROM audit_entry'.($action ? ' WHERE action = ?' : '').' ORDER BY id', $action ? [$action] : []);
        foreach ($rows as &$row) {
            $row['context'] = null === $row['context'] ? null : json_decode($row['context'], true);
        }

        return $rows;
    }

    public function testRegistryIsOpenToAnySignedInUser(): void
    {
        $r = $this->req($this->member(), 'GET', '/api/permissions/scopes');
        $this->assertSame(200, $r['status']);
        $byScope = array_column($r['body']['scopes'], null, 'scope');
        $this->assertCount(\count(Scope::cases()), $byScope);
        $this->assertSame(['club.members.read', 'club.members.invite'], $byScope['club.permissions.manage']['requires']);
        $this->assertContains('calendar.read', $byScope['club.calendars.manage']['impliedCalendarScopes']);
        $this->assertSame('calendar', $byScope['calendar.events.write']['level']);
        $sys = array_column($r['body']['systemRoles'], null, 'systemKey');
        $this->assertSame([], $sys['member']['scopes']);
        $this->assertTrue($sys['admin']['canDeleteClub']);
        $this->assertContains('calendar.drafts.read', $sys['editor']['scopes']);
        $this->assertNotContains('club.feeds.manage', $sys['editor']['scopes']);

        self::$client->request('GET', '/api/permissions/scopes');
        $this->assertSame(401, self::$client->getResponse()->getStatusCode());
    }

    public function testRoutesNeedPermissionsManage(): void
    {
        $other = $this->userWith([Scope::ClubMembersRead, Scope::ClubMembersInvite, Scope::ClubSettingsEdit]);
        $id = $this->customRole([])->getId();
        $target = $this->member();
        foreach ([
            ['GET', '/roles', []],
            ['POST', '/roles', ['name' => 'X']],
            ['PATCH', "/roles/$id", ['name' => 'Y']],
            ['PUT', "/roles/$id/scopes", ['entries' => []]],
            ['DELETE', "/roles/$id", []],
            ['PUT', '/members/'.$target->getId().'/roles', ['roleIds' => []]],
        ] as [$method, $path, $body]) {
            $this->assertSame(403, $this->req($other, $method, $this->base($path), $body)['status'], "$method $path");
        }
        $this->assertSame(200, $this->req($this->manager(), 'GET', $this->base('/roles'))['status']);
    }

    public function testListShowsSystemRolesFirstWithCounts(): void
    {
        $this->assign($this->member(), $this->customRole([Scope::CalendarRead], 'Reader'));
        $this->member(ClubRole::EDITOR);

        $r = $this->req($this->admin, 'GET', $this->base('/roles'));
        $this->assertSame(200, $r['status']);
        $this->assertSame(['admin', 'editor', 'viewer', 'member', null], array_column($r['body'], 'systemKey'));
        $byKey = array_column(array_filter($r['body'], static fn (array $role) => null !== $role['systemKey']), null, 'systemKey');
        $this->assertSame(1, $byKey['admin']['userCount']);
        $this->assertSame(1, $byKey['editor']['userCount']);
        $this->assertSame(3, $byKey['member']['userCount']);
        $custom = end($r['body']);
        $this->assertSame(['name' => 'Reader', 'system' => false, 'userCount' => 1], ['name' => $custom['name'], 'system' => $custom['system'], 'userCount' => $custom['userCount']]);
        $this->assertSame([['scope' => 'calendar.read', 'entityId' => null]], $custom['scopes']);
        $this->assertSame(['calendar.read'], $custom['resolved']);
        $this->assertSame([], $byKey['editor']['scopes']);
        $this->assertContains('calendar.events.write', $byKey['editor']['resolved']);
    }

    public function testCreateRenameDeleteAndValidation(): void
    {
        $r = $this->req($this->admin, 'POST', $this->base('/roles'), ['name' => ' Trainer ', 'scopes' => ['calendar.events.publish', ['scope' => 'club.locations.manage', 'entityId' => null], ['scope' => 'calendar.events.publish', 'entityId' => null]]]);
        $this->assertSame(201, $r['status']);
        $id = $r['body']['id'];
        $this->assertSame('Trainer', $r['body']['name']);
        $this->assertSame(
            [['scope' => 'calendar.events.publish', 'entityId' => null], ['scope' => 'club.locations.manage', 'entityId' => null]],
            $r['body']['scopes'],
            'duplicates are merged, only explicit scopes are stored',
        );
        $this->assertEqualsCanonicalizing(['calendar.events.publish', 'calendar.events.write', 'calendar.drafts.read', 'calendar.read', 'club.locations.manage'], $r['body']['resolved']);

        $dup = $this->req($this->admin, 'POST', $this->base('/roles'), ['name' => 'TRAINER']);
        $this->assertSame([422, 'duplicate_name'], [$dup['status'], $dup['body']['code']]);
        $sys = $this->req($this->admin, 'POST', $this->base('/roles'), ['name' => 'admin']);
        $this->assertSame([422, 'duplicate_name'], [$sys['status'], $sys['body']['code']]);
        $this->assertSame(400, $this->req($this->admin, 'POST', $this->base('/roles'), ['name' => ''])['status']);

        $r = $this->req($this->admin, 'PATCH', $this->base("/roles/$id"), ['name' => 'Coach']);
        $this->assertSame([200, 'Coach'], [$r['status'], $r['body']['name']]);

        $this->assertSame(200, $this->req($this->admin, 'DELETE', $this->base("/roles/$id"))['status']);
        $this->assertSame([404, 'role_not_found'], $this->codes($this->req($this->admin, 'DELETE', $this->base("/roles/$id"))));
        $this->assertSame([404, 'role_not_found'], $this->codes($this->req($this->admin, 'PATCH', $this->base('/roles/nope'), ['name' => 'Z'])));
    }

    private function codes(array $r): array
    {
        return [$r['status'], $r['body']['code'] ?? null];
    }

    public function testScopeEntryValidation(): void
    {
        $id = $this->customRole([])->getId();
        $put = fn (array $entries) => $this->codes($this->req($this->admin, 'PUT', $this->base("/roles/$id/scopes"), ['entries' => $entries]));

        $this->assertSame([422, 'invalid_scope'], $put([['scope' => 'nope.nothing']]));
        $this->assertSame([422, 'invalid_scope'], $put([['scope' => 'club.settings.edit', 'entityId' => $this->calA->getId()]]));
        $this->assertSame([422, 'unknown_reference'], $put([['scope' => 'calendar.read', 'entityId' => 'unknown']]));
        $this->assertSame([422, 'unknown_reference'], $put([['scope' => 'resource.calendar.read', 'entityId' => $this->calA->getId()]]), 'a calendar id is no resource');

        $other = TestHelper::createUser(self::$em, self::$hasher, 'o@example.com');
        $foreignClub = TestHelper::createClub(self::$em, $other, 'Other');
        $foreign = TestHelper::createCalendar(self::$em, $foreignClub, 'F');
        $this->assertSame([422, 'unknown_reference'], $put([['scope' => 'calendar.read', 'entityId' => $foreign->getId()]]));
        $this->assertSame(400, $this->req($this->admin, 'PUT', $this->base("/roles/$id/scopes"), ['entries' => 'x'])['status']);
        $this->assertSame(400, $this->req($this->admin, 'PUT', $this->base("/roles/$id/scopes"), [])['status']);

        $r = $this->req($this->admin, 'PUT', $this->base("/roles/$id/scopes"), ['entries' => [
            ['scope' => 'calendar.events.write', 'entityId' => $this->calA->getId()],
            ['scope' => 'calendar.events.write', 'entityId' => $this->calA->getId()],
            ['scope' => 'club.feeds.manage'],
        ]]);
        $this->assertSame(200, $r['status']);
        $this->assertCount(2, $r['body']['scopes']);
        $this->assertSame(['club.feeds.manage', 'club.feeds.read', 'club.feeds.secret'], $r['body']['resolved']);
        $this->assertSame([$this->calA->getId() => ['calendar.drafts.read', 'calendar.events.write', 'calendar.read']], (array) $r['body']['resolvedByEntity']);

        // a role of another club is unknown here
        $this->assertSame([404, 'role_not_found'], $this->codes($this->req($other, 'PUT', '/api/clubs/'.$foreignClub->getId()."/roles/$id/scopes", ['entries' => []])));
    }

    public function testSystemRolesAreImmutableButTakeEntityAdditions(): void
    {
        $adminId = SystemRole::Admin->id();
        $memberId = SystemRole::Member->id();
        $this->assertSame([422, 'system_role_immutable'], $this->codes($this->req($this->admin, 'PATCH', $this->base("/roles/$adminId"), ['name' => 'Boss'])));
        $this->assertSame([422, 'system_role_immutable'], $this->codes($this->req($this->admin, 'DELETE', $this->base("/roles/$adminId"))));
        $this->assertSame([422, 'system_role_immutable'], $this->codes($this->req($this->admin, 'PUT', $this->base("/roles/$memberId/scopes"), ['entries' => [['scope' => 'calendar.read']]])));

        $plain = $this->member();
        $this->assertSame(403, $this->req($plain, 'GET', "/api/calendars/{$this->calA->getId()}/events")['status']);
        $r = $this->req($this->admin, 'PUT', $this->base("/roles/$memberId/scopes"), ['entries' => [['scope' => 'calendar.read', 'entityId' => $this->calA->getId()]]]);
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['body']['system']);
        $this->assertSame([['scope' => 'calendar.read', 'entityId' => $this->calA->getId()]], $r['body']['scopes']);
        $this->assertSame([], $r['body']['resolved'], 'global set of Member stays empty');

        $this->assertSame(200, $this->req($plain, 'GET', "/api/calendars/{$this->calA->getId()}/events")['status'], 'every member reads calendar A now');
        $this->assertSame(403, $this->req($plain, 'GET', "/api/calendars/{$this->calB->getId()}/events")['status']);

        // entries of another club on the shared system role stay untouched by this club's replace
        $other = TestHelper::createUser(self::$em, self::$hasher, 'o@example.com');
        $foreignClub = TestHelper::createClub(self::$em, $other, 'Other');
        $foreign = TestHelper::createCalendar(self::$em, $foreignClub, 'F');
        self::$em->persist(new RoleScope(self::$em->getReference(Role::class, $memberId), Scope::CalendarRead, $foreign->getId()));
        self::$em->flush();
        $this->assertSame(200, $this->req($this->admin, 'PUT', $this->base("/roles/$memberId/scopes"), ['entries' => []])['status']);
        $this->assertSame(1, (int) self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM role_scope WHERE role_id = ? AND entity_id = ?', [$memberId, $foreign->getId()]));
        $this->assertSame(403, $this->req($plain, 'GET', "/api/calendars/{$this->calA->getId()}/events")['status']);
    }

    public function testMultipleRolesAreUnitedAndEntityEntriesStayOnTheirCalendar(): void
    {
        $writer = $this->customRole([Scope::CalendarEventsWrite], 'Writer');
        $locations = $this->customRole([Scope::ClubLocationsManage], 'Places');
        $onlyA = $this->customRole([], 'Only A');
        $this->assertSame(200, $this->req($this->admin, 'PUT', $this->base('/roles/'.$onlyA->getId().'/scopes'), ['entries' => [['scope' => 'calendar.read', 'entityId' => $this->calA->getId()]]])['status']);
        $user = $this->member();
        $uid = $user->getId();
        $cal = fn (string $id) => "/api/calendars/$id/events";
        $loc = $this->base('/locations');

        $this->assertSame([403, 403], [$this->req($user, 'GET', $cal($this->calA->getId()))['status'], $this->req($user, 'POST', $loc, ['name' => 'P'])['status']]);

        $r = $this->req($this->admin, 'PUT', $this->base("/members/$uid/roles"), ['roleIds' => [$onlyA->getId(), SystemRole::Member->id()]]);
        $this->assertSame(200, $r['status']);
        $this->assertSame([['id' => $onlyA->getId(), 'name' => 'Only A', 'system' => false]], $r['body']['roles']);
        $this->assertSame('member', $r['body']['role']);
        $this->assertSame(200, $this->req($user, 'GET', $cal($this->calA->getId()))['status']);
        $this->assertSame(403, $this->req($user, 'GET', $cal($this->calB->getId()))['status'], 'entity entry only on calendar A');

        $r = $this->req($this->admin, 'PUT', $this->base("/members/$uid/roles"), ['roleIds' => [$writer->getId(), $locations->getId()]]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['Places', 'Writer'], array_column($r['body']['roles'], 'name'));
        $this->assertSame(200, $this->req($user, 'GET', $cal($this->calB->getId()))['status'], 'role Writer reads every calendar via its dependencies');
        $this->assertSame(201, $this->req($user, 'POST', $loc, ['name' => 'Hall'])['status']);

        $this->assertSame(200, $this->req($this->admin, 'PUT', $this->base("/members/$uid/roles"), ['roleIds' => [$locations->getId()]])['status']);
        $this->assertSame(403, $this->req($user, 'GET', $cal($this->calA->getId()))['status']);
        $this->assertSame(201, $this->req($user, 'POST', $loc, ['name' => 'Hall 2'])['status']);

        $list = $this->req($this->admin, 'GET', $this->base('/members'));
        $mine = current(array_filter($list['body'], static fn (array $m) => $m['id'] === $uid));
        $this->assertSame([['id' => $locations->getId(), 'name' => 'Places', 'system' => false]], $mine['roles']);
        $adminId = $this->admin->getId();
        $adminRow = current(array_filter($list['body'], static fn (array $m) => $m['id'] === $adminId));
        $this->assertSame('admin', $adminRow['role']);
        $this->assertSame([['id' => SystemRole::Admin->id(), 'name' => $adminRow['roles'][0]['name'], 'system' => true]], $adminRow['roles']);
    }

    public function testAssignmentValidation(): void
    {
        $user = $this->member();
        $path = $this->base('/members/'.$user->getId().'/roles');
        $foreignOwner = TestHelper::createUser(self::$em, self::$hasher, 'o@example.com');
        $foreignClub = TestHelper::createClub(self::$em, $foreignOwner, 'Other');
        $foreignRole = new Role($foreignClub, 'Foreign');
        self::$em->persist($foreignRole);
        self::$em->flush();

        $this->assertSame([422, 'unknown_reference'], $this->codes($this->req($this->admin, 'PUT', $path, ['roleIds' => [$foreignRole->getId()]])));
        $this->assertSame([422, 'unknown_reference'], $this->codes($this->req($this->admin, 'PUT', $path, ['roleIds' => ['nope']])));
        $this->assertSame(400, $this->req($this->admin, 'PUT', $path, ['roleIds' => 'x'])['status']);
        $this->assertSame(400, $this->req($this->admin, 'PUT', $path, [])['status']);
        $this->assertSame([404, 'member_not_found'], $this->codes($this->req($this->admin, 'PUT', $this->base('/members/'.$foreignOwner->getId().'/roles'), ['roleIds' => []])));
    }

    public function testAdminRoleCanOnlyBeGrantedByAdminsButRevokedByManagers(): void
    {
        $manager = $this->manager();
        $second = $this->member(ClubRole::ADMIN);
        $adminRole = SystemRole::Admin->id();
        $plain = $this->member();

        $this->assertSame(403, $this->req($manager, 'PUT', $this->base('/members/'.$plain->getId().'/roles'), ['roleIds' => [$adminRole]])['status']);
        $this->assertSame(403, $this->req($manager, 'PATCH', $this->base('/members/'.$plain->getId()), ['role' => 'admin'])['status']);
        $this->assertSame(200, $this->req($manager, 'PATCH', $this->base('/members/'.$plain->getId()), ['role' => 'editor'])['status']);
        $this->assertSame(200, $this->req($this->admin, 'PUT', $this->base('/members/'.$plain->getId().'/roles'), ['roleIds' => [$adminRole]])['status']);

        // revoking needs only permissions.manage; the last admin stays
        $this->assertSame(200, $this->req($manager, 'PATCH', $this->base('/members/'.$plain->getId()), ['role' => 'viewer'])['status']);
        $this->assertSame(200, $this->req($manager, 'PUT', $this->base('/members/'.$second->getId().'/roles'), ['roleIds' => []])['status']);
        $last = $this->req($manager, 'PUT', $this->base('/members/'.$this->admin->getId().'/roles'), ['roleIds' => []]);
        $this->assertSame([422, 'last_admin'], $this->codes($last));
        $this->assertSame([422, 'last_admin'], $this->codes($this->req($manager, 'PATCH', $this->base('/members/'.$this->admin->getId()), ['role' => 'editor'])));
        $this->assertSame('admin', self::$em->getConnection()->fetchOne("SELECT 'admin' FROM club_user_role WHERE user_id = ? AND role_id = ?", [$this->admin->getId(), $adminRole]));
    }

    public function testPatchKeepsOtherRolesAndWorksWithMemberRole(): void
    {
        $custom = $this->customRole([Scope::CalendarRead], 'Reader');
        $user = $this->member(ClubRole::EDITOR);
        $this->assign($user, $custom);

        $r = $this->req($this->admin, 'PATCH', $this->base('/members/'.$user->getId()), ['role' => 'member']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('member', $r['body']['role']);
        $this->assertSame(['Reader'], array_column($r['body']['roles'], 'name'));
    }

    public function testPermissionsAreCheckedAgainstTheCurrentStateUnderTheLock(): void
    {
        $c = static::getContainer();
        $manager = $this->manager();
        $target = $this->member();
        $club = self::$em->find(Club::class, $this->club->getId());
        // warm the per-request cache, then drop the permission behind its back
        $this->assertTrue($c->get(ScopeChecker::class)->hasClubScope($manager, $club, Scope::ClubPermissionsManage));
        self::$em->getConnection()->executeStatement('DELETE FROM club_user_role WHERE user_id = ?', [$manager->getId()]);

        try {
            $c->get(MemberRoleService::class)->setRoles($club, $target->getId(), [], $manager);
            $this->fail('403 expected');
        } catch (\App\Exception\ApiProblemException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function testQuotas(): void
    {
        $club = self::$em->find(Club::class, $this->club->getId());
        for ($i = 0; $i < Quota::LIMITS[Quota::ROLES_PER_CLUB]; ++$i) {
            self::$em->persist(new Role($club, 'Q'.$i));
        }
        self::$em->flush();
        $r = $this->req($this->admin, 'POST', $this->base('/roles'), ['name' => 'One too many']);
        $this->assertSame([422, 'quota_exceeded', 'rolesPerClub', 50], [$r['status'], $r['body']['code'], $r['body']['resource'], $r['body']['limit']]);

        $ids = self::$em->getConnection()->fetchFirstColumn('SELECT id FROM role WHERE club_id = ? ORDER BY name', [$club->getId()]);
        $user = $this->member();
        $path = $this->base('/members/'.$user->getId().'/roles');
        $this->assertSame(200, $this->req($this->admin, 'PUT', $path, ['roleIds' => \array_slice($ids, 0, 20)])['status']);
        $r = $this->req($this->admin, 'PUT', $path, ['roleIds' => \array_slice($ids, 0, 21)]);
        $this->assertSame([422, 'quota_exceeded', 'rolesPerUserAndClub'], [$r['status'], $r['body']['code'], $r['body']['resource']]);
    }

    public function testAuditEntriesOfRoleManagement(): void
    {
        $r = $this->req($this->admin, 'POST', $this->base('/roles'), ['name' => 'Trainer', 'scopes' => ['calendar.read']]);
        $roleId = $r['body']['id'];
        $this->req($this->admin, 'PATCH', $this->base("/roles/$roleId"), ['name' => 'Coach']);
        $this->req($this->admin, 'PUT', $this->base("/roles/$roleId/scopes"), ['entries' => [['scope' => 'calendar.events.write', 'entityId' => $this->calA->getId()]]]);
        $this->req($this->admin, 'PUT', $this->base("/roles/$roleId/scopes"), ['entries' => [['scope' => 'calendar.events.write', 'entityId' => $this->calA->getId()]]]);
        $user = $this->member();
        $this->req($this->admin, 'PUT', $this->base('/members/'.$user->getId().'/roles'), ['roleIds' => [$roleId]]);
        $this->req($this->admin, 'PUT', $this->base('/members/'.$user->getId().'/roles'), ['roleIds' => [$roleId]]);
        $this->req($this->admin, 'PUT', $this->base('/members/'.$user->getId().'/roles'), ['roleIds' => []]);
        $this->req($this->admin, 'DELETE', $this->base("/roles/$roleId"));

        $entries = $this->audit();
        $this->assertSame(
            ['role.created', 'role.updated', 'role.scopes_changed', 'member.role_assigned', 'member.role_unassigned', 'role.deleted'],
            array_column($entries, 'action'),
            'an unchanged replace writes nothing',
        );
        foreach ($entries as $e) {
            $this->assertSame($this->club->getId(), $e['club_id']);
            $this->assertNull($e['calendar_id']);
            $this->assertSame($this->admin->getId(), $e['actor_id']);
            $this->assertSame('rest', $e['source']);
        }
        [$created, $updated, $scopes, $assigned, $unassigned, $deleted] = $entries;
        $this->assertSame(['role', $roleId], [$created['entity_type'], $created['entity_id']]);
        $this->assertEquals(['name' => 'Trainer', 'scopes' => [['scope' => 'calendar.read', 'entityId' => null]]], $created['context']);
        $this->assertEquals(['oldName' => 'Trainer', 'newName' => 'Coach'], $updated['context']);
        $this->assertSame(
            ['added' => [['scope' => 'calendar.events.write', 'entityId' => $this->calA->getId()]], 'removed' => [['scope' => 'calendar.read', 'entityId' => null]]],
            $scopes['context'],
        );
        $this->assertSame('club_user', $assigned['entity_type']);
        $this->assertEquals(['targetUserId' => $user->getId(), 'roleId' => $roleId, 'roleName' => 'Coach'], $assigned['context']);
        $this->assertEquals(['targetUserId' => $user->getId(), 'roleId' => $roleId, 'roleName' => 'Coach'], $unassigned['context']);
        $this->assertSame('Coach', $deleted['context']['name']);
        $this->assertSame([['scope' => 'calendar.events.write', 'entityId' => $this->calA->getId()]], $deleted['context']['scopes']);
    }

    public function testAuditOfRemovalAndInvitation(): void
    {
        $user = $this->member(ClubRole::EDITOR);
        $this->assign($user, $this->customRole([], 'Extra'));
        $this->assertSame(200, $this->req($this->admin, 'DELETE', $this->base('/members/'.$user->getId()))['status']);
        $leaver = $this->member();
        $this->assertSame(200, $this->req($leaver, 'DELETE', $this->base('/members/'.$leaver->getId()))['status']);
        $this->assertSame(204, $this->req($this->admin, 'POST', $this->base('/invitations'), ['email' => 'new@example.com', 'role' => 'viewer'])['status']);

        $removed = $this->audit('member.removed');
        $this->assertCount(2, $removed);
        $this->assertSame($user->getId(), $removed[0]['context']['targetUserId']);
        $names = array_column($removed[0]['context']['roles'], 'name');
        $this->assertCount(2, $names);
        $this->assertContains('Extra', $names);
        $this->assertSame($leaver->getId(), $removed[1]['context']['targetUserId']);
        $this->assertSame([], $removed[1]['context']['roles']);
        $this->assertSame($leaver->getId(), $removed[1]['actor_id']);

        $inv = $this->audit('invitation.created');
        $this->assertCount(1, $inv);
        $this->assertSame(['role' => 'viewer'], $inv[0]['context']);
        $this->assertStringNotContainsString('new@example.com', json_encode($inv[0]));
    }

    public function testOnlyAdminsMayInviteAsAdmin(): void
    {
        $manager = $this->manager();
        $this->assertSame(403, $this->req($manager, 'POST', $this->base('/invitations'), ['email' => 'a1@example.com', 'role' => 'admin'])['status']);
        foreach (['editor', 'viewer', 'member'] as $i => $role) {
            $this->assertSame(204, $this->req($manager, 'POST', $this->base('/invitations'), ['email' => "r$i@example.com", 'role' => $role])['status']);
        }
        $this->assertSame(204, $this->req($this->admin, 'POST', $this->base('/invitations'), ['email' => 'a2@example.com', 'role' => 'admin'])['status']);
    }

    public function testChangingTheRoleOfAnOpenInvitationIsAudited(): void
    {
        $uri = $this->base('/invitations');
        $this->assertSame(204, $this->req($this->admin, 'POST', $uri, ['email' => 'again@example.com', 'role' => 'viewer'])['status']);
        $this->assertSame(204, $this->req($this->admin, 'POST', $uri, ['email' => 'again@example.com', 'role' => 'viewer'])['status']);
        $this->assertCount(1, $this->audit('invitation.created'));

        $this->assertSame(204, $this->req($this->admin, 'POST', $uri, ['email' => 'again@example.com', 'role' => 'admin'])['status']);
        $entries = $this->audit('invitation.created');
        $this->assertCount(2, $entries);
        $this->assertSame(['role' => 'admin'], $entries[1]['context']);
    }

    public function testAuditRollsBackWithTheChange(): void
    {
        static::getContainer()->get('security.token_storage')->setToken(null);
        $service = static::getContainer()->get(RoleService::class);
        $club = self::$em->find(Club::class, $this->club->getId());
        try {
            self::$em->wrapInTransaction(function () use ($service, $club): void {
                $service->create($club, ['name' => 'Ghost']);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
            // a failed transaction closes the manager
            static::getContainer()->get('doctrine')->resetManager();
            self::$em = static::getContainer()->get(EntityManagerInterface::class);
        }
        $this->assertSame(0, (int) self::$em->getConnection()->fetchOne("SELECT COUNT(*) FROM role WHERE name = 'Ghost'"));
        $this->assertSame([], $this->audit('role.created'));
    }

    public function testNothingIsRecordedWhenTheAuditLogIsOff(): void
    {
        $c = static::getContainer();
        $recorder = new AuditRecorder(self::$em->getConnection(), new AuditConfig('0'), new AuditContext(), new TokenStorage(), new RequestStack(), $c->get(ClockInterface::class));
        $service = new RoleService(self::$em, $c->get(Quota::class), new \App\Permission\ScopeResolver(), new UniqueNames(self::$em), $recorder);
        $club = self::$em->find(Club::class, $this->club->getId());

        $role = $service->create($club, ['name' => 'Silent', 'scopes' => ['calendar.read']]);
        $service->delete($club, $role['id']);
        $this->assertSame([], $this->audit());
    }

    public function testTargetUserIdIsRemovedWhenTheTargetAccountIsDeleted(): void
    {
        $role = $this->customRole([], 'R');
        $target = $this->member();
        $other = $this->member();
        $this->req($this->admin, 'PUT', $this->base('/members/'.$target->getId().'/roles'), ['roleIds' => [$role->getId()]]);
        $this->req($this->admin, 'PUT', $this->base('/members/'.$other->getId().'/roles'), ['roleIds' => [$role->getId()]]);
        $this->assertCount(2, $this->audit('member.role_assigned'));

        static::getContainer()->get(AuthService::class)->deleteMe(self::$em->find(User::class, $target->getId()));

        $rows = $this->audit('member.role_assigned');
        $this->assertCount(2, $rows);
        $this->assertArrayNotHasKey('targetUserId', $rows[0]['context']);
        $this->assertSame('R', $rows[0]['context']['roleName']);
        $this->assertSame($other->getId(), $rows[1]['context']['targetUserId']);
    }

    private function invite(string $email, string $role): string
    {
        $this->assertSame(204, $this->req($this->admin, 'POST', $this->base('/invitations'), ['email' => $email, 'role' => $role])['status']);
        $user = TestHelper::createUser(self::$em, self::$hasher, $email);
        $list = $this->req($user, 'GET', '/api/invitations');

        return $list['body'][0]['id'].'|'.$user->getId();
    }

    public function testAcceptingAnInvitationAuditsTheGrantedRole(): void
    {
        foreach (['viewer' => '00000000-0000-7000-8000-000000000003', 'member' => '00000000-0000-7000-8000-000000000004'] as $role => $roleId) {
            [$invId, $userId] = explode('|', $this->invite($role.'@example.com', $role));
            $user = self::$em->find(User::class, $userId);
            $this->assertSame(200, $this->req($user, 'POST', '/api/invitations/'.$invId.'/accept')['status']);
            $rows = array_values(array_filter($this->audit('member.role_assigned'), static fn (array $r) => ($r['context']['targetUserId'] ?? null) === $userId));
            $this->assertCount(1, $rows);
            $this->assertSame($roleId, $rows[0]['context']['roleId']);
            $this->assertSame($userId, $rows[0]['actor_id']);
            $this->assertSame($this->club->getId(), $rows[0]['entity_id']);
            $this->assertStringNotContainsString('@', json_encode($rows[0]['context']));
        }
    }

    public function testInvitationAuditRollsBackAndRespectsRetention(): void
    {
        [$invId, $userId] = explode('|', $this->invite('rb@example.com', 'editor'));
        $service = static::getContainer()->get(\App\Service\ClubInvitationService::class);
        $user = self::$em->find(User::class, $userId);
        try {
            self::$em->wrapInTransaction(function () use ($service, $user, $invId): void {
                $service->accept($user, $invId, null);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
            static::getContainer()->get('doctrine')->resetManager();
            self::$em = static::getContainer()->get(EntityManagerInterface::class);
        }
        $this->assertSame([], $this->audit('member.role_assigned'));

        $header = TestHelper::authHeader(self::$em->find(User::class, $userId), self::$tokens);
        static::ensureKernelShutdown();
        $_SERVER['AUDIT_RETENTION_DAYS'] = $_ENV['AUDIT_RETENTION_DAYS'] = '0';
        try {
            $client = static::createClient();
            $r = TestHelper::jsonRequest($client, 'POST', '/api/invitations/'.$invId.'/accept', [], $header);
            $this->assertSame(200, $r['status']);
            $this->assertSame(0, (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_entry WHERE action = 'member.role_assigned'"));
        } finally {
            unset($_SERVER['AUDIT_RETENTION_DAYS'], $_ENV['AUDIT_RETENTION_DAYS']);
            static::ensureKernelShutdown();
            self::$client = static::createClient();
            self::$em = static::getContainer()->get(EntityManagerInterface::class);
            self::$tokens = static::getContainer()->get(TokenService::class);
        }
    }

    public function testDeletingCalendarAndResourceRemovesRoleEntries(): void
    {
        $club = self::$em->find(Club::class, $this->club->getId());
        $loc = TestHelper::createLocation(self::$em, $club);
        $res = (new \App\Entity\Resource())->setClub($club)->setName('Halle')->setLocation($loc);
        self::$em->persist($res);
        $custom = $this->customRole([], 'Mixed');
        $editor = self::$em->getReference(Role::class, SystemRole::Editor->id());
        foreach ([$custom, $editor] as $role) {
            self::$em->persist(new RoleScope($role, Scope::CalendarRead, $this->calA->getId()));
            self::$em->persist(new RoleScope($role, Scope::CalendarRead, $this->calB->getId()));
            self::$em->persist(new RoleScope($role, Scope::ResourceCalendarRead, $res->getId()));
        }
        self::$em->flush();
        $resId = $res->getId();

        $this->assertSame(200, $this->req($this->admin, 'DELETE', $this->base('/calendars/'.$this->calA->getId()))['status']);
        $this->assertSame(200, $this->req($this->admin, 'DELETE', $this->base('/resources/'.$resId))['status']);

        foreach ([$custom->getId(), SystemRole::Editor->id()] as $roleId) {
            $this->assertSame([$this->calB->getId()], self::$em->getConnection()->fetchFirstColumn('SELECT entity_id FROM role_scope WHERE role_id = ? AND entity_id IS NOT NULL', [$roleId]));
        }
    }

    public function testRoleApiHidesOrphanedEntries(): void
    {
        $custom = $this->customRole([], 'Orphan');
        self::$em->persist(new RoleScope($custom, Scope::CalendarRead, $this->calA->getId()));
        self::$em->persist(new RoleScope($custom, Scope::CalendarRead, '00000000-0000-7000-8000-0000000000ff'));
        self::$em->flush();

        $roles = $this->req($this->admin, 'GET', $this->base('/roles'))['body'];
        $item = array_values(array_filter($roles, static fn (array $r) => 'Orphan' === $r['name']))[0];
        $this->assertSame([['scope' => 'calendar.read', 'entityId' => $this->calA->getId()]], $item['scopes']);
    }
}
