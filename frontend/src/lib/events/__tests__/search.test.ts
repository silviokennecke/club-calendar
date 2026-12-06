import { describe, expect, it } from "vitest";
import { recentOrUpcoming, searchEvents, type SearchableEvent } from "../search";

interface E extends SearchableEvent {
  id: string;
}
const events: E[] = [
  {
    id: "a",
    name: "Training",
    note: "Bitte pünktlich",
    location: ["Schützenhaus"],
    extras: ["Bonusschießen"],
  },
  {
    id: "b",
    name: "Sommerfest",
    note: "Training für alle",
    location: ["Festhalle", "Hauptstraße", "Köln"],
  },
  { id: "c", name: "Vorstandssitzung", note: null, extras: [] },
];
const ids = (r: E[]) => r.map((e) => e.id);
const run = (q: string, rel = false) => searchEvents(events, q, (e) => e, rel);

describe("searchEvents", () => {
  it("matches note, location and extras", () => {
    expect(ids(run("pünktlich"))).toEqual(["a"]);
    expect(ids(run("Festhalle"))).toEqual(["b"]);
    expect(ids(run("Bonusschießen"))).toEqual(["a"]);
    expect(ids(run("Köln"))).toEqual(["b"]);
  });

  it("tolerates typos and folds diacritics", () => {
    expect(ids(run("Vorstandssitzng"))).toEqual(["c"]);
    expect(ids(run("schutzenhaus"))).toEqual(["a"]);
    expect(ids(run("koln"))).toEqual(["b"]);
  });

  it("ranks name above note in relevance mode, input order in list mode", () => {
    expect(ids(run("Training", true))).toEqual(["a", "b"]);
    const reversed = [events[1], events[0]];
    expect(ids(searchEvents(reversed, "Training", (e) => e, true))).toEqual(["a", "b"]);
    expect(ids(searchEvents(reversed, "Training", (e) => e))).toEqual(["b", "a"]);
  });

  it("returns nothing for an empty query", () => {
    expect(run("  ")).toEqual([]);
  });
});

describe("recentOrUpcoming", () => {
  it("keeps events ending within 14 days back and all future ones", () => {
    const list = [
      { id: "old", date: "2026-09-01" },
      { id: "edge", date: "2026-09-16" },
      { id: "multi", date: "2026-09-01", dateEnd: "2026-09-20" },
      { id: "future", date: "2027-05-01" },
    ];
    expect(recentOrUpcoming(list, "2026-09-30").map((x) => x.id)).toEqual([
      "edge",
      "multi",
      "future",
    ]);
  });
});
