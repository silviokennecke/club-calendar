import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter, Outlet, Route, Routes, useLocation } from "react-router-dom";
import ResourceCalendarPage from "../ResourceCalendarPage";
import type { ShellData } from "@/components/layout/shellTypes";
import { permissionsForRole, seedPermissions } from "@/test/clubRole";
import type { ClubRole } from "@/lib/types";

const apiGet = vi.fn();
vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  apiGet: (...a: unknown[]) => apiGet(...a),
}));
vi.mock("@/lib/auth-context", () => ({
  useAuth: () => ({ user: { id: "u1", firstDayOfWeek: 1 } }),
}));

let shellCalendars: unknown[] = [];
let memberCals: unknown[] = [];

function shell(role: string): ShellData {
  return {
    clubs: [
      {
        id: "c1",
        name: "Verein",
        timezone: "Europe/Berlin",
        role,
        ...(role === "member" ? { calendars: memberCals } : {}),
      },
    ],
    calendars: shellCalendars,
    clubId: "c1",
    calendarId: null,
    userName: "Alex",
    onSelectClub: vi.fn(),
    onLogout: vi.fn(),
  } as unknown as ShellData;
}

function Probe() {
  const l = useLocation();
  return <p data-testid="loc">{l.pathname + l.search}</p>;
}

