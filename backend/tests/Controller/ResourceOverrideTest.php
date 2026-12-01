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

/** `confirmDoubleBooking` + `resource.booking.override` on every publish path. */
class ResourceOverrideTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private string $clubId;
    private string $calId;
    private string $loc1;
    private string $loc2;
    private string $res1;
    private string $res2;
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
        $this->calId = TestHelper::createCalendar(self::$em, $club, 'Main')->getId();
        $this->loc1 = TestHelper::createLocation(self::$em, $club, 'Hall')->getId();
        $this->loc2 = TestHelper::createLocation(self::$em, $club, 'Room')->getId();
        $this->res1 = $this->resource('Hall', $this->loc1);
        $this->res2 = $this->resource('Room', $this->loc2);
        $this->published('Blocker 1', $this->loc1, '2026-07-01');
        $this->published('Blocker 2', $this->loc2, '2026-07-01');
    }

    protected function tearDown(): void
    {
    }

    private function resource(string $name, string $locationId): string
    {
        $r = (new Resource())
            ->setClub(self::$em->find(Club::class, $this->clubId))
            ->setName($name)
            ->setLocation(self::$em->find(Location::class, $locationId))
            ->setAllowDoubleBooking(false);
        self::$em->persist($r);
        self::$em->flush();

        return $r->getId();
    }

    private function published(string $name, string $locationId, string $date, bool $draft = false): string
    {
        $event = TestHelper::createEvent(self::$em, self::$em->find(Calendar::class, $this->calId), ['name' => $name, 'date' => $date, 'isDraft' => $draft]);
        $event->setLocation(self::$em->find(Location::class, $locationId));
        self::$em->flush();

        return $event->getId();
    }

    /** @param list<array{0: Scope, 1?: ?string}> $grants */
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

    /** Writes and publishes, override only on the given resource (null = none, '*' = all). */
    private function publisher(?string $overrideOn): User
    {
        $grants = [[Scope::CalendarRead], [Scope::CalendarDraftsRead], [Scope::CalendarEventsWrite], [Scope::CalendarEventsPublish]];
        if (null !== $overrideOn) {
            $grants[] = '*' === $overrideOn ? [Scope::ResourceBookingOverride] : [Scope::ResourceBookingOverride, $overrideOn];
        }

        return $this->userWith($grants);
    }

    private function req(User $who, string $method, string $path, array $body = []): array
    {
        return TestHelper::jsonRequest(self::$client, $method, "/api/calendars/{$this->calId}/$path", $body, TestHelper::authHeader($who, self::$tokens));
    }

    private function body(string $loc, array $more = []): array
    {
        return $more + ['name' => 'New', 'date' => '2026-07-01', 'timeBegin' => '19:00', 'timeEnd' => '21:00', 'locationId' => $loc, 'isDraft' => false];
    }

    private function eventCount(): int
    {
        return (int) self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM event');
    }

    /** @return list<array<string, mixed>> */
    private function audits(): array
    {
        $rows = self::$em->getConnection()->fetchAllAssociative("SELECT * FROM audit_entry WHERE action = 'event.double_booking_confirmed' ORDER BY id");
        foreach ($rows as &$row) {
            $row['context'] = json_decode((string) $row['context'], true);
        }

        return $rows;
    }

    public function testWithoutFlagIs422AndCanOverrideReflectsRights(): void
    {
        $with = $this->req($this->publisher($this->res1), 'POST', 'events', $this->body($this->loc1));
        $this->assertSame(422, $with['status']);
        $this->assertSame('resource_conflict', $with['body']['code']);
        $this->assertTrue($with['body']['canOverride']);

        $without = $this->req($this->publisher(null), 'POST', 'events', $this->body($this->loc1));
        $this->assertSame(422, $without['status']);
        $this->assertFalse($without['body']['canOverride']);

        $this->assertSame(422, $this->req($this->admin, 'POST', 'events', $this->body($this->loc1))['status']);
        $this->assertSame(2, $this->eventCount());
        $this->assertSame([], $this->audits());
    }

    public function testFlagWithoutScopeIs403(): void
    {
        $r = $this->req($this->publisher(null), 'POST', 'events', $this->body($this->loc1, ['confirmDoubleBooking' => true]));
        $this->assertSame(403, $r['status']);
        $this->assertSame('forbidden', $r['body']['code']);
        $this->assertSame(2, $this->eventCount());
    }

    public function testEditorRoleHasNoOverrideAdminHas(): void
    {
        $editor = TestHelper::createUser(self::$em, self::$hasher, 'editor@example.com');
        TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->clubId), $editor, ClubRole::EDITOR);
        $r = $this->req($editor, 'POST', 'events', $this->body($this->loc1, ['confirmDoubleBooking' => true]));
        $this->assertSame(403, $r['status']);

        $ok = $this->req($this->admin, 'POST', 'events', $this->body($this->loc1, ['confirmDoubleBooking' => true]));
        $this->assertSame(201, $ok['status'], json_encode($ok['body']));
    }

    public function testCreateWithFlagAndScopeSavesAndAudits(): void
    {
        $user = $this->publisher($this->res1);
        $r = $this->req($user, 'POST', 'events', $this->body($this->loc1, ['confirmDoubleBooking' => true]));
        $this->assertSame(201, $r['status'], json_encode($r['body']));
        $this->assertSame(3, $this->eventCount());

        $audits = $this->audits();
        $this->assertCount(1, $audits);
        $a = $audits[0];
        $this->assertSame('event', $a['entity_type']);
        $this->assertSame($r['body']['id'], $a['entity_id']);
        $this->assertSame($this->clubId, $a['club_id']);
        $this->assertSame($this->calId, $a['calendar_id']);
        $this->assertSame($user->getId(), $a['actor_id']);
        $this->assertSame($this->res1, $a['context']['resourceId']);
        $this->assertSame('Hall', $a['context']['resourceName']);
        $this->assertSame('resource.booking.override', $a['context']['scope']);
        $this->assertCount(1, $a['context']['conflicts']);
        $keys = array_keys($a['context']['conflicts'][0]);
        sort($keys);
        $this->assertSame(['calendarName', 'date', 'eventId', 'name', 'timeBegin', 'timeEnd'], $keys);
        $this->assertSame('Blocker 1', $a['context']['conflicts'][0]['name']);
        $this->assertSame('Main', $a['context']['conflicts'][0]['calendarName']);
    }

    public function testEntityScopeOnResourceAGivesNoOverrideOnB(): void
    {
        $user = $this->publisher($this->res1);
        $r = $this->req($user, 'POST', 'events', $this->body($this->loc2, ['confirmDoubleBooking' => true]));
        $this->assertSame(403, $r['status']);
        $this->assertSame(2, $this->eventCount());
    }

    public function testFlagWithoutConflictIsIgnored(): void
    {
        $r = $this->req($this->publisher(null), 'POST', 'events', $this->body($this->loc1, ['date' => '2026-08-01', 'confirmDoubleBooking' => true]));
        $this->assertSame(201, $r['status']);
        $this->assertSame([], $this->audits());
    }

    public function testUpdateAndPublishDraftWithFlag(): void
    {
        $draft = $this->published('Draft', $this->loc1, '2026-07-01', true);
        $user = $this->publisher(null);
        $this->assertSame(403, $this->req($user, 'PATCH', "events/$draft", ['isDraft' => false, 'timeBegin' => '19:00', 'timeEnd' => '21:00', 'confirmDoubleBooking' => true])['status']);
        $this->assertSame(422, $this->req($this->publisher($this->res1), 'PATCH', "events/$draft", ['isDraft' => false])['status']);

        $r = $this->req($this->publisher($this->res1), 'PATCH', "events/$draft", ['isDraft' => false, 'confirmDoubleBooking' => true]);
        $this->assertSame(200, $r['status'], json_encode($r['body']));
        $this->assertFalse($r['body']['isDraft']);
        $this->assertSame($draft, $this->audits()[0]['entity_id']);
    }

    public function testBulkPublishAllOrNothingAcrossTwoResources(): void
    {
        $d1 = $this->published('D1', $this->loc1, '2026-07-01', true);
        $d2 = $this->published('D2', $this->loc2, '2026-07-01', true);
        $body = ['action' => 'publish', 'ids' => [$d1, $d2], 'confirmDoubleBooking' => true];

        $r = $this->req($this->publisher($this->res1), 'POST', 'events/bulk', $body);
        $this->assertSame(403, $r['status']);
        $this->assertSame(2, (int) self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM event WHERE is_draft = 0'));
        $this->assertSame([], $this->audits());

        $no = $this->req($this->publisher($this->res1), 'POST', 'events/bulk', ['confirmDoubleBooking' => false] + $body);
        $this->assertSame(422, $no['status']);
        $this->assertFalse($no['body']['canOverride']);

        $ok = $this->req($this->publisher('*'), 'POST', 'events/bulk', $body);
        $this->assertSame(200, $ok['status'], json_encode($ok['body']));
        $this->assertSame(4, (int) self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM event WHERE is_draft = 0'));
        $audits = $this->audits();
        $this->assertCount(2, $audits);
        $this->assertNotNull($audits[0]['batch_id']);
        $this->assertSame($audits[0]['batch_id'], $audits[1]['batch_id']);
        $this->assertEqualsCanonicalizing([$d1, $d2], array_column($audits, 'entity_id'));
    }

    public function testSeriesCreateAndRuleChange(): void
    {
        $this->published('Blocker 3', $this->loc1, '2027-07-14');
        $this->published('Blocker 5', $this->loc1, '2027-07-21');
        $rule = ['frequency' => 'weekly', 'weekday' => 3, 'startDate' => '2027-07-07', 'until' => '2027-07-27', 'skipHolidays' => false];
        $body = ['rule' => $rule, 'event' => ['name' => 'S', 'timeBegin' => '19:00', 'timeEnd' => '21:00', 'locationId' => $this->loc1], 'isDraft' => false];

        $this->assertSame(403, $this->req($this->publisher(null), 'POST', 'events/series', $body + ['confirmDoubleBooking' => true])['status']);
        $this->assertSame(0, (int) self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM event_series'));

        $user = $this->publisher($this->res1);
        $s = $this->req($user, 'POST', 'events/series', $body + ['confirmDoubleBooking' => true]);
        $this->assertSame(201, $s['status'], json_encode($s['body']));
        $audits = $this->audits();
        $this->assertCount(2, $audits);
        $this->assertSame($audits[0]['batch_id'], $audits[1]['batch_id']);

        $this->published('Blocker 4', $this->loc1, '2027-07-28');
        $url = 'event-series/'.$s['body']['series']['id'];
        $newRule = ['until' => '2027-08-04'] + $rule;
        $this->assertSame(422, $this->req($user, 'PATCH', $url, ['rule' => $newRule])['status']);
        $r = $this->req($user, 'PATCH', $url, ['rule' => $newRule, 'confirmDoubleBooking' => true]);
        $this->assertSame(200, $r['status'], json_encode($r['body']));
        $this->assertCount(3, $this->audits());
    }

    public function testFromTemplateWithFlag(): void
    {
        $template = TestHelper::createTemplate(self::$em, self::$em->find(Calendar::class, $this->calId));
        $body = [
            'templateId' => $template->getId(),
            'dates' => ['2026-07-01'],
            'overrides' => ['locationId' => $this->loc1, 'isDraft' => false, 'timeBegin' => '18:00', 'timeEnd' => '19:00'],
        ];
        $this->assertSame(403, $this->req($this->publisher(null), 'POST', 'events/from-template', $body + ['confirmDoubleBooking' => true])['status']);
        $r = $this->req($this->publisher($this->res1), 'POST', 'events/from-template', $body + ['confirmDoubleBooking' => true]);
        $this->assertSame(201, $r['status'], json_encode($r['body']));
        $this->assertCount(1, $this->audits());
    }

    public function testImportWithFlagIncludingBatchInternalOverlap(): void
    {
        $entry = fn (string $date, string $b, string $e) => ['name' => 'I', 'date' => $date, 'timeBegin' => $b, 'timeEnd' => $e, 'locationId' => $this->loc1, 'isDraft' => false];
        $body = ['events' => [$entry('2026-07-09', '18:00', '20:00'), $entry('2026-07-09', '19:00', '21:00')]];

        $this->assertSame(403, $this->req($this->publisher(null), 'POST', 'events/import', $body + ['confirmDoubleBooking' => true])['status']);
        $this->assertSame(2, $this->eventCount());

        $r = $this->req($this->publisher($this->res1), 'POST', 'events/import', $body + ['confirmDoubleBooking' => true]);
        $this->assertSame(201, $r['status'], json_encode($r['body']));
        $this->assertSame(4, $this->eventCount());
        $audits = $this->audits();
        $this->assertCount(2, $audits);
        $this->assertSame($audits[0]['batch_id'], $audits[1]['batch_id']);
    }

    public function testAuditFailureRollsBackTheEvent(): void
    {
        $db = self::$em->getConnection();
        $db->executeStatement('RENAME TABLE audit_entry TO audit_entry_bak');
        try {
            $this->assertNotSame(201, $this->req($this->publisher($this->res1), 'POST', 'events', $this->body($this->loc1, ['confirmDoubleBooking' => true]))['status']);
            $this->assertSame(2, $this->eventCount());
        } finally {
            $db->executeStatement('RENAME TABLE audit_entry_bak TO audit_entry');
        }
    }

    public function testRetentionZeroOverridesWithoutEntry(): void
    {
        $user = $this->publisher($this->res1);
        $header = TestHelper::authHeader($user, self::$tokens);
        static::ensureKernelShutdown();
        $_SERVER['AUDIT_RETENTION_DAYS'] = $_ENV['AUDIT_RETENTION_DAYS'] = '0';
        try {
            $client = static::createClient();
            $r = TestHelper::jsonRequest($client, 'POST', "/api/calendars/{$this->calId}/events", $this->body($this->loc1, ['confirmDoubleBooking' => true]), $header);
            $this->assertSame(201, $r['status'], json_encode($r['body']));
            $this->assertSame([], $this->audits());
        } finally {
            unset($_SERVER['AUDIT_RETENTION_DAYS'], $_ENV['AUDIT_RETENTION_DAYS']);
            static::ensureKernelShutdown();
            self::$client = static::createClient();
            self::$em = static::getContainer()->get(EntityManagerInterface::class);
            self::$tokens = static::getContainer()->get(TokenService::class);
        }
    }
}
