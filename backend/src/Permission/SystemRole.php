<?php

declare(strict_types=1);

namespace App\Permission;

use App\Enum\ClubRole;

enum SystemRole: string
{
    case Admin = 'admin';
    case Editor = 'editor';
    case Viewer = 'viewer';
    case Member = 'member';

    /** Fixed id of the system role row (created by the migration and the test resetter). */
    public function id(): string
    {
        return match ($this) {
            self::Admin => '00000000-0000-7000-8000-000000000001',
            self::Editor => '00000000-0000-7000-8000-000000000002',
            self::Viewer => '00000000-0000-7000-8000-000000000003',
            self::Member => '00000000-0000-7000-8000-000000000004',
        };
    }

    public function clubRole(): ClubRole
    {
        return match ($this) {
            self::Admin => ClubRole::ADMIN,
            self::Editor => ClubRole::EDITOR,
            self::Viewer => ClubRole::VIEWER,
            self::Member => ClubRole::MEMBER,
        };
    }

    /** Only the system role Admin may delete the club (not a grantable scope). */
    public function canDeleteClub(): bool
    {
        return self::Admin === $this;
    }

    /**
     * Fully resolved scope set.
     *
     * @return list<Scope>
     */
    public function scopes(): array
    {
        return new ScopeResolver()->resolve($this->explicitScopes());
    }

    /** @return list<Scope> */
    private function explicitScopes(): array
    {
        return match ($this) {
            self::Admin => Scope::cases(),
            self::Editor => [
                Scope::ClubMembersRead,
                Scope::ClubLocationsManage,
                Scope::ClubGroupsManage,
                Scope::ClubFeedsRead,
                Scope::ClubFeedsSecret,
                Scope::ClubFeedsPrivateAccess,
                Scope::ClubMcpAccess,
                Scope::CalendarEventsPublish,
                Scope::CalendarTemplatesManage,
                Scope::CalendarPropertiesManage,
                Scope::CalendarFeaturesManage,
                Scope::CalendarHolidaysManage,
                Scope::ResourceCalendarDetails,
            ],
            self::Viewer => [
                Scope::ClubMembersRead,
                Scope::ClubFeedsPrivateAccess,
                Scope::ClubMcpAccess,
                Scope::CalendarRead,
                Scope::ResourceCalendarDetails,
            ],
            self::Member => [],
        };
    }
}
