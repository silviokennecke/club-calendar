<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Resource;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\Scope;
use App\Permission\ScopeLevel;
use App\Permission\SystemRole;
use App\Service\TokenService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\QueryCounter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** GET /api/clubs/{id}/my-permissions: resolved own scopes; `systemRoles` lists only assigned admin|editor|viewer (a plain member has []). */
class MyPermissionsTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private Club $club;
    private Calendar $calA;
    private Calendar $calB;
    private int $n = 0;

    public static function setUpBeforeClass(): void
    {
        self::$client = static::createClient();
        self::$hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::$tokens = static::getContainer()->get(TokenService::class);
    }

    protected function setUp(): void
    {
        self::$em = static::getContainer()->get(EntityManagerInterface::class);
        DatabaseResetter::reset(self::$em);
        $this->admin = TestHelper::createUser(self::$em, self::$hasher, 'admin@example.com');
        $this->club = TestHelper::createClub(self::$em, $this->admin);
        $this->calA = TestHelper::createCalendar(self::$em, $this->club, 'A');
        $this->calB = TestHelper::createCalendar(self::$em, $this->club, 'B');
    }

    protected function tearDown(): void
    {
    }

    private function get(User $who): array
    {
        return TestHelper::jsonRequest(self::$client, 'GET', '/api/clubs/'.$this->club->getId().'/my-permissions', [], TestHelper::authHeader($who, self::$tokens));
    }

    private function user(ClubRole $role): User
    {
        $user = TestHelper::createUser(self::$em, self::$hasher, 'u'.++$this->n.'@example.com');
        TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->club->getId()), $user, $role);

        return $user;
    }

    /** @param list<array{0: Scope, 1?: ?string}> $grants */
    private function custom(array $grants): User
    {
        $user = $this->user(ClubRole::MEMBER);
        $role = new Role(self::$em->find(Club::class, $this->club->getId()), 'Custom '.$this->n);
        self::$em->persist($role);
        foreach ($grants as $g) {
            self::$em->persist(new RoleScope($role, $g[0], $g[1] ?? null));
        }
        self::$em->persist(new ClubUserRole(self::$em->find(ClubUser::class, ['club' => $this->club->getId(), 'user' => $user->getId()]), $role));
        self::$em->flush();

        return $user;
    }

    /** @return list<string> */
    private static function values(SystemRole $role, ScopeLevel $level): array
    {
        $v = array_map(static fn (Scope $s) => $s->value, array_filter($role->scopes(), static fn (Scope $s) => $s->level() === $level));
        sort($v);

        return $v;
    }

    public function testSystemRolesMapToResolvedScopes(): void
    {
        $resource = (new Resource())->setClub($this->club)->setName('Hall')
            ->setLocation(TestHelper::createLocation(self::$em, $this->club, 'Hall'));
        self::$em->persist($resource);
        self::$em->flush();

        foreach ([SystemRole::Admin, SystemRole::Editor, SystemRole::Viewer] as $system) {
            $r = $this->get($this->user($system->clubRole()));
            $this->assertSame(200, $r['status']);
            $this->assertSame(self::values($system, ScopeLevel::Club), $r['body']['clubScopes'], $system->value);
            $this->assertSame([$system->value], $r['body']['systemRoles']);
            $this->assertSame(SystemRole::Admin === $system, $r['body']['canDeleteClub']);
            foreach ([$this->calA, $this->calB] as $cal) {
                $this->assertSame(self::values($system, ScopeLevel::Calendar), $r['body']['calendars'][$cal->getId()], $system->value);
            }
            $this->assertSame(self::values($system, ScopeLevel::Resource), $r['body']['resources'][$resource->getId()], $system->value);
        }
    }

    public function testPlainMemberHasEmptyMaps(): void
    {
        $r = $this->get($this->user(ClubRole::MEMBER));
        $this->assertSame(200, $r['status']);
        $this->assertSame([], $r['body']['clubScopes']);
        $this->assertSame([], $r['body']['calendars']);
        $this->assertSame([], $r['body']['resources']);
        $this->assertSame([], $r['body']['systemRoles']);
        $this->assertFalse($r['body']['canDeleteClub']);
        $this->assertStringContainsString('"calendars":{}', $r['content']);
    }

    public function testCustomRoleWithEntityEntriesOnlyShowsThatCalendarAndResource(): void
    {
        $resource = (new Resource())->setClub($this->club)->setName('Room')
            ->setLocation(TestHelper::createLocation(self::$em, $this->club, 'Room'));
        self::$em->persist($resource);
        self::$em->flush();
        $user = $this->custom([
            [Scope::CalendarEventsPublish, $this->calA->getId()],
            [Scope::ResourceBookingOverride, $resource->getId()],
            [Scope::ClubMembersInvite],
        ]);
        $r = $this->get($user);
        $this->assertSame(['club.members.invite', 'club.members.read'], $r['body']['clubScopes']);
        $this->assertSame([$this->calA->getId()], array_keys($r['body']['calendars']));
        $this->assertSame(['calendar.drafts.read', 'calendar.events.publish', 'calendar.events.write', 'calendar.read'], $r['body']['calendars'][$this->calA->getId()]);
        $this->assertSame([$resource->getId() => ['resource.booking.override', 'resource.calendar.read']], $r['body']['resources']);
        $this->assertSame([], $r['body']['systemRoles']);
        $this->assertFalse($r['body']['canDeleteClub']);
    }

    public function testCalendarsManageImpliesCalendarScopesOnAllCalendars(): void
    {
        $r = $this->get($this->custom([[Scope::ClubCalendarsManage]]));
        $this->assertSame(['club.calendars.manage'], $r['body']['clubScopes']);
        $this->assertSame(['calendar.features.manage', 'calendar.holidays.manage', 'calendar.properties.manage', 'calendar.read', 'calendar.settings.edit'], $r['body']['calendars'][$this->calB->getId()]);
        $this->assertSame([], $r['body']['resources']);
    }

    public function testCustomRoleWithAllScopesCannotDeleteClub(): void
    {
        $r = $this->get($this->custom(array_map(static fn (Scope $s) => [$s], array_filter(Scope::cases(), static fn (Scope $s) => ScopeLevel::Club === $s->level()))));
        $this->assertFalse($r['body']['canDeleteClub']);
    }

    public function testNonMemberIsForbidden(): void
    {
        $outsider = TestHelper::createUser(self::$em, self::$hasher, 'outsider@example.com');
        $this->assertSame(403, $this->get($outsider)['status']);
    }

    public function testQueryCountDoesNotGrowWithCalendars(): void
    {
        $user = $this->user(ClubRole::EDITOR);
        $this->get($user);
        QueryCounter::$count = 0;
        $this->get($user);
        $before = QueryCounter::$count;
        for ($i = 0; $i < 5; ++$i) {
            TestHelper::createCalendar(self::$em, self::$em->find(Club::class, $this->club->getId()), 'X'.$i);
        }
        QueryCounter::$count = 0;
        $this->get($user);
        $this->assertSame($before, QueryCounter::$count);
        $this->assertLessThan(12, $before);
    }
}
