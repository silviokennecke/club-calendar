<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Event;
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

/** Event routes with custom roles: write, publish and drafts.read are separate scopes. */
class EventScopeTest extends WebTestCase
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
        $cu = TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->club->getId()), $user, ClubRole::MEMBER);
        $role = new Role(self::$em->find(Club::class, $this->club->getId()), 'Custom '.$this->n);
        self::$em->persist($role);
        foreach ($entries as [$scope, $entity]) {
            self::$em->persist(new RoleScope($role, $scope, $entity));
        }
        self::$em->persist(new ClubUserRole(self::$em->find(ClubUser::class, ['club' => $cu->getClub()->getId(), 'user' => $user->getId()]), $role));
        self::$em->flush();

        return $user;
    }

    private function writer(): User
    {
        return $this->userWith([[Scope::CalendarEventsWrite, null]]);
    }

    private function publisher(): User
    {
        return $this->userWith([[Scope::CalendarEventsPublish, null]]);
    }

    private function base(?Calendar $cal = null): string
    {
        return '/api/calendars/'.($cal ?? $this->cal)->getId().'/events';
    }

    private function event(bool $draft, string $name = 'E'): string
    {
        return TestHelper::createEvent(self::$em, self::$em->find(Calendar::class, $this->cal->getId()), ['isDraft' => $draft, 'name' => $name, 'date' => '2027-03-05'])->getId();
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['name' => 'New', 'date' => '2027-03-06', 'timeBegin' => '18:00', 'timeEnd' => '19:00'];
    }

    private function exists(string $id): bool
    {
        self::$em->clear();

        return null !== self::$em->find(Event::class, $id);
    }

    private function series(bool $draft): array
    {
        $r = $this->req($this->admin, 'POST', $this->base().'/series', [
            'rule' => ['frequency' => 'weekly', 'weekday' => 4, 'startDate' => '2027-03-04', 'until' => '2027-03-25', 'skipHolidays' => false],
            'event' => ['name' => 'S', 'timeBegin' => '19:00', 'timeEnd' => '20:00'],
            'isDraft' => $draft,
        ]);
        $this->assertSame(201, $r['status']);

        return [$r['body']['series']['id'], $r['body']['events'][0]['id']];
    }

    public function testWriteOnlyHandlesDraftsButCannotPublish(): void
    {
        $u = $this->writer();
        $draft = $this->event(true);
        $published = $this->event(false);
        $base = $this->base();

        $this->assertSame(201, $this->req($u, 'POST', $base, $this->payload())['status']);
        $this->assertSame(403, $this->req($u, 'POST', $base, $this->payload(['isDraft' => false]))['status']);
        $this->assertSame(200, $this->req($u, 'PATCH', "$base/$draft", ['name' => 'Renamed'])['status']);
        $this->assertSame(200, $this->req($u, 'PATCH', "$base/$draft", ['isDraft' => true])['status']);
        $this->assertSame(403, $this->req($u, 'PATCH', "$base/$draft", ['isDraft' => false])['status']);
        $this->assertSame(403, $this->req($u, 'PATCH', "$base/$published", ['name' => 'X'])['status']);
        $this->assertSame(403, $this->req($u, 'PATCH', "$base/$published", ['isDraft' => true])['status']);
        $this->assertSame(403, $this->req($u, 'DELETE', "$base/$published")['status']);
        $this->assertTrue($this->exists($published));
        $this->assertSame(200, $this->req($u, 'DELETE', "$base/$draft")['status']);
        $this->assertFalse($this->exists($draft));
        $r = $this->req($u, 'POST', "$base/conflicts", $this->payload(['locationId' => TestHelper::createLocation(self::$em, self::$em->find(Club::class, $this->club->getId()))->getId()]));
        $this->assertSame(200, $r['status'], $r['content']);
    }

    public function testWriteOnlyBulkRules(): void
    {
        $u = $this->writer();
        $d1 = $this->event(true);
        $d2 = $this->event(true);
        $p = $this->event(false);
        $base = $this->base().'/bulk';

        $this->assertSame(403, $this->req($u, 'POST', $base, ['ids' => [$d1], 'action' => 'publish'])['status']);
        $this->assertSame(403, $this->req($u, 'POST', $base, ['ids' => [$d1], 'action' => 'draft'])['status']);
        $this->assertSame(403, $this->req($u, 'POST', $base, ['ids' => [$d1, $p], 'action' => 'delete'])['status']);
        $this->assertTrue($this->exists($d1));
        $this->assertTrue($this->exists($p));
        $this->assertSame(200, $this->req($u, 'POST', $base, ['ids' => [$d1, $d2], 'action' => 'delete'])['status']);
        $this->assertFalse($this->exists($d1));
        $this->assertFalse($this->exists($d2));
    }

    public function testWriteOnlySeriesAndTemplateAndImport(): void
    {
        $u = $this->writer();
        $base = $this->base();
        $rule = ['frequency' => 'weekly', 'weekday' => 4, 'startDate' => '2027-05-06', 'until' => '2027-05-20', 'skipHolidays' => false];

        $r = $this->req($u, 'POST', "$base/series", ['rule' => $rule, 'event' => ['name' => 'S', 'timeBegin' => '19:00', 'timeEnd' => '20:00']]);
        $this->assertSame(201, $r['status'], $r['content']);
        $this->assertSame(403, $this->req($u, 'POST', "$base/series", ['rule' => $rule, 'event' => ['name' => 'S', 'timeBegin' => '19:00', 'timeEnd' => '20:00'], 'isDraft' => false])['status']);

        $tpl = TestHelper::createTemplate(self::$em, self::$em->find(Calendar::class, $this->cal->getId()));
        $body = ['templateId' => $tpl->getId(), 'dates' => ['2027-06-01']];
        $this->assertSame(201, $this->req($u, 'POST', "$base/from-template", $body)['status']);
        $this->assertSame(403, $this->req($u, 'POST', "$base/from-template", $body + ['overrides' => ['isDraft' => false]])['status']);

        $this->assertSame(201, $this->req($u, 'POST', "$base/import", ['events' => [$this->payload()]])['status']);
        $this->assertSame(403, $this->req($u, 'POST', "$base/import", ['events' => [$this->payload(['isDraft' => false])]])['status']);
        $this->assertSame(200, $this->req($u, 'POST', "$base/import/preview", ['events' => [$this->payload(['isDraft' => false])]])['status']);
        $this->assertSame(403, $this->req($u, 'POST', "$base/import", ['events' => [$this->payload()], 'locations' => [['tempId' => 'p', 'name' => 'Hall']]])['status']);
    }

    public function testWriteOnlySeriesWithPublishedEvents(): void
    {
        $u = $this->writer();
        [$seriesId, $eventId] = $this->series(false);
        $base = $this->base();

        $this->assertSame(403, $this->req($u, 'DELETE', "$base/$eventId?scope=all")['status']);
        $this->assertSame(403, $this->req($u, 'PATCH', "$base/$eventId", ['name' => 'X', 'scope' => 'all'])['status']);
        $rule = ['frequency' => 'weekly', 'weekday' => 4, 'startDate' => '2027-03-04', 'until' => '2027-04-08', 'skipHolidays' => false];
        $this->assertSame(403, $this->req($u, 'PATCH', "/api/calendars/{$this->cal->getId()}/event-series/$seriesId", ['rule' => $rule])['status']);
        $this->assertTrue($this->exists($eventId));

        // a series of drafts is fully editable with write
        [$draftSeries, $draftEvent] = $this->series(true);
        $this->assertSame(200, $this->req($u, 'PATCH', "$base/$draftEvent", ['name' => 'X', 'scope' => 'all'])['status']);
        $this->assertSame(200, $this->req($u, 'PATCH', "/api/calendars/{$this->cal->getId()}/event-series/$draftSeries", ['rule' => $rule])['status']);
        $this->assertSame(200, $this->req($u, 'DELETE', "$base/$draftEvent?scope=all")['status']);
    }

    public function testWriteAndPublishCanDoEverythingOnEvents(): void
    {
        $u = $this->userWith([[Scope::CalendarEventsPublish, null]]);
        $draft = $this->event(true);
        $published = $this->event(false);
        $base = $this->base();

        $this->assertSame(201, $this->req($u, 'POST', $base, $this->payload(['isDraft' => false]))['status']);
        $this->assertSame(200, $this->req($u, 'PATCH', "$base/$draft", ['isDraft' => false])['status']);
        $this->assertSame(200, $this->req($u, 'PATCH', "$base/$published", ['isDraft' => true])['status']);
        $this->assertSame(200, $this->req($u, 'POST', "$base/bulk", ['ids' => [$draft], 'action' => 'publish'])['status']);
        $this->assertSame(200, $this->req($u, 'DELETE', "$base/$draft")['status']);
        $r = $this->req($u, 'POST', "$base/series", [
            'rule' => ['frequency' => 'weekly', 'weekday' => 4, 'startDate' => '2027-05-06', 'until' => '2027-05-20', 'skipHolidays' => false],
            'event' => ['name' => 'S', 'timeBegin' => '19:00', 'timeEnd' => '20:00'], 'isDraft' => false,
        ]);
        $this->assertSame(201, $r['status'], $r['content']);
        $this->assertSame(201, $this->req($u, 'POST', "$base/import", ['events' => [$this->payload(['isDraft' => false])]])['status']);
        // no club.locations.manage: new places stay forbidden
        $this->assertSame(403, $this->req($u, 'POST', "$base/import", ['events' => [$this->payload()], 'locations' => [['tempId' => 'p', 'name' => 'Hall']]])['status']);
    }

    public function testImportWithPlacesNeedsLocationsManage(): void
    {
        $u = $this->userWith([[Scope::CalendarEventsWrite, null], [Scope::ClubLocationsManage, null]]);
        $r = $this->req($u, 'POST', $this->base().'/import', [
            'events' => [$this->payload(['locationTempId' => 'p'])],
            'locations' => [['tempId' => 'p', 'name' => 'Hall']],
        ]);
        $this->assertSame(201, $r['status']);
    }

    public function testDraftsReadOnlySeesButDoesNotWrite(): void
    {
        $u = $this->userWith([[Scope::CalendarDraftsRead, null]]);
        $draft = $this->event(true);
        $base = $this->base();

        $this->assertCount(1, $this->req($u, 'GET', $base)['body']);
        $this->assertSame(200, $this->req($u, 'GET', "$base/$draft")['status']);
        $this->assertStringContainsString('BEGIN:VEVENT', $this->req($u, 'GET', "$base.ics?includeDrafts=true")['content']);
        $this->assertSame(403, $this->req($u, 'POST', $base, $this->payload())['status']);
        $this->assertSame(403, $this->req($u, 'PATCH', "$base/$draft", ['name' => 'X'])['status']);
        $this->assertSame(403, $this->req($u, 'DELETE', "$base/$draft")['status']);
        $this->assertSame(403, $this->req($u, 'POST', "$base/conflicts", $this->payload())['status']);
    }

    public function testReadOnlyDoesNotSeeDrafts(): void
    {
        $u = $this->userWith([[Scope::CalendarRead, null]]);
        $draft = $this->event(true);
        $published = $this->event(false, 'Pub');
        $base = $this->base();

        $list = $this->req($u, 'GET', $base)['body'];
        $this->assertSame([$published], array_column($list, 'id'));
        $this->assertSame(404, $this->req($u, 'GET', "$base/$draft")['status']);
        $this->assertSame(200, $this->req($u, 'GET', "$base/$published")['status']);
        $ics = $this->req($u, 'GET', "$base.ics?includeDrafts=true")['content'];
        $this->assertStringContainsString('Pub', $ics);
        $this->assertSame(1, substr_count($ics, 'BEGIN:VEVENT'));
    }

    public function testEntityScopeOnlyAppliesToThatCalendar(): void
    {
        $u = $this->userWith([[Scope::CalendarRead, null], [Scope::CalendarEventsWrite, $this->cal->getId()]]);

        $this->assertSame(201, $this->req($u, 'POST', $this->base(), $this->payload())['status']);
        $this->assertSame(403, $this->req($u, 'POST', $this->base($this->other), $this->payload())['status']);
        $this->assertSame(403, $this->req($u, 'POST', $this->base($this->other), $this->payload(['isDraft' => false]))['status']);
        $this->assertSame(200, $this->req($u, 'GET', $this->base($this->other))['status']);
    }

    public function testStandardEditorKeepsWriteAndPublish(): void
    {
        $editor = TestHelper::createUser(self::$em, self::$hasher, 'ed@example.com');
        TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->club->getId()), $editor, ClubRole::EDITOR);
        $published = $this->event(false);

        $this->assertSame(201, $this->req($editor, 'POST', $this->base(), $this->payload(['isDraft' => false]))['status']);
        $this->assertSame(200, $this->req($editor, 'PATCH', $this->base()."/$published", ['isDraft' => true])['status']);
        $this->assertSame(200, $this->req($editor, 'DELETE', $this->base()."/$published")['status']);
    }

    public function testSeriesEventCountDoesNotRevealDrafts(): void
    {
        [$seriesId, $firstId] = $this->series(false);
        $this->assertSame(200, $this->req($this->admin, 'PATCH', $this->base().'/'.$firstId, ['isDraft' => true])['status']);
        $reader = $this->userWith([[Scope::CalendarRead, null]]);
        $writer = $this->writer();
        $seriesUri = '/api/calendars/'.$this->cal->getId().'/event-series/'.$seriesId;

        $all = $this->req($writer, 'GET', $seriesUri)['body']['eventCount'];
        $published = $this->req($reader, 'GET', $seriesUri)['body']['eventCount'];
        $this->assertSame($all - 1, $published);

        $second = $this->req($this->admin, 'GET', $this->base())['body'][1]['id'];
        $detail = $this->req($reader, 'GET', $this->base().'/'.$second);
        $this->assertSame(200, $detail['status']);
        $this->assertSame($published, $detail['body']['series']['eventCount']);
    }
}
