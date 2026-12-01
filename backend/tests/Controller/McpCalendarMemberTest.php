<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Event;
use App\Entity\EventTemplate;
use App\Entity\Location;
use App\Entity\OAuthClient;
use App\Entity\Property;
use App\Entity\Resource;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\TargetGroup;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Enum\FeedVisibility;
use App\OAuth\OAuthServerService;
use App\Permission\RoleBackfill;
use App\Permission\Scope;
use App\Permission\ScopeLevel;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * MCP tools are decided by scopes: `club.mcp.access` as the access check, then the business scope of the tool, with
 * the same ScopeChecker as REST. A matrix over every tool; a new tool needs an entry with its scope.
 */
class McpCalendarMemberTest extends WebTestCase
{
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const string REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private const string NOT_CAL = 'Calendar not found.';
    private const string NOT_CLUB = 'Club not found.';
    private const string FORBIDDEN = 'Forbidden';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private UserPasswordHasherInterface $hasher;
    private string $clientId;
    private int $n = 0;
    private ?string $feed = null;

    /** @var array<string, User> */
    private array $u = [];
    private Club $club;
    private Club $club2;
    private Calendar $calA;
    private Calendar $calB;
    private Event $draftA;
    private Event $pubA;
    private Event $draftB;
    private EventTemplate $tplA;
    private EventTemplate $tplB;
    private Property $propA;
    private Property $propB;
    private Property $prop2;
    private Location $loc;
    private Location $loc2;
    private TargetGroup $tg;
    private TargetGroup $tg2;
    private Resource $resource;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->hasher = $c->get(UserPasswordHasherInterface::class);
        DatabaseResetter::reset($this->em);
        $oauthClient = new OAuthClient('Claude', [self::REDIRECT], new \DateTimeImmutable());
        $this->em->persist($oauthClient);
        $this->em->flush();
        $this->clientId = $oauthClient->getId();

        foreach (['admin', 'editor', 'viewer', 'noRole', 'other', 'outsider'] as $name) {
            $this->u[$name] = TestHelper::createUser($this->em, $this->hasher, $name.'@example.com');
        }
        $this->club = TestHelper::createClub($this->em, $this->u['admin'], 'Verein');
        $this->club2 = TestHelper::createClub($this->em, $this->u['other'], 'Anderer Verein');
        TestHelper::addMember($this->em, $this->club, $this->u['editor'], ClubRole::EDITOR);
        TestHelper::addMember($this->em, $this->club, $this->u['viewer'], ClubRole::VIEWER);
        TestHelper::addMember($this->em, $this->club, $this->u['noRole'], ClubRole::MEMBER);

        $this->calA = TestHelper::createCalendar($this->em, $this->club, 'A');
        $this->calB = TestHelper::createCalendar($this->em, $this->club, 'B');
        $cal2 = TestHelper::createCalendar($this->em, $this->club2, 'Fremd');

