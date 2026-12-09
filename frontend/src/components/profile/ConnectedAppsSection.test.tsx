import { beforeEach, describe, expect, it, vi } from "vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ConnectedAppsSection } from "./ConnectedAppsSection";

const apiGet = vi.fn();
const apiDelete = vi.fn();
vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  apiGet: (...a: unknown[]) => apiGet(...a),
  apiDelete: (...a: unknown[]) => apiDelete(...a),
}));
vi.mock("@/lib/auth-context", () => ({
  useAuth: () => ({ user: { dateFormat: "dd.MM.yyyy" } }),
}));

const grants = [
  {
    id: "g1",
    label: "Claude",
    claimedName: "Claude",
    redirectHost: "claude.ai",
    family: "claude",
    scopes: ["mcp:read", "mcp:write"],
    createdAt: "2026-10-01T10:00:00Z",
    lastUsedAt: "2026-10-20T10:00:00Z",
  },
  {
    id: "g2",
    label: null,
    claimedName: "Claude",
    redirectHost: "127.0.0.1",
    family: null,
    scopes: ["mcp:read"],
    createdAt: "2026-10-02T10:00:00Z",
    lastUsedAt: null,
  },
];

function renderSection() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={qc}>
      <ConnectedAppsSection />
    </QueryClientProvider>,
  );
}

let registration: unknown = { restricted: false, mcpUrl: "https://kalender.example/api/mcp" };

beforeEach(() => {
  vi.clearAllMocks();
  registration = { restricted: false, mcpUrl: "https://kalender.example/api/mcp" };
  apiGet.mockImplementation((path: string) =>
    path === "/api/auth/registration"
      ? registration instanceof Error
        ? Promise.reject(registration)
        : Promise.resolve(registration)
      : Promise.resolve(grants),
  );
  apiDelete.mockResolvedValue(undefined);
});

describe("ConnectedAppsSection", () => {
  it("lists grants with rights and last use", async () => {
    renderSection();
    expect(await screen.findByText("Claude")).toBeInTheDocument();
    expect(apiGet).toHaveBeenCalledWith("/api/auth/mcp-grants");
    expect(screen.getByText("Lesen und Entwürfe")).toBeInTheDocument();
    expect(screen.getByText("Nur lesen")).toBeInTheDocument();
    expect(screen.getByText(/Zuletzt genutzt am 20\.10\.2026/)).toBeInTheDocument();
    expect(screen.getByText(/Noch nie genutzt/)).toBeInTheDocument();
  });

  it("shows a self-declared name only as a claim", async () => {
    renderSection();
    expect(await screen.findByText("Unbekannte App (127.0.0.1)")).toBeInTheDocument();
    expect(screen.getAllByText(/Nennt sich „Claude“/)).toHaveLength(1);
    expect(screen.getByText("Claude", { selector: "strong" })).toBeInTheDocument();
  });

  it("shows an empty state", async () => {
    apiGet.mockImplementation((path: string) =>
      Promise.resolve(path === "/api/auth/registration" ? registration : []),
    );
    renderSection();
    expect(await screen.findByText("Keine verbundenen Apps")).toBeInTheDocument();
    await waitFor(() =>
      expect(screen.getByLabelText("MCP-Server-Adresse")).toHaveValue(
        "https://kalender.example/api/mcp",
      ),
    );
  });

  it("shows the MCP server address next to the intro", async () => {
    renderSection();
    await waitFor(() =>
      expect(screen.getByLabelText("MCP-Server-Adresse")).toHaveValue(
        "https://kalender.example/api/mcp",
      ),
    );
  });

  it("falls back to the API address without registration info", async () => {
    registration = new Error("x");
    renderSection();
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith("/api/auth/registration"));
    const field = screen.getByLabelText<HTMLInputElement>("MCP-Server-Adresse");
    expect(field.value).toMatch(/\/api\/mcp$/);
  });

  it("shows an error with retry", async () => {
    let failed = false;
    apiGet.mockImplementation((path: string) => {
      if (path === "/api/auth/registration") return Promise.resolve(registration);
      if (!failed) {
        failed = true;
        return Promise.reject(new Error("x"));
      }
      return Promise.resolve(grants);
    });
    renderSection();
    await userEvent.click(await screen.findByRole("button", { name: "Erneut versuchen" }));
    expect(await screen.findByText("Claude")).toBeInTheDocument();
  });

  it("revokes after confirmation", async () => {
    renderSection();
    await userEvent.click(await screen.findByRole("button", { name: "Claude trennen" }));
    const dialog = await screen.findByRole("alertdialog");
    expect(apiDelete).not.toHaveBeenCalled();
    await userEvent.click(within(dialog).getByRole("button", { name: "Trennen" }));
    await waitFor(() => expect(apiDelete).toHaveBeenCalledWith("/api/auth/mcp-grants/g1"));
  });
});
