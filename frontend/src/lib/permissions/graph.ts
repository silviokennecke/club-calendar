import { useMemo } from "react";
import { useScopeRegistry, type ScopeRegistry } from "./api";
import type { Scope } from "./scopes";

export interface CellState {
  /** In the resolved set (explicit, required or implied). */
  checked: boolean;
  /** Held only through other scopes: cannot be switched off while they stay. */
  locked: boolean;
  /** The explicitly chosen scopes that bring it along. */
  reasons: Scope[];
}

/**
 * Dependency logic of the permission matrix (pure, orientation independent). Only explicit scopes are
 * stored; `requires` (transitive) and the calendar scopes implied by club scopes are resolved here.
 */
export function createScopeGraph(registry: ScopeRegistry) {
  const direct = new Map<Scope, Scope[]>();
  for (const s of registry.scopes) direct.set(s.scope, [...s.requires, ...s.impliedCalendarScopes]);

  const closures = new Map<Scope, Set<Scope>>();
  function closure(scope: Scope): Set<Scope> {
    const known = closures.get(scope);
    if (known) return known;
    const out = new Set<Scope>([scope]);
    const stack = [...(direct.get(scope) ?? [])];
    while (stack.length) {
      const next = stack.pop() as Scope;
      if (out.has(next)) continue;
      out.add(next);
      stack.push(...(direct.get(next) ?? []));
    }
    closures.set(scope, out);
    return out;
  }

  function resolve(explicit: Iterable<Scope>): Set<Scope> {
    const out = new Set<Scope>();
    for (const s of explicit) for (const c of closure(s)) out.add(c);
    return out;
  }

  function cell(scope: Scope, explicit: ReadonlySet<Scope>): CellState {
    const reasons = [...explicit].filter((e) => e !== scope && closure(e).has(scope));
    return {
      checked: explicit.has(scope) || reasons.length > 0,
      locked: reasons.length > 0,
      reasons,
    };
  }

  function toggle(explicit: ReadonlySet<Scope>, scope: Scope): Set<Scope> {
    const next = new Set(explicit);
    if (cell(scope, explicit).locked) return next;
    if (next.has(scope)) next.delete(scope);
    else next.add(scope);
    return next;
  }

  /** Switches a whole group on (adds what is missing) or off (removes what nothing else requires). */
  function setGroup(
    explicit: ReadonlySet<Scope>,
    scopes: readonly Scope[],
    on: boolean,
  ): Set<Scope> {
    const next = new Set(explicit);
    if (on) {
      for (const s of scopes) if (!cell(s, next).checked) next.add(s);
      return next;
    }
    let changed = true;
    while (changed) {
      changed = false;
      for (const s of scopes) {
        if (next.has(s) && !cell(s, next).locked) {
          next.delete(s);
          changed = true;
        }
      }
    }
    return next;
  }

  /** Drops scopes another scope of the set already brings along (what a copy or a system role needs to store). */
  function minimal(scopes: Iterable<Scope>): Set<Scope> {
    const all = new Set(scopes);
    return new Set([...all].filter((s) => ![...all].some((o) => o !== s && closure(o).has(s))));
  }

  return { resolve, cell, toggle, setGroup, minimal };
}

export type ScopeGraph = ReturnType<typeof createScopeGraph>;

export function useScopeGraph(): ScopeGraph | undefined {
  const registry = useScopeRegistry().data;
  return useMemo(() => (registry ? createScopeGraph(registry) : undefined), [registry]);
}

export function sameScopes(a: ReadonlySet<Scope>, b: ReadonlySet<Scope>): boolean {
  return a.size === b.size && [...a].every((s) => b.has(s));
}
