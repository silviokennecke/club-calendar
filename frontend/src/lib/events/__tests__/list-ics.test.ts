import { describe, expect, it } from "vitest";
import type { CalendarEvent } from "@/lib/types";
import {
  countByStatus,
  emptyKind,
  filterEvents,
  groupByMonth,
  parseKindFilter,
  parseStatusTab,
  summarizeSelection,
  suggestEvents,
} from "../list";
import {
  exportFileName,
  exportQuery,
  exportRange,
  icsFileName,
  monthBounds,
  selectForExport,
} from "../ics";
import { formatEventDates, formatShortDate, joinList } from "../format";

function ev(partial: Partial<CalendarEvent> & { id: string; name: string; date: string }) {
  return {
    calendarId: "k1",
    dateEnd: null,
    timeBegin: "19:00",
    timeEnd: "21:00",
    isAllDay: false,
    timezone: null,
    isDraft: false,
    locationId: null,
    location: null,
    properties: [],
    features: [],
    targetGroups: [],
    ...partial,
  } as CalendarEvent;
}

const youth = { targetGroup: { id: "g1", clubId: "k1", name: "Jugend" } };
const adults = { targetGroup: { id: "g2", clubId: "k1", name: "Erwachsene" } };

const events = [
  ev({
    id: "3",
    name: "Vorstandssitzung",
    date: "2026-10-07",
    isDraft: true,
    targetGroups: [adults],
  }),
  ev({ id: "1", name: "Training Luftgewehr", date: "2026-10-01", targetGroups: [adults] }),
  ev({
    id: "2",
    name: "Jugendtraining",
    date: "2026-10-05",
    timeBegin: "18:00",
    targetGroups: [youth],
  }),
  ev({ id: "4", name: "Herbstfest", date: "2026-11-24", isAllDay: true }),
];

describe("event list", () => {
  it("sorts by date and filters by tab, search and audience", () => {
    const all = filterEvents(events, { tab: "all", query: "", groupIds: [] });
    expect(all.map((e) => e.id)).toEqual(["1", "2", "3", "4"]);
    expect(
      filterEvents(events, { tab: "draft", query: "", groupIds: [] }).map((e) => e.id),
    ).toEqual(["3"]);
    expect(
      filterEvents(events, { tab: "all", query: "TRAINING", groupIds: [] }).map((e) => e.id),
    ).toEqual(["1", "2"]);
    expect(
      filterEvents(events, { tab: "published", query: "", groupIds: ["g2"] }).map((e) => e.id),
    ).toEqual(["1"]);
  });

  it("counts tabs with search and audience applied", () => {
    expect(countByStatus(events, { query: "", groupIds: [] })).toEqual({
      all: 4,
      published: 3,
      draft: 1,
    });
    expect(countByStatus(events, { query: "training", groupIds: [] })).toEqual({
      all: 2,
      published: 2,
      draft: 0,
    });
  });

  it("groups by month", () => {
    const groups = groupByMonth(filterEvents(events, { tab: "all", query: "", groupIds: [] }));
    expect(groups.map((g) => [g.month, g.events.length])).toEqual([
      ["2026-10-01", 3],
      ["2026-11-01", 1],
    ]);
  });

  it("names the right empty state", () => {
    const f = { tab: "all" as const, query: "", groupIds: [] };
    expect(emptyKind(0, 0, f)).toBe("noCalendarEvents");
    expect(emptyKind(4, 0, { ...f, query: "Schwimmen" })).toBe("noSearchHits");
    expect(emptyKind(4, 0, { ...f, tab: "published" })).toBe("noPublished");
    expect(emptyKind(4, 0, { ...f, tab: "draft" })).toBe("noDrafts");
    expect(emptyKind(4, 0, { ...f, groupIds: ["g1"] })).toBe("noFilterHits");
    expect(emptyKind(4, 2, f)).toBe("none");
  });

  it("parses tabs and summarizes selections", () => {
    expect(parseStatusTab("draft")).toBe("draft");
    expect(parseStatusTab("x")).toBe("all");
    expect(summarizeSelection(events)).toEqual({ count: 4, drafts: 1, published: 3 });
  });

  it("formats lists and dates", () => {
    expect(joinList(["A", "B", "C"], "und")).toBe("A, B und C");
    expect(joinList(["A"], "und")).toBe("A");
    expect(formatShortDate("2026-10-17", "de")).toBe("17.10.");
    expect(formatEventDates({ date: "2026-10-10", dateEnd: "2026-10-11" }, "de")).toBe(
      "10.10.2026 – 11.10.2026",
    );
  });
});

