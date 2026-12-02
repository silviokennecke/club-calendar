import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import CalendarPermissionsPage from "../CalendarPermissionsPage";
import { BASE, PATTERN, renderRoute } from "../../events/__tests__/testUtils";
import { mockApiGet } from "@/test/clubRole";
import { registry } from "@/test/scopeRegistry";
import type { ClubRole } from "@/lib/types";

const apiGet = vi.fn();
const apiPut = vi.fn();

vi.mock("@/lib/api", () => ({
  apiGet: (...a: unknown[]) => apiGet(...a),
  apiPut: (...a: unknown[]) => apiPut(...a),
}));

const route = `${PATTERN}/settings/permissions`;
const url = `${BASE}/settings/permissions`;

const roles = [
  {
    id: "r-kasse",
    name: "Kassenwart",
    system: false,
    systemKey: null,
    userCount: 2,
    scopes: [{ scope: "calendar.read", entityId: "k1" }],
    resolved: [],
    resolvedByEntity: {},
  },
];

function setup(role: ClubRole) {
  mockApiGet(
    apiGet,
    (path: string) => {
      if (path === "/api/clubs/c1/calendars/k1")
        return Promise.resolve({ id: "k1", clubId: "c1", name: "Schießbetrieb", timezone: null });
      if (path === "/api/permissions/scopes") return Promise.resolve(registry);
      if (path === "/api/clubs/c1/roles") return Promise.resolve(roles);
      return Promise.resolve([]);
    },
    role,
  );
  return renderRoute(route, url, <CalendarPermissionsPage />);
}

beforeEach(() => {
  apiGet.mockReset();
  apiPut.mockReset().mockResolvedValue(undefined);
});

describe("CalendarPermissionsPage", () => {
  it("shows the matrix of this calendar, the tab and saves an entry", async () => {
    setup("admin");
    const user = userEvent.setup();
    const cell = await screen.findByRole("checkbox", {
      name: "Termine bearbeiten, Rolle Kassenwart",
    });
    const tabs = screen.getByRole("navigation", { name: "Einstellungen des Kalenders" });
    expect(within(tabs).getByRole("link", { name: "Berechtigungen" })).toHaveAttribute(
      "aria-current",
      "page",
    );
    await user.click(cell);
    await user.click(screen.getByRole("button", { name: "Änderungen speichern" }));
    await waitFor(() =>
      expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/roles/r-kasse/scopes", {
        entries: [
          { scope: "calendar.read", entityId: "k1" },
          { scope: "calendar.events.write", entityId: "k1" },
        ],
      }),
    );
  });

  it("shows no matrix and no tab without club.permissions.manage", async () => {
    setup("editor");
    expect(await screen.findByText(/Rollen und Rechte können nur Mitglieder/)).toBeInTheDocument();
    expect(screen.queryByRole("table")).toBeNull();
    const tabs = screen.getByRole("navigation", { name: "Einstellungen des Kalenders" });
    expect(within(tabs).queryByRole("link", { name: "Berechtigungen" })).toBeNull();
    expect(apiGet).not.toHaveBeenCalledWith("/api/clubs/c1/roles");
  });
});
