import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter } from "react-router-dom";
import { EntityPermissionMatrix } from "../EntityPermissionMatrix";
import { registry as baseRegistry } from "@/test/scopeRegistry";
import type { ScopeRegistry } from "@/lib/permissions";

const apiGet = vi.fn();
const apiPut = vi.fn();

vi.mock("@/lib/api", () => ({
  apiGet: (...a: unknown[]) => apiGet(...a),
  apiPut: (...a: unknown[]) => apiPut(...a),
}));

const registry: ScopeRegistry = {
  ...baseRegistry,
  scopes: [
    ...baseRegistry.scopes,
    { scope: "resource.calendar.read", level: "resource", requires: [], impliedCalendarScopes: [] },
    {
      scope: "resource.calendar.details",
      level: "resource",
      requires: ["resource.calendar.read"],
      impliedCalendarScopes: [],
    },
  ],
};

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
  role({ id: "s-admin", name: "Admin", system: true, systemKey: "admin" }),
  role({
    id: "s-member",
    name: "Member",
    system: true,
    systemKey: "member",
    scopes: [
      { scope: "calendar.read", entityId: "k1" },
      { scope: "calendar.settings.edit", entityId: "k2" },
      { scope: "resource.calendar.read", entityId: "r1" },
    ],
  }),
  role({
    id: "r-kasse",
    name: "Kassenwart",
    scopes: [
      { scope: "calendar.events.write", entityId: null },
      { scope: "calendar.settings.edit", entityId: "k1" },
      { scope: "calendar.read", entityId: "k2" },
    ],
  }),
  role({
    id: "r-verw",
    name: "Verwalter",
    scopes: [{ scope: "club.calendars.manage", entityId: null }],
  }),
];

