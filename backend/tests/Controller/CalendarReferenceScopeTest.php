<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\HolidayCalendar;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\Scope;
use App\Service\OpenHolidaysClient;
use App\Service\TokenService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Templates, badges, extras, holidays and calendar settings with custom roles: one scope per group. */
class CalendarReferenceScopeTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private Club $club;
    private Calendar $cal;
    private Calendar $other;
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
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([['isoCode' => 'DE', 'name' => [['language' => 'DE', 'text' => 'Deutschland']]]]), ['http_code' => 200]));
        static::getContainer()->set(OpenHolidaysClient::class, new OpenHolidaysClient($http, new ArrayAdapter()));
        $this->admin = TestHelper::createUser(self::$em, self::$hasher, 'admin@example.com');
        $this->club = TestHelper::createClub(self::$em, $this->admin);
        $this->cal = TestHelper::createCalendar(self::$em, $this->club, 'A');
        $this->other = TestHelper::createCalendar(self::$em, $this->club, 'B');
    }

    protected function tearDown(): void
    {
        // keep the kernel alive across tests
    }

    private function req(User $who, string $method, string $uri, array $body = []): array
    {
        return TestHelper::jsonRequest(self::$client, $method, $uri, $body, TestHelper::authHeader($who, self::$tokens));
    }

    /** @param list<array{Scope, ?string}> $entries */
    private function userWith(array $entries): User
    {
        $user = TestHelper::createUser(self::$em, self::$hasher, 'u'.++$this->n.'@example.com');
        $club = self::$em->find(Club::class, $this->club->getId());
        $cu = TestHelper::addMember(self::$em, $club, $user, ClubRole::MEMBER);
        $role = new Role($club, 'Custom '.$this->n);
        self::$em->persist($role);
        foreach ($entries as [$scope, $entity]) {
            self::$em->persist(new RoleScope($role, $scope, $entity));
        }
        self::$em->persist(new ClubUserRole(self::$em->find(ClubUser::class, ['club' => $cu->getClub()->getId(), 'user' => $user->getId()]), $role));
        self::$em->flush();

        return $user;
    }

    private function cal(?Calendar $c = null): string
    {
        return '/api/calendars/'.($c ?? $this->cal)->getId();
    }

    /** Status of every write route of one group on the calendar. @return list<int> */
    private function group(User $u, string $group, ?Calendar $c = null): array
    {
        $c ??= $this->cal;
        $cal = self::$em->find(Calendar::class, $c->getId());
        $base = $this->cal($c);
        if ('templates' === $group) {
            $id = TestHelper::createTemplate(self::$em, $cal)->getId();

            return [
                $this->req($u, 'POST', "$base/templates", ['name' => 'T'.++$this->n, 'timeBegin' => '18:00', 'timeEnd' => '19:00'])['status'],
                $this->req($u, 'PATCH', "$base/templates/$id", ['name' => 'Renamed'])['status'],
                $this->req($u, 'DELETE', "$base/templates/$id")['status'],
            ];
        }
        if ('properties' === $group || 'features' === $group) {
            $id = ('properties' === $group ? TestHelper::createProperty(self::$em, $cal, 'P'.++$this->n) : TestHelper::createFeature(self::$em, $cal, 'F'.++$this->n))->getId();

            return [
                $this->req($u, 'POST', "$base/$group", ['name' => 'N'.++$this->n])['status'],
                $this->req($u, 'PATCH', "$base/$group/$id", ['name' => 'Renamed'.++$this->n])['status'],
                $this->req($u, 'DELETE', "$base/$group/$id")['status'],
            ];
        }
        if ('holidays' === $group) {
            $hc = new HolidayCalendar($cal, 'H'.++$this->n, 'https://example.com/h.ics');
            self::$em->persist($hc);
            self::$em->flush();

            return [
                $this->req($u, 'POST', "$base/holiday-calendars/predefined", ['country' => 'x'])['status'],
                $this->req($u, 'PATCH', "$base/holiday-calendars/{$hc->getId()}", ['name' => 'Renamed'])['status'],
                $this->req($u, 'DELETE', "$base/holiday-calendars/{$hc->getId()}")['status'],
            ];
        }

        return [$this->req($u, 'PATCH', "/api/clubs/{$this->club->getId()}/calendars/{$c->getId()}", ['name' => 'Settings'.++$this->n])['status']];
    }

    /** @param list<int> $statuses */
    private function assertAllowed(array $statuses, string $what): void
    {
        foreach ($statuses as $s) {
            $this->assertNotSame(403, $s, $what.' should be allowed: '.json_encode($statuses));
        }
    }

    /** @param list<int> $statuses */
    private function assertDenied(array $statuses, string $what): void
    {
        foreach ($statuses as $s) {
            $this->assertSame(403, $s, $what.' should be denied: '.json_encode($statuses));
        }
    }

    public function testEachScopeOpensOnlyItsGroup(): void
    {
        $map = [
            'templates' => Scope::CalendarTemplatesManage,
            'properties' => Scope::CalendarPropertiesManage,
            'features' => Scope::CalendarFeaturesManage,
            'holidays' => Scope::CalendarHolidaysManage,
            'settings' => Scope::CalendarSettingsEdit,
        ];
        foreach ($map as $group => $scope) {
            $u = $this->userWith([[$scope, null]]);
            foreach (array_keys($map) as $g) {
                $statuses = $this->group($u, $g);
                $g === $group ? $this->assertAllowed($statuses, "$scope->value on $g") : $this->assertDenied($statuses, "$scope->value on $g");
            }
        }
    }

    public function testReadOnlyReadsButWritesNothing(): void
    {
        $u = $this->userWith([[Scope::CalendarRead, null]]);
        $base = $this->cal();
        foreach (['templates', 'properties', 'features', 'holiday-calendars'] as $path) {
            $this->assertSame(200, $this->req($u, 'GET', "$base/$path")['status'], $path);
        }
        foreach (['templates', 'properties', 'features', 'holidays', 'settings'] as $g) {
            $this->assertDenied($this->group($u, $g), "read on $g");
        }
    }

    public function testUsingATemplateNeedsOnlyEventWrite(): void
    {
        $u = $this->userWith([[Scope::CalendarEventsWrite, null]]);
        $tpl = TestHelper::createTemplate(self::$em, self::$em->find(Calendar::class, $this->cal->getId()));
        $r = $this->req($u, 'POST', $this->cal().'/events/from-template', ['templateId' => $tpl->getId(), 'dates' => ['2027-06-01']]);
        $this->assertSame(201, $r['status'], $r['content']);
        $this->assertDenied($this->group($u, 'templates'), 'events.write on templates');
    }

    public function testEntityGrantOnlyAffectsThatCalendar(): void
    {
        $u = $this->userWith([[Scope::CalendarPropertiesManage, $this->cal->getId()], [Scope::CalendarRead, null]]);
        $this->assertAllowed($this->group($u, 'properties', $this->cal), 'own calendar');
        $this->assertDenied($this->group($u, 'properties', $this->other), 'other calendar');
    }

    public function testCalendarsManageGrantsAllFiveOnAllCalendars(): void
    {
        $u = $this->userWith([[Scope::ClubCalendarsManage, null]]);
        foreach ([$this->cal, $this->other] as $c) {
            foreach (['properties', 'features', 'holidays', 'settings'] as $g) {
                $this->assertAllowed($this->group($u, $g, $c), "calendars.manage on $g");
            }
        }
    }

    public function testHolidaySourcesNeedHolidaysManageSomewhere(): void
    {
        $without = $this->userWith([[Scope::CalendarTemplatesManage, null]]);
        $global = $this->userWith([[Scope::CalendarHolidaysManage, null]]);
        $single = $this->userWith([[Scope::CalendarHolidaysManage, $this->other->getId()]]);
        $this->assertSame(403, $this->req($without, 'GET', '/api/holiday-sources/countries')['status']);
        $this->assertSame(200, $this->req($global, 'GET', '/api/holiday-sources/countries')['status']);
        $this->assertSame(200, $this->req($single, 'GET', '/api/holiday-sources/countries')['status']);
    }
}
