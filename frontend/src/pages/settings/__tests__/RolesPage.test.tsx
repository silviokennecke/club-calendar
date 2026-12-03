import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import RolesPage from "../RolesPage";
import { CLUB_BASE, CLUB_PATTERN, renderRoute } from "../../events/__tests__/testUtils";
import { mockApiGet } from "@/test/clubRole";
import { registry } from "@/test/scopeRegistry";
import type { ClubRole } from "@/lib/types";

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();
const apiDelete = vi.fn();
const apiPut = vi.fn();

vi.mock("@/lib/api", () => ({
  apiGet: (...a: unknown[]) => apiGet(...a),
  apiPost: (...a: unknown[]) => apiPost(...a),
  apiPatch: (...a: unknown[]) => apiPatch(...a),
  apiDelete: (...a: unknown[]) => apiDelete(...a),
  apiPut: (...a: unknown[]) => apiPut(...a),
}));

const route = `${CLUB_PATTERN}/settings/roles`;
const url = `${CLUB_BASE}/settings/roles`;

function role(partial: Record<string, unknown>) {
  return {
    system: false,
    systemKey: null,
    userCount: 0,
    scopes: [],
    resolved: [],
    resolvedByEntity: {},
    ...partial,
  };
}

const roles = [
  role({ id: "s-admin", name: "Admin", system: true, systemKey: "admin", userCount: 1 }),
  role({ id: "s-editor", name: "Editor", system: true, systemKey: "editor", userCount: 3 }),
  role({ id: "s-viewer", name: "Viewer", system: true, systemKey: "viewer" }),
  role({ id: "s-member", name: "Member", system: true, systemKey: "member", userCount: 9 }),
  role({
    id: "r-kasse",
    name: "Kassenwart",
    userCount: 2,
    scopes: [
      { scope: "calendar.read", entityId: null },
      { scope: "calendar.events.write", entityId: "k1" },
    ],
  }),
  role({ id: "r-leer", name: "Leer" }),
];

function setup(userRole: ClubRole = "admin", startUrl = url) {
  mockApiGet(
    apiGet,
    (path: string) => {
      if (path === "/api/clubs/c1/roles") return Promise.resolve(roles);
      if (path === "/api/permissions/scopes") return Promise.resolve(registry);
      if (path.startsWith("/api/clubs/c1/calendars"))
        return Promise.resolve([
          { id: "k1", name: "Schießbetrieb" },
          { id: "k2", name: "Jugend" },
        ]);
      return Promise.resolve([]);
    },
    userRole,
  );
  return renderRoute(route, startUrl, <RolesPage />);
}

const box = (scope: string, roleName: string) =>
  screen.findByRole("checkbox", { name: `${scope}, Rolle ${roleName}` });

beforeEach(() => {
  apiGet.mockReset();
  apiPost.mockReset().mockResolvedValue({});
  apiPatch.mockReset().mockResolvedValue({});
  apiDelete.mockReset().mockResolvedValue({ ok: true });
  apiPut.mockReset().mockResolvedValue(undefined);
});

