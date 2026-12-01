<?php

declare(strict_types=1);

namespace App\Tests\Permission;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\RoleBackfill;
use App\Permission\Scope;
use App\Permission\SystemRole;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class RoleBackfillTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
        DatabaseResetter::reset($this->em);
    }

    private function user(string $email): User
    {
        return TestHelper::createUser($this->em, static::getContainer()->get(UserPasswordHasherInterface::class), $email);
    }

    private function join(Club $club, User $user, ClubRole $role): ClubUser
    {
        $cu = (new ClubUser())->setClub($club)->setUser($user)->setRole($role);
        $this->em->persist($cu);
        $this->em->flush();

        return $cu;
    }

    private function calendar(Club $club, string $name): Calendar
    {
        $c = (new Calendar())->setClub($club)->setName($name);
        $this->em->persist($c);
        $this->em->flush();

        return $c;
    }

    private const string LEGACY_TABLE = 'CREATE TABLE calendar_member (id VARCHAR(36) NOT NULL, calendar_id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, created_by_id VARCHAR(36) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, updated_by_id VARCHAR(36) DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

    private function snapshot(): array
    {
        return [
            $this->conn->fetchFirstColumn('SELECT CONCAT_WS("|", name, IFNULL(club_id,"-")) FROM role ORDER BY 1'),
            $this->conn->fetchFirstColumn('SELECT CONCAT_WS("|", club_id, user_id, role_id) FROM club_user_role ORDER BY 1'),
            $this->conn->fetchFirstColumn('SELECT CONCAT_WS("|", role_id, scope, IFNULL(entity_id,"-")) FROM role_scope ORDER BY 1'),
        ];
    }

    public function testBackfill(): void
    {
        $club = (new Club())->setName('Club');
        $this->em->persist($club);
        $this->em->flush();

        $admin = $this->user('admin@example.com');
        $editor = $this->user('editor@example.com');
        $viewer = $this->user('viewer@example.com');
        $member = $this->user('member@example.com');
        $cuAdmin = $this->join($club, $admin, ClubRole::ADMIN);
        $this->join($club, $editor, ClubRole::EDITOR);
        $this->join($club, $viewer, ClubRole::VIEWER);
        $this->join($club, $member, ClubRole::MEMBER);

        $cal1 = $this->calendar($club, 'Jugend');
        $cal2 = $this->calendar($club, 'jugend');
        $calLong = $this->calendar($club, str_repeat('x', 80));
        $this->calendar($club, 'Ohne Zeilen');
        $this->conn->executeStatement(self::LEGACY_TABLE);
        foreach ([[$cal1, $member], [$cal2, $member], [$calLong, $member], [$cal1, $viewer]] as $i => [$cal, $user]) {
            $this->conn->insert('calendar_member', ['id' => 'cm-'.$i, 'calendar_id' => $cal->getId(), 'user_id' => $user->getId(), 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }

        $this->conn->executeStatement(
            "INSERT INTO location (id, club_id, name, updated_at) SELECT 'loc-staff', ?, 'A', NOW() UNION ALL SELECT 'loc-members', ?, 'B', NOW()",
            [$club->getId(), $club->getId()],
        );
        // The column is gone since the migration that drops it: bring it back for the legacy data.
        $this->conn->executeStatement("ALTER TABLE resource ADD visibility VARCHAR(20) NOT NULL DEFAULT 'staff'");
        try {
            foreach (['staff', 'members'] as $vis) {
                $this->conn->executeStatement(
                    'INSERT INTO resource (id, club_id, type, name, location_id, visibility, allow_double_booking, buffer_minutes, updated_at) VALUES (?, ?, ?, ?, ?, ?, 0, 0, NOW())',
                    ["res-$vis", $club->getId(), 'location', $vis, "loc-$vis", $vis],
                );
            }

            $backfill = new RoleBackfill($this->conn);
            $backfill->run();
            $before = $this->snapshot();
            $backfill->run();
            $this->assertSame($before, $this->snapshot(), 'idempotent');
        } finally {
            $this->conn->executeStatement('ALTER TABLE resource DROP visibility');
            $this->conn->executeStatement('DROP TABLE calendar_member');
        }
        // without the legacy table the backfill is a no-op
        $backfill->run();
        $this->assertSame($before, $this->snapshot());

        // System roles, fixed ids
        $this->assertSame(4, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM role WHERE club_id IS NULL'));
        $this->assertSame('Admin', $this->conn->fetchOne('SELECT name FROM role WHERE id = ?', [SystemRole::Admin->id()]));

        // Assignments for admin/editor/viewer, none for plain member
        $assigned = $this->conn->fetchAllKeyValue('SELECT user_id, role_id FROM club_user_role WHERE role_id IN (?, ?, ?)', [SystemRole::Admin->id(), SystemRole::Editor->id(), SystemRole::Viewer->id()]);
        $this->assertSame(SystemRole::Admin->id(), $assigned[$admin->getId()]);
        $this->assertSame(SystemRole::Editor->id(), $assigned[$editor->getId()]);
        $this->assertSame(SystemRole::Viewer->id(), $assigned[$viewer->getId()]);
        $this->assertArrayNotHasKey($member->getId(), $assigned);

        // One custom role per calendar with rows; duplicate and long names handled
        $names = $this->conn->fetchFirstColumn('SELECT name FROM role WHERE club_id = ? ORDER BY name', [$club->getId()]);
        $this->assertCount(3, $names);
        $this->assertContains('Bearbeiter: Jugend', $names);
        $this->assertContains('Bearbeiter: jugend (2)', $names);
        foreach ($names as $n) {
            $this->assertLessThanOrEqual(60, mb_strlen($n));
        }

        $roleId = (string) $this->conn->fetchOne('SELECT r.id FROM role r JOIN role_scope s ON s.role_id = r.id WHERE s.entity_id = ? AND s.scope = ?', [$cal1->getId(), Scope::CalendarEventsPublish->value]);
        $scopes = $this->conn->fetchAllAssociative('SELECT scope, entity_id FROM role_scope WHERE role_id = ?', [$roleId]);
        $this->assertCount(8, $scopes);
        $byScope = array_column($scopes, 'entity_id', 'scope');
        $this->assertNull($byScope[Scope::ClubMcpAccess->value]);
        $this->assertSame($cal1->getId(), $byScope[Scope::CalendarRead->value]);
        $this->assertArrayHasKey(Scope::CalendarTemplatesManage->value, $byScope);
        $this->assertArrayNotHasKey(Scope::CalendarHolidaysManage->value, $byScope);

        $users = $this->conn->fetchFirstColumn('SELECT user_id FROM club_user_role WHERE role_id = ?', [$roleId]);
        sort($users);
        $expected = [$member->getId(), $viewer->getId()];
        sort($expected);
        $this->assertSame($expected, $users);

        // Resource visibility
        $memberScopes = $this->conn->fetchAllAssociative('SELECT scope, entity_id FROM role_scope WHERE role_id = ?', [SystemRole::Member->id()]);
        $this->assertSame([['scope' => Scope::ResourceCalendarRead->value, 'entity_id' => 'res-members']], $memberScopes);

        $this->assertNotNull($cuAdmin);
    }

    public function testMappingMatchesMigration(): void
    {
        $sql = (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());
        $mine = array_values(array_filter($sql, fn (string $s) => 1 === preg_match('/\brole\b|role_scope|club_user_role/', $s)));
        $this->assertSame([], $mine);
    }

    public function testUniqueConstraints(): void
    {
        $club = (new Club())->setName('Club');
        $this->em->persist($club);
        $u = $this->user('u@example.com');
        $this->em->flush();
        $cu = $this->join($club, $u, ClubRole::MEMBER);

        $role = new Role($club, '  Custom  ');
        $this->assertSame('Custom', $role->getName());
        $this->em->persist($role);
        $this->em->persist(new RoleScope($role, Scope::CalendarRead, 'cal-1'));
        $this->em->persist(new ClubUserRole($cu, $role));
        $this->em->flush();
        $this->assertSame(36, strlen($role->getId()));

        $dupes = [
            ['INSERT INTO role (id, club_id, name, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())', ['dup-role', $club->getId(), 'Custom']],
            ['INSERT INTO role_scope (id, role_id, scope, entity_id) VALUES (?, ?, ?, ?)', ['dup-scope', $role->getId(), Scope::CalendarRead->value, 'cal-1']],
            ['INSERT INTO club_user_role (id, club_id, user_id, role_id) VALUES (?, ?, ?, ?)', ['dup-cur', $club->getId(), $u->getId(), $role->getId()]],
        ];
        foreach ($dupes as [$sql, $params]) {
            try {
                $this->conn->executeStatement($sql, $params);
                $this->fail('Expected unique violation');
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }

        // Cascade: deleting the club removes custom roles, scopes and assignments
        $this->em->remove($club);
        $this->em->flush();
        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM role_scope'));
        $this->assertSame(4, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM role'));
    }
}
