import { describe, expect, it } from "vitest";
import { parseContextFromPath } from "../parseContextFromPath";

describe("parseContextFromPath", () => {
  it("reads club and calendar", () => {
    expect(parseContextFromPath("/clubs/c1/calendars/k1/events")).toEqual({
      clubId: "c1",
      calendarId: "k1",
    });
  });

  it.each(["/clubs/c1/settings/resources", "/clubs/c1/resources/r1/calendar", "/clubs/c1/me"])(
    "recognises the club-only route %s",
    (p) => {
      expect(parseContextFromPath(p)).toEqual({ clubId: "c1", calendarId: null });
    },
  );

  it("ignores unrelated paths", () => {
    expect(parseContextFromPath("/profile")).toBeNull();
    expect(parseContextFromPath("/clubs/c1/resources/r1/other")).toBeNull();
  });
});
