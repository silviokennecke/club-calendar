import { useQuery, type QueryClient } from "@tanstack/react-query";
import { apiGet } from "@/lib/api";
import type { Scope, ScopeLevel } from "./scopes";

/** Resolved own permissions in one club (`GET /api/clubs/:id/my-permissions`). */
export interface MyPermissions {
  clubScopes: Scope[];
  /** Calendar id => resolved scopes (global and per-calendar entries). */
  calendars: Record<string, Scope[]>;
  /** Resource id => resolved scopes. */
  resources: Record<string, Scope[]>;
  canDeleteClub: boolean;
  /** System roles held through assignments; a plain member has none. */
  systemRoles: ("admin" | "editor" | "viewer")[];
}

export interface ScopeRegistry {
  scopes: {
    scope: Scope;
    level: ScopeLevel;
    requires: Scope[];
    impliedCalendarScopes: Scope[];
  }[];
  systemRoles: {
    id: string;
    systemKey: "admin" | "editor" | "viewer" | "member";
    scopes: Scope[];
    canDeleteClub: boolean;
  }[];
}

export const myPermissionsKey = (clubId: string) => ["my-permissions", clubId] as const;
export const scopeRegistryKey = ["permission-scopes"] as const;

const PERMISSIONS_STALE_MS = 30_000;
const REGISTRY_STALE_MS = 10 * 60_000;

/** Own permissions per club; undefined while loading or failed (which means "no right"). */
export function useMyPermissions(clubId: string | undefined) {
  return useQuery<MyPermissions>({
    queryKey: myPermissionsKey(clubId ?? ""),
    queryFn: () => apiGet<MyPermissions>(`/api/clubs/${clubId}/my-permissions`),
    enabled: !!clubId,
    staleTime: PERMISSIONS_STALE_MS,
    retry: false,
  });
}

export function useScopeRegistry() {
  return useQuery<ScopeRegistry>({
    queryKey: scopeRegistryKey,
    queryFn: () => apiGet<ScopeRegistry>("/api/permissions/scopes"),
    staleTime: REGISTRY_STALE_MS,
  });
}

/** Call after anything that changes the own rights (role of a member, role matrix, membership). */
export function invalidateMyPermissions(qc: QueryClient, clubId?: string) {
  return qc.invalidateQueries({
    queryKey: clubId ? myPermissionsKey(clubId) : ["my-permissions"],
  });
}