        $this->draftA = TestHelper::createEvent($this->em, $this->calA, ['name' => 'Entwurf A', 'isDraft' => true]);
        $this->pubA = TestHelper::createEvent($this->em, $this->calA, ['name' => 'Fest A', 'isDraft' => false, 'date' => '2026-07-02']);
        $this->draftB = TestHelper::createEvent($this->em, $this->calB, ['name' => 'Entwurf B', 'isDraft' => true]);
        TestHelper::createEvent($this->em, $this->calB, ['name' => 'Fest B', 'isDraft' => false, 'date' => '2026-07-03']);
        $this->tplA = TestHelper::createTemplate($this->em, $this->calA, ['name' => 'Vorlage A']);
        $this->tplB = TestHelper::createTemplate($this->em, $this->calB, ['name' => 'Vorlage B']);
        $this->propA = TestHelper::createProperty($this->em, $this->calA, 'Tracht A');
        $this->propB = TestHelper::createProperty($this->em, $this->calB, 'Tracht B');
        $this->prop2 = TestHelper::createProperty($this->em, $cal2, 'Tracht Fremd');
        TestHelper::createFeature($this->em, $this->calA, 'Bonus A');
        $featB = TestHelper::createFeature($this->em, $this->calB, 'Bonus B');
        $this->featB = $featB->getId();
        $this->loc = TestHelper::createLocation($this->em, $this->club, 'Halle');
        $this->loc2 = TestHelper::createLocation($this->em, $this->club2, 'Fremdhalle');
        $this->tg = TestHelper::createTargetGroup($this->em, $this->club, 'Jugend');
        $this->tg2 = TestHelper::createTargetGroup($this->em, $this->club2, 'Fremdgruppe');
        $this->resource = (new Resource())->setClub($this->club)->setName('Halle')->setLocation($this->loc);
        $this->em->persist($this->resource);
        $this->em->flush();
    }

    private string $featB = '';

    /**
     * Member of the club with one custom role holding exactly these scopes; calendar and resource scopes are bound
     * to the given entity.
     *
     * @param list<Scope> $scopes
     */
    private function userWith(array $scopes, ?string $entityId = null): User
    {
        $user = TestHelper::createUser($this->em, $this->hasher, 'u'.++$this->n.'@example.com');
        $club = $this->em->find(Club::class, $this->club->getId());
        TestHelper::addMember($this->em, $club, $user, ClubRole::MEMBER);
        $role = new Role($club, 'Custom '.$this->n);
        $this->em->persist($role);
        foreach ($scopes as $scope) {
            $this->em->persist(new RoleScope($role, $scope, ScopeLevel::Club === $scope->level() ? null : $entityId));
        }
        $this->em->persist(new ClubUserRole($this->em->find(ClubUser::class, ['club' => $this->club->getId(), 'user' => $user->getId()]), $role));
        $this->em->flush();
        $this->u[$user->getEmail()] = $user;

        return $user;
    }

    /** Key of the user in the call helpers. */
    private function k(User $user): string
    {
        return $user->getEmail();
    }

    private function feedId(): string
    {
        return $this->feed ??= TestHelper::createFeed($this->em, $this->em->find(Club::class, $this->club->getId()), [$this->em->find(Calendar::class, $this->calA->getId())], FeedVisibility::CLUB)->getId();
    }

    private function token(User $user): string
    {
        $key = $user->getId();
        if (!isset($this->tokens[$key])) {
            $oauth = static::getContainer()->get(OAuthServerService::class);
            $client = $this->em->find(OAuthClient::class, $this->clientId);
            $request = $oauth->createAuthorizationRequest($client, self::REDIRECT, 'mcp:write', self::CHALLENGE, 'S256', 's', null);
            $code = $oauth->approve($request, $this->em->find(User::class, $key))['code'];
            $this->tokens[$key] = $oauth->exchangeCode($client, $code, self::REDIRECT, self::VERIFIER, null)['access_token'];
        }

        return $this->tokens[$key];
    }

    /** @return array{status: int, body: mixed, session: string} */
    private function rpc(array $message, string $token, ?string $session = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_AUTHORIZATION' => 'Bearer '.$token];
        if (null !== $session) {
            $headers['HTTP_MCP_SESSION_ID'] = $session;
        }
        $this->client->request('POST', '/api/mcp', [], [], $headers, json_encode($message));
        $response = $this->client->getResponse();

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true), 'session' => (string) $response->headers->get('Mcp-Session-Id')];
    }

    private function session(string $token): string
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]], $token);
        $this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $token, $r['session']);

        return $r['session'];
    }

    /** @return array{error: bool, text: string, data: mixed} */
    private function call(string $who, string $tool, array $args = []): array
    {
        $token = $this->token($this->u[$who]);
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => [] === $args ? new \stdClass() : $args]], $token, $this->session($token));
        $this->assertSame(200, $r['status']);
        $result = $r['body']['result'] ?? $this->fail(json_encode($r['body']));
        $text = $result['content'][0]['text'] ?? '';

        return ['error' => true === ($result['isError'] ?? false), 'text' => $text, 'data' => json_decode($text, true)];
    }

    private function ok(string $who, string $tool, array $args = []): mixed
    {
        $r = $this->call($who, $tool, $args);
        $this->assertFalse($r['error'], $who.' '.$tool.': '.$r['text']);

        return $r['data'];
    }

    private function denied(string $who, string $tool, array $args, string $contains): void
    {
        $r = $this->call($who, $tool, $args);
        $this->assertTrue($r['error'], $who.' '.$tool.' should be denied: '.$r['text']);
        $this->assertStringContainsString($contains, $r['text'], $who.' '.$tool);
    }

    /**
     * Every tool with the scope it needs besides `club.mcp.access`. `kind`: calendar (entity checked per calendar),
     * club (club or any-calendar check), resource, clubs (list_clubs: only the access scope).
     *
     * @return array<string, array{scope: Scope, kind: string, args: callable(string): array<string, mixed>}>
     */
    private function matrix(): array
    {
        $club = $this->club->getId();
        $calOf = fn (string $c): Calendar => $this->em->find(Calendar::class, ('A' === $c ? $this->calA : $this->calB)->getId());
        $cal = fn (string $c): string => $calOf($c)->getId();
        $freshEvent = fn (string $c): string => TestHelper::createEvent($this->em, $calOf($c), ['name' => 'Frisch', 'isDraft' => false, 'date' => '2026-07-05'])->getId();
        $freshTemplate = fn (string $c): string => TestHelper::createTemplate($this->em, $calOf($c), ['name' => 'Frisch'])->getId();
        $draft = fn (string $c): string => 'A' === $c ? $this->draftA->getId() : $this->draftB->getId();
        $tpl = fn (string $c): string => 'A' === $c ? $this->tplA->getId() : $this->tplB->getId();
        $write = ['name' => 'Neu', 'date' => '2026-08-01', 'timeBegin' => '10:00', 'timeEnd' => '11:00'];
        $calendarTool = fn (Scope $scope, callable $args): array => ['scope' => $scope, 'kind' => 'calendar', 'args' => $args];
        $clubTool = fn (Scope $scope, array $args): array => ['scope' => $scope, 'kind' => 'club', 'args' => fn () => $args];

        return [
            'list_events' => $calendarTool(Scope::CalendarRead, fn ($c) => ['calendarId' => $cal($c)]),
            'get_event' => $calendarTool(Scope::CalendarRead, fn ($c) => ['calendarId' => $cal($c), 'eventId' => $freshEvent($c)]),
            'list_properties' => $calendarTool(Scope::CalendarRead, fn ($c) => ['calendarId' => $cal($c)]),
            'list_features' => $calendarTool(Scope::CalendarRead, fn ($c) => ['calendarId' => $cal($c)]),
            'list_event_templates' => $calendarTool(Scope::CalendarRead, fn ($c) => ['calendarId' => $cal($c)]),
            'get_event_template' => $calendarTool(Scope::CalendarRead, fn ($c) => ['calendarId' => $cal($c), 'templateId' => $tpl($c)]),
            'create_event_draft' => $calendarTool(Scope::CalendarEventsWrite, fn ($c) => ['calendarId' => $cal($c)] + $write),
            'update_event_draft' => $calendarTool(Scope::CalendarEventsWrite, fn ($c) => ['calendarId' => $cal($c), 'eventId' => $draft($c), 'name' => 'Geändert']),
            'check_event_conflicts' => $calendarTool(Scope::CalendarEventsWrite, fn ($c) => ['calendarId' => $cal($c), 'locationId' => $this->loc->getId(), 'date' => '2026-07-01', 'timeBegin' => '19:00', 'timeEnd' => '21:00']),
            'unpublish_event' => $calendarTool(Scope::CalendarEventsPublish, fn ($c) => ['calendarId' => $cal($c), 'eventId' => $freshEvent($c)]),
            'create_property' => $calendarTool(Scope::CalendarPropertiesManage, fn ($c) => ['calendarId' => $cal($c), 'name' => 'P '.$c.uniqid()]),
            'create_feature' => $calendarTool(Scope::CalendarFeaturesManage, fn ($c) => ['calendarId' => $cal($c), 'name' => 'F '.$c.uniqid()]),
            'create_event_template' => $calendarTool(Scope::CalendarTemplatesManage, fn ($c) => ['calendarId' => $cal($c), 'name' => 'T '.$c.uniqid()]),
            'update_event_template' => $calendarTool(Scope::CalendarTemplatesManage, fn ($c) => ['calendarId' => $cal($c), 'templateId' => $tpl($c), 'name' => 'Umbenannt']),
            'delete_event_template' => $calendarTool(Scope::CalendarTemplatesManage, fn ($c) => ['calendarId' => $cal($c), 'templateId' => $freshTemplate($c)]),
            'list_clubs' => ['scope' => Scope::ClubMcpAccess, 'kind' => 'clubs', 'args' => fn () => []],
            'list_calendars' => $clubTool(Scope::CalendarRead, ['clubId' => $club]),
            'list_locations' => $clubTool(Scope::CalendarRead, ['clubId' => $club]),
            'list_target_groups' => $clubTool(Scope::CalendarRead, ['clubId' => $club]),
            'create_location' => ['scope' => Scope::ClubLocationsManage, 'kind' => 'club', 'args' => fn () => ['clubId' => $club, 'name' => 'Neu '.uniqid()]],
            'create_target_group' => ['scope' => Scope::ClubGroupsManage, 'kind' => 'club', 'args' => fn () => ['clubId' => $club, 'name' => 'Neu '.uniqid()]],
            'list_feeds' => $clubTool(Scope::ClubFeedsRead, ['clubId' => $club]),
            'get_feed' => ['scope' => Scope::ClubFeedsRead, 'kind' => 'club', 'args' => fn () => ['clubId' => $club, 'feedId' => $this->feedId()]],
            'create_feed' => ['scope' => Scope::ClubFeedsManage, 'kind' => 'club', 'args' => fn () => ['clubId' => $club, 'name' => 'Feed '.uniqid(), 'calendarIds' => [$this->calA->getId()]]],
            'list_resources' => ['scope' => Scope::ResourceCalendarRead, 'kind' => 'resource', 'args' => fn () => ['clubId' => $club]],
            'list_resource_events' => ['scope' => Scope::ResourceCalendarRead, 'kind' => 'resource', 'args' => fn () => ['clubId' => $club, 'resourceId' => $this->resource->getId(), 'from' => '2026-07-01', 'to' => '2026-07-31']],
        ];
    }

    /** Tools of the matrix that are decided per entity (everything except list_clubs). */
    private function scoped(): \Generator
    {
        foreach ($this->matrix() as $tool => $spec) {
            if ('clubs' !== $spec['kind']) {
                yield $tool => $spec;
            }
        }
    }

    private function entityFor(array $spec): ?string
    {
        if ('resource' === $spec['kind']) {
            return $this->resource->getId();
        }

        return ScopeLevel::Calendar === $spec['scope']->level() ? $this->calA->getId() : null;
    }

    public function testMatrixCoversEveryRegisteredTool(): void
    {
        $registered = [];
        foreach (glob(dirname(__DIR__, 2).'/src/Mcp/Tool/*Tool.php') as $file) {
            $class = 'App\\Mcp\\Tool\\'.basename($file, '.php');
            $registered[] = (new \ReflectionClass($class))->getAttributes(McpTool::class)[0]->newInstance()->name;
        }
        $covered = array_keys($this->matrix());
        sort($registered);
        sort($covered);
        $this->assertSame($registered, $covered, 'every MCP tool needs an entry in the scope matrix');
    }

    public function testEveryToolNeedsMcpAccessAndItsScope(): void
    {
        foreach ($this->scoped() as $tool => $spec) {
            $args = $spec['args'];
            $entity = $this->entityFor($spec);
            $notFound = 'calendar' === $spec['kind'] ? self::NOT_CAL : self::NOT_CLUB;

            $with = $this->k($this->userWith([Scope::ClubMcpAccess, $spec['scope']], $entity));
            $this->ok($with, $tool, ($args)('A'));

            // the scope without club.mcp.access: the club is invisible
            $this->denied($this->k($this->userWith([$spec['scope']], $entity)), $tool, ($args)('A'), $notFound);

            // access but no scope at all
            $bare = $this->k($this->userWith([Scope::ClubMcpAccess]));
            if ('resource' === $spec['kind']) {
                'list_resources' === $tool
                    ? $this->assertSame([], $this->ok($bare, $tool, ($args)('A')))
                    : $this->denied($bare, $tool, ($args)('A'), 'not found');
            } else {
                $this->denied($bare, $tool, ($args)('A'), 'calendar' === $spec['kind'] ? self::NOT_CAL : self::FORBIDDEN);
            }

            // read access alone is not enough for a write scope
            if (Scope::CalendarRead !== $spec['scope'] && 'resource' !== $spec['kind']) {
                $readOnly = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarRead], $this->calA->getId()));
                $this->denied($readOnly, $tool, ($args)('A'), self::FORBIDDEN);
            }
            // an entry on calendar A does not reach calendar B
            if ('calendar' === $spec['kind']) {
                $this->denied($with, $tool, ($args)('B'), self::NOT_CAL);
            }
            $this->denied('outsider', $tool, ($args)('A'), $notFound);
            $this->denied('other', $tool, ($args)('A'), $notFound);
            // a member without a role sees nothing
            $this->denied('noRole', $tool, ($args)('A'), $notFound);
        }
    }

    public function testDefaultRoles(): void
    {
        $readOnly = [Scope::CalendarRead, Scope::ResourceCalendarRead, Scope::ClubMcpAccess];
        foreach ($this->matrix() as $tool => $spec) {
            $args = $spec['args'];
            $this->ok('admin', $tool, ($args)('A'));
            // the editor holds everything except feed management
            'create_feed' === $tool
                ? $this->denied('editor', $tool, ($args)('A'), self::FORBIDDEN)
                : $this->ok('editor', $tool, ($args)('A'));
            // the viewer only reads (and has no feed access)
            \in_array($spec['scope'], $readOnly, true)
                ? $this->ok('viewer', $tool, ($args)('A'))
                : $this->denied('viewer', $tool, ($args)('A'), self::FORBIDDEN);
        }
        $this->assertSame([], $this->ok('noRole', 'list_clubs'));
        $this->assertSame([], $this->ok('outsider', 'list_clubs'));
    }

    public function testDraftsNeedTheDraftsScope(): void
    {
        $a = $this->calA->getId();
        $reader = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarRead], $a));
        $this->assertSame(1, $this->ok($reader, 'list_events', ['calendarId' => $a])['total']);
        $this->denied($reader, 'get_event', ['calendarId' => $a, 'eventId' => $this->draftA->getId()], 'not found');

        $drafts = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarDraftsRead], $a));
        $this->assertSame(2, $this->ok($drafts, 'list_events', ['calendarId' => $a])['total']);
        $this->assertSame('Entwurf A', $this->ok($drafts, 'get_event', ['calendarId' => $a, 'eventId' => $this->draftA->getId()])['name']);
        // an event of calendar B is not reachable through calendar A
        $this->denied($drafts, 'get_event', ['calendarId' => $a, 'eventId' => $this->draftB->getId()], 'not found');
    }

    public function testFeedSecretNeedsItsOwnScope(): void
    {
        $args = ['clubId' => $this->club->getId()];
        $feedId = $this->feedId();
        $plain = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::ClubFeedsRead]));
        $this->assertArrayNotHasKey('sharedSecret', $this->ok($plain, 'list_feeds', $args)[0]);
        $this->assertArrayNotHasKey('sharedSecret', $this->ok($plain, 'get_feed', $args + ['feedId' => $feedId]));
        $secret = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::ClubFeedsSecret]));
        $this->assertArrayHasKey('sharedSecret', $this->ok($secret, 'list_feeds', $args)[0]);
        $this->assertArrayHasKey('sharedSecret', $this->ok($secret, 'get_feed', $args + ['feedId' => $feedId]));
    }

    public function testListClubsAndCalendarsFollowScopes(): void
    {
        $access = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarRead], $this->calA->getId()));
        $clubs = $this->ok($access, 'list_clubs');
        $this->assertSame([$this->club->getId()], array_column($clubs, 'id'));
        $this->assertSame([$this->calA->getId()], array_column($clubs[0]['calendars'], 'id'));
        $this->assertSame([$this->calA->getId()], array_column($this->ok($access, 'list_calendars', ['clubId' => $this->club->getId()]), 'id'));

        $noAccess = $this->k($this->userWith([Scope::CalendarRead], $this->calA->getId()));
        $this->assertSame([], $this->ok($noAccess, 'list_clubs'));

        $this->assertCount(2, $this->ok('viewer', 'list_calendars', ['clubId' => $this->club->getId()]));
        $this->assertSame([$this->club2->getId()], array_column($this->ok('other', 'list_clubs'), 'id'));
    }

    public function testMigrationRoleKeepsMcpOnItsCalendarOnly(): void
    {
        $user = TestHelper::createUser($this->em, $this->hasher, 'migrated@example.com');
        TestHelper::addMember($this->em, $this->club, $user, ClubRole::MEMBER);
        $conn = $this->em->getConnection();
        $conn->executeStatement(self::LEGACY_TABLE);
        try {
            $now = gmdate('Y-m-d H:i:s');
            $conn->insert('calendar_member', ['id' => 'cm-1', 'calendar_id' => $this->calA->getId(), 'user_id' => $user->getId(), 'created_at' => $now, 'updated_at' => $now]);
            (new RoleBackfill($conn))->run();
        } finally {
            $conn->executeStatement('DROP TABLE calendar_member');
        }
        $this->u['migrated'] = $user;

        $a = $this->calA->getId();
        $this->ok('migrated', 'create_event_draft', ['calendarId' => $a, 'name' => 'Neu', 'date' => '2026-08-01', 'timeBegin' => '10:00', 'timeEnd' => '11:00']);
        $this->ok('migrated', 'unpublish_event', ['calendarId' => $a, 'eventId' => $this->pubA->getId()]);
        $this->denied('migrated', 'list_events', ['calendarId' => $this->calB->getId()], self::NOT_CAL);
        $this->assertSame([$this->club->getId()], array_column($this->ok('migrated', 'list_clubs'), 'id'));
    }

    private const string LEGACY_TABLE = 'CREATE TABLE calendar_member (id VARCHAR(36) NOT NULL, calendar_id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, created_by_id VARCHAR(36) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, updated_by_id VARCHAR(36) DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

    public function testWritesToArchivedCalendarAreRefused(): void
    {
        $who = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarEventsWrite], $this->calA->getId()));
        $this->calA->setArchivedAt(new \DateTimeImmutable());
        $this->em->flush();
        $this->denied($who, 'create_event_draft', ['calendarId' => $this->calA->getId(), 'name' => 'X', 'date' => '2026-08-01', 'timeBegin' => '10:00', 'timeEnd' => '11:00'], 'archived');
        $this->ok($who, 'list_events', ['calendarId' => $this->calA->getId()]);
    }

    public function testForeignReferencesAreRejected(): void
    {
        $a = $this->calA->getId();
        $who = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarEventsWrite, Scope::CalendarTemplatesManage], $a));
        $base = ['calendarId' => $a, 'name' => 'X', 'date' => '2026-08-01', 'timeBegin' => '10:00', 'timeEnd' => '11:00'];
        $this->denied($who, 'create_event_draft', $base + ['locationId' => $this->loc2->getId()], 'unknown_reference');
        $this->denied($who, 'create_event_draft', $base + ['targetGroupIds' => [$this->tg2->getId()]], 'unknown_reference');
        $this->denied($who, 'create_event_draft', $base + ['propertyIds' => [$this->prop2->getId()]], 'unknown_reference');
        $this->denied($who, 'create_event_draft', $base + ['propertyIds' => [$this->propB->getId()]], 'unknown_reference');
        $this->denied($who, 'create_event_draft', $base + ['featureIds' => [$this->featB]], 'unknown_reference');
        $this->denied($who, 'create_event_draft', $base + ['eventTemplateId' => $this->tplB->getId()], 'unknown_reference');
        $this->denied($who, 'update_event_draft', ['calendarId' => $a, 'eventId' => $this->draftB->getId(), 'name' => 'X'], 'not found');
        foreach (['get_event_template', 'update_event_template', 'delete_event_template'] as $tool) {
            $this->denied($who, $tool, ['calendarId' => $a, 'templateId' => $this->tplB->getId(), 'name' => 'Y'], 'not found');
        }
        $this->em->clear();
        $this->assertSame('Vorlage B', $this->em->find(EventTemplate::class, $this->tplB->getId())->getName());
        $this->assertSame('Entwurf B', $this->em->find(Event::class, $this->draftB->getId())->getName());
        $ok = $this->ok($who, 'create_event_draft', $base + ['locationId' => $this->loc->getId(), 'targetGroupIds' => [$this->tg->getId()], 'propertyIds' => [$this->propA->getId()]]);
        $this->assertTrue($ok['isDraft']);
        $this->assertSame($this->loc->getId(), $ok['locationId']);
    }

    public function testUpdateDraftRefusesPublishedEventsAndNoticesWork(): void
    {
        $a = $this->calA->getId();
        $who = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarEventsWrite], $a));
        $this->denied($who, 'update_event_draft', ['calendarId' => $a, 'eventId' => $this->pubA->getId(), 'name' => 'X'], 'event_not_draft');
        $n = $this->ok($who, 'create_event_draft', ['calendarId' => $a, 'type' => 'notice', 'name' => 'Ferien', 'date' => '2026-08-01']);
        $this->assertSame('notice', $n['type']);
    }

    public function testConflictDetailsFollowReadScopeOfTheOtherCalendar(): void
    {
        $other = TestHelper::createEvent($this->em, $this->calB, ['name' => 'Geheim', 'isDraft' => false]);
        $other->setLocation($this->loc);
        $this->em->flush();
        $args = ['calendarId' => $this->calA->getId(), 'locationId' => $this->loc->getId(), 'date' => '2026-07-01', 'timeBegin' => '19:00', 'timeEnd' => '21:00'];

        $blind = $this->k($this->userWith([Scope::ClubMcpAccess, Scope::CalendarEventsWrite], $this->calA->getId()));
        $r = $this->ok($blind, 'check_event_conflicts', $args + ['isDraft' => false]);
        $this->assertTrue($r['blocking']);
        $this->assertStringNotContainsString('Geheim', json_encode($r));
        $this->assertStringNotContainsString($other->getId(), json_encode($r));

        $this->assertSame('Geheim', $this->ok('editor', 'check_event_conflicts', $args)['conflicts'][0]['eventName']);
    }

    public function testRemovingTheRoleEndsAccessImmediatelyWithTheSameToken(): void
    {
        $a = $this->calA->getId();
        $user = $this->userWith([Scope::ClubMcpAccess, Scope::CalendarEventsWrite], $a);
        $who = $this->k($user);
        $this->ok($who, 'list_events', ['calendarId' => $a]);
        $this->assertCount(1, $this->ok($who, 'list_clubs'));

        $this->em->getConnection()->executeStatement('DELETE FROM club_user_role WHERE user_id = ?', [$user->getId()]);

        $this->denied($who, 'list_events', ['calendarId' => $a], self::NOT_CAL);
        $this->denied($who, 'list_locations', ['clubId' => $this->club->getId()], self::NOT_CLUB);
        $this->assertSame([], $this->ok($who, 'list_clubs'));
    }

    public function testLeavingTheClubEndsAccess(): void
    {
        $user = $this->userWith([Scope::ClubMcpAccess, Scope::CalendarRead], $this->calA->getId());
        $who = $this->k($user);
        $this->ok($who, 'list_events', ['calendarId' => $this->calA->getId()]);
        $this->em->getConnection()->executeStatement('DELETE FROM club_user WHERE user_id = ?', [$user->getId()]);
        $this->denied($who, 'list_events', ['calendarId' => $this->calA->getId()], self::NOT_CAL);
        $this->assertSame([], $this->ok($who, 'list_clubs'));
    }
}
