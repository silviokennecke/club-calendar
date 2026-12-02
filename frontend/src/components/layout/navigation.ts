import type { Glyph } from "@/components/ui/shared";
import { isPlainMember } from "@/lib/club/permissions";
import { myClubPath } from "@/lib/club/myClub";
import { can, canAnyOf, type MyPermissions } from "@/lib/permissions";
import type { ClubRole } from "@/lib/types";
import { clubSettingsRoutes } from "@/components/settings/clubSettingsRoutes";

/** Areas of the app shell (design: Sidebar.dc.html "active"). */
export type NavKey =
  | "calendar"
  | "events"
  | "templates"
  | "settings"
  | "feeds"
  | "clubSettings"
  | "resources"
  | "resource"
  | "club"
  | "me"
  | "profile"
  | "more";

export type TabKey = "calendar" | "events" | "feeds" | "me" | "more";

export interface NavItem {
  key: NavKey;
  /** i18n key of the label. */
  labelKey: string;
  /** Literal label (user data such as a resource name); wins over `labelKey`. */
  label?: string;
  href: string;
  icon: Glyph;
}

/** Favourite resource shown in the sidebar. */
export interface NavFavorite {
  id: string;
  name: string;
}

export interface NavGroup {
  /** i18n key of the group title. */
  titleKey: string;
  items: NavItem[];
}

export interface TabItem {
  key: TabKey;
  labelKey: string;
  href: string;
  icon: Glyph;
}

export function resourceCalendarPath(clubId: string, resourceId: string) {
  return `/clubs/${clubId}/resources/${resourceId}/calendar`;
}

export function calendarBase(clubId: string, calendarId: string) {
  return `/clubs/${clubId}/calendars/${calendarId}`;
}

/** Sidebar navigation mapped onto the existing routes. */
/**
 * Calendar the navigation and the switchers point at: the one of the URL, else (plain member on
 * "Mein Verein") their first permitted calendar, else none.
 */
export function shellCalendarId(data: {
  role?: ClubRole;
  calendarId: string | null;
  calendars: { id: string; archivedAt?: string | null }[];
}): string | null {
  if (data.calendarId || !isPlainMember(data.role)) return data.calendarId;
  return (data.calendars.find((c) => !c.archivedAt) ?? data.calendars[0])?.id ?? null;
}

/** Club settings landing page: the first tab the user may use (feeds and resources have their own entries). */
function clubSettingsHref(clubId: string, perms: MyPermissions | undefined): string {
  const routes = clubSettingsRoutes(clubId);
  if (can(perms, "club.locations.manage")) return routes.locations;
  if (can(perms, "club.groups.manage")) return routes.targetGroups;
  if (can(perms, "club.permissions.manage")) return routes.roles;
  return routes.locations;
}

export function buildNavGroups(
  clubId: string,
  calendarId: string | null,
  /** Own permissions of the club; without them (loading) only "Mein Verein" is offered. */
  perms: MyPermissions | undefined,
  /** Favourite resources of the user (section "Ressourcen"). */
  favorites: NavFavorite[] = [],
): NavGroup[] {
  const myClub: NavItem = {
    key: "me",
    labelKey: "shell.nav.myClub",
    href: myClubPath(clubId),
    icon: "user",
  };
  if (!calendarId) {
    return [{ titleKey: "shell.groups.club", items: [myClub] }];
  }
  const base = calendarBase(clubId, calendarId);
  const clubSettings = clubSettingsRoutes(clubId);
  const readsCalendar = can(perms, "calendar.read", { calendarId });
  const manageResources = can(perms, "club.resources.manage");
  const groups: NavGroup[] = [
    {
      titleKey: "shell.groups.events",
      items: readsCalendar
        ? [
            { key: "calendar", labelKey: "shell.nav.calendar", href: base, icon: "calendar" },
            { key: "events", labelKey: "shell.nav.events", href: `${base}/events`, icon: "list" },
            {
              key: "templates",
              labelKey: "shell.nav.templates",
              href: `${base}/templates`,
              icon: "layers",
            },
          ]
        : [],
    },
    {
      titleKey: "shell.groups.setup",
      items: [
        ...(can(perms, "club.feeds.read")
          ? [
              {
                key: "feeds",
                labelKey: "shell.nav.feeds",
                href: clubSettings.feeds,
                icon: "rss",
              } as NavItem,
            ]
          : []),
        ...(readsCalendar
          ? [
              {
                key: "settings",
                labelKey: "shell.nav.settings",
                href: `${base}/settings`,
                icon: "sliders",
              } as NavItem,
            ]
          : []),
      ],
    },
    {
      titleKey: "shell.groups.resources",
      items: [
        ...(manageResources
          ? [
              {
                key: "resources",
                labelKey: "shell.nav.resourcesManage",
                href: clubSettings.resources,
                icon: "layers",
              } as NavItem,
            ]
          : []),
        ...favorites
          .filter((f) => can(perms, "resource.calendar.read", { resourceId: f.id }))
          .map((f): NavItem => ({
            key: "resource",
            label: f.name,
            labelKey: "",
            href: resourceCalendarPath(clubId, f.id),
            icon: "star",
          })),
      ],
    },
    {
      titleKey: "shell.groups.club",
      items: [
        myClub,
        ...(canAnyOf(perms, [
          "club.locations.manage",
          "club.groups.manage",
          "club.permissions.manage",
        ])
          ? [
              {
                key: "clubSettings",
                labelKey: "shell.nav.clubSettings",
                href: clubSettingsHref(clubId, perms),
                icon: "map-pin",
              } as NavItem,
            ]
          : []),
        ...(canAnyOf(perms, [
          "club.settings.edit",
          "club.calendars.manage",
          "club.members.read",
          "club.permissions.manage",
        ])
          ? [
              {
                key: "club",
                labelKey: "shell.nav.club",
                href: `/clubs/${clubId}/general`,
                icon: "building",
              } as NavItem,
            ]
          : []),
      ],
    },
  ];
  return groups.filter((g) => g.items.length > 0);
}