function renderPage(role: string, entry = "/clubs/c1/resources/r1/calendar?date=2026-10-08") {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const perms = permissionsForRole(role as ClubRole);
  if (role === "member") {
    // A plain member writes only where a role grants it, and sees busy time only.
    perms.calendars = Object.fromEntries(
      (memberCals as { id: string }[]).map((c) => [
        c.id,
        ["calendar.read", "calendar.events.write"],
      ]),
    ) as typeof perms.calendars;
    perms.resources = { r1: ["resource.calendar.read"] };
  }
  seedPermissions(client, "c1", role as ClubRole, perms);
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[entry]}>
        <Routes>
          <Route element={<Outlet context={shell(role)} />}>
            <Route
              path="/clubs/:clubId/resources/:resourceId/calendar"
              element={
                <>
                  <ResourceCalendarPage />
                  <Probe />
                </>
              }
            />
          </Route>
          <Route path="*" element={<Probe />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

const staffItem = {
  id: "e1",
  name: "Training",
  calendarId: "k1",
  calendarName: "Schießbetrieb",
  date: "2026-10-08",
  dateEnd: null,
  timeBegin: "19:00",
  timeEnd: "21:00",
  isAllDay: false,
  timezone: "Europe/Berlin",
  isDraft: false,
};
const busyItem = {
  calendarName: "Schießbetrieb",
  date: "2026-10-08",
  dateEnd: null,
  timeBegin: "19:00",
  timeEnd: "21:00",
  isAllDay: false,
  timezone: "Europe/Berlin",
};

let eventsResult: () => Promise<unknown>;
let listResult: unknown[];

beforeEach(() => {
  apiGet.mockReset();
  shellCalendars = [];
  memberCals = [];
  listResult = [{ id: "r1", name: "Schützenhaus", locationId: "loc1" }];
  eventsResult = () => Promise.resolve([staffItem]);
  apiGet.mockImplementation((path: string) => {
    if (path === "/api/clubs/c1/resources") return Promise.resolve(listResult);
    if (/\/api\/clubs\/c1\/resources\/r\d\/events/.test(path)) return eventsResult();
    return Promise.resolve([]);
  });
});

describe("ResourceCalendarPage", () => {
  it("shows event and calendar name for staff and requests the visible range", async () => {
    renderPage("editor");
    expect(await screen.findByRole("heading", { name: "Schützenhaus" })).toBeInTheDocument();
    const grid = await screen.findByRole("grid", { name: "Oktober 2026" });
    expect(await within(grid).findAllByText(/Training · Schießbetrieb/)).not.toHaveLength(0);
    const call = apiGet.mock.calls.map((c) => c[0] as string).find((p) => p.includes("/events"))!;
    expect(call).toMatch(/events\?from=2026-09-28&to=2026-11-0\d$/);
  });

  it("shows busy-only items as Belegt", async () => {
    eventsResult = () => Promise.resolve([busyItem]);
    renderPage("member");
    const grid = await screen.findByRole("grid", { name: "Oktober 2026" });
    expect(await within(grid).findAllByText(/Belegt · Schießbetrieb/)).not.toHaveLength(0);
    expect(screen.queryByText(/Training/)).not.toBeInTheDocument();
  });

  it("switches to the week view", async () => {
    renderPage("viewer");
    await screen.findByRole("grid", { name: "Oktober 2026" });
    await userEvent.click(screen.getByRole("link", { name: "Woche" }));
    expect(await screen.findByRole("heading", { name: /KW 41/ })).toBeInTheDocument();
  });

  it("shows the not-found state on resource_not_found", async () => {
    eventsResult = () => Promise.reject(Object.assign(new Error("nf"), { status: 404 }));
    listResult = [];
    renderPage("member");
    expect(await screen.findByText("Ressource nicht gefunden")).toBeInTheDocument();
  });

  it("switches to another resource by search and keeps view and date", async () => {
    listResult = [
      { id: "r1", name: "Schützenhaus" },
      { id: "r2", name: "Turnhalle" },
      { id: "r3", name: "Anbau", favorite: true },
    ];
    renderPage("editor", "/clubs/c1/resources/r1/calendar?view=week&date=2026-10-08");
    const input = await screen.findByRole("combobox", { name: "Ressource wechseln" });
    await waitFor(() => expect(input).toHaveValue("Schützenhaus"));
    await userEvent.clear(input);
    await userEvent.type(input, "turn");
    await userEvent.click(await screen.findByRole("option", { name: "Turnhalle" }));
    expect(screen.getByTestId("loc")).toHaveTextContent(
      "/clubs/c1/resources/r2/calendar?view=week&date=2026-10-08",
    );
  });

  it("hides the switcher when there is only one resource", async () => {
    renderPage("editor");
    await screen.findByRole("heading", { name: "Schützenhaus" });
    expect(screen.queryByRole("combobox")).not.toBeInTheDocument();
  });

  describe("create event", () => {
    const cal = (id: string, name: string, archivedAt: string | null = null) => ({
      id,
      name,
      archivedAt,
    });

    it("asks for the calendar and opens the form", async () => {
      shellCalendars = [cal("k1", "Schießbetrieb"), cal("k2", "Jugend"), cal("k3", "Alt", "x")];
      renderPage("editor");
      await screen.findByRole("grid", { name: "Oktober 2026" });
      await userEvent.click(screen.getByRole("button", { name: "Termin anlegen" }));
      const dialog = await screen.findByRole("dialog", { name: "Für welchen Kalender?" });
      const select = within(dialog).getByRole("combobox", { name: "Kalender" });
      expect(within(select).queryByRole("option", { name: "Alt" })).toBeNull();
      await userEvent.selectOptions(select, "k2");
      await userEvent.click(within(dialog).getByRole("button", { name: "Weiter" }));
      expect(screen.getByTestId("loc")).toHaveTextContent("/clubs/c1/calendars/k2/events/new/form");
    });

    it("skips the dialog with a single writable calendar", async () => {
      shellCalendars = [cal("k1", "Schießbetrieb")];
      renderPage("editor");
      await screen.findByRole("grid", { name: "Oktober 2026" });
      await userEvent.click(screen.getByRole("button", { name: "Termin anlegen" }));
      expect(screen.getByTestId("loc")).toHaveTextContent("/clubs/c1/calendars/k1/events/new/form");
      expect(screen.queryByRole("dialog")).toBeNull();
    });

    it("lets a plain member use only permitted calendars", async () => {
      memberCals = [cal("k9", "Mein Kalender")];
      shellCalendars = [cal("k1", "Schießbetrieb"), cal("k9", "Mein Kalender")];
      renderPage("member");
      await screen.findByRole("grid", { name: "Oktober 2026" });
      await userEvent.click(screen.getByRole("button", { name: "Termin anlegen" }));
      expect(screen.getByTestId("loc")).toHaveTextContent("/clubs/c1/calendars/k9/events/new/form");
    });

    it("hides the button without a writable calendar", async () => {
      renderPage("member");
      await screen.findByRole("grid", { name: "Oktober 2026" });
      expect(screen.queryByRole("button", { name: "Termin anlegen" })).toBeNull();
    });
  });
});
