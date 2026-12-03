import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ClubPage from "../ClubPage";
import { ApiError } from "@/lib/api";
import { toast } from "sonner";
import { renderRoute } from "../events/__tests__/testUtils";
import { registry } from "@/test/scopeRegistry";
import { permissionsForRole } from "@/test/clubRole";
import type { ClubRole } from "@/lib/types";

const apiGet = vi.fn();
const apiGetWithTotal = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();
const apiPut = vi.fn();
const apiDelete = vi.fn();
const updateUser = vi.fn();

vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  apiGet: (...a: unknown[]) => apiGet(...a),
  apiGetWithTotal: (...a: unknown[]) => apiGetWithTotal(...a),
  apiPost: (...a: unknown[]) => apiPost(...a),
  apiPatch: (...a: unknown[]) => apiPatch(...a),
  apiPut: (...a: unknown[]) => apiPut(...a),
  apiDelete: (...a: unknown[]) => apiDelete(...a),
}));
vi.mock("@/lib/auth-context", () => ({
  useAuth: () => ({ user: { id: "u1", dateFormat: "dd.MM.yyyy" }, updateUser }),
}));

// Counters of GET /api/clubs/:id (delete dialog) and of the calendar list (rows, delete dialog)
const club = {
  id: "c1",
  name: "Schützenverein Waldblick",
  timezone: "Europe/Berlin",
  calendarCount: 2,
  archivedCalendarCount: 1,
  memberCount: 2,
  eventCount: 14,
  feedCount: 2,
  role: "admin",
};
let invitations: unknown[];
let members: {
  id: string;
  name: string;
  email: string;
  role: string;
  roles?: { id: string; name: string; system: boolean }[];
}[];

const systemRole = (key: "member" | "viewer" | "editor" | "admin", n: number) => ({
  id: `r-${key}`,
  name: key,
  system: true,
  systemKey: key,
  userCount: n,
  scopes: [],
  resolved: key === "admin" ? ["club.settings.edit", "club.members.read"] : ["club.members.read"],
  resolvedByEntity: {},
});
const clubRoles = [
  systemRole("member", 0),
  systemRole("viewer", 0),
  systemRole("editor", 1),
  systemRole("admin", 1),
  {
    id: "r-cash",
    name: "Kassenwart",
    system: false,
    systemKey: null,
    userCount: 0,
    scopes: [],
    resolved: ["club.members.read"],
    resolvedByEntity: {},
  },
];
let clubRole: string;
let calendars: Record<string, unknown>[];
let clubError: Error | null;
let clubList: unknown[];

/** Stand-in for the server side of `GET /api/clubs/c1/members` (search, role filter, page). */
function memberPage(path: string) {
  const params = new URL(path, "http://x").searchParams;
  const q = (params.get("q") ?? "").toLowerCase();
  const role = params.get("role");
  const perPage = Number(params.get("perPage") ?? 10);
  const page = Number(params.get("page") ?? 1);
  const matches = members.filter(
    (m) =>
      (!q || m.name.toLowerCase().includes(q) || m.email.toLowerCase().includes(q)) &&
      (!role || m.role === role),
  );
  return Promise.resolve({
    data: matches.slice((page - 1) * perPage, page * perPage),
    total: matches.length,
  });
}

function renderClub(tab?: "general" | "calendars" | "members" | "roles") {
  return renderRoute("/clubs/:clubId/*", `/clubs/c1/${tab ?? "general"}`, <ClubPage />);
}

