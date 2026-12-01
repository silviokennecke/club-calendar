import { useParams } from "react-router-dom";
import { useMyPermissions } from "./api";
import { can, canAnyCalendar, canAnyResource } from "./can";
import type { Scope } from "./scopes";

export interface CanOptions {
  /** Defaults to the `:clubId` of the route. */
  clubId?: string;
  /** Calendar scopes: defaults to the `:calendarId` of the route. */
  calendarId?: string | null;
  /** Resource scopes: defaults to the `:resourceId` of the route. */
  resourceId?: string | null;
}

/** Whether the signed-in user holds `scope` (for the calendar/resource scopes: on that subject). False while loading. */
export function useCan(scope: Scope, options: CanOptions = {}): boolean {
  const params = useParams();
  const perms = useMyPermissions(options.clubId ?? params.clubId).data;
  return can(perms, scope, {
    calendarId: options.calendarId === undefined ? params.calendarId : options.calendarId,
    resourceId: options.resourceId === undefined ? params.resourceId : options.resourceId,
  });
}

/** The scope on at least one calendar of the club. */
export function useCanAnyCalendar(scope: Scope, clubId?: string): boolean {
  const params = useParams();
  return canAnyCalendar(useMyPermissions(clubId ?? params.clubId).data, scope);
}

export function useCanAnyResource(scope: Scope, clubId?: string): boolean {
  const params = useParams();
  return canAnyResource(useMyPermissions(clubId ?? params.clubId).data, scope);
}

/** Deleting the club is a flag of the system role Admin, not a scope. */
export function useCanDeleteClub(clubId?: string): boolean {
  const params = useParams();
  return !!useMyPermissions(clubId ?? params.clubId).data?.canDeleteClub;
}
