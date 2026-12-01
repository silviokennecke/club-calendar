<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Club;
use App\Entity\Resource;
use App\Entity\ResourceFavorite;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\Scope;
use App\Permission\SystemRole;
use App\Service\Quota;
use App\Service\TokenService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class ResourceFavoriteTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    private User $admin;
    private User $member;
    private Club $club;
    private string $base;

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
        $this->member = TestHelper::createUser(self::$em, self::$hasher, 'member@example.com');
        TestHelper::addMember(self::$em, $this->club, $this->member, ClubRole::MEMBER);
        $this->base = '/api/clubs/'.$this->club->getId().'/resources';
    }

    protected function tearDown(): void
    {
    }

    private function req(User $who, string $method, string $uri, array $body = []): array
    {
        return TestHelper::jsonRequest(self::$client, $method, $uri, $body, TestHelper::authHeader($who, self::$tokens));
    }

    /** `$forMembers`: the system role Member may read the resource calendar (the old visibility `members`). */
    private function resource(string $name, string $visibility): string
    {
        $club = self::$em->getRepository(Club::class)->find($this->club->getId());
        $location = TestHelper::createLocation(self::$em, $club, $name);
        $r = $this->req($this->admin, 'POST', $this->base, ['name' => $name, 'locationId' => $location->getId()]);
        $this->assertSame(201, $r['status']);
        $this->memberVisible($r['body']['id'], 'members' === $visibility);

        return $r['body']['id'];
    }

    private function memberVisible(string $id, bool $visible): void
    {
        $role = self::$em->find(Role::class, SystemRole::Member->id());
        $existing = self::$em->getRepository(RoleScope::class)->findBy(['role' => $role, 'scope' => Scope::ResourceCalendarRead, 'entityId' => $id]);
        if ($visible && [] === $existing) {
            self::$em->persist(new RoleScope($role, Scope::ResourceCalendarRead, $id));
        }
        if (!$visible) {
            array_map(self::$em->remove(...), $existing);
        }
        self::$em->flush();
    }

    private function favoriteCount(): int
    {
        return (int) self::$em->getConnection()->fetchOne('SELECT COUNT(*) FROM resource_favorite');
    }

    public function testPutAndDeleteAreIdempotentAndListShowsFlagPerUser(): void
    {
        $id = $this->resource('Hall', 'members');
        $this->assertSame(204, $this->req($this->admin, 'PUT', "$this->base/$id/favorite")['status']);
        $this->assertSame(204, $this->req($this->admin, 'PUT', "$this->base/$id/favorite")['status']);
        $this->assertSame(1, $this->favoriteCount());

        $this->assertTrue($this->req($this->admin, 'GET', $this->base)['body'][0]['favorite']);
        $this->assertFalse($this->req($this->member, 'GET', $this->base)['body'][0]['favorite']);

        $this->assertSame(204, $this->req($this->member, 'PUT', "$this->base/$id/favorite")['status']);
        $this->assertTrue($this->req($this->member, 'GET', $this->base)['body'][0]['favorite']);

        $this->assertSame(204, $this->req($this->admin, 'DELETE', "$this->base/$id/favorite")['status']);
        $this->assertSame(204, $this->req($this->admin, 'DELETE', "$this->base/$id/favorite")['status']);
        $this->assertFalse($this->req($this->admin, 'GET', $this->base)['body'][0]['favorite']);
        $this->assertTrue($this->req($this->member, 'GET', $this->base)['body'][0]['favorite']);
    }

    public function testPlainMemberCannotFavouriteStaffResource(): void
    {
        $id = $this->resource('Office', 'staff');
        foreach (['PUT', 'DELETE'] as $method) {
            $r = $this->req($this->member, $method, "$this->base/$id/favorite");
            $this->assertSame(404, $r['status']);
            $this->assertSame('resource_not_found', $r['body']['code']);
        }
        $r = $this->req($this->member, 'PUT', "$this->base/00000000-0000-7000-8000-000000000000/favorite");
        $this->assertSame('resource_not_found', $r['body']['code']);
        $this->assertSame(0, $this->favoriteCount());
    }

    public function testOutsiderIsForbidden(): void
    {
        $id = $this->resource('Hall', 'members');
        $outsider = TestHelper::createUser(self::$em, self::$hasher, 'out@example.com');
        $this->assertSame(403, $this->req($outsider, 'PUT', "$this->base/$id/favorite")['status']);
        $this->assertSame(403, $this->req($outsider, 'DELETE', "$this->base/$id/favorite")['status']);
    }

    public function testFavouriteIsIgnoredWhileTheResourceIsNotVisible(): void
    {
        $id = $this->resource('Hall', 'members');
        $this->req($this->member, 'PUT', "$this->base/$id/favorite");
        $this->assertCount(1, $this->req($this->member, 'GET', $this->base)['body']);

        $this->memberVisible($id, false);
        $this->assertSame([], $this->req($this->member, 'GET', $this->base)['body']);

        $this->memberVisible($id, true);
        $this->assertTrue($this->req($this->member, 'GET', $this->base)['body'][0]['favorite']);
    }

    public function testLeavingTheClubDeletesFavourites(): void
    {
        $id = $this->resource('Hall', 'members');
        $this->req($this->member, 'PUT', "$this->base/$id/favorite");
        $this->req($this->admin, 'PUT', "$this->base/$id/favorite");
        $r = $this->req($this->member, 'DELETE', '/api/clubs/'.$this->club->getId().'/members/'.$this->member->getId());
        $this->assertSame(200, $r['status']);
        $this->assertSame(1, $this->favoriteCount());
    }

    public function testResourceAndUserDeletionCascade(): void
    {
        $id = $this->resource('Hall', 'members');
        $this->req($this->member, 'PUT', "$this->base/$id/favorite");
        $this->assertSame(200, $this->req($this->admin, 'DELETE', "$this->base/$id")['status']);
        $this->assertSame(0, $this->favoriteCount());
    }

    public function testExportListsOnlyVisibleFavourites(): void
    {
        $id = $this->resource('Hall', 'members');
        $this->req($this->member, 'PUT', "$this->base/$id/favorite");
        $user = self::$em->getRepository(User::class)->find($this->member->getId());
        $export = static::getContainer()->get(\App\Export\UserDataExportService::class);
        $read = function () use ($export, $user) {
            static::getContainer()->get(\App\Permission\ScopeChecker::class)->reset();

            return json_decode(implode('', iterator_to_array($export->chunks($user), false)), true)['favoriteResources'];
        };

        $rows = $read();
        $this->assertCount(1, $rows);
        $this->assertSame($id, $rows[0]['resourceId']);
        $this->assertSame('Hall', $rows[0]['resourceName']);

        $this->memberVisible($id, false);
        $this->assertSame([], $read());
    }

    public function testQuotaPerUserAndClub(): void
    {
        $id = $this->resource('Hall', 'members');
        $limit = Quota::LIMITS[Quota::RESOURCE_FAVORITES_PER_USER_AND_CLUB];
        $club = self::$em->getRepository(Club::class)->find($this->club->getId());
        $user = self::$em->getRepository(User::class)->find($this->member->getId());
        $first = null;
        for ($i = 0; $i < $limit; ++$i) {
            $resource = (new Resource())->setClub($club)->setName("R$i")
                ->setLocation(TestHelper::createLocation(self::$em, $club, "L$i"));
            self::$em->persist($resource);
            self::$em->persist(new ResourceFavorite($user, $resource));
            $first ??= $resource;
        }
        self::$em->flush();
        $firstId = $first->getId();
        self::$em->clear();
        $this->memberVisible($firstId, true);

        $r = $this->req($this->member, 'PUT', "$this->base/$id/favorite");
        $this->assertSame(422, $r['status']);
        $this->assertSame('quota_exceeded', $r['body']['code']);
        $this->assertSame($limit, $r['body']['limit']);
        $this->assertSame(204, $this->req($this->member, 'PUT', "$this->base/$firstId/favorite")['status']);
        $this->assertSame(204, $this->req($this->admin, 'PUT', "$this->base/$id/favorite")['status']);
    }
}
