<?php

declare(strict_types=1);

namespace App\Permission;

enum Scope: string
{
    case ClubSettingsEdit = 'club.settings.edit';
    case ClubCalendarsManage = 'club.calendars.manage';
    case ClubPermissionsManage = 'club.permissions.manage';
    case ClubMembersRead = 'club.members.read';
    case ClubMembersInvite = 'club.members.invite';
    case ClubLocationsManage = 'club.locations.manage';
    case ClubGroupsManage = 'club.groups.manage';
    case ClubResourcesManage = 'club.resources.manage';
    case ClubFeedsRead = 'club.feeds.read';
    case ClubFeedsSecret = 'club.feeds.secret';
    case ClubFeedsManage = 'club.feeds.manage';
    case ClubFeedsPrivateAccess = 'club.feeds.private_access';
    case ClubMcpAccess = 'club.mcp.access';

    case CalendarRead = 'calendar.read';
    case CalendarDraftsRead = 'calendar.drafts.read';
    case CalendarEventsWrite = 'calendar.events.write';
    case CalendarEventsPublish = 'calendar.events.publish';
    case CalendarTemplatesManage = 'calendar.templates.manage';
    case CalendarPropertiesManage = 'calendar.properties.manage';
    case CalendarFeaturesManage = 'calendar.features.manage';
    case CalendarHolidaysManage = 'calendar.holidays.manage';
    case CalendarSettingsEdit = 'calendar.settings.edit';

    case ResourceCalendarRead = 'resource.calendar.read';
    case ResourceCalendarDetails = 'resource.calendar.details';
    case ResourceBookingOverride = 'resource.booking.override';

    public function level(): ScopeLevel
    {
        return match (explode('.', $this->value, 2)[0]) {
            'club' => ScopeLevel::Club,
            'calendar' => ScopeLevel::Calendar,
            'resource' => ScopeLevel::Resource,
        };
    }

    /**
     * Direct dependencies only; ScopeResolver builds the transitive closure.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::ClubPermissionsManage => [self::ClubMembersRead, self::ClubMembersInvite],
            self::ClubMembersInvite => [self::ClubMembersRead],
            self::ClubFeedsSecret => [self::ClubFeedsRead],
            self::ClubFeedsManage => [self::ClubFeedsRead, self::ClubFeedsSecret],
            self::CalendarDraftsRead,
            self::CalendarTemplatesManage,
            self::CalendarPropertiesManage,
            self::CalendarFeaturesManage,
            self::CalendarHolidaysManage,
            self::CalendarSettingsEdit => [self::CalendarRead],
            self::CalendarEventsWrite => [self::CalendarDraftsRead],
            self::CalendarEventsPublish => [self::CalendarEventsWrite],
            self::ResourceCalendarDetails,
            self::ResourceBookingOverride => [self::ResourceCalendarRead],
            default => [],
        };
    }

    /**
     * Calendar scopes granted on every calendar by a club scope. Cross-level, so not part of requires().
     *
     * @return list<self>
     */
    public function impliedCalendarScopes(): array
    {
        return match ($this) {
            self::ClubCalendarsManage => [
                self::CalendarRead,
                self::CalendarPropertiesManage,
                self::CalendarFeaturesManage,
                self::CalendarHolidaysManage,
                self::CalendarSettingsEdit,
            ],
            default => [],
        };
    }
}