describe("event list search", () => {
  const base = { tab: "all" as const, groupIds: [] as string[] };
  const data = [
    ev({
      id: "a",
      name: "Sommerfest",
      date: "2026-07-01",
      note: "Grillen am Teich",
      location: { id: "l1", clubId: "k1", name: "Vereinsheim", city: "Köln" },
      features: [{ feature: { id: "f1", name: "Bonusschießen" } }] as CalendarEvent["features"],
    }),
    ev({ id: "b", name: "Training", date: "2026-06-01", isDraft: true }),
    ev({
      id: "c",
      name: "Hinweis Ferien",
      date: "2026-06-15",
      type: "notice",
      note: "Teich gesperrt",
    }),
  ];
  const ids = (query: string, extra = {}) =>
    filterEvents(data, { ...base, query, ...extra }).map((e) => e.id);

  it("finds by note, location and extra", () => {
    expect(ids("Grillen")).toEqual(["a"]);
    expect(ids("Vereinsheim")).toEqual(["a"]);
    expect(ids("Bonusschießen")).toEqual(["a"]);
  });

  it("tolerates a typo", () => {
    expect(ids("Sommerfset")).toEqual(["a"]);
  });

  it("combines with filters and keeps chronological order", () => {
    expect(ids("Teich")).toEqual(["c", "a"]);
    expect(ids("Teich", { kind: "notice" })).toEqual(["c"]);
    expect(ids("Teich", { tab: "draft" })).toEqual([]);
    expect(countByStatus(data, { query: "Teich", groupIds: [] }).all).toBe(2);
  });
});

describe("export selection", () => {
  const base = { today: "2026-10-02", includeDrafts: false, groupIds: [] as string[] };

  it("exports only published events of the whole calendar by default", () => {
    expect(selectForExport(events, { ...base, range: "all" }).map((e) => e.id)).toEqual([
      "1",
      "2",
      "4",
    ]);
  });

  it("limits to this month, a custom range, drafts and audiences", () => {
    expect(monthBounds("2026-02-10")).toEqual(["2026-02-01", "2026-02-28"]);
    expect(selectForExport(events, { ...base, range: "month" }).map((e) => e.id)).toEqual([
      "1",
      "2",
    ]);
    expect(
      selectForExport(events, {
        ...base,
        range: "custom",
        from: "2026-10-04",
        to: "2026-10-31",
        includeDrafts: true,
      }).map((e) => e.id),
    ).toEqual(["3", "2"]);
    expect(
      selectForExport(events, { ...base, range: "all", groupIds: ["g1"] }).map((e) => e.id),
    ).toEqual(["2"]);
  });

  it("counts multi-day events that overlap the range", () => {
    const long = ev({ id: "m", name: "Fahrt", date: "2026-09-29", dateEnd: "2026-10-02" });
    expect(selectForExport([long], { ...base, range: "month" })).toHaveLength(1);
  });
});

describe("ICS", () => {
  it("derives a file name", () => {
    expect(icsFileName("Schießbetrieb 2026")).toBe("schiessbetrieb-2026.ics");
    expect(icsFileName("!!!")).toBe("termine.ics");
  });
});

