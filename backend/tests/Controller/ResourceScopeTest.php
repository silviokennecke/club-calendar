<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Location;
use App\Entity\Resource;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\Scope;
use App\Service\TokenService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Resource reading and the conflict view are decided by scopes (custom roles), not by club roles. */
class ResourceScopeTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private string $clubId;
    private string $calA;
    private string $calB;
    private string $res1;
    private string $res2;
    private string $loc1;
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
        $club = TestHelper::createClub(self::$em, $this->admin);
        $this->clubId = $club->getId();
        $this->calA = TestHelper::createCalendar(self::$em, $club, 'Alpha Cal')->getId();
        $this->calB = TestHelper::createCalendar(self::$em, $club, 'Beta Cal')->getId();
        $this->loc1 = TestHelper::createLocation(self::$em, $club, 'Hall')->getId();
        $this->res1 = $this->resource('Hall', $this->loc1);
        $this->res2 = $this->resource('Room', TestHelper::createLocation(self::$em, $club, 'Room')->getId());
    }

    protected function tearDown(): void
    {
    }

    private function resource(string $name, string $locationId): string
    {
        $r = (new Resource())
            ->setClub(self::$em->find(Club::class, $this->clubId))
            ->setName($name)
            ->setLocation(self::$em->find(Location::class, $locationId));
        self::$em->persist($r);
        self::$em->flush();

        return $r->getId();
    }

    private function req(User $who, string $method, string $uri, array $body = []): array
    {
        return TestHelper::jsonRequest(self::$client, $method, $uri, $body, TestHelper::authHeader($who, self::$tokens));
    }

    /** Plain member plus a custom role with the given grants. @param list<array{0: Scope, 1?: ?string}> $grants */
    private function userWith(array $grants): User
    {
        $user = TestHelper::createUser(self::$em, self::$hasher, 'u'.++$this->n.'@example.com');
        $club = self::$em->find(Club::class, $this->clubId);
        TestHelper::addMember(self::$em, $club, $user, ClubRole::MEMBER);
        $role = new Role($club, 'Custom '.$this->n);
        self::$em->persist($role);
        foreach ($grants as $grant) {
            self::$em->persist(new RoleScope($role, $grant[0], $grant[1] ?? null));
        }
        self::$em->persist(new ClubUserRole(self::$em->find(ClubUser::class, ['club' => $this->clubId, 'user' => $user->getId()]), $role));
        self::$em->flush();

        return $user;
    }

    private function event(string $name, string $calendarId, bool $draft, string $begin = '18:00', string $end = '20:00'): void
    {
        $event = TestHelper::createEvent(self::$em, self::$em->find(Calendar::class, $calendarId), ['name' => $name, 'date' => '2026-07-02', 'timeBegin' => $begin, 'timeEnd' => $end, 'isDraft' => $draft]);
        $event->setLocation(self::$em->find(Location::class, $this->loc1));
        self::$em->flush();
    }

    private function list(User $who): array
    {
        return $this->req($who, 'GET', "/api/clubs/{$this->clubId}/resources");
    }

    private function events(User $who, ?string $id = null): array
    {
        return $this->req($who, 'GET', "/api/clubs/{$this->clubId}/resources/".($id ?? $this->res1).'/events?from=2026-07-01&to=2026-07-31');
    }

    private function sortedKeys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    public function testMemberWithoutGrantSeesNothing(): void
    {
        $user = $this->userWith([]);
        $this->assertSame([], $this->list($user)['body']);
        $this->assertSame(404, $this->events($user)['status']);
    }

    public function testListIsFilteredPerResourceAndMinimalWithoutDetails(): void
    {
        $user = $this->userWith([[Scope::ResourceCalendarRead, $this->res1]]);
        $r = $this->list($user);
        $this->assertSame(200, $r['status']);
        $this->assertCount(1, $r['body']);
        $this->assertSame($this->res1, $r['body'][0]['id']);
        $this->assertSame(['favorite', 'id', 'locationId', 'name', 'type'], $this->sortedKeys($r['body'][0]));
    }

    public function testDetailsGiveTheFullShapeOnThatResourceOnly(): void
    {
        $user = $this->userWith([[Scope::ResourceCalendarRead, $this->res2], [Scope::ResourceCalendarDetails, $this->res1]]);
        $byId = array_column($this->list($user)['body'], null, 'id');
        $this->assertCount(2, $byId);
        $this->assertArrayHasKey('allowDoubleBooking', $byId[$this->res1]);
        $this->assertArrayHasKey('bufferMinutes', $byId[$this->res1]);
        $this->assertArrayNotHasKey('visibility', $byId[$this->res1]);
        $this->assertArrayNotHasKey('allowDoubleBooking', $byId[$this->res2]);
    }

    public function testGlobalGrantCoversAllResources(): void
    {
        $user = $this->userWith([[Scope::ResourceCalendarRead]]);
        $this->assertCount(2, $this->list($user)['body']);
    }

    public function testManagementSeesTheFullListButNotTheCalendar(): void
    {
        $user = $this->userWith([[Scope::ClubResourcesManage]]);
        $r = $this->list($user);
        $this->assertCount(2, $r['body']);
        $this->assertArrayHasKey('allowDoubleBooking', $r['body'][0]);
        $this->assertSame(404, $this->events($user)['status']);
        $this->assertSame('resource_not_found', $this->events($user)['body']['code']);
        $this->assertSame(204, $this->req($user, 'PUT', "/api/clubs/{$this->clubId}/resources/{$this->res1}/favorite")['status']);
    }

    public function testCalendarBusyOnlyWithoutAndNamesWithDetails(): void
    {
        $this->event('Pub', $this->calA, false);
        $busy = $this->events($this->userWith([[Scope::ResourceCalendarRead, $this->res1]]));
        $this->assertSame(200, $busy['status']);
        $this->assertSame(['calendarName', 'date', 'dateEnd', 'isAllDay', 'timeBegin', 'timeEnd', 'timezone'], $this->sortedKeys($busy['body'][0]));
        $this->assertSame('Alpha Cal', $busy['body'][0]['calendarName']);

        $full = $this->events($this->userWith([[Scope::ResourceCalendarDetails, $this->res1]]));
        $this->assertSame('Pub', $full['body'][0]['name']);
        $this->assertSame($this->calA, $full['body'][0]['calendarId']);

        $this->assertSame(404, $this->events($this->userWith([[Scope::ResourceCalendarRead, $this->res1]]), $this->res2)['status']);
    }

    public function testDraftsNeedDraftsReadOnTheCalendarOfTheEvent(): void
    {
        $this->event('PubA', $this->calA, false, '08:00', '09:00');
        $this->event('DraftA', $this->calA, true, '10:00', '11:00');
        $this->event('DraftB', $this->calB, true, '12:00', '13:00');

        $none = $this->userWith([[Scope::ResourceCalendarDetails, $this->res1]]);
        $this->assertSame(['PubA'], array_column($this->events($none)['body'], 'name'));

        $onA = $this->userWith([[Scope::ResourceCalendarDetails, $this->res1], [Scope::CalendarDraftsRead, $this->calA]]);
        $r = $this->events($onA);
        $this->assertSame(['PubA', 'DraftA'], array_column($r['body'], 'name'));
        $this->assertSame('2', self::$client->getResponse()->headers->get('X-Total-Count'));

        $busy = $this->userWith([[Scope::ResourceCalendarRead, $this->res1], [Scope::CalendarDraftsRead, $this->calA]]);
        $this->assertCount(1, $this->events($busy)['body']);
    }

    public function testFavouritesOnlyOfVisibleResources(): void
    {
        $user = $this->userWith([[Scope::ResourceCalendarRead, $this->res1]]);
        $base = "/api/clubs/{$this->clubId}/resources";
        $this->assertSame(204, $this->req($user, 'PUT', "$base/{$this->res1}/favorite")['status']);
        foreach (['PUT', 'DELETE'] as $method) {
            $r = $this->req($user, $method, "$base/{$this->res2}/favorite");
            $this->assertSame(404, $r['status']);
            $this->assertSame('resource_not_found', $r['body']['code']);
        }
        $this->assertTrue($this->list($user)['body'][0]['favorite']);
    }

    public function testStandardRolesKeepTheirReadRights(): void
    {
        foreach ([ClubRole::VIEWER, ClubRole::EDITOR] as $role) {
            $user = TestHelper::createUser(self::$em, self::$hasher, $role->value.'@example.com');
            TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->clubId), $user, $role);
            $r = $this->list($user);
            $this->assertCount(2, $r['body'], $role->value);
            $this->assertArrayHasKey('allowDoubleBooking', $r['body'][0], $role->value);
            $this->assertSame(200, $this->events($user)['status'], $role->value);
        }
    }

    /** Candidate in Alpha Cal; Alpha and Beta Cal each hold a colliding event, the user reads only Alpha Cal. */
    private function conflictSetup(): User
    {
        $this->event('InAlpha', $this->calA, false);
        $this->event('InBeta', $this->calB, false);

        return $this->userWith([[Scope::CalendarEventsPublish, $this->calA]]);
    }

    public function testConflictViewIsDecidedPerCollidingEventsCalendar(): void
    {
        $user = $this->conflictSetup();
        $r = $this->req($user, 'POST', "/api/calendars/{$this->calA}/events/conflicts", [
            'date' => '2026-07-02', 'timeBegin' => '19:00', 'timeEnd' => '21:00', 'locationId' => $this->loc1, 'isDraft' => false,
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['body']['blocking']);
        $byCalendar = array_column($r['body']['conflicts'], null, 'calendarName');
        $this->assertSame(['Alpha Cal', 'Beta Cal'], array_keys($byCalendar));
        $this->assertSame('InAlpha', $byCalendar['Alpha Cal']['eventName']);
        $this->assertArrayHasKey('eventId', $byCalendar['Alpha Cal']);
        $this->assertArrayNotHasKey('eventName', $byCalendar['Beta Cal']);
        $this->assertArrayNotHasKey('eventId', $byCalendar['Beta Cal']);
        $this->assertSame('2026-07-02', $byCalendar['Beta Cal']['date']);
        $this->assertSame('18:00', $byCalendar['Beta Cal']['timeBegin']);
        $this->assertArrayNotHasKey('calendarId', $byCalendar['Beta Cal']);
    }

    public function testPublishingIntoAnUnreadableConflictIsAnonymousButStillBlocked(): void
    {
        $this->event('InBeta', $this->calB, false);
        $user = $this->userWith([[Scope::CalendarEventsPublish, $this->calA]]);
        $r = $this->req($user, 'POST', "/api/calendars/{$this->calA}/events", [
            'name' => 'New', 'date' => '2026-07-02', 'timeBegin' => '19:00', 'timeEnd' => '21:00', 'locationId' => $this->loc1, 'isDraft' => false,
        ]);
        $this->assertSame(422, $r['status']);
        $this->assertSame('resource_conflict', $r['body']['code']);
        $conflict = $r['body']['conflicts'][0];
        $this->assertSame('Beta Cal', $conflict['calendarName']);
        $this->assertArrayNotHasKey('eventName', $conflict);
        $this->assertArrayNotHasKey('eventId', $conflict);
    }

    public function testDraftConflictNeedsDraftsReadOnItsCalendar(): void
    {
        $this->event('DraftBeta', $this->calB, true);
        $this->event('DraftAlpha', $this->calA, true, '18:00', '20:00');
        // read on Beta Cal, but no drafts there; drafts on Alpha Cal via events.write
        $user = $this->userWith([[Scope::CalendarEventsWrite, $this->calA], [Scope::CalendarRead, $this->calB]]);
        $r = $this->req($user, 'POST', "/api/calendars/{$this->calA}/events/conflicts", [
            'date' => '2026-07-02', 'timeBegin' => '19:00', 'timeEnd' => '21:00', 'locationId' => $this->loc1, 'isDraft' => true,
        ]);
        $byCalendar = array_column($r['body']['conflicts'], null, 'calendarName');
        $this->assertSame('DraftAlpha', $byCalendar['Alpha Cal']['eventName']);
        $this->assertArrayNotHasKey('eventName', $byCalendar['Beta Cal']);
        $this->assertTrue($byCalendar['Beta Cal']['isDraft']);
    }
}