beforeEach(() => {
  members = [
    {
      id: "u1",
      name: "Alex Beispiel",
      email: "alex@beispiel.de",
      role: "admin",
      roles: [{ id: "r-admin", name: "admin", system: true }],
    },
    {
      id: "u2",
      name: "Mara Sommer",
      email: "mara@beispiel.de",
      role: "editor",
      roles: [
        { id: "r-editor", name: "editor", system: true },
        { id: "r-cash", name: "Kassenwart", system: false },
      ],
    },
    { id: "u3", name: "Nora Neu", email: "nora@beispiel.de", role: "member", roles: [] },
  ];
  calendars = [
    { id: "k1", name: "Schießbetrieb 2026", timezone: null, eventCount: 12 },
    { id: "k2", name: "Jugend", timezone: "Europe/Vienna", eventCount: 1 },
    {
      id: "k0",
      name: "Saison 2025",
      archivedAt: "2026-01-15T10:00:00+00:00",
      eventCount: 1,
      feedCount: 1,
      exclusiveFeedCount: 0,
    },
  ];
  invitations = [];
  clubRole = "admin";
  clubError = null;
  clubList = [club];
  for (const fn of [apiGet, apiGetWithTotal, apiPost, apiPatch, apiPut, apiDelete, updateUser])
    fn.mockReset();
  updateUser.mockResolvedValue(true);
  apiGet.mockImplementation((path: string) => {
    if (path === "/api/clubs") return Promise.resolve(clubList);
    if (path === "/api/clubs/c1")
      return clubError ? Promise.reject(clubError) : Promise.resolve({ ...club, role: clubRole });
    if (path === "/api/clubs/c1/my-permissions")
      return Promise.resolve(permissionsForRole(clubRole as ClubRole));
    if (path === "/api/permissions/scopes") return Promise.resolve(registry);
    if (path === "/api/clubs/c1/roles") return Promise.resolve(clubRoles);
    if (path === "/api/clubs/c1/invitations") return Promise.resolve(invitations);
    // Single GET (delete dialog): fresh counters
    if (path === "/api/clubs/c1/calendars/k2")
      return Promise.resolve({
        ...calendars[1],
        eventCount: 3,
        feedCount: 3,
        exclusiveFeedCount: 1,
      });
    if (path.startsWith("/api/clubs/c1/calendars")) return Promise.resolve(calendars);
    return Promise.resolve([]);
  });
  apiGetWithTotal.mockImplementation((path: string) => memberPage(path));
  apiPost.mockResolvedValue({ id: "new", name: "Copy of Schießbetrieb 2026" });
  apiPatch.mockResolvedValue({});
  apiDelete.mockResolvedValue(undefined);
});

afterEach(() => {
  vi.restoreAllMocks();
});

