import { describe, expect, it } from "vitest";
import { createScopeGraph } from "../graph";
import { registry } from "@/test/scopeRegistry";

const g = createScopeGraph(registry);

describe("scope graph", () => {
  it("resolves requirements transitively", () => {
    expect([...g.resolve(["calendar.events.write"])].sort()).toEqual([
      "calendar.drafts.read",
      "calendar.events.write",
      "calendar.read",
    ]);
  });

  it("locks required scopes with their reasons and keeps the trigger editable", () => {
    const explicit = new Set(["calendar.events.write" as const]);
    expect(g.cell("calendar.read", explicit)).toEqual({
      checked: true,
      locked: true,
      reasons: ["calendar.events.write"],
    });
    expect(g.cell("calendar.events.write", explicit).locked).toBe(false);
    expect(g.cell("calendar.settings.edit", explicit).checked).toBe(false);
  });

  it("shows calendar scopes implied by a club scope as locked", () => {
    const explicit = new Set(["club.calendars.manage" as const]);
    const cell = g.cell("calendar.settings.edit", explicit);
    expect(cell).toMatchObject({ checked: true, locked: true });
  });

  it("drops auto-added scopes when the trigger goes, but keeps explicit and still required ones", () => {
    let e = g.toggle(new Set(), "calendar.read");
    e = g.toggle(e, "calendar.events.write");
    expect(g.toggle(e, "calendar.drafts.read")).toEqual(e); // locked, no change
    expect(g.cell("calendar.drafts.read", e).checked).toBe(true);
    e = g.toggle(e, "calendar.events.write");
    expect([...e]).toEqual(["calendar.read"]);
    e = g.toggle(g.toggle(e, "calendar.settings.edit"), "calendar.read");
    expect(g.cell("calendar.read", e).locked).toBe(true);
    expect(e.has("calendar.read")).toBe(true);
  });

  it("switches a group on and off without removing what outside scopes require", () => {
    const calendar = [
      "calendar.read",
      "calendar.drafts.read",
      "calendar.events.write",
      "calendar.settings.edit",
    ] as const;
    const on = g.setGroup(new Set(), calendar, true);
    expect(g.resolve(on).size).toBe(4);
    expect(g.setGroup(on, calendar, false).size).toBe(0);
    const withClub = new Set(["club.calendars.manage" as const, ...on]);
    const off = g.setGroup(withClub, calendar, false);
    expect([...off].sort()).toEqual([
      "calendar.read",
      "calendar.settings.edit",
      "club.calendars.manage",
    ]);
  });

  it("reduces a set to its minimal explicit scopes", () => {
    expect(
      [
        ...g.minimal([
          "club.members.read",
          "club.members.invite",
          "club.permissions.manage",
          "calendar.read",
        ]),
      ].sort(),
    ).toEqual(["calendar.read", "club.permissions.manage"]);
  });
});
