import type { Mock } from "vitest";
import type { QueryClient } from "@tanstack/react-query";
import type { MyPermissions } from "@/lib/permissions";
import type { Scope } from "@/lib/permissions";
import type { ClubRole } from "@/lib/types";

const VIEWER_CALENDAR: Scope[] = ["calendar.read"];
const EDITOR_CALENDAR: Scope[] = [
  "calendar.read",
  "calendar.drafts.read",
  "calendar.events.write",
  "calendar.events.publish",
  "calendar.templates.manage",
  "calendar.properties.manage",
  "calendar.features.manage",
  "calendar.holidays.manage",
];
const ADMIN_CALENDAR: Scope[] = [...EDITOR_CALENDAR, "calendar.settings.edit"];

const CLUB: Record<ClubRole, Scope[]> = {
  member: [],
  viewer: ["club.members.read", "club.feeds.private_access", "club.mcp.access"],
  editor: [
    "club.members.read",
    "club.locations.manage",
    "club.groups.manage",
    "club.feeds.read",
    "club.feeds.secret",
    "club.feeds.private_access",
    "club.mcp.access",
  ],
  admin: [
    "club.settings.edit",
    "club.calendars.manage",
    "club.permissions.manage",
    "club.members.read",
    "club.members.invite",
    "club.locations.manage",
    "club.groups.manage",
    "club.resources.manage",
    "club.feeds.read",
    "club.feeds.secret",
    "club.feeds.manage",
    "club.feeds.private_access",
    "club.mcp.access",
  ],
};
const CALENDAR: Record<ClubRole, Scope[]> = {
  member: [],
  viewer: VIEWER_CALENDAR,
  editor: EDITOR_CALENDAR,
  admin: ADMIN_CALENDAR,
};
const RESOURCE: Record<ClubRole, Scope[]> = {
  member: [],
  viewer: ["resource.calendar.read", "resource.calendar.details"],
  editor: ["resource.calendar.read", "resource.calendar.details"],
  admin: ["resource.calendar.read", "resource.calendar.details", "resource.booking.override"],
};

/** Calendar and resource ids the default test permissions cover. */
export const TEST_CALENDARS = ["k1", "k2", "k3", "cal1", "cal-1", "cal2"];
export const TEST_RESOURCES = ["r1", "r2", "res1"];

/** Resolved permissions of a default system role (plan section 2) for the common test ids. */
export function permissionsForRole(
  role: ClubRole,
  calendarIds: string[] = TEST_CALENDARS,
  resourceIds: string[] = TEST_RESOURCES,
): MyPermissions {
  return {
    clubScopes: CLUB[role],
    calendars: Object.fromEntries(calendarIds.map((id) => [id, CALENDAR[role]])),
    resources: Object.fromEntries(resourceIds.map((id) => [id, RESOURCE[role]])),
    canDeleteClub: role === "admin",
    systemRoles: role === "member" ? [] : [role],
  };
}

/** Puts the default permissions of `role` into the query cache (fresh for the hooks' stale time). */
export function seedPermissions(
  client: QueryClient,
  clubId: string,
  role: ClubRole,
  perms: MyPermissions = permissionsForRole(role),
) {
  client.setQueryData(["my-permissions", clubId], perms);
}

/**
 * `apiGet` mock that also answers `GET /api/clubs` with club `c1` in which the signed-in user has
 * `role` (default admin) and `GET /api/clubs/c1/my-permissions` with that role's default scopes,
 * so pages gated by scopes show their write controls.
 */
export function mockApiGet(
  apiGet: Mock,
  impl: (path: string, ...rest: unknown[]) => unknown,
  role: ClubRole = "admin",
) {
  apiGet.mockImplementation((path: string, ...rest: unknown[]) =>
    path === "/api/clubs"
      ? Promise.resolve([{ id: "c1", name: "Schützenverein", timezone: "Europe/Berlin", role }])
      : path === "/api/clubs/c1/my-permissions"
        ? Promise.resolve(permissionsForRole(role))
        : impl(path, ...rest),
  );
}

/** Like `mockApiGet`, but the role's permissions without the given calendar scopes. */
export function mockApiGetWithout(
  apiGet: Mock,
  impl: (path: string, ...rest: unknown[]) => unknown,
  without: Scope[],
  role: ClubRole = "editor",
) {
  const base = permissionsForRole(role);
  const perms: MyPermissions = {
    ...base,
    calendars: Object.fromEntries(
      Object.entries(base.calendars ?? {}).map(([id, s]) => [
        id,
        s.filter((x) => !without.includes(x)),
      ]),
    ),
  };
  apiGet.mockImplementation((path: string, ...rest: unknown[]) =>
    path === "/api/clubs"
      ? Promise.resolve([{ id: "c1", name: "Schützenverein", timezone: "Europe/Berlin", role }])
      : path === "/api/clubs/c1/my-permissions"
        ? Promise.resolve(perms)
        : impl(path, ...rest),
  );
}
