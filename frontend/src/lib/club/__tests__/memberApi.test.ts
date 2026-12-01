import { describe, expect, it } from "vitest";
import { isPlainMember, memberCalendars } from "../permissions";
import { memberMayOpen, myClubPath, parseMyClubTab } from "../myClub";
import { mySubscriptionAddresses } from "../memberApi";

describe("member shape", () => {
  it("only role member is a plain member and lists its calendars", () => {
    expect(isPlainMember("member")).toBe(true);
    for (const role of ["viewer", "editor", "admin", undefined] as const)
      expect(isPlainMember(role)).toBe(false);
    const calendars = [{ id: "k1", name: "A", timezone: null, archivedAt: null }];
    expect(memberCalendars({ role: "member", calendars })).toEqual(calendars);
    expect(memberCalendars({ role: "editor", calendars })).toEqual([]);
    expect(memberCalendars({ role: "member" })).toEqual([]);
  });
});

describe("Mein Verein paths", () => {
  it("builds paths and parses the tab", () => {
    expect(myClubPath("c1")).toBe("/clubs/c1/me");
    expect(myClubPath("c1", "subscription")).toBe("/clubs/c1/me?tab=subscription");
    expect(parseMyClubTab("subscription")).toBe("subscription");
    expect(parseMyClubTab("x")).toBe("calendar");
  });

  it("lets a member open only Mein Verein and the profile", () => {
    expect(memberMayOpen("/clubs/c1/me", "c1")).toBe(true);
    expect(memberMayOpen("/clubs/c1/me/", "c1")).toBe(true);
    expect(memberMayOpen("/profile", "c1")).toBe(true);
    for (const tab of ["security", "apps", "privacy"])
      expect(memberMayOpen(`/profile/${tab}`, "c1")).toBe(true);
    expect(memberMayOpen("/profiles", "c1")).toBe(false);
    expect(memberMayOpen("/clubs/c1/me/events/e1", "c1")).toBe(true);
    expect(memberMayOpen("/clubs/c2/me/events/e1", "c1")).toBe(false);
    expect(memberMayOpen("/clubs/c1", "c1")).toBe(false);
    expect(memberMayOpen("/clubs/c1/calendars/k1", "c1")).toBe(false);
    expect(memberMayOpen("/clubs/c2/me", "c1")).toBe(false);
  });
});

describe("calendar permissions", () => {
  it("opens only the permitted calendars' pages and read-only settings to a member", () => {
    const ids = ["k1"];
    for (const rest of ["", "/events", "/events/e1", "/import", "/templates/new", "/more"])
      expect(memberMayOpen(`/clubs/c1/calendars/k1${rest}`, "c1", ids)).toBe(true);
    for (const rest of ["", "/properties", "/features", "/holiday-calendars"])
      expect(memberMayOpen(`/clubs/c1/calendars/k1/settings${rest}`, "c1", ids)).toBe(true);
    for (const rest of ["/locations", "/target-groups", "/feeds", "/feeds/new"])
      expect(memberMayOpen(`/clubs/c1/calendars/k1/settings${rest}`, "c1", ids)).toBe(false);
    expect(memberMayOpen("/clubs/c1/calendars/k2", "c1", ids)).toBe(false);
    expect(memberMayOpen("/clubs/c2/calendars/k1", "c1", ids)).toBe(false);
    expect(memberMayOpen("/clubs/c1/settings/locations", "c1", ids)).toBe(false);
    expect(memberMayOpen("/clubs/c1/settings/resources", "c1", ids)).toBe(false);
    expect(memberMayOpen("/clubs/c1", "c1", ids)).toBe(false);
  });
});

describe("mySubscriptionAddresses", () => {
  it("builds the personal ICS and webcal address", () => {
    const { ics, webcal } = mySubscriptionAddresses(
      { id: "s1", secret: "abc" },
      "https://kalender.example/",
    );
    expect(ics).toBe("https://kalender.example/api/feed/me/s1/ics?secret=abc");
    expect(webcal).toBe("webcal://kalender.example/api/feed/me/s1/ics?secret=abc");
  });
});
