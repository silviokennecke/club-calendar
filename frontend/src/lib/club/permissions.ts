// Shape of the club payload, NOT rights: rights come from scopes (`@/lib/permissions`).
// A plain `member` (no system role) gets the club's `calendars` list in the club payload and has no
// club-wide calendar list, so the shell loads its calendars from there.
import type { Club, ClubRole, MemberCalendar } from "@/lib/types";

export const CLUB_ROLES: readonly ClubRole[] = ["member", "viewer", "editor", "admin"];

/** Role `member`: no system role; the shell takes its calendars from the club payload. */
export function isPlainMember(role: ClubRole | undefined | null): boolean {
  return role === "member";
}

/** Calendars a plain member may read (empty for every other role). */
export function memberCalendars(
  club: Pick<Club, "role" | "calendars"> | undefined,
): MemberCalendar[] {
  return isPlainMember(club?.role) ? (club?.calendars ?? []) : [];
}
