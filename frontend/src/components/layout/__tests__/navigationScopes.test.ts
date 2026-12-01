import { describe, expect, it } from "vitest";
import type { MyPermissions } from "@/lib/permissions";
import { buildNavGroups, buildSettingsTabs, buildTabs } from "../navigation";

const perms = (over: Partial<MyPermissions>): MyPermissions => ({
  clubScopes: [],
  calendars: {},
  resources: {},
  canDeleteClub: false,
  systemRoles: [],
  ...over,
});
const keys = (
  p: MyPermissions | undefined,
  cal: string | null = "k1",
  fav = [{ id: "r1", name: "Halle" }],
) => buildNavGroups("c1", cal, p, fav).flatMap((g) => g.items.map((i) => i.key));

describe("navigation by scopes", () => {
  it("offers only Mein Verein while permissions are unknown or empty", () => {
    expect(keys(undefined)).toEqual(["me"]);
    expect(keys(perms({}))).toEqual(["me"]);
  });

  it("shows entries for exactly the scopes held", () => {
    const p = perms({
      clubScopes: ["club.resources.manage", "club.groups.manage", "club.members.read"],
      calendars: { k1: ["calendar.read"] },
      resources: { r1: ["resource.calendar.read"] },
    });
    expect(keys(p)).toEqual([
      "calendar",
      "events",
      "templates",
      "settings",
      "resources",
      "resource",
      "me",
      "clubSettings",
      "club",
    ]);
    expect(keys(p, "k2")).not.toContain("calendar");
    expect(keys(p, "k1", [{ id: "r2", name: "Raum" }])).not.toContain("resource");
  });

  it("gates the tabs by calendar.read and feeds access", () => {
    const only = perms({ calendars: { k1: ["calendar.read"] } });
    expect(buildTabs("c1", "k1", only).map((t) => t.key)).toEqual([
      "calendar",
      "events",
      "me",
      "more",
    ]);
    const feeds = perms({ clubScopes: ["club.feeds.read"], calendars: { k1: ["calendar.read"] } });
    expect(buildTabs("c1", "k1", feeds).map((t) => t.key)).toEqual([
      "calendar",
      "events",
      "feeds",
      "more",
    ]);
    expect(buildTabs("c1", "k1", undefined).map((t) => t.key)).toEqual(["me", "more"]);
  });

  it("has no permissions tab in the calendar settings", () => {
    expect(buildSettingsTabs("c1", "k1")).toHaveLength(4);
  });
});
