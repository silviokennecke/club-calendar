import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import EventFormModal from "../EventFormModal";
import { BASE, PATTERN, groups, renderRoute } from "./testUtils";
import { mockApiGet } from "@/test/clubRole";

const apiGet = vi.fn();

vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  apiGet: (...a: unknown[]) => apiGet(...a),
}));

const locations = [
  { id: "l1", clubId: "c1", name: "Schützenhaus", street: "", zip: "", city: "", country: "" },
  { id: "l2", clubId: "c1", name: "Gasthof Linde", street: "", zip: "", city: "", country: "" },
];
let calendar: Record<string, unknown>;

beforeEach(() => {
  apiGet.mockReset();
  calendar = { id: "k1", clubId: "c1", name: "Kalender" };
  mockApiGet(apiGet, (path: string) => {
    if (path === "/api/clubs/c1/calendars/k1") return Promise.resolve(calendar);
    if (path.endsWith("/target-groups")) return Promise.resolve([...groups]);
    if (path.endsWith("/locations")) return Promise.resolve(locations);
    return Promise.resolve([]);
  });
});

function renderNew(query = "date=2026-10-14", state?: unknown) {
  return renderRoute(
    `${PATTERN}/events/new/form`,
    `${BASE}/events/new/form?${query}`,
    <EventFormModal />,
    state,
  );
}

describe("event form in a simplified calendar", () => {
  it("shows audiences, extras and badges in a normal calendar", async () => {
    renderNew();
    expect(await screen.findByLabelText(/^Name/)).toBeInTheDocument();
    expect(screen.getByText("Besonderheiten")).toBeInTheDocument();
    expect(screen.getByText("Zusatzangebote")).toBeInTheDocument();
    expect(screen.getByRole("group", { name: "Gruppen" })).toBeInTheDocument();
  });

  it("hides audiences, extras and badges", async () => {
    calendar.simplified = true;
    renderNew();
    expect(await screen.findByLabelText(/^Name/)).toBeInTheDocument();
    expect(screen.queryByText("Besonderheiten")).toBeNull();
    expect(screen.queryByText("Zusatzangebote")).toBeNull();
    expect(screen.queryByRole("group", { name: "Gruppen" })).toBeNull();
  });

  it("hides the notice audiences too", async () => {
    calendar.simplified = true;
    renderNew("type=notice&date=2026-10-14");
    expect(await screen.findByLabelText(/^Name/)).toBeInTheDocument();
    expect(screen.queryByRole("group", { name: "Gruppen" })).toBeNull();
  });
});

describe("default place of a calendar", () => {
  it("preselects the default place for a new event", async () => {
    calendar.defaultLocationId = "l2";
    renderNew();
    expect(await screen.findByRole("combobox", { name: /^Ort/ })).toHaveValue("Gasthof Linde");
  });

  it("prefers the place passed from a resource calendar over the default", async () => {
    calendar.defaultLocationId = "l2";
    renderNew("date=2026-10-14", { locationId: "l1" });
    expect(await screen.findByRole("combobox", { name: /^Ort/ })).toHaveValue("Schützenhaus");
  });

  it("leaves the place empty without a default", async () => {
    calendar.defaultLocationId = null;
    renderNew();
    expect(await screen.findByRole("combobox", { name: /^Ort/ })).toHaveValue("");
  });

  it("has no place field for notices", async () => {
    calendar.defaultLocationId = "l2";
    renderNew("type=notice&date=2026-10-14");
    expect(await screen.findByLabelText(/^Name/)).toBeInTheDocument();
    expect(screen.queryByRole("combobox", { name: /^Ort/ })).toBeNull();
  });
});