describe("RolesPage", () => {
  it("renders the matrix with groups, system roles read-only and the tab as current", async () => {
    setup();
    const matrix = await screen.findByRole("table");
    expect(within(matrix).getByRole("columnheader", { name: /Kassenwart/ })).toBeInTheDocument();
    expect(within(matrix).getByText("Verein")).toBeInTheDocument();
    expect(within(matrix).getByText("Kalender (alle Kalender)")).toBeInTheDocument();
    const adminCell = await box("Kalender ansehen", "Admin");
    expect(adminCell).toBeChecked();
    expect(adminCell).toBeDisabled();
    expect(await box("Entwürfe sehen", "Betrachter")).not.toBeChecked();
    expect(await box("Kalender ansehen", "Kassenwart")).toBeChecked();
    expect(await box("Kalender ansehen", "Kassenwart")).toBeEnabled();
    const tabs = screen.getByRole("navigation", { name: "Einstellungen des Vereins" });
    expect(within(tabs).getByRole("link", { name: "Rollen" })).toHaveAttribute(
      "aria-current",
      "page",
    );
  });

  it("checks and locks required scopes and releases them again", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await box("Termine bearbeiten", "Leer"));
    const drafts = await box("Entwürfe sehen", "Leer");
    expect(drafts).toBeChecked();
    expect(drafts).toBeDisabled();
    expect(drafts).toHaveAccessibleDescription("Benötigt für: Termine bearbeiten");
    expect(await box("Kalender ansehen", "Leer")).toBeDisabled();
    await user.click(await box("Termine bearbeiten", "Leer"));
    expect(await box("Entwürfe sehen", "Leer")).not.toBeChecked();
    expect(await box("Entwürfe sehen", "Leer")).toBeEnabled();
    expect(screen.queryByText("1 Rolle geändert")).not.toBeInTheDocument();
  });

  it("switches a whole group per role", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(
      await screen.findByRole("checkbox", {
        name: "Alle Rechte der Gruppe „Kalender (alle Kalender)“, Rolle Leer",
      }),
    );
    expect(await box("Kalender ansehen", "Leer")).toBeChecked();
    expect(await box("Kalendereinstellungen ändern", "Leer")).toBeChecked();
  });

  it("saves one PUT per changed role and keeps the per-entity entries", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await box("Termine bearbeiten", "Kassenwart"));
    await user.click(await box("Mitglieder sehen", "Leer"));
    expect(await screen.findByText("2 Rollen geändert")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Änderungen speichern" }));
    await waitFor(() => expect(apiPut).toHaveBeenCalledTimes(2));
    expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/roles/r-kasse/scopes", {
      entries: [
        { scope: "calendar.read", entityId: null },
        { scope: "calendar.events.write", entityId: null },
        { scope: "calendar.events.write", entityId: "k1" },
      ],
    });
    expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/roles/r-leer/scopes", {
      entries: [{ scope: "club.members.read", entityId: null }],
    });
    await waitFor(() => expect(screen.queryByText(/Rollen? geändert/)).not.toBeInTheDocument());
  });

  it("switches to the matrix of a single calendar and saves its entries per role", async () => {
    setup();
    const user = userEvent.setup();
    await screen.findByRole("table");
    await user.click(screen.getByRole("tab", { name: "Einzelner Kalender" }));
    const pick = await screen.findByLabelText("Kalender");
    expect(pick).toHaveValue("k1");
    expect(await box("Termine bearbeiten", "Kassenwart")).toBeChecked();
    await user.selectOptions(pick, "k2");
    expect(await box("Termine bearbeiten", "Kassenwart")).not.toBeChecked();
    expect(await box("Kalender ansehen", "Kassenwart")).toBeDisabled();
    await user.click(await box("Kalender ansehen", "Leer"));
    await user.click(screen.getByRole("button", { name: "Änderungen speichern" }));
    await waitFor(() => expect(apiPut).toHaveBeenCalledTimes(1));
    expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/roles/r-leer/scopes", {
      entries: [{ scope: "calendar.read", entityId: "k2" }],
    });
  });

  it("asks before leaving a mode with unsaved entity changes", async () => {
    setup();
    const user = userEvent.setup();
    await screen.findByRole("table");
    await user.click(screen.getByRole("tab", { name: "Einzelner Kalender" }));
    await user.click(await box("Kalender ansehen", "Leer"));
    await user.click(screen.getByRole("tab", { name: "Global" }));
    expect(await screen.findByRole("alertdialog")).toBeInTheDocument();
  });

  it("restores scope and entity from the URL and falls back to global", async () => {
    setup("admin", `${CLUB_BASE}/settings/roles?scope=calendar&entity=k2`);
    expect(await screen.findByLabelText("Kalender")).toHaveValue("k2");
    expect(screen.getByRole("tab", { name: "Einzelner Kalender" })).toHaveAttribute(
      "aria-selected",
      "true",
    );
  });

  it("treats an unknown scope as global", async () => {
    setup("admin", `${CLUB_BASE}/settings/roles?scope=bogus`);
    expect(await screen.findByRole("tab", { name: "Global" })).toHaveAttribute(
      "aria-selected",
      "true",
    );
  });

  it("discards changes", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await box("Kalender ansehen", "Leer"));
    await user.click(await screen.findByRole("button", { name: "Verwerfen" }));
    expect(await box("Kalender ansehen", "Leer")).not.toBeChecked();
    expect(apiPut).not.toHaveBeenCalled();
  });

  it("creates a role from a template and shows a duplicate name at the field", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "Rolle anlegen" }));
    const dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText(/Name/), "Schriftführer");
    await user.selectOptions(within(dialog).getByLabelText("Rechte übernehmen von"), "r-kasse");
    apiPost.mockRejectedValueOnce({ code: "duplicate_name" });
    await user.click(within(dialog).getByRole("button", { name: "Rolle anlegen" }));
    expect(
      await within(dialog).findAllByText("Eine Rolle mit diesem Namen gibt es schon."),
    ).not.toHaveLength(0);
    await user.click(within(dialog).getByRole("button", { name: "Rolle anlegen" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiPost).toHaveBeenLastCalledWith("/api/clubs/c1/roles", {
      name: "Schriftführer",
      scopes: roles[4].scopes,
    });
  });

  it("copies a system role as its minimal global scopes", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "Rolle anlegen" }));
    const dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText(/Name/), "Neu");
    await user.selectOptions(within(dialog).getByLabelText("Rechte übernehmen von"), "s-editor");
    await user.click(within(dialog).getByRole("button", { name: "Rolle anlegen" }));
    await waitFor(() => expect(apiPost).toHaveBeenCalled());
    expect(apiPost).toHaveBeenCalledWith("/api/clubs/c1/roles", {
      name: "Neu",
      scopes: [
        { scope: "club.members.read", entityId: null },
        { scope: "calendar.events.write", entityId: null },
      ],
    });
  });

  it("renames a role and reports the immutable system role", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "Rolle Kassenwart umbenennen" }));
    const dialog = await screen.findByRole("dialog");
    const input = within(dialog).getByLabelText(/Name/);
    await user.clear(input);
    await user.type(input, "Kasse");
    apiPatch.mockRejectedValueOnce({ code: "system_role_immutable" });
    await user.click(within(dialog).getByRole("button", { name: "Speichern" }));
    expect(
      await within(dialog).findAllByText("Systemrollen lassen sich nicht ändern."),
    ).not.toHaveLength(0);
    await user.click(within(dialog).getByRole("button", { name: "Speichern" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiPatch).toHaveBeenLastCalledWith("/api/clubs/c1/roles/r-kasse", { name: "Kasse" });
  });

  it("deletes a role after naming how many members hold it", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await screen.findByRole("button", { name: "Rolle Kassenwart löschen" }));
    const dialog = await screen.findByRole("alertdialog");
    expect(within(dialog).getByText("2 Mitglieder haben diese Rolle.")).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Rolle löschen" }));
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/clubs/c1/roles/r-kasse"));
  });

  it("shows a notice without club.permissions.manage and loads nothing", async () => {
    setup("editor");
    expect(await screen.findByText("Kein Zugriff")).toBeInTheDocument();
    expect(apiGet).not.toHaveBeenCalledWith("/api/clubs/c1/roles");
  });
});
