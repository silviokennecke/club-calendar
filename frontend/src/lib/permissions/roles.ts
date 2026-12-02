import { useQuery } from "@tanstack/react-query";
import { apiGet } from "@/lib/api";
import type { Scope } from "./scopes";

export interface RoleScopeEntry {
  scope: Scope;
  /** Null = global (all calendars / resources), else one calendar or resource. */
  entityId: string | null;
}

/** A role of a club (`GET /api/clubs/:id/roles`). */
export interface Role {
  id: string;
  name: string;
  system: boolean;
  systemKey: "admin" | "editor" | "viewer" | "member" | null;
  userCount: number;
  /** Explicitly stored entries only. */
  scopes: RoleScopeEntry[];
  resolved: Scope[];
  resolvedByEntity: Record<string, Scope[]>;
}

export const rolesKey = (clubId: string) => ["roles", clubId] as const;

export function useRoles(clubId: string | undefined, enabled = true) {
  return useQuery<Role[]>({
    queryKey: rolesKey(clubId ?? ""),
    queryFn: () => apiGet<Role[]>(`/api/clubs/${clubId}/roles`),
    enabled: !!clubId && enabled,
  });
}

/** The global (all calendars / resources) explicit scopes of a role. */
export function globalScopes(role: Role): Set<Scope> {
  return new Set(role.scopes.filter((e) => e.entityId === null).map((e) => e.scope));
}

/** Body of `PUT …/scopes`: the edited global scopes plus the role's per-entity entries, which stay untouched. */
export function entriesWithGlobal(role: Role, global: Iterable<Scope>): RoleScopeEntry[] {
  return [
    ...[...global].map((scope) => ({ scope, entityId: null })),
    ...role.scopes.filter((e) => e.entityId !== null),
  ];
}

const SYSTEM_KEYS = ["admin", "editor", "viewer", "member"] as const;

/** Display name of a role: system roles use the translated name, custom roles their own. */
export function roleDisplayName(
  t: (key: string) => string,
  role: { id: string; name: string; system: boolean },
  roles?: ReadonlyArray<Role>,
): string {
  if (!role.system) return role.name;
  const key =
    roles?.find((r) => r.id === role.id)?.systemKey ??
    SYSTEM_KEYS.find((k) => k === role.name.toLowerCase());
  return key ? t(`permissions.systemRoles.${key}`) : role.name;
}
