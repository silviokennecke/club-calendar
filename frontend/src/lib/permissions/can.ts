import type { MyPermissions } from "./api";
import { scopeLevel, type Scope } from "./scopes";

export interface ScopeSubject {
  calendarId?: string | null;
  resourceId?: string | null;
}

/** Pure check on loaded permissions; missing data or a missing subject id is always "no". */
export function can(
  perms: MyPermissions | undefined,
  scope: Scope,
  subject: ScopeSubject = {},
): boolean {
  if (!perms) return false;
  switch (scopeLevel(scope)) {
    case "club":
      return !!perms.clubScopes?.includes(scope);
    case "calendar":
      return !!subject.calendarId && !!perms.calendars?.[subject.calendarId]?.includes(scope);
    case "resource":
      return !!subject.resourceId && !!perms.resources?.[subject.resourceId]?.includes(scope);
  }
}

/** Any of the calendars carries the scope. */
export function canAnyCalendar(perms: MyPermissions | undefined, scope: Scope): boolean {
  return !!perms && Object.values(perms.calendars ?? {}).some((s) => s.includes(scope));
}

export function canAnyResource(perms: MyPermissions | undefined, scope: Scope): boolean {
  return !!perms && Object.values(perms.resources ?? {}).some((s) => s.includes(scope));
}

export function canAnyOf(perms: MyPermissions | undefined, scopes: readonly Scope[]): boolean {
  return scopes.some((s) => can(perms, s));
}