export function buildTabs(
  clubId: string,
  calendarId: string | null,
  perms: MyPermissions | undefined,
): TabItem[] {
  const myClub: TabItem = {
    key: "me",
    labelKey: "shell.nav.myClub",
    href: myClubPath(clubId),
    icon: "user",
  };
  if (!calendarId) return [myClub];
  const base = calendarBase(clubId, calendarId);
  const more: TabItem = {
    key: "more",
    labelKey: "shell.tabs.more",
    href: `${base}/more`,
    icon: "menu",
  };
  const tabs: TabItem[] = [];
  if (can(perms, "calendar.read", { calendarId })) {
    tabs.push(
      { key: "calendar", labelKey: "shell.tabs.calendar", href: base, icon: "calendar" },
      { key: "events", labelKey: "shell.tabs.events", href: `${base}/events`, icon: "list" },
    );
  }
  // Without feed access "Mein Verein" takes the tab's place.
  if (can(perms, "club.feeds.read")) {
    tabs.push({
      key: "feeds",
      labelKey: "shell.tabs.feeds",
      href: clubSettingsRoutes(clubId).feeds,
      icon: "rss",
    });
  } else {
    tabs.push(myClub);
  }
  return [...tabs, more];
}

/** Which area the current path belongs to (null = none of the shell areas). */
export function activeNavKey(
  pathname: string,
  clubId: string,
  calendarId: string | null,
): NavKey | null {
  const path = pathname.replace(/\/+$/, "") || "/";
  if (path === "/profile" || path.startsWith("/profile/")) return "profile";
  if (
    path === `/clubs/${clubId}` ||
    ["general", "calendars", "members"].some((t) => path === `/clubs/${clubId}/${t}`)
  )
    return "club";
  if (path === `/clubs/${clubId}/me`) return "me";
  // Club settings (locations, target groups, feeds) have no calendar in the URL.
  const clubSettings = clubSettingsRoutes(clubId);
  if (path.startsWith(`/clubs/${clubId}/resources/`)) return "resource";
  if (path === clubSettings.resources) return "resources";
  if (path.startsWith(clubSettings.feeds)) return "feeds";
  if (path === clubSettings.base || path.startsWith(`${clubSettings.base}/`)) return "clubSettings";
  if (!calendarId) return null;
  const base = calendarBase(clubId, calendarId);
  if (path === base) return "calendar";
  // Design (Export.dc.html): the export page belongs to "Veröffentlichen".
  if (path === `${base}/events/export`) return "feeds";
  if (path.startsWith(`${base}/events`)) return "events";
  if (path.startsWith(`${base}/import`)) return "events";
  if (path.startsWith(`${base}/templates`)) return "templates";
  if (path.startsWith(`${base}/settings`)) return "settings";
  if (path.startsWith(`${base}/more`)) return "more";
  return null;
}

/** Mobile tab for an area (design: Kalender | Termine | Veröffentlichen | Mehr). */
export function tabForNavKey(key: NavKey | null): TabKey | null {
  switch (key) {
    case "calendar":
      return "calendar";
    case "events":
    case "templates":
      return "events";
    case "feeds":
      return "feeds";
    case "me":
      return "me";
    case null:
      return null;
    default:
      return "more";
  }
}

export interface SettingsTab {
  labelKey: string;
  href: string;
}

/** Calendar settings sub-pages (design: SettingsTabs.dc.html). */
export function buildSettingsTabs(
  clubId: string,
  calendarId: string,
  perms?: MyPermissions,
): SettingsTab[] {
  const base = `${calendarBase(clubId, calendarId)}/settings`;
  const tabs: SettingsTab[] = [
    { labelKey: "shell.settingsTabs.general", href: base },
    { labelKey: "shell.settingsTabs.properties", href: `${base}/properties` },
    { labelKey: "shell.settingsTabs.features", href: `${base}/features` },
    { labelKey: "shell.settingsTabs.holidays", href: `${base}/holiday-calendars` },
  ];
  if (can(perms, "club.permissions.manage")) {
    tabs.push({ labelKey: "shell.settingsTabs.permissions", href: `${base}/permissions` });
  }
  return tabs;
}

/** Club settings sub-pages the user may manage: locations, target groups, resources (feeds have their own page). */
export function buildClubSettingsTabs(
  clubId: string,
  perms: MyPermissions | undefined,
): SettingsTab[] {
  const routes = clubSettingsRoutes(clubId);
  const tabs: (SettingsTab & { show: boolean })[] = [
    {
      labelKey: "shell.settingsTabs.locations",
      href: routes.locations,
      show: can(perms, "club.locations.manage"),
    },
    {
      labelKey: "shell.settingsTabs.targetGroups",
      href: routes.targetGroups,
      show: can(perms, "club.groups.manage"),
    },
    {
      labelKey: "shell.settingsTabs.resources",
      href: routes.resources,
      show: can(perms, "club.resources.manage"),
    },
    {
      labelKey: "shell.settingsTabs.roles",
      href: routes.roles,
      show: can(perms, "club.permissions.manage"),
    },
  ];
  return tabs.filter((tab) => tab.show).map(({ labelKey, href }) => ({ labelKey, href }));
}

export function initials(name: string | undefined | null): string {
  if (!name) return "?";
  return (
    name
      .trim()
      .split(/\s+/)
      .map((s) => s.charAt(0))
      .join("")
      .slice(0, 2)
      .toUpperCase() || "?"
  );
}
