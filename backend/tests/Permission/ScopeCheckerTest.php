<?php

declare(strict_types=1);

namespace App\Tests\Permission;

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
use App\Permission\ScopeChecker;
use App\Permission\ScopeResolver;
use App\Permission\SystemRole;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\QueryCounter;
use App\Tests\Helper\TestHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class ScopeCheckerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private ScopeChecker $checker;
    private Club $club;
    private Calendar $cal1;
    private Calendar $cal2;
    private Resource $resource;
    private int $n = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
        DatabaseResetter::reset($this->em);
        $this->checker = new ScopeChecker($this->conn, new ScopeResolver());

        $this->club = (new Club())->setName('Club');
        $this->em->persist($this->club);
        $this->em->flush();
        $this->cal1 = TestHelper::createCalendar($this->em, $this->club, 'One');
        $this->cal2 = TestHelper::createCalendar($this->em, $this->club, 'Two');
        $loc = TestHelper::createLocation($this->em, $this->club);
        $this->resource = (new Resource())->setClub($this->club)->setName('Hall')->setLocation($loc);
        $this->em->persist($this->resource);
        $this->em->flush();
    }

    private function member(ClubRole $role = ClubRole::MEMBER, ?Club $club = null): User
    {
        $user = TestHelper::createUser($this->em, static::getContainer()->get(UserPasswordHasherInterface::class), 'u'.++$this->n.'@example.com');
        TestHelper::addMember($this->em, $club ?? $this->club, $user, $role);

        return $user;
    }

    private function assign(User $user, Role $role, ?Club $club = null): void
    {
        $cu = $this->em->getRepository(ClubUser::class)->findOneBy(['club' => $club ?? $this->club, 'user' => $user]);
        $this->em->persist(new ClubUserRole($cu, $role));
        $this->em->flush();
        $this->checker->reset();
    }

    /** @param list<array{Scope, ?string}> $entries */
    private function customRole(array $entries, ?Club $club = null): Role
    {
        $role = new Role($club ?? $this->club, 'Custom '.++$this->n);
        $this->em->persist($role);
        foreach ($entries as [$scope, $entityId]) {
            $this->em->persist(new RoleScope($role, $scope, $entityId));
        }
        $this->em->flush();

        return $role;
    }

    private function systemRole(SystemRole $r): Role
    {
        return $this->em->find(Role::class, $r->id());
    }

    /** @return array<string, array{SystemRole, ClubRole}> */
    public static function roles(): array
    {
        return [
            'admin' => [SystemRole::Admin, ClubRole::ADMIN],
            'editor' => [SystemRole::Editor, ClubRole::EDITOR],
            'viewer' => [SystemRole::Viewer, ClubRole::VIEWER],
            'member' => [SystemRole::Member, ClubRole::MEMBER],
        ];
    }

    #[DataProvider('roles')]
    public function testLegacyRoleMatchesSystemRoleScopes(SystemRole $system, ClubRole $legacy): void
    {
        $user = $this->member($legacy);
        $this->assertSame($legacy->value, $system->value);
        $expected = $system->scopes();
        $eff = $this->checker->effective($user, $this->club);
        $this->assertTrue($eff->isMember());
        foreach (Scope::cases() as $scope) {
            $want = \in_array($scope, $expected, true);
            $this->assertSame($want, match ($scope->level()->value) {
                'club' => $eff->hasClub($scope),
                'calendar' => $eff->hasCalendar($this->cal1->getId(), $scope) && $eff->hasCalendar($this->cal2->getId(), $scope),
                'resource' => $eff->hasResource($this->resource->getId(), $scope),
            }, $system->value.' '.$scope->value);
        }
    }

    #[DataProvider('roles')]
    public function testAssignedSystemRoleMatchesToo(SystemRole $system, ClubRole $legacy): void
    {
        $user = $this->member();
        if (SystemRole::Member !== $system) {
            $this->assign($user, $this->systemRole($system));
        }
        $this->assertTrue($this->checker->effective($user, $this->club)->isMember());
        foreach ($system->scopes() as $scope) {
            $this->assertTrue($this->has($user, $scope), $scope->value);
        }
    }

    private function has(User $user, Scope $scope, ?string $entityId = null): bool
    {
        $eff = $this->checker->effective($user, $this->club);

        return match ($scope->level()->value) {
            'club' => $eff->hasClub($scope),
            'calendar' => $eff->hasCalendar($entityId ?? $this->cal1->getId(), $scope),
            'resource' => $eff->hasResource($entityId ?? $this->resource->getId(), $scope),
        };
    }

    public function testNonMemberHasNothing(): void
    {
        $other = (new Club())->setName('Other');
        $this->em->persist($other);
        $this->em->flush();
        $user = $this->member(ClubRole::ADMIN, $other);
        $eff = $this->checker->effective($user, $this->club);
        $this->assertFalse($eff->isMember());
        $this->assertFalse($eff->hasClub(Scope::ClubMembersRead));
        $this->assertFalse($eff->hasCalendar($this->cal1->getId(), Scope::CalendarRead));
        $this->assertFalse($eff->hasAnyCalendar(Scope::CalendarRead));
        $this->assertFalse($this->checker->hasCalendarScope($user, $this->cal1, Scope::CalendarRead));
    }

    public function testMultipleRolesAreUnited(): void
    {
        $user = $this->member(ClubRole::VIEWER);
        $this->assign($user, $this->customRole([[Scope::ClubLocationsManage, null], [Scope::CalendarEventsWrite, null]]));
        $this->assign($user, $this->customRole([[Scope::ClubGroupsManage, null]]));
        foreach ([Scope::ClubLocationsManage, Scope::ClubGroupsManage, Scope::ClubMembersRead, Scope::CalendarRead, Scope::CalendarEventsWrite, Scope::CalendarDraftsRead] as $s) {
            $this->assertTrue($this->has($user, $s), $s->value);
        }
        $this->assertFalse($this->has($user, Scope::CalendarEventsPublish));
        $this->assertTrue($this->checker->hasClubScope($user, $this->club, Scope::ClubGroupsManage));
        $this->assertTrue($this->checker->hasCalendarScope($user, $this->cal2, Scope::CalendarEventsWrite));
    }

    public function testCustomRoleGlobalVersusEntity(): void
    {
        $global = $this->member();
        $this->assign($global, $this->customRole([[Scope::CalendarEventsWrite, null]]));
        $this->assertTrue($this->has($global, Scope::CalendarEventsWrite, $this->cal1->getId()));
        $this->assertTrue($this->has($global, Scope::CalendarEventsWrite, $this->cal2->getId()));

        $single = $this->member();
        $this->assign($single, $this->customRole([[Scope::CalendarEventsWrite, $this->cal1->getId()]]));
        $this->assertTrue($this->has($single, Scope::CalendarEventsWrite, $this->cal1->getId()));
        $this->assertFalse($this->has($single, Scope::CalendarEventsWrite, $this->cal2->getId()));
        $this->assertTrue($this->checker->effective($single, $this->club)->hasAnyCalendar(Scope::CalendarEventsWrite));
        $this->assertFalse($this->checker->effective($single, $this->club)->hasAnyCalendar(Scope::CalendarSettingsEdit));
        $this->assertTrue($this->checker->effective($global, $this->club)->hasAnyCalendar(Scope::CalendarEventsWrite));
    }

    public function testDependenciesResolvedPerEntity(): void
    {
        $user = $this->member();
        $this->assign($user, $this->customRole([[Scope::CalendarEventsPublish, $this->cal1->getId()]]));
        foreach ([Scope::CalendarEventsPublish, Scope::CalendarEventsWrite, Scope::CalendarDraftsRead, Scope::CalendarRead] as $s) {
            $this->assertTrue($this->has($user, $s, $this->cal1->getId()), $s->value);
            $this->assertFalse($this->has($user, $s, $this->cal2->getId()), $s->value);
        }
    }

    public function testCalendarsManageImpliesCalendarScopesEverywhere(): void
    {
        $user = $this->member();
        $this->assign($user, $this->customRole([[Scope::ClubCalendarsManage, null]]));
        foreach ($this->cal([$this->cal1, $this->cal2]) as $id) {
            foreach (Scope::ClubCalendarsManage->impliedCalendarScopes() as $s) {
                $this->assertTrue($this->has($user, $s, $id), $s->value);
            }
            $this->assertFalse($this->has($user, Scope::CalendarEventsWrite, $id));
        }
    }

    /** @param list<Calendar> $cals @return list<string> */
    private function cal(array $cals): array
    {
        return array_map(static fn (Calendar $c) => $c->getId(), $cals);
    }

    public function testMemberResourceReadOnlyWhereGranted(): void
    {
        $loc = TestHelper::createLocation($this->em, $this->club, 'L2');
        $other = (new Resource())->setClub($this->club)->setName('Other')->setLocation($loc);
        $this->em->persist($other);
        $this->em->flush();

        $user = $this->member();
        $this->assertFalse($this->has($user, Scope::ResourceCalendarRead, $this->resource->getId()));
        $this->assign($user, $this->customRole([[Scope::ResourceCalendarDetails, $this->resource->getId()]]));
        $this->assertTrue($this->has($user, Scope::ResourceCalendarRead, $this->resource->getId()));
        $this->assertTrue($this->has($user, Scope::ResourceCalendarDetails, $this->resource->getId()));
        $this->assertFalse($this->has($user, Scope::ResourceCalendarRead, $other->getId()));
        $this->assertTrue($this->checker->hasResourceScope($user, $this->resource, Scope::ResourceCalendarRead));
        $this->assertFalse($this->checker->hasResourceScope($user, $other, Scope::ResourceCalendarRead));
    }

    public function testEntityEntryOnSystemRoleMember(): void
    {
        $this->conn->executeStatement(
            'INSERT INTO role_scope (id, role_id, scope, entity_id) VALUES (UUID(), ?, ?, ?)',
            [SystemRole::Member->id(), Scope::ResourceCalendarRead->value, $this->resource->getId()],
        );
        $user = $this->member();
        $this->assertTrue($this->has($user, Scope::ResourceCalendarRead, $this->resource->getId()));
        $this->assertFalse($this->has($user, Scope::ResourceCalendarRead, 'unknown'));
    }

    public function testInvalidEntriesIgnored(): void
    {
        $otherClub = (new Club())->setName('Other');
        $this->em->persist($otherClub);
        $this->em->flush();
        $foreignCal = TestHelper::createCalendar($this->em, $otherClub, 'Foreign');

        $user = $this->member();
        $role = $this->customRole([
            [Scope::ClubGroupsManage, $this->cal1->getId()],
            [Scope::CalendarEventsWrite, $foreignCal->getId()],
        ]);
        $this->conn->executeStatement(
            'INSERT INTO role_scope (id, role_id, scope, entity_id) VALUES (UUID(), ?, ?, NULL)',
            [$role->getId(), 'calendar.bogus'],
        );
        $this->assign($user, $role);
        // role of another club assigned to this user is ignored
        $foreignRole = $this->customRole([[Scope::ClubLocationsManage, null]], $otherClub);
        $this->conn->executeStatement(
            'INSERT INTO club_user_role (id, club_id, user_id, role_id) VALUES (UUID(), ?, ?, ?)',
            [$this->club->getId(), $user->getId(), $foreignRole->getId()],
        );
        $this->checker->reset();

        $this->assertFalse($this->has($user, Scope::ClubGroupsManage));
        $this->assertFalse($this->has($user, Scope::ClubLocationsManage));
        $this->assertFalse($this->has($user, Scope::CalendarEventsWrite, $foreignCal->getId()));
        $this->assertFalse($this->checker->effective($user, $this->club)->hasAnyCalendar(Scope::CalendarEventsWrite));
    }

    public function testCalendarRoleGrantsOnlyItsCalendar(): void
    {
        $user = $this->member();
        TestHelper::grantCalendarRole($this->em, $user, $this->cal1);
        $this->checker->reset();

        foreach ([Scope::CalendarRead, Scope::CalendarDraftsRead, Scope::CalendarEventsWrite, Scope::CalendarEventsPublish, Scope::CalendarTemplatesManage, Scope::CalendarPropertiesManage, Scope::CalendarFeaturesManage] as $s) {
            $this->assertTrue($this->has($user, $s, $this->cal1->getId()), $s->value);
            $this->assertFalse($this->has($user, $s, $this->cal2->getId()), $s->value);
        }
        $this->assertFalse($this->has($user, Scope::CalendarHolidaysManage, $this->cal1->getId()));
        $this->assertFalse($this->has($user, Scope::CalendarSettingsEdit, $this->cal1->getId()));
        $this->assertTrue($this->has($user, Scope::ClubMcpAccess));
        $this->assertFalse($this->has($user, Scope::ClubMembersRead));
        $this->assertFalse($this->has($user, Scope::ClubLocationsManage));

        $eff = $this->checker->effective($user, $this->club);
        $this->assertSame([$this->cal1->getId()], $eff->calendarIdsWith(Scope::CalendarRead));
        $this->assertSame([], $eff->calendarIdsWith(Scope::CalendarHolidaysManage));
        $this->assertNull($this->checker->effective($this->member(ClubRole::EDITOR), $this->club)->calendarIdsWith(Scope::CalendarRead));
    }

    public function testMemberWithoutRowsHasNoCalendarOrMcpAccess(): void
    {
        $user = $this->member();
        $this->assertFalse($this->has($user, Scope::CalendarRead));
        $this->assertFalse($this->has($user, Scope::ClubMcpAccess));
        $this->assertFalse($this->checker->effective($user, $this->club)->hasAnyCalendar(Scope::CalendarRead));
    }

    public function testCacheResetAndInvalidate(): void
    {
        $user = $this->member();
        $this->assertFalse($this->has($user, Scope::ClubLocationsManage));
        $this->conn->executeStatement('INSERT INTO club_user_role (id, club_id, user_id, role_id) VALUES (UUID(), ?, ?, ?)', [$this->club->getId(), $user->getId(), SystemRole::Editor->id()]);
        $this->assertFalse($this->has($user, Scope::ClubLocationsManage), 'cached');
        $this->checker->invalidate($user->getId(), $this->club->getId());
        $this->assertTrue($this->has($user, Scope::ClubLocationsManage));

        $this->conn->executeStatement('DELETE FROM club_user_role WHERE user_id = ?', [$user->getId()]);
        $this->checker->reset();
        $this->assertFalse($this->has($user, Scope::ClubLocationsManage));
    }

    public function testQueryCountIsBounded(): void
    {
        $user = $this->member(ClubRole::EDITOR);
        $this->assign($user, $this->customRole([[Scope::CalendarRead, $this->cal1->getId()], [Scope::CalendarSettingsEdit, $this->cal2->getId()]]));

        QueryCounter::$count = 0;
        $eff = $this->checker->effective($user, $this->club);
        $this->assertSame(2, QueryCounter::$count);

        $eff->hasClub(Scope::ClubGroupsManage);
        $eff->hasClub(Scope::ClubFeedsRead);
        $this->assertSame(2, QueryCounter::$count, 'club scopes need no further query');
        $eff->hasCalendar($this->cal1->getId(), Scope::CalendarRead);
        $eff->hasCalendar($this->cal2->getId(), Scope::CalendarRead);
        $eff->hasAnyCalendar(Scope::CalendarRead);
        $this->assertSame(3, QueryCounter::$count, 'calendar ids load once');
        $this->checker->effective($user, $this->club);
        $this->assertSame(3, QueryCounter::$count, 'cached');
    }
}
