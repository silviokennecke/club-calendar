<?php

declare(strict_types=1);

namespace App\Tests\Unit\Permission;

use App\Permission\Scope;
use App\Permission\ScopeLevel;
use App\Permission\ScopeResolver;
use App\Permission\SystemRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScopeRegistryTest extends TestCase
{
    private ScopeResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new ScopeResolver();
    }

    /** @param iterable<Scope> $scopes @return list<string> */
    private static function values(iterable $scopes): array
    {
        $out = [];
        foreach ($scopes as $s) {
            $out[] = $s->value;
        }
        sort($out);

        return $out;
    }

    public function testNoCycles(): void
    {
        $this->resolver->assertAcyclic();
        $this->addToAssertionCount(1);
    }

    public function testNoAuditScopesAndValuesUnique(): void
    {
        $values = array_map(static fn (Scope $s) => $s->value, Scope::cases());
        self::assertSame($values, array_values(array_unique($values)));
        self::assertCount(25, $values);
        foreach ($values as $v) {
            self::assertStringNotContainsString('audit', $v);
        }
    }

    public function testClosureIsIdempotentMonotonicAndSorted(): void
    {
        foreach (Scope::cases() as $scope) {
            $once = $this->resolver->resolve([$scope]);
            self::assertContains($scope, $once);
            self::assertSame(self::values($once), self::values($this->resolver->resolve($once)));
            $values = array_map(static fn (Scope $s) => $s->value, $once);
            $sorted = $values;
            sort($sorted);
            self::assertSame($sorted, $values, 'deterministic order');
            self::assertSame($values, array_values(array_unique($values)));
        }

        $a = [Scope::CalendarEventsWrite];
        $b = [Scope::CalendarEventsWrite, Scope::ClubFeedsManage];
        self::assertEmpty(array_diff(self::values($this->resolver->resolve($a)), self::values($this->resolver->resolve($b))));
        self::assertSame(
            self::values($this->resolver->resolve($b)),
            self::values($this->resolver->resolve(array_reverse($b))),
        );
    }

    public function testDependenciesPointToExistingScopesAndRespectLevels(): void
    {
        foreach (Scope::cases() as $scope) {
            foreach ($scope->requires() as $dep) {
                self::assertNotNull(Scope::tryFrom($dep->value));
                // Same level or a club scope; no current scope needs the exception beyond that.
                self::assertTrue(
                    $dep->level() === $scope->level() || ScopeLevel::Club === $dep->level(),
                    $scope->value.' requires '.$dep->value,
                );
            }
            foreach ($scope->impliedCalendarScopes() as $implied) {
                self::assertSame(ScopeLevel::Club, $scope->level());
                self::assertSame(ScopeLevel::Calendar, $implied->level());
            }
        }
    }

    public function testLevels(): void
    {
        self::assertSame(ScopeLevel::Club, Scope::ClubMcpAccess->level());
        self::assertSame(ScopeLevel::Calendar, Scope::CalendarEventsPublish->level());
        self::assertSame(ScopeLevel::Resource, Scope::ResourceBookingOverride->level());
    }

    public function testPlanDependencies(): void
    {
        self::assertSame(
            ['club.members.invite', 'club.members.read', 'club.permissions.manage'],
            self::values($this->resolver->resolve([Scope::ClubPermissionsManage])),
        );
        self::assertSame(
            ['club.feeds.manage', 'club.feeds.read', 'club.feeds.secret'],
            self::values($this->resolver->resolve([Scope::ClubFeedsManage])),
        );
        self::assertSame(
            ['calendar.drafts.read', 'calendar.events.publish', 'calendar.events.write', 'calendar.read'],
            self::values($this->resolver->resolve([Scope::CalendarEventsPublish])),
        );
        self::assertSame(
            ['resource.booking.override', 'resource.calendar.read'],
            self::values($this->resolver->resolve([Scope::ResourceBookingOverride])),
        );
        self::assertSame(
            ['club.calendars.manage'],
            self::values($this->resolver->resolve([Scope::ClubCalendarsManage])),
        );
        self::assertSame(
            ['calendar.features.manage', 'calendar.holidays.manage', 'calendar.properties.manage', 'calendar.read', 'calendar.settings.edit'],
            self::values(Scope::ClubCalendarsManage->impliedCalendarScopes()),
        );
        self::assertSame([], Scope::CalendarRead->impliedCalendarScopes());
    }

    #[DataProvider('roles')]
    public function testSystemRoleIsClosed(SystemRole $role): void
    {
        $scopes = $role->scopes();
        self::assertSame(self::values($scopes), self::values($this->resolver->resolve($scopes)));
    }

    /** @return iterable<string, array{SystemRole}> */
    public static function roles(): iterable
    {
        foreach (SystemRole::cases() as $role) {
            yield $role->value => [$role];
        }
    }

    public function testAdminHasAllAndMemberNone(): void
    {
        self::assertSame(self::values(Scope::cases()), self::values(SystemRole::Admin->scopes()));
        self::assertSame([], SystemRole::Member->scopes());
        self::assertTrue(SystemRole::Admin->canDeleteClub());
        foreach ([SystemRole::Editor, SystemRole::Viewer, SystemRole::Member] as $r) {
            self::assertFalse($r->canDeleteClub());
        }
    }

    public function testPlanMappingExamples(): void
    {
        $editor = self::values(SystemRole::Editor->scopes());
        self::assertSame(
            [
                'calendar.drafts.read', 'calendar.events.publish', 'calendar.events.write',
                'calendar.features.manage', 'calendar.holidays.manage', 'calendar.properties.manage',
                'calendar.read', 'calendar.templates.manage',
                'club.feeds.private_access', 'club.feeds.read', 'club.feeds.secret',
                'club.groups.manage', 'club.locations.manage', 'club.mcp.access', 'club.members.read',
                'resource.calendar.details', 'resource.calendar.read',
            ],
            $editor,
        );
        self::assertNotContains('club.feeds.manage', $editor);
        self::assertNotContains('resource.booking.override', $editor);
        self::assertNotContains('calendar.settings.edit', $editor);

        self::assertSame(
            [
                'calendar.read', 'club.feeds.private_access', 'club.mcp.access', 'club.members.read',
                'resource.calendar.details', 'resource.calendar.read',
            ],
            self::values(SystemRole::Viewer->scopes()),
        );

        $admin = SystemRole::Admin->scopes();
        self::assertContains(Scope::ResourceBookingOverride, $admin);
        self::assertContains(Scope::ClubFeedsManage, $admin);
    }
}