describe("ClubPage", () => {
  it("shows name and zone on the general tab; members and calendars on their own tabs", async () => {
    renderClub();
    expect(
      await screen.findByRole("heading", { level: 1, name: "Verein verwalten" }),
    ).toBeInTheDocument();
    expect(
      await screen.findByText("Schützenverein Waldblick · Zeitzone Europe/Berlin"),
    ).toBeInTheDocument();
    expect(await screen.findByLabelText(/^Name des Vereins/)).toHaveValue(
      "Schützenverein Waldblick",
    );
    expect(screen.getByRole("tab", { name: "Allgemeines", selected: true })).toBeInTheDocument();
    expect(screen.queryByRole("table")).not.toBeInTheDocument();
  });

  it("offers the roles tab after members with the permissions scope", async () => {
    renderClub("roles");
    expect(await screen.findByRole("tab", { name: "Rollen", selected: true })).toBeVisible();
    const names = screen.getAllByRole("tab").map((t) => t.textContent);
    expect(names.slice(0, 4)).toEqual(["Allgemeines", "Kalender", "Mitglieder", "Rollen"]);
    expect(await screen.findByRole("tab", { name: "Global" })).toBeInTheDocument();
  });

  it("hides the roles tab without club.permissions.manage", async () => {
    clubRole = "editor";
    renderClub();
    await screen.findByRole("tab", { name: "Allgemeines" });
    expect(screen.queryByRole("tab", { name: "Rollen" })).not.toBeInTheDocument();
  });

  it("lists members on the members tab", async () => {
    renderClub("members");
    expect(await screen.findByRole("tab", { name: "Mitglieder", selected: true })).toBeVisible();
    const table = await screen.findByRole("table", { name: "Mitglieder des Vereins (3)" });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(4);
    // The current user is marked in words and can leave; others can be removed.
    expect(within(rows[1]).getByText("Du")).toBeInTheDocument();
    expect(
      within(rows[1]).getByRole("button", { name: "Verein Schützenverein Waldblick verlassen" }),
    ).toBeInTheDocument();
    expect(
      within(rows[2]).getByRole("button", { name: "Mara Sommer entfernen" }),
    ).toBeInTheDocument();
  });

  describe("members: server-side paging, search and role filter", () => {
    beforeEach(() => {
      members = Array.from({ length: 23 }, (_, i) => ({
        id: i === 0 ? "u1" : `x${i}`,
        name: `Person ${String(i).padStart(2, "0")}`,
        email: `p${i}@beispiel.de`,
        role: i === 0 ? "admin" : i % 5 === 0 ? "member" : "viewer",
      }));
    });

    const lastMembersUrl = () =>
      String(apiGetWithTotal.mock.calls.at(-1)?.[0]).replace("/api/clubs/c1/members?", "");

    it("asks for one page only and pages forward", async () => {
      renderClub("members");
      const table = await screen.findByRole("table", { name: "Mitglieder des Vereins (23)" });
      expect(within(table).getAllByRole("row")).toHaveLength(11);
      expect(apiGet).not.toHaveBeenCalledWith(expect.stringContaining("/members"));
      expect(screen.getByText("Seite 1 von 3 (23 Einträge)")).toBeInTheDocument();
      await userEvent.click(screen.getByRole("button", { name: "Weiter" }));
      expect(await screen.findByText("Seite 2 von 3 (23 Einträge)")).toBeInTheDocument();
      expect(lastMembersUrl()).toContain("page=2");
      expect(await screen.findByText("Person 10")).toBeInTheDocument();
    });

    it("searches with a debounce and returns to page 1", async () => {
      renderClub("members");
      await screen.findByRole("table", { name: /Mitglieder des Vereins/ });
      await userEvent.click(screen.getByRole("button", { name: "Weiter" }));
      await screen.findByText("Seite 2 von 3 (23 Einträge)");
      await userEvent.type(screen.getByRole("searchbox", { name: "Mitglieder durchsuchen" }), "p2");
      await waitFor(() => expect(lastMembersUrl()).toContain("q=p2"));
      expect(lastMembersUrl()).toContain("page=1");
      expect(
        await screen.findByRole("table", { name: "Mitglieder des Vereins (4)" }),
      ).toBeVisible();
      expect(screen.queryByRole("navigation", { name: "Seiten" })).not.toBeInTheDocument();
    });

    it("filters by role and shows a no-match state", async () => {
      renderClub("members");
      await screen.findByRole("table", { name: /Mitglieder des Vereins/ });
      await userEvent.selectOptions(screen.getByLabelText("Nach Rolle filtern"), "member");
      await waitFor(() => expect(lastMembersUrl()).toContain("role=member"));
      expect(
        await screen.findByRole("table", { name: "Mitglieder des Vereins (4)" }),
      ).toBeVisible();
      await userEvent.type(
        screen.getByRole("searchbox", { name: "Mitglieder durchsuchen" }),
        "zzz",
      );
      expect(await screen.findByText("Keine Treffer")).toBeInTheDocument();
    });
  });

  it("switches tabs and lists calendars incl. archived on the calendars tab", async () => {
    renderClub();
    await userEvent.click(await screen.findByRole("tab", { name: "Kalender" }));
    expect(screen.queryByLabelText(/^Name des Vereins/)).not.toBeInTheDocument();
    // Rows name the number of events (design: Club "n Termine"), not the zone
    expect(await screen.findByText("12 Termine")).toBeInTheDocument();
    expect(screen.getByText("1 Termin")).toBeInTheDocument();
    expect(screen.queryByText("Zeitzone Europe/Vienna")).not.toBeInTheDocument();
    const archived = screen.getByRole("list", { name: "Archivierte Kalender" });
    expect(within(archived).getByText("Saison 2025")).toBeInTheDocument();
    expect(within(archived).getByText("Archiviert", { selector: ".ap-badge" })).toBeInTheDocument();
    expect(within(archived).getByText("Archiviert am 15.01.2026")).toBeInTheDocument();
    expect(
      within(archived).getByRole("link", { name: "Kalender Saison 2025 ansehen" }),
    ).toHaveAttribute("href", "/clubs/c1/calendars/k0");
  });

  it("changes the feed self-join setting (admins only)", async () => {
    const user = userEvent.setup();
    renderClub();
    const internal = await screen.findByRole("radio", { name: /Nur über vereinsinterne Feeds/ });
    expect(internal).toBeChecked();
    await user.click(screen.getByRole("radio", { name: /Auch über öffentliche Feeds/ }));
    await waitFor(() =>
      expect(apiPatch).toHaveBeenCalledWith("/api/clubs/c1", { feedSignup: "public" }),
    );
  });

  it("renames the club and validates an empty name", async () => {
    const user = userEvent.setup();
    renderClub("general");
    const name = await screen.findByLabelText(/^Name des Vereins/);
    await user.clear(name);
    await user.click(screen.getByRole("button", { name: "Namen speichern" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Bitte gib einen Namen für den Verein ein.",
    );
    expect(apiPatch).not.toHaveBeenCalled();
    await user.type(name, "  Neuer Name{Enter}");
    await waitFor(() =>
      expect(apiPatch).toHaveBeenCalledWith("/api/clubs/c1", { name: "Neuer Name" }),
    );
  });

  it("invites by e-mail with a neutral message and clears the field", async () => {
    const success = vi.spyOn(toast, "success");
    const user = userEvent.setup();
    renderClub("members");
    await user.type(await screen.findByLabelText(/^E-Mail-Adresse/), "jonas@beispiel.de");
    await user.click(screen.getByRole("button", { name: "Einladung senden" }));
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/invitations", {
        email: "jonas@beispiel.de",
        role: "editor",
      }),
    );
    await waitFor(() => expect(screen.getByLabelText(/^E-Mail-Adresse/)).toHaveValue(""));
    // never says whether the address has an account
    expect(success).toHaveBeenCalledWith(
      "Wenn jonas@beispiel.de eingeladen werden kann, wurde eine Einladung verschickt.",
    );
    expect(apiPost).not.toHaveBeenCalledWith("/api/clubs/c1/members", expect.anything());
  });

  it("explains invalid and duplicate addresses, quota and rate limits", async () => {
    const user = userEvent.setup();
    renderClub("members");
    const field = await screen.findByLabelText(/^E-Mail-Adresse/);
    const send = screen.getByRole("button", { name: "Einladung senden" });

    await user.click(send);
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Bitte gib eine E-Mail-Adresse ein.",
    );

    await user.type(field, "kein-mail");
    await user.click(send);
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Bitte gib eine gültige E-Mail-Adresse ein.",
    );

    await user.clear(field);
    await user.type(field, "MARA@beispiel.de");
    await user.click(send);
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Diese Person ist schon Mitglied im Verein.",
    );
    expect(apiPost).not.toHaveBeenCalled();

    apiPost.mockRejectedValue(new ApiError("x", 422, "quota_exceeded"));
    await user.clear(field);
    await user.type(field, "viele@beispiel.de");
    await user.click(send);
    expect(await screen.findByRole("alert")).toHaveTextContent("so viele Einladungen offen");
    expect(field).toHaveAccessibleDescription(/so viele Einladungen offen/);
    expect(field).toHaveValue("viele@beispiel.de");

    apiPost.mockRejectedValue(new ApiError("x", 429, "rate_limited"));
    await user.click(send);
    expect(await screen.findByRole("alert")).toHaveTextContent("Zu viele Einladungen");
  });

  it("lists open invitations: both can be sent again", async () => {
    invitations = [
      {
        id: "i1",
        email: "offen@beispiel.de",
        status: "pending",
        invitedByName: "Alex Beispiel",
        createdAt: "2026-10-10T10:00:00+00:00",
        expiresAt: "2026-10-24T10:00:00+00:00",
      },
      {
        id: "i2",
        email: "alt@beispiel.de",
        status: "expired",
        invitedByName: null,
        createdAt: "2026-09-01T10:00:00+00:00",
        expiresAt: "2026-09-15T10:00:00+00:00",
      },
    ];
    const user = userEvent.setup();
    renderClub("members");
    const table = await screen.findByRole("table", { name: "Offene Einladungen (2)" });
    const pending = within(within(table).getByText("offen@beispiel.de").closest("tr")!);
    expect(pending.getByText("Offen bis 24.10.2026")).toBeInTheDocument();
    expect(
      pending.getByRole("button", { name: "Einladung an offen@beispiel.de erneut senden" }),
    ).toBeInTheDocument();
    const expired = within(within(table).getByText("alt@beispiel.de").closest("tr")!);
    expect(expired.getByText("Abgelaufen")).toBeInTheDocument();
    await user.click(
      expired.getByRole("button", { name: "Einladung an alt@beispiel.de erneut senden" }),
    );
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/invitations/i2/resend", {}),
    );
  });

  it("shows a toast when sending again is rate limited", async () => {
    invitations = [
      {
        id: "i1",
        email: "offen@beispiel.de",
        status: "pending",
        invitedByName: null,
        createdAt: "2026-10-10T10:00:00+00:00",
        expiresAt: "2026-10-24T10:00:00+00:00",
      },
    ];
    apiPost.mockRejectedValue(new ApiError("x", 429, "rate_limited"));
    const error = vi.spyOn(toast, "error");
    const user = userEvent.setup();
    renderClub("members");
    await user.click(
      await screen.findByRole("button", { name: "Einladung an offen@beispiel.de erneut senden" }),
    );
    await waitFor(() => expect(error).toHaveBeenCalledWith(expect.stringContaining("Zu viele")));
  });

  it("revokes an invitation only after confirming", async () => {
    invitations = [
      {
        id: "i1",
        email: "offen@beispiel.de",
        status: "pending",
        invitedByName: null,
        createdAt: "2026-10-10T10:00:00+00:00",
        expiresAt: "2026-10-24T10:00:00+00:00",
      },
    ];
    const user = userEvent.setup();
    renderClub("members");
    await user.click(
      await screen.findByRole("button", { name: "Einladung an offen@beispiel.de widerrufen" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: "Einladung an offen@beispiel.de widerrufen?",
    });
    expect(apiDelete).not.toHaveBeenCalled();
    await user.click(within(dialog).getByRole("button", { name: "Einladung widerrufen" }));
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1/invitations/i1"));
  });

  it("shows no invitation list without open invitations", async () => {
    renderClub("members");
    await screen.findByLabelText(/^E-Mail-Adresse/);
    expect(screen.queryByRole("heading", { name: "Offene Einladungen" })).not.toBeInTheDocument();
  });

  it("removes a member only after confirming and names the consequence", async () => {
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Mara Sommer entfernen" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Mara Sommer entfernen?" });
    expect(dialog).toHaveTextContent("Ihr Konto bleibt bestehen.");
    expect(apiDelete).not.toHaveBeenCalled();
    await user.click(within(dialog).getByRole("button", { name: "Abbrechen" }));
    expect(apiDelete).not.toHaveBeenCalled();

    await user.click(screen.getByRole("button", { name: "Mara Sommer entfernen" }));
    await user.click(
      within(await screen.findByRole("alertdialog")).getByRole("button", {
        name: "Mitglied entfernen",
      }),
    );
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1/members/u2"));
  });

  it("disables leaving for the only member and explains why", async () => {
    members = [members[0]];
    renderClub("members");
    expect(await screen.findByRole("button", { name: /Verein .* verlassen/ })).toBeDisabled();
    expect(screen.getByText(/Du bist das einzige Mitglied/)).toBeInTheDocument();
  });

  it("explains a refused removal of the last member (422 last_member)", async () => {
    apiDelete.mockRejectedValue(new ApiError("last", 422, "last_member"));
    const error = vi.spyOn(toast, "error");
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Mara Sommer entfernen" }));
    await user.click(
      within(await screen.findByRole("alertdialog")).getByRole("button", {
        name: "Mitglied entfernen",
      }),
    );
    await waitFor(() =>
      expect(error).toHaveBeenCalledWith(expect.stringContaining("letzte Mitglied")),
    );
  });

  it("treats a member someone else removed meanwhile (404 member_not_found) as removed", async () => {
    apiDelete.mockRejectedValue(new ApiError("Member not found", 404, "member_not_found"));
    const success = vi.spyOn(toast, "success");
    const error = vi.spyOn(toast, "error");
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Mara Sommer entfernen" }));
    members = [members[0]];
    await user.click(
      within(await screen.findByRole("alertdialog")).getByRole("button", {
        name: "Mitglied entfernen",
      }),
    );
    await waitFor(() =>
      expect(success).toHaveBeenCalledWith("Mara Sommer wurde aus dem Verein entfernt."),
    );
    await waitFor(() =>
      expect(
        screen.queryByRole("button", { name: "Mara Sommer entfernen" }),
      ).not.toBeInTheDocument(),
    );
    expect(error).not.toHaveBeenCalled();
  });

  it("reports other failures of removing a member", async () => {
    apiDelete.mockRejectedValue(new ApiError("Forbidden", 403));
    const error = vi.spyOn(toast, "error");
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Mara Sommer entfernen" }));
    await user.click(
      within(await screen.findByRole("alertdialog")).getByRole("button", {
        name: "Mitglied entfernen",
      }),
    );
    await waitFor(() =>
      expect(error).toHaveBeenCalledWith(
        "Das Mitglied konnte nicht entfernt werden. Bitte versuche es erneut.",
      ),
    );
  });

  it("leaving the club removes yourself and goes to the club picker", async () => {
    const user = userEvent.setup();
    renderClub("members");
    await user.click(
      await screen.findByRole("button", { name: "Verein Schützenverein Waldblick verlassen" }),
    );
    const dialog = await screen.findByRole("alertdialog", { name: "Verein verlassen?" });
    await user.click(within(dialog).getByRole("button", { name: "Verein verlassen" }));
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1/members/u1"));
    expect(await screen.findByTestId("location")).toHaveTextContent("/clubs?select=1");
    expect(updateUser).toHaveBeenCalledWith({ lastClubId: null, lastCalendarId: null });
  });

  it("creates a calendar from the inline form and stays on the page", async () => {
    const user = userEvent.setup();
    renderClub("calendars");
    const toggle = await screen.findByRole("button", { name: "Kalender anlegen", expanded: false });
    await user.click(toggle);
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    const form = screen.getByRole("form", { name: "Kalender anlegen" });
    await user.click(within(form).getByRole("button", { name: "Kalender anlegen" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Bitte gib einen Namen für den Kalender ein.",
    );
    await user.type(within(form).getByLabelText(/^Name des Kalenders/), "Schießbetrieb 2027");
    await user.click(within(form).getByRole("button", { name: "Kalender anlegen" }));
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/calendars", {
        name: "Schießbetrieb 2027",
      }),
    );
    await waitFor(() =>
      expect(screen.queryByRole("form", { name: "Kalender anlegen" })).not.toBeInTheDocument(),
    );
    expect(screen.queryByTestId("location")).not.toBeInTheDocument();
    await waitFor(() => expect(toggle).toHaveFocus());
  });

  it("duplicates a calendar, names the copy and stays on the page", async () => {
    const user = userEvent.setup();
    renderClub("calendars");
    await user.click(
      await screen.findByRole("button", { name: "Kalender Schießbetrieb 2026 duplizieren" }),
    );
    // The localized name goes with the POST (no rename afterwards)
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/calendars/k1/duplicate", {
        name: "Kopie von Schießbetrieb 2026",
      }),
    );
    expect(apiPatch).not.toHaveBeenCalled();
    expect(screen.queryByTestId("location")).not.toBeInTheDocument();
  });

  it("archives after confirming and restores an archived calendar", async () => {
    const user = userEvent.setup();
    renderClub("calendars");
    await user.click(await screen.findByRole("button", { name: "Kalender Jugend archivieren" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: "Kalender „Jugend“ archivieren?",
    });
    expect(dialog).toHaveTextContent(
      "Der Kalender wandert in die Liste der archivierten Kalender.",
    );
    expect(dialog).toHaveTextContent(
      "Der Kalender ist danach gesperrt: Niemand kann Termine anlegen, ändern oder löschen.",
    );
    expect(apiPost).not.toHaveBeenCalled();
    await user.click(within(dialog).getByRole("button", { name: "Kalender archivieren" }));
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/calendars/k2/archive", {}),
    );

    await user.click(screen.getByRole("button", { name: "Archivierung von Saison 2025 aufheben" }));
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/calendars/k0/unarchive", {}),
    );
  });

  it("deletes a calendar after confirming and names what is lost", async () => {
    const user = userEvent.setup();
    renderClub("calendars");
    await user.click(await screen.findByRole("button", { name: "Kalender Jugend löschen" }));
    const dialog = await screen.findByRole("alertdialog", { name: "Kalender „Jugend“ löschen?" });
    expect(dialog).toHaveTextContent("Der Kalender wird dauerhaft gelöscht.");
    await waitFor(() =>
      expect(dialog).toHaveTextContent(
        "Löscht den Kalender mit allen 3 Terminen unwiderruflich. 1 Feed, der nur diesen Kalender enthält, wird mit gelöscht; seine Adressen funktionieren danach nicht mehr. 2 weitere Feeds verlieren diesen Kalender, bleiben aber bestehen.",
      ),
    );
    // Counted by the backend: no event list is loaded
    expect(apiGet.mock.calls.some(([path]) => String(path).endsWith("/events"))).toBe(false);
    expect(apiDelete).not.toHaveBeenCalled();
    await user.click(within(dialog).getByRole("button", { name: "Kalender löschen" }));
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1/calendars/k2"));
    expect(screen.queryByTestId("location")).not.toBeInTheDocument();
  });

  it("uses its own wording for deleting an archived calendar (no restore afterwards)", async () => {
    const user = userEvent.setup();
    renderClub("calendars");
    await user.click(await screen.findByRole("button", { name: "Kalender Saison 2025 löschen" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: "Archivierten Kalender „Saison 2025“ löschen?",
    });
    expect(dialog).toHaveTextContent("Der archivierte Kalender wird dauerhaft gelöscht.");
    await waitFor(() =>
      expect(dialog).toHaveTextContent(
        "Löscht Saison 2025 mit allen Terminen unwiderruflich. Eine Wiederherstellung ist danach nicht mehr möglich. 1 weiterer Feed verliert diesen Kalender, bleibt aber bestehen.",
      ),
    );
    await user.click(within(dialog).getByRole("button", { name: "Kalender löschen" }));
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1/calendars/k0"));
  });

  it("names the club scope in general words while the counters are unknown", async () => {
    clubList = [club];
    const { eventCount: _events, feedCount: _feeds, ...withoutCounts } = club;
    apiGet.mockImplementation((path: string) =>
      path === "/api/clubs/c1"
        ? Promise.resolve(withoutCounts)
        : path === "/api/clubs/c1/my-permissions"
          ? Promise.resolve(permissionsForRole("admin"))
          : path === "/api/clubs/c1/invitations"
            ? Promise.resolve([])
            : Promise.resolve(path === "/api/clubs" ? clubList : calendars),
    );
    const user = userEvent.setup();
    renderClub("general");
    await user.click(await screen.findByRole("button", { name: "Verein löschen" }));
    expect(await screen.findByRole("alertdialog")).toHaveTextContent(
      "Löscht den Verein, alle Kalender, Termine, Feeds und Vorlagen unwiderruflich. Alle Mitglieder verlieren den Zugriff.",
    );
  });

  it("deletes the club only after typing its name", async () => {
    const user = userEvent.setup();
    renderClub("general");
    await user.click(await screen.findByRole("button", { name: "Verein löschen" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: "Verein „Schützenverein Waldblick“ löschen?",
    });
    // Scope from the club's counters (all calendars incl. archived ones)
    expect(dialog).toHaveTextContent(
      "Löscht den Verein mit 3 Kalendern, 14 Terminen und 2 Feeds sowie allen Vorlagen unwiderruflich. Alle Mitglieder verlieren den Zugriff.",
    );
    const confirm = within(dialog).getByRole("button", { name: "Verein löschen" });
    expect(confirm).toBeDisabled();
    await user.type(
      within(dialog).getByLabelText("Vereinsname zur Bestätigung eingeben"),
      "Schützenverein",
    );
    expect(confirm).toBeDisabled();
    await user.type(
      within(dialog).getByLabelText("Vereinsname zur Bestätigung eingeben"),
      " Waldblick",
    );
    expect(confirm).toBeEnabled();
    await user.click(confirm);
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1"));
    expect(await screen.findByTestId("location")).toHaveTextContent("/clubs");
  });

  it("explains an unknown club (404, or not in my list when the status is unreadable)", async () => {
    clubError = new Error("Failed to fetch");
    clubList = [];
    renderClub();
    expect(
      await screen.findByRole("heading", { name: "Verein nicht gefunden" }),
    ).toBeInTheDocument();
    expect(screen.getAllByRole("link", { name: "Zu allen Vereinen" })).toHaveLength(2);
  });

  it("offers a retry when the club cannot be loaded", async () => {
    clubError = new Error("API error 500");
    const user = userEvent.setup();
    renderClub();
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Der Verein konnte nicht geladen werden.",
    );
    clubError = null;
    await user.click(screen.getByRole("button", { name: "Erneut versuchen" }));
    expect(await screen.findByLabelText(/^Name des Vereins/)).toBeInTheDocument();
  });

  it("shows errors of the member and calendar lists separately", async () => {
    apiGet.mockImplementation((path: string) => {
      if (path === "/api/clubs/c1") return Promise.resolve(club);
      if (path === "/api/clubs/c1/my-permissions")
        return Promise.resolve(permissionsForRole("admin"));
      return Promise.reject(new Error("API error 500"));
    });
    apiGetWithTotal.mockRejectedValue(new Error("API error 500"));
    renderClub("members");
    expect(
      await screen.findByText("Die Mitglieder konnten nicht geladen werden."),
    ).toBeInTheDocument();
    expect(
      await screen.findByText("Die offenen Einladungen konnten nicht geladen werden."),
    ).toBeInTheDocument();
    expect(screen.getAllByRole("button", { name: "Erneut versuchen" })).toHaveLength(2);
    await userEvent.click(screen.getByRole("tab", { name: "Kalender" }));
    expect(
      await screen.findByText("Die Kalender konnten nicht geladen werden."),
    ).toBeInTheDocument();
  });

  it("shows all roles of a member as tags, plain members as Mitglied", async () => {
    renderClub("members");
    const mara = (await screen.findByText("Mara Sommer")).closest("tr")!;
    expect(within(mara).getByText("Bearbeiter")).toBeInTheDocument();
    expect(within(mara).getByText("Kassenwart")).toBeInTheDocument();
    const nora = screen.getByText("Nora Neu").closest("tr")!;
    expect(within(nora).getByText("Mitglied")).toBeInTheDocument();
  });

  it("admin picks several roles and saves them with roleIds", async () => {
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Rollen von Nora Neu bearbeiten" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByRole("checkbox", { name: /Mitglied/ })).toBeDisabled();
    await user.click(within(dialog).getByRole("checkbox", { name: /Betrachter/ }));
    await user.click(within(dialog).getByRole("checkbox", { name: /Kassenwart/ }));
    await user.click(within(dialog).getByRole("button", { name: "Rollen speichern" }));
    await waitFor(() =>
      expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/members/u3/roles", {
        roleIds: ["r-viewer", "r-cash"],
      }),
    );
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  });

  it("keeps the own admin role and refreshes permissions when saving own roles", async () => {
    const user = userEvent.setup();
    renderClub("members");
    await user.click(
      await screen.findByRole("button", { name: "Rollen von Alex Beispiel bearbeiten" }),
    );
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByRole("checkbox", { name: /Admin/ })).toBeChecked();
    await user.click(within(dialog).getByRole("checkbox", { name: /Bearbeiter/ }));
    await user.click(within(dialog).getByRole("button", { name: "Rollen speichern" }));
    await waitFor(() => expect(apiPut).toHaveBeenCalled());
    await waitFor(() =>
      expect(apiGet.mock.calls.filter(([p]) => p === "/api/clubs/c1/my-permissions").length).toBe(
        2,
      ),
    );
  });

  it("admin invites with a role", async () => {
    const user = userEvent.setup();
    renderClub("members");
    await user.type(await screen.findByLabelText(/^E-Mail-Adresse/), "neu@beispiel.de");
    await user.selectOptions(screen.getByLabelText("Rolle", { selector: "select" }), "admin");
    await user.click(screen.getByRole("button", { name: "Einladung senden" }));
    await waitFor(() =>
      expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/invitations", {
        email: "neu@beispiel.de",
        role: "admin",
      }),
    );
  });

  it("explains last_admin when removing the admin role is refused", async () => {
    apiPut.mockRejectedValue(new ApiError("x", 422, "last_admin"));
    const user = userEvent.setup();
    renderClub("members");
    await user.click(
      await screen.findByRole("button", { name: "Rollen von Alex Beispiel bearbeiten" }),
    );
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("checkbox", { name: /Admin/ }));
    await user.click(within(dialog).getByRole("button", { name: "Rollen speichern" }));
    expect(await within(dialog).findByText(/mindestens ein Admin/)).toBeInTheDocument();
  });

  it("shows forbidden when the server refuses the Admin role", async () => {
    apiPut.mockRejectedValue(new ApiError("x", 403, "forbidden"));
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Rollen von Nora Neu bearbeiten" }));
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("checkbox", { name: /Admin/ }));
    await user.click(within(dialog).getByRole("button", { name: "Rollen speichern" }));
    expect(await within(dialog).findByText(/nur Admins vergeben/)).toBeInTheDocument();
  });

  it("a role manager without Admin cannot add Admin but can still remove it", async () => {
    apiGet.mockImplementation((path: string) => {
      if (path === "/api/clubs/c1") return Promise.resolve({ ...club, role: "editor" });
      if (path === "/api/clubs/c1/my-permissions")
        return Promise.resolve({
          ...permissionsForRole("editor"),
          clubScopes: [...permissionsForRole("editor").clubScopes, "club.permissions.manage"],
        });
      if (path === "/api/clubs/c1/roles") return Promise.resolve(clubRoles);
      return Promise.resolve([]);
    });
    const user = userEvent.setup();
    renderClub("members");
    await user.click(await screen.findByRole("button", { name: "Rollen von Nora Neu bearbeiten" }));
    expect(
      within(await screen.findByRole("dialog")).getByRole("checkbox", { name: /Admin/ }),
    ).toBeDisabled();
    await user.click(screen.getByRole("button", { name: "Abbrechen" }));
    await user.click(screen.getByRole("button", { name: "Rollen von Alex Beispiel bearbeiten" }));
    expect(
      within(await screen.findByRole("dialog")).getByRole("checkbox", { name: /Admin/ }),
    ).toBeEnabled();
  });

  it("non-admins see roles read-only, no invite form and cannot remove others", async () => {
    clubRole = "editor";
    renderClub("members");
    const table = await screen.findByRole("table", { name: "Mitglieder des Vereins (3)" });
    expect(within(table).getByText("Bearbeiter")).toBeInTheDocument();
    expect(within(table).getByText("Admin")).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: /Rollen von .* bearbeiten/ }),
    ).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Mara Sommer entfernen" })).not.toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Verein Schützenverein Waldblick verlassen" }),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Einladung senden" })).not.toBeInTheDocument();
  });
});