describe("export file name and year range", () => {
  it("slugifies the calendar name for both formats", () => {
    expect(exportFileName("Schießbetrieb 2026", "pdf")).toBe("schiessbetrieb-2026.pdf");
    expect(exportFileName("", "ics")).toBe("termine.ics");
    expect(icsFileName("Schießbetrieb 2026")).toBe("schiessbetrieb-2026.ics");
  });

  it("covers the calendar year of today for range year", () => {
    expect(
      exportRange({ range: "year", today: "2026-10-27", includeDrafts: false, groupIds: [] }),
    ).toEqual({ from: "2026-01-01", to: "2026-12-31" });
  });

  it("covers next calendar year across the year boundary", () => {
    const next = (today: string) =>
      exportRange({ range: "nextYear", today, includeDrafts: false, groupIds: [] });
    expect(next("2026-12-31")).toEqual({ from: "2027-01-01", to: "2027-12-31" });
    expect(next("2027-01-01")).toEqual({ from: "2028-01-01", to: "2028-12-31" });
    const year = (today: string) =>
      exportRange({ range: "year", today, includeDrafts: false, groupIds: [] });
    expect(year("2026-12-31")).toEqual({ from: "2026-01-01", to: "2026-12-31" });
    expect(year("2027-01-01")).toEqual({ from: "2027-01-01", to: "2027-12-31" });
  });

  it("sends from/to for both year ranges and counts overlapping events", () => {
    const o = { today: "2026-12-31", includeDrafts: false, groupIds: [] };
    expect(exportQuery({ ...o, range: "year" })).toBe("?from=2026-01-01&to=2026-12-31");
    expect(exportQuery({ ...o, range: "nextYear" })).toBe("?from=2027-01-01&to=2027-12-31");
    const evs = [
      ev({ id: "a", name: "A", date: "2026-12-30", dateEnd: "2027-01-02" }),
      ev({ id: "b", name: "B", date: "2027-06-01" }),
      ev({ id: "c", name: "C", date: "2028-01-01" }),
    ];
    const ids = (range: "year" | "nextYear") =>
      selectForExport(evs, { ...o, range }).map((e) => e.id);
    expect(ids("year")).toEqual(["a"]);
    expect(ids("nextYear")).toEqual(["a", "b"]);
  });
});

describe("kind filter", () => {
  const events = [
    ev({ id: "a", name: "Training", date: "2026-10-01" }),
    ev({ id: "b", name: "Halle gesperrt", date: "2026-10-02", type: "notice" }),
  ];

  it("parses the type param", () => {
    expect(parseKindFilter("notice")).toBe("notice");
    expect(parseKindFilter("event")).toBe("event");
    expect(parseKindFilter("x")).toBe("all");
    expect(parseKindFilter(null)).toBe("all");
  });

  it("filters and counts by kind", () => {
    const base = { tab: "all" as const, query: "", groupIds: [] };
    expect(filterEvents(events, { ...base, kind: "notice" }).map((e) => e.id)).toEqual(["b"]);
    expect(filterEvents(events, { ...base, kind: "event" }).map((e) => e.id)).toEqual(["a"]);
    expect(filterEvents(events, base)).toHaveLength(2);
    expect(countByStatus(events, { query: "", groupIds: [], kind: "notice" }).all).toBe(1);
  });
});

describe("suggestEvents", () => {
  const list = [
    ev({ id: "old", name: "Training alt", date: "2026-01-10" }),
    ev({ id: "new", name: "Training neu", date: "2026-10-10" }),
    ev({ id: "n", name: "Training Hinweis", date: "2026-10-11", type: "notice" }),
    ev({
      id: "x",
      name: "Fest",
      date: "2026-10-12",
      features: [{ feature: { id: "f", name: "Training extra" } }] as CalendarEvent["features"],
    }),
  ];
  it("drops notices, cuts old events from suggestions but counts all matches", () => {
    const { matches, suggestions } = suggestEvents(list, "Training", "2026-10-01");
    expect(matches.map((e) => e.id).sort()).toEqual(["new", "old", "x"]);
    expect(suggestions.map((e) => e.id).sort()).toEqual(["new", "x"]);
  });
});
