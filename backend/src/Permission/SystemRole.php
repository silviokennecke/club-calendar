<?php

declare(strict_types=1);

namespace App\Permission;

enum SystemRole: string
{
    case Admin = 'admin';
    case Editor = 'editor';
    case Viewer = 'viewer';
    case Member = 'member';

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
