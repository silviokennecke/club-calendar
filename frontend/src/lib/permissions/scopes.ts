// Scope values of the permission system (`GET /api/permissions/scopes` is the server-side source of truth).
export type ClubScope =
  | "club.settings.edit"
  | "club.calendars.manage"
  | "club.permissions.manage"
  | "club.members.read"
  | "club.members.invite"
  | "club.locations.manage"
  | "club.groups.manage"
  | "club.resources.manage"
  | "club.feeds.read"
  | "club.feeds.secret"
  | "club.feeds.manage"
  | "club.feeds.private_access"
  | "club.mcp.access";

export type CalendarScope =
  | "calendar.read"
  | "calendar.drafts.read"
  | "calendar.events.write"
  | "calendar.events.publish"
  | "calendar.templates.manage"
  | "calendar.properties.manage"
  | "calendar.features.manage"
  | "calendar.holidays.manage"
  | "calendar.settings.edit";

export type ResourceScope =
  "resource.calendar.read" | "resource.calendar.details" | "resource.booking.override";

export type Scope = ClubScope | CalendarScope | ResourceScope;

export type ScopeLevel = "club" | "calendar" | "resource";

export function scopeLevel(scope: Scope): ScopeLevel {
  return scope.startsWith("club.")
    ? "club"
    : scope.startsWith("calendar.")
      ? "calendar"
      : "resource";
}