function setup(level: "calendar" | "resource" = "calendar", entityId = "k1") {
  apiGet.mockImplementation((path: string) =>
    Promise.resolve(path === "/api/permissions/scopes" ? registry : roles),
  );
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <EntityPermissionMatrix clubId="c1" level={level} entityId={entityId} />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

const box = (scope: string, roleName: string) =>
  screen.findByRole("checkbox", { name: `${scope}, Rolle ${roleName}` });

beforeEach(() => {
  apiGet.mockReset();
  apiPut.mockReset().mockResolvedValue(undefined);
});

describe("EntityPermissionMatrix", () => {
  it("locks cells granted globally or by a system role and says why", async () => {
    setup();
    const admin = await box("Kalender ansehen", "Admin");
    expect(admin).toBeChecked();
    expect(admin).toBeDisabled();
    expect(admin).toHaveAccessibleDescription(
      "Gilt für alle Kalender (fest durch die Systemrolle)",
    );
    const own = await box("Entwürfe sehen", "Kassenwart");
    expect(own).toBeChecked();
    expect(own).toBeDisabled();
    expect(own).toHaveAccessibleDescription("Gilt für alle Kalender (globales Recht der Rolle)");
    // implied by club.calendars.manage
    expect(await box("Kalendereinstellungen ändern", "Verwalter")).toBeDisabled();
    expect(await box("Entwürfe sehen", "Verwalter")).toBeEnabled();
  });

  it("shows explicit entries of this entity as editable and ignores other entities", async () => {
    setup();
    const own = await box("Kalendereinstellungen ändern", "Kassenwart");
    expect(own).toBeChecked();
    expect(own).toBeEnabled();
    expect(await box("Kalender ansehen", "Mitglied")).toBeChecked();
    expect(await box("Kalendereinstellungen ändern", "Mitglied")).not.toBeChecked();
    expect(await box("Kalendereinstellungen ändern", "Mitglied")).toBeEnabled();
  });

  it("resolves dependencies per entity", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await box("Termine bearbeiten", "Mitglied"));
    const drafts = await box("Entwürfe sehen", "Mitglied");
    expect(drafts).toBeChecked();
    expect(drafts).toBeDisabled();
    expect(drafts).toHaveAccessibleDescription("Benötigt für: Termine bearbeiten");
    expect(await box("Kalender ansehen", "Mitglied")).toBeDisabled();
    await user.click(await box("Termine bearbeiten", "Mitglied"));
    expect(await box("Entwürfe sehen", "Mitglied")).not.toBeChecked();
    expect(screen.queryByText("1 Rolle geändert")).not.toBeInTheDocument();
  });

  it("lets a system role add rights for the entity and saves them with the other entries", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await box("Termine bearbeiten", "Mitglied"));
    expect(await screen.findByText("1 Rolle geändert")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Änderungen speichern" }));
    await waitFor(() => expect(apiPut).toHaveBeenCalledTimes(1));
    expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/roles/s-member/scopes", {
      entries: [
        { scope: "calendar.settings.edit", entityId: "k2" },
        { scope: "resource.calendar.read", entityId: "r1" },
        { scope: "calendar.read", entityId: "k1" },
        { scope: "calendar.events.write", entityId: "k1" },
      ],
    });
  });

  it("keeps global and foreign entity entries when an entry is removed", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(await box("Kalendereinstellungen ändern", "Kassenwart"));
    await user.click(screen.getByRole("button", { name: "Änderungen speichern" }));
    await waitFor(() => expect(apiPut).toHaveBeenCalledTimes(1));
    expect(apiPut).toHaveBeenCalledWith("/api/clubs/c1/roles/r-kasse/scopes", {
      entries: [
        { scope: "calendar.events.write", entityId: null },
        { scope: "calendar.read", entityId: "k2" },
      ],
    });
  });

  it("switches a whole role or a whole scope for the editable cells", async () => {
    setup();
    const user = userEvent.setup();
    await user.click(
      await screen.findByRole("checkbox", { name: "Alle ergänzbaren Rechte, Rolle Mitglied" }),
    );
    expect(await box("Kalendereinstellungen ändern", "Mitglied")).toBeChecked();
    expect(await box("Entwürfe sehen", "Mitglied")).toBeChecked();
    await user.click(screen.getByRole("button", { name: "Verwerfen" }));
    expect(await box("Entwürfe sehen", "Mitglied")).not.toBeChecked();
    await user.click(
      await screen.findByRole("checkbox", { name: "Entwürfe sehen für alle Rollen" }),
    );
    expect(await box("Entwürfe sehen", "Mitglied")).toBeChecked();
    expect(await box("Entwürfe sehen", "Verwalter")).toBeChecked();
    expect(await box("Entwürfe sehen", "Kassenwart")).toBeDisabled();
  });

  it("shows the resource scopes for a resource", async () => {
    setup("resource", "r1");
    expect(await box("Ressourcen-Kalender ansehen", "Mitglied")).toBeChecked();
    expect(await box("Belegung im Detail sehen", "Mitglied")).toBeEnabled();
    expect(screen.queryByRole("checkbox", { name: "Kalender ansehen, Rolle Mitglied" })).toBeNull();
  });

  it("shows checked, unchecked and mixed select-all states and selects all from mixed", async () => {
    setup();
    const user = userEvent.setup();
    const roleBox = () =>
      screen.findByRole("checkbox", { name: "Alle ergänzbaren Rechte, Rolle Mitglied" });
    // Mitglied has only "Kalender ansehen" on this entity: some, not all
    const mixed = (await roleBox()) as HTMLInputElement;
    expect(mixed.indeterminate).toBe(true);
    expect(mixed).toHaveAttribute("aria-checked", "mixed");
    await user.click(mixed);
    const all = (await roleBox()) as HTMLInputElement;
    expect(all.indeterminate).toBe(false);
    expect(all).toBeChecked();
    // column header: Verwalter still open -> mixed; selecting all checks it
    const col = (await screen.findByRole("checkbox", {
      name: "Entwürfe sehen für alle Rollen",
    })) as HTMLInputElement;
    expect(col.indeterminate).toBe(true);
    await user.click(col);
    expect(
      (await screen.findByRole("checkbox", {
        name: "Entwürfe sehen für alle Rollen",
      })) as HTMLInputElement,
    ).toBeChecked();
  });
});
