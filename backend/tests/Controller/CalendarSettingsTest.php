<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\TokenService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class CalendarSettingsTest extends WebTestCase
{
    private static KernelBrowser $client;
    private static EntityManagerInterface $em;
    private static UserPasswordHasherInterface $hasher;
    private static TokenService $tokens;

    public static function setUpBeforeClass(): void
    {
        self::$client = static::createClient();
        $container = static::getContainer();
        self::$em = $container->get(EntityManagerInterface::class);
        self::$hasher = $container->get(UserPasswordHasherInterface::class);
        self::$tokens = $container->get(TokenService::class);
    }

    protected function setUp(): void
    {
        self::$em = static::getContainer()->get(EntityManagerInterface::class);
        DatabaseResetter::reset(self::$em);
    }

    /** @return array{0: string, 1: string, 2: \App\Entity\Club} */
    private function fixture(): array
    {
        ['user' => $user, 'club' => $club, 'calendar' => $cal] = TestHelper::createCalendarWithClub(self::$em, self::$hasher);

        return ["/api/clubs/{$club->getId()}/calendars/{$cal->getId()}", TestHelper::authHeader($user, self::$tokens), $club];
    }

    private function patch(string $base, string $auth, array $body): array
    {
        return TestHelper::jsonRequest(self::$client, 'PATCH', $base, $body, $auth);
    }

    public function testDefaultsSetAndClear(): void
    {
        [$base, $auth, $club] = $this->fixture();
        $loc = TestHelper::createLocation(self::$em, $club);

        $get = TestHelper::jsonRequest(self::$client, 'GET', $base, [], $auth)['body'];
        $this->assertFalse($get['simplified']);
        $this->assertNull($get['defaultLocationId']);

        $res = $this->patch($base, $auth, ['simplified' => true, 'defaultLocationId' => $loc->getId()]);
        $this->assertSame(200, $res['status']);
        $this->assertTrue($res['body']['simplified']);
        $this->assertSame($loc->getId(), $res['body']['defaultLocationId']);

        $res = $this->patch($base, $auth, ['defaultLocationId' => '']);
        $this->assertNull($res['body']['defaultLocationId']);
        $this->assertTrue($res['body']['simplified']);

        $this->patch($base, $auth, ['defaultLocationId' => $loc->getId()]);
        $res = $this->patch($base, $auth, ['defaultLocationId' => null, 'simplified' => false]);
        $this->assertNull($res['body']['defaultLocationId']);
        $this->assertFalse($res['body']['simplified']);
    }

    public function testForeignClubLocationRejected(): void
    {
        [$base, $auth] = $this->fixture();
        $otherUser = TestHelper::createUser(self::$em, self::$hasher, 'other@example.com');
        $other = TestHelper::createClub(self::$em, $otherUser, 'Other Club');
        $foreign = TestHelper::createLocation(self::$em, $other);

        $res = $this->patch($base, $auth, ['defaultLocationId' => $foreign->getId()]);
        $this->assertSame(422, $res['status']);
        $this->assertSame('unknown_reference', $res['body']['code']);
    }

    public function testSimplifiedMustBeBoolean(): void
    {
        [$base, $auth] = $this->fixture();

        $this->assertSame(400, $this->patch($base, $auth, ['simplified' => 'yes'])['status']);
    }

    public function testDuplicateCopiesSettings(): void
    {
        [$base, $auth, $club] = $this->fixture();
        $loc = TestHelper::createLocation(self::$em, $club);
        $this->patch($base, $auth, ['simplified' => true, 'defaultLocationId' => $loc->getId()]);

        $res = TestHelper::jsonRequest(self::$client, 'POST', "$base/duplicate", [], $auth);
        $this->assertSame(201, $res['status']);
        $this->assertTrue($res['body']['simplified']);
        $this->assertSame($loc->getId(), $res['body']['defaultLocationId']);
    }

    public function testDeletingLocationClearsDefault(): void
    {
        [$base, $auth, $club] = $this->fixture();
        $loc = TestHelper::createLocation(self::$em, $club);
        $this->patch($base, $auth, ['defaultLocationId' => $loc->getId()]);

        $res = TestHelper::jsonRequest(self::$client, 'DELETE', "/api/clubs/{$club->getId()}/locations/{$loc->getId()}", [], $auth);
        $this->assertSame(200, $res['status']);
        self::$em->clear();
        $this->assertNull(TestHelper::jsonRequest(self::$client, 'GET', $base, [], $auth)['body']['defaultLocationId']);
    }

    public function testArchivedCalendarStillRejected(): void
    {
        [$base, $auth] = $this->fixture();
        TestHelper::jsonRequest(self::$client, 'POST', "$base/archive", [], $auth);

        $this->assertSame(403, $this->patch($base, $auth, ['simplified' => true])['status']);
    }
}
