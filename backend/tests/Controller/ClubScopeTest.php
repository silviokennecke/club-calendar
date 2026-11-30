<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubInvitation;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\FeedMember;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Enum\FeedVisibility;
use App\Permission\Scope;
use App\Service\TokenService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Club-wide scopes with custom roles: each scope opens only its own group of routes. */
class ClubScopeTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private Club $club;
    private Calendar $cal;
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
    }

    protected function tearDown(): void
    {
        // keep the kernel alive across tests
    }

    private function req(User $who, string $method, string $uri, array $body = []): array
    {
        return TestHelper::jsonRequest(self::$client, $method, $uri, $body, TestHelper::authHeader($who, self::$tokens));
    }

    private function base(string $suffix = ''): string
    {
        return '/api/clubs/'.$this->club->getId().$suffix;
    }

    /** Plain member plus a custom role holding exactly the given scopes. @param list<Scope> $scopes */
    private function userWith(array $scopes): User
    {
        $user = TestHelper::createUser(self::$em, self::$hasher, 'u'.++$this->n.'@example.com');
        $club = self::$em->find(Club::class, $this->club->getId());
        $cu = TestHelper::addMember(self::$em, $club, $user, ClubRole::MEMBER);
        $role = new Role($club, 'Custom '.$this->n);
        self::$em->persist($role);
        foreach ($scopes as $scope) {
            self::$em->persist(new RoleScope($role, $scope, null));
        }
        self::$em->persist(new ClubUserRole(self::$em->find(ClubUser::class, ['club' => $cu->getClub()->getId(), 'user' => $user->getId()]), $role));
        self::$em->flush();

        return $user;
    }

    /** Asserts that only a user holding `$scope` gets past the check (status not 403). @param callable(User): list<int> $probe */
    private function onlyScopeOpens(Scope $scope, callable $probe, int $expectAllowed = 0): void
    {
        $other = $this->userWith(array_values(array_filter(
            [Scope::ClubSettingsEdit, Scope::ClubCalendarsManage, Scope::ClubLocationsManage, Scope::ClubGroupsManage, Scope::ClubResourcesManage, Scope::ClubFeedsManage, Scope::ClubMembersInvite, Scope::ClubMembersRead],
            static fn (Scope $s) => $s !== $scope && !\in_array($s, $scope->requires(), true),
        )));
        $this->assertSame([], array_values(array_filter($probe($other), static fn (int $s) => 403 !== $s)), $scope->value.': other scopes must not open');
        $allowed = $probe($this->userWith([$scope]));
        $this->assertNotContains(403, $allowed, $scope->value.' opens its routes');
    }

    public function testSettingsEdit(): void
    {
        $this->onlyScopeOpens(Scope::ClubSettingsEdit, fn (User $u) => [$this->req($u, 'PATCH', $this->base(), ['name' => 'Renamed', 'feedSignup' => 'off'])['status']]);
    }

    public function testDeleteClubIsOnlyForTheSystemRoleAdmin(): void
    {
        $everything = $this->userWith(Scope::cases());
        $this->assertSame(403, $this->req($everything, 'DELETE', $this->base())['status']);
        $this->assertSame(200, $this->req($this->admin, 'DELETE', $this->base())['status']);
    }

    public function testCalendarsManage(): void
    {
        $this->onlyScopeOpens(Scope::ClubCalendarsManage, function (User $u): array {
            $id = TestHelper::createCalendar(self::$em, self::$em->find(Club::class, $this->club->getId()), 'X'.++$this->n)->getId();
            $cal = $this->base('/calendars');

            return [
                $this->req($u, 'POST', $cal, ['name' => 'N'.++$this->n, 'timezone' => 'Europe/Berlin'])['status'],
                $this->req($u, 'POST', "$cal/$id/duplicate")['status'],
                $this->req($u, 'POST', "$cal/$id/archive")['status'],
                $this->req($u, 'POST', "$cal/$id/unarchive")['status'],
                $this->req($u, 'DELETE', "$cal/$id")['status'],
            ];
        });
    }

    public function testMembersReadAndPermissionsManage(): void
    {
        $this->assertSame(403, $this->req($this->userWith([Scope::ClubSettingsEdit]), 'GET', $this->base('/members'))['status']);
        $this->assertSame(200, $this->req($this->userWith([Scope::ClubMembersRead]), 'GET', $this->base('/members'))['status']);

        $target = $this->userWith([]);
        $reader = $this->userWith([Scope::ClubMembersRead, Scope::ClubMembersInvite]);
        $this->assertSame(403, $this->req($reader, 'PATCH', $this->base('/members/'.$target->getId()), ['role' => 'viewer'])['status']);
        $this->assertSame(403, $this->req($reader, 'DELETE', $this->base('/members/'.$target->getId()))['status']);
        $manager = $this->userWith([Scope::ClubPermissionsManage]);
        // passes the scope check; the service re-check under the lock (admin role) stays until AP7
        $r = $this->req($manager, 'PATCH', $this->base('/members/'.$target->getId()), ['role' => 'viewer']);
        $this->assertSame('Only club admins can do this', $r['body']['detail']);
        $this->assertSame(200, $this->req($this->admin, 'PATCH', $this->base('/members/'.$target->getId()), ['role' => 'viewer'])['status']);
        // leaving stays open to everybody
        $this->assertSame(200, $this->req($reader, 'DELETE', $this->base('/members/'.$reader->getId()))['status']);
    }

    public function testInviteIsLimitedToMemberWithoutPermissionsManage(): void
    {
        $inviter = $this->userWith([Scope::ClubMembersInvite]);
        $this->assertSame(403, $this->req($this->userWith([Scope::ClubMembersRead]), 'POST', $this->base('/invitations'), ['email' => 'a@example.com'])['status']);

        foreach (['viewer', 'editor', 'admin'] as $role) {
            $this->assertSame(403, $this->req($inviter, 'POST', $this->base('/invitations'), ['email' => "$role@example.com", 'role' => $role])['status'], $role);
        }
        $this->assertSame(204, $this->req($inviter, 'POST', $this->base('/invitations'), ['email' => 'm@example.com', 'role' => 'member'])['status']);
        $this->assertSame(204, $this->req($inviter, 'POST', $this->base('/invitations'), ['email' => 'default@example.com'])['status']);
        $this->assertSame(200, $this->req($inviter, 'GET', $this->base('/invitations'))['status']);

        $roles = [];
        foreach (self::$em->getRepository(ClubInvitation::class)->findAll() as $i) {
            $roles[$i->getEmail()] = $i->getRole()->value;
        }
        $this->assertSame(['m@example.com' => 'member', 'default@example.com' => 'member'], $roles);

        $id = self::$em->getRepository(ClubInvitation::class)->findOneBy(['email' => 'm@example.com'])->getId();
        $this->assertSame(204, $this->req($inviter, 'POST', $this->base("/invitations/$id/resend"))['status']);
        $this->assertSame(200, $this->req($inviter, 'DELETE', $this->base("/invitations/$id"))['status']);

        // with permissions.manage a higher role is fine and the default stays editor (admins are unchanged)
        $this->assertSame(204, $this->req($this->admin, 'POST', $this->base('/invitations'), ['email' => 'adm@example.com'])['status']);
        $this->assertSame(204, $this->req($this->admin, 'POST', $this->base('/invitations'), ['email' => 'adm2@example.com', 'role' => 'admin'])['status']);
        $this->assertSame('editor', self::$em->getRepository(ClubInvitation::class)->findOneBy(['email' => 'adm@example.com'])->getRole()->value);
    }

    public function testLocationsGroupsAndResources(): void
    {
        $club = self::$em->find(Club::class, $this->club->getId());
        $this->onlyScopeOpens(Scope::ClubLocationsManage, function (User $u): array {
            $club = self::$em->find(Club::class, $this->club->getId());
            $id = TestHelper::createLocation(self::$em, $club, 'L'.++$this->n)->getId();

            return [
                $this->req($u, 'POST', $this->base('/locations'), ['name' => 'N'.++$this->n])['status'],
                $this->req($u, 'PATCH', $this->base("/locations/$id"), ['name' => 'R'.++$this->n])['status'],
                $this->req($u, 'DELETE', $this->base("/locations/$id"))['status'],
            ];
        });
        $this->onlyScopeOpens(Scope::ClubGroupsManage, function (User $u): array {
            $club = self::$em->find(Club::class, $this->club->getId());
            $id = TestHelper::createTargetGroup(self::$em, $club, 'G'.++$this->n)->getId();

            return [
                $this->req($u, 'POST', $this->base('/target-groups'), ['name' => 'N'.++$this->n])['status'],
                $this->req($u, 'PATCH', $this->base("/target-groups/$id"), ['name' => 'R'.++$this->n])['status'],
                $this->req($u, 'DELETE', $this->base("/target-groups/$id"))['status'],
            ];
        });
        $this->onlyScopeOpens(Scope::ClubResourcesManage, function (User $u): array {
            $club = self::$em->find(Club::class, $this->club->getId());
            $loc = TestHelper::createLocation(self::$em, $club, 'RL'.++$this->n)->getId();
            $created = $this->req($this->admin, 'POST', $this->base('/resources'), ['name' => 'Hall'.++$this->n, 'locationId' => $loc]);
            $id = $created['body']['id'];
            $loc2 = TestHelper::createLocation(self::$em, $club, 'RL'.++$this->n)->getId();

            return [
                $this->req($u, 'POST', $this->base('/resources'), ['name' => 'N'.++$this->n, 'locationId' => $loc2])['status'],
                $this->req($u, 'PATCH', $this->base("/resources/$id"), ['bufferMinutes' => 5])['status'],
                $this->req($u, 'DELETE', $this->base("/resources/$id"))['status'],
            ];
        });
        $this->assertNotNull($club);
    }

    public function testFeedReadSecretAndManage(): void
    {
        $club = self::$em->find(Club::class, $this->club->getId());
        $feed = TestHelper::createFeed(self::$em, $club, [self::$em->find(Calendar::class, $this->cal->getId())], FeedVisibility::PRIVATE, 'Intern', 'the-secret');
        $uri = $this->base('/feeds/'.$feed->getId());

        $this->assertSame(403, $this->req($this->userWith([Scope::ClubMembersRead]), 'GET', $this->base('/feeds'))['status']);
        $this->assertSame(403, $this->req($this->userWith([Scope::ClubMembersRead]), 'GET', $uri)['status']);

        $reader = $this->userWith([Scope::ClubFeedsRead]);
        $this->assertSame(200, $this->req($reader, 'GET', $this->base('/feeds'))['status']);
        $r = $this->req($reader, 'GET', "$uri?includeSecret=1");
        $this->assertSame(200, $r['status']);
        $this->assertArrayNotHasKey('sharedSecret', $r['body']);
        $this->assertArrayNotHasKey('sharedSecret', $this->req($reader, 'GET', $this->base('/feeds?includeSecret=1'))['body'][0]);

        $secret = $this->userWith([Scope::ClubFeedsSecret]);
        $this->assertSame('the-secret', $this->req($secret, 'GET', "$uri?includeSecret=1")['body']['sharedSecret']);
        $this->assertArrayNotHasKey('sharedSecret', $this->req($secret, 'GET', $uri)['body']);
        foreach ([['PATCH', $uri, ['name' => 'X']], ['DELETE', $uri, []], ['POST', "$uri/regenerate-secret", []], ['POST', $this->base('/feeds'), ['name' => 'N', 'visibility' => 'CLUB', 'calendarIds' => [$this->cal->getId()]]]] as [$m, $u, $b]) {
            $this->assertSame(403, $this->req($secret, $m, $u, $b)['status'], "$m $u");
        }

        $manager = $this->userWith([Scope::ClubFeedsManage]);
        $this->assertSame('the-secret', $this->req($manager, 'GET', "$uri?includeSecret=1")['body']['sharedSecret']);
        $this->assertSame(201, $this->req($manager, 'POST', $this->base('/feeds'), ['name' => 'N', 'visibility' => 'CLUB', 'calendarIds' => [$this->cal->getId()]])['status']);
        $this->assertSame(200, $this->req($manager, 'PATCH', $uri, ['name' => 'X'])['status']);
        $this->assertSame(200, $this->req($manager, 'POST', "$uri/regenerate-secret")['status']);
        $this->assertSame(200, $this->req($manager, 'DELETE', $uri)['status']);
    }

    public function testFeedMembersNeedFeedsManage(): void
    {
        $club = self::$em->find(Club::class, $this->club->getId());
        $feed = TestHelper::createFeed(self::$em, $club, [self::$em->find(Calendar::class, $this->cal->getId())], FeedVisibility::PRIVATE);
        $members = $this->base('/feeds/'.$feed->getId().'/members');
        $target = $this->userWith([]);

        $probe = fn (User $u): array => [
            $this->req($u, 'GET', $members)['status'],
            $this->req($u, 'POST', $members, ['userIds' => [$target->getId()]])['status'],
            $this->req($u, 'POST', "$members/by-email", ['emails' => []])['status'],
            $this->req($u, 'POST', "$members/bulk-delete", ['userIds' => []])['status'],
            $this->req($u, 'DELETE', "$members/{$target->getId()}")['status'],
        ];
        // the default editor loses the management, the admin keeps it
        $editor = TestHelper::createUser(self::$em, self::$hasher, 'editor@example.com');
        TestHelper::addMember(self::$em, self::$em->find(Club::class, $this->club->getId()), $editor, ClubRole::EDITOR);
        $this->assertSame([403, 403, 403, 403, 403], $probe($editor));
        $this->assertSame([403, 403, 403, 403, 403], $probe($this->userWith([Scope::ClubFeedsRead, Scope::ClubFeedsSecret])));
        $this->assertNotContains(403, $probe($this->userWith([Scope::ClubFeedsManage])));
        $this->assertNotContains(403, $probe($this->admin));
        // the editor keeps reading feeds with the secret
        $this->assertSame(200, $this->req($editor, 'GET', $this->base('/feeds/'.$feed->getId().'?includeSecret=1'))['status']);
    }

    public function testPrivateAccessDecidesAboutPrivateFeeds(): void
    {
        $club = self::$em->find(Club::class, $this->club->getId());
        $private = TestHelper::createFeed(self::$em, $club, [self::$em->find(Calendar::class, $this->cal->getId())], FeedVisibility::PRIVATE, 'Intern', 'sec-1');
        $public = TestHelper::createFeed(self::$em, $club, [self::$em->find(Calendar::class, $this->cal->getId())], FeedVisibility::CLUB, 'Club');

        $without = $this->userWith([Scope::ClubFeedsRead, Scope::ClubFeedsManage]);
        $with = $this->userWith([Scope::ClubFeedsPrivateAccess]);

        $ids = fn (User $u): array => array_column($this->req($u, 'GET', $this->base('/my-feeds'))['body']['feeds'], 'id');
        $this->assertSame([$public->getId()], $ids($without));
        $this->assertEqualsCanonicalizing([$public->getId(), $private->getId()], $ids($with));

        // my subscription: selecting the private feed works only with private_access
        $put = fn (User $u): int => $this->req($u, 'PUT', $this->base('/my-subscription'), ['feedIds' => [$private->getId()], 'targetGroupIds' => []])['status'];
        $this->assertSame(422, $put($without));
        $this->assertSame(200, $put($with));

        // claiming a private feed gives a feed_member row only without private_access
        $this->assertSame(200, $this->req($without, 'POST', "/api/feed/{$private->getId()}/claim", ['secret' => 'sec-1'])['status']);
        $this->assertSame(200, $this->req($with, 'POST', "/api/feed/{$private->getId()}/claim", ['secret' => 'sec-1'])['status']);
        $rows = self::$em->getRepository(FeedMember::class)->findBy(['feed' => $private->getId()]);
        $this->assertSame([$without->getId()], array_map(static fn (FeedMember $m) => $m->getUser()->getId(), $rows));
    }
}
