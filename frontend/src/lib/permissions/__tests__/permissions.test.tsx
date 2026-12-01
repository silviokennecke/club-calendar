import type { ReactNode } from "react";
import { describe, expect, it, vi, beforeEach } from "vitest";
import { renderHook, waitFor } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { apiGet } from "@/lib/api";
import {
  can,
  canAnyCalendar,
  invalidateMyPermissions,
  useCan,
  useCanAnyCalendar,
  useCanDeleteClub,
  useScopeRegistry,
  type MyPermissions,
} from "..";

vi.mock("@/lib/api", () => ({ apiGet: vi.fn() }));

const perms: MyPermissions = {
  clubScopes: ["club.feeds.read", "club.locations.manage"],
  calendars: { k1: ["calendar.read", "calendar.events.write"], k2: ["calendar.read"] },
  resources: { r1: ["resource.calendar.read"] },
  canDeleteClub: true,
  systemRoles: ["editor"],
};

function setup(path = "/clubs/c1/calendars/k1") {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/clubs/:clubId/calendars/:calendarId" element={children} />
          <Route path="/clubs/:clubId" element={children} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  );
  return { qc, wrapper };
}

beforeEach(() => {
  vi.mocked(apiGet).mockReset();
  vi.mocked(apiGet).mockResolvedValue(perms);
});

describe("can helpers", () => {
  it("is false without data and without a subject", () => {
    expect(can(undefined, "club.feeds.read")).toBe(false);
    expect(can(perms, "calendar.read")).toBe(false);
    expect(can(perms, "resource.calendar.read")).toBe(false);
  });

  it("resolves club, calendar and resource scopes", () => {
    expect(can(perms, "club.feeds.read")).toBe(true);
    expect(can(perms, "club.feeds.manage")).toBe(false);
    expect(can(perms, "calendar.events.write", { calendarId: "k1" })).toBe(true);
    expect(can(perms, "calendar.events.write", { calendarId: "k2" })).toBe(false);
    expect(can(perms, "resource.calendar.read", { resourceId: "r1" })).toBe(true);
    expect(canAnyCalendar(perms, "calendar.events.write")).toBe(true);
    expect(canAnyCalendar(perms, "calendar.holidays.manage")).toBe(false);
  });
});

describe("hooks", () => {
  it("grants nothing while loading, then reads the route's club and calendar", async () => {
    const { wrapper } = setup();
    const { result } = renderHook(() => useCan("calendar.events.write"), { wrapper });
    expect(result.current).toBe(false);
    await waitFor(() => expect(result.current).toBe(true));
    expect(apiGet).toHaveBeenCalledWith("/api/clubs/c1/my-permissions");
  });

  it("takes explicit subjects and the any-calendar / delete checks", async () => {
    const { wrapper } = setup();
    const { result } = renderHook(
      () => ({
        k2: useCan("calendar.events.write", { calendarId: "k2" }),
        any: useCanAnyCalendar("calendar.events.write"),
        del: useCanDeleteClub(),
      }),
      { wrapper },
    );
    await waitFor(() => expect(result.current.any).toBe(true));
    expect(result.current).toEqual({ k2: false, any: true, del: true });
  });

  it("caches per club and refetches after invalidation", async () => {
    const { qc, wrapper } = setup("/clubs/c1");
    const { result } = renderHook(() => useCan("club.feeds.read"), { wrapper });
    await waitFor(() => expect(result.current).toBe(true));
    vi.mocked(apiGet).mockResolvedValue({ ...perms, clubScopes: [] });
    await invalidateMyPermissions(qc, "c1");
    await waitFor(() => expect(result.current).toBe(false));
    expect(apiGet).toHaveBeenCalledTimes(2);
  });

  it("is false when the request fails", async () => {
    vi.mocked(apiGet).mockRejectedValue(new Error("403"));
    const { wrapper } = setup();
    const { result } = renderHook(() => useCan("club.feeds.read"), { wrapper });
    await waitFor(() => expect(apiGet).toHaveBeenCalled());
    expect(result.current).toBe(false);
  });

  it("loads the scope registry", async () => {
    vi.mocked(apiGet).mockResolvedValue({ scopes: [], systemRoles: [] });
    const { wrapper } = setup();
    const { result } = renderHook(() => useScopeRegistry(), { wrapper });
    await waitFor(() => expect(result.current.data).toEqual({ scopes: [], systemRoles: [] }));
    expect(apiGet).toHaveBeenCalledWith("/api/permissions/scopes");
  });
});
