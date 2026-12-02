import type { ScopeRegistry } from "@/lib/permissions";

/** Small scope registry for permission tests. */
export const registry: ScopeRegistry = {
  scopes: [
    { scope: "club.members.read", level: "club", requires: [], impliedCalendarScopes: [] },
    {
      scope: "club.members.invite",
      level: "club",
      requires: ["club.members.read"],
      impliedCalendarScopes: [],
    },
    {
      scope: "club.permissions.manage",
      level: "club",
      requires: ["club.members.read", "club.members.invite"],
      impliedCalendarScopes: [],
    },
    {
      scope: "club.calendars.manage",
      level: "club",
      requires: [],
      impliedCalendarScopes: ["calendar.read", "calendar.settings.edit"],
    },
    { scope: "calendar.read", level: "calendar", requires: [], impliedCalendarScopes: [] },
    {
      scope: "calendar.drafts.read",
      level: "calendar",
      requires: ["calendar.read"],
      impliedCalendarScopes: [],
    },
    {
      scope: "calendar.events.write",
      level: "calendar",
      requires: ["calendar.drafts.read"],
      impliedCalendarScopes: [],
    },
    {
      scope: "calendar.settings.edit",
      level: "calendar",
      requires: ["calendar.read"],
      impliedCalendarScopes: [],
    },
  ],
  systemRoles: [
    {
      id: "s-admin",
      systemKey: "admin",
      scopes: [
        "club.members.read",
        "club.members.invite",
        "club.permissions.manage",
        "calendar.read",
      ],
      canDeleteClub: true,
    },
    {
      id: "s-editor",
      systemKey: "editor",
      scopes: [
        "club.members.read",
        "calendar.read",
        "calendar.drafts.read",
        "calendar.events.write",
      ],
      canDeleteClub: false,
    },
    {
      id: "s-viewer",
      systemKey: "viewer",
      scopes: ["club.members.read", "calendar.read"],
      canDeleteClub: false,
    },
    { id: "s-member", systemKey: "member", scopes: [], canDeleteClub: false },
  ],
};
