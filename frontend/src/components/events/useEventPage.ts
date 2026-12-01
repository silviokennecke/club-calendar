import { useOutletContext, useParams } from "react-router-dom";
import { useQuery } from "@tanstack/react-query";
import { apiGet } from "@/lib/api";
import { todayIn } from "@/lib/calendar";
import type { Calendar, CalendarEvent, Club } from "@/lib/types";
import type { ShellData } from "@/components/layout/shellTypes";
import { can, useMyPermissions } from "@/lib/permissions";
import { eventRoutes } from "./routes";

/**
 * Shared context of the calendar pages and the event dialogs: ids, calendar, routes. The routed
 * event dialogs render outside the app shell's outlet, they read the clubs from the query cache.
 */
export function useEventPage() {
  const { clubId = "", calendarId = "" } = useParams<{ clubId: string; calendarId: string }>();
  const shell = useOutletContext<ShellData | undefined>();
  const base = `/clubs/${clubId}/calendars/${calendarId}`;

  const calendarQuery = useQuery<Calendar>({
    queryKey: ["calendar", clubId, calendarId],
    queryFn: () => apiGet<Calendar>(`/api/clubs/${clubId}/calendars/${calendarId}`),
  });
  // Same query as the app shell (shared cache).
  const clubsQuery = useQuery<Club[]>({
    queryKey: ["clubs"],
    queryFn: () => apiGet<Club[]>("/api/clubs"),
    enabled: !shell,
  });
  const calendar = calendarQuery.data;
  const club = (shell?.clubs ?? clubsQuery.data)?.find((c) => c.id === clubId);
  const timeZone = calendar?.timezone || club?.timezone || null;
  // Scopes of the signed-in user: nothing is allowed until they are loaded.
  const permissions = useMyPermissions(clubId);
  const perms = permissions.data;
  const at = { calendarId };
  const canWriteEvents = can(perms, "calendar.events.write", at);
  const canPublish = can(perms, "calendar.events.publish", at);
  const canReadDrafts = can(perms, "calendar.drafts.read", at);
  const canManageLocations = can(perms, "club.locations.manage");
  const canManageGroups = can(perms, "club.groups.manage");
  const permissionsLoading = permissions.isLoading;

  return {
    clubId,
    calendarId,
    base,
    calendar,
    calendarLoading: calendarQuery.isLoading,
    /** The calendar could not be loaded (and nothing is cached). */
    calendarFailed: calendarQuery.isError && !calendar,
    reloadCalendar: () => void calendarQuery.refetch(),
    isArchived: !!calendar?.archivedAt,
    /** The permissions are still loading (no write control until known). */
    permissionsLoading,
    /** `calendar.events.write` on this calendar: drafts can be created, changed and deleted. */
    canWriteEvents,
    /** `calendar.events.publish`: everything published (publish, change, delete, withdraw). */
    canPublish,
    /** `calendar.drafts.read`: drafts are visible in lists, filters and exports. */
    canReadDrafts,
    canManageLocations,
    canManageGroups,
    /** `club.calendars.manage`: archive, restore, duplicate, delete calendars. */
    canManageCalendars: can(perms, "club.calendars.manage"),
    canEditCalendarSettings: can(perms, "calendar.settings.edit", at),
    canManageTemplates: can(perms, "calendar.templates.manage", at),
    canManageProperties: can(perms, "calendar.properties.manage", at),
    canManageFeatures: can(perms, "calendar.features.manage", at),
    canManageHolidays: can(perms, "calendar.holidays.manage", at),
    /** Event writer and the calendar is loaded and not archived: events etc. can be changed. */
    canEdit: canWriteEvents && !!calendar && !calendar.archivedAt,
    /** Opposite of `canEdit` for loaded calendars (archived or no event write scope). */
    readOnly: !canWriteEvents || !!calendar?.archivedAt,
    timeZone,
    today: todayIn(timeZone),
    routes: eventRoutes(base),
  };
}

/** All events of the calendar (list, export); invalidated with ["events", calendarId]. */
export function useAllEvents(calendarId: string, { enabled = true }: { enabled?: boolean } = {}) {
  return useQuery<CalendarEvent[]>({
    queryKey: ["events", calendarId, "list"],
    queryFn: () => apiGet<CalendarEvent[]>(`/api/calendars/${calendarId}/events`),
    enabled,
  });
}
