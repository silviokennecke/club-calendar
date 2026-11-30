<?php

declare(strict_types=1);

namespace App\Permission;

use App\Enum\ClubRole;

/**
 * Maps the legacy rights (club_user.role, calendar_member rows) onto scopes until the role model is the only
 * source. Will be removed in AP10.
 */
final class LegacyAccessBridge
{
    /** Same set as the editor scopes of the old per-calendar permission (see RoleBackfill). */
    private const array CALENDAR_MEMBER_CALENDAR_SCOPES = [
        Scope::CalendarRead,
        Scope::CalendarDraftsRead,
        Scope::CalendarEventsWrite,
        Scope::CalendarEventsPublish,
        Scope::CalendarTemplatesManage,
        Scope::CalendarPropertiesManage,
        Scope::CalendarFeaturesManage,
    ];

    /** Member is implicit, so it maps to null. */
    public static function systemRole(ClubRole $role): ?SystemRole
    {
        return match ($role) {
            ClubRole::ADMIN => SystemRole::Admin,
            ClubRole::EDITOR => SystemRole::Editor,
            ClubRole::VIEWER => SystemRole::Viewer,
            ClubRole::MEMBER => null,
        };
    }

    /** @return list<Scope> granted on the one calendar of a calendar_member row */
    public static function calendarScopes(): array
    {
        return self::CALENDAR_MEMBER_CALENDAR_SCOPES;
    }

    /** @return list<Scope> club scopes granted once a user holds any calendar_member row in the club */
    public static function clubScopesForCalendarMember(): array
    {
        return [Scope::ClubMcpAccess];
    }
}
