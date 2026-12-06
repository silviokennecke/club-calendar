import { addDays, type IsoDate } from "@/lib/calendar";
import { rankByRelevance } from "@/lib/fuzzySearch";

/** The text fields every event search looks at; name outranks the rest. */
export interface SearchableEvent {
  name: string;
  note?: string | null;
  location?: (string | null | undefined)[];
  extras?: (string | null | undefined)[];
}

interface Row<T> {
  item: T;
  name: string;
  note: string;
  location: string;
  extras: string;
}

const join = (parts?: (string | null | undefined)[]) => (parts ?? []).filter(Boolean).join(" ");

/**
 * Fuzzy search over name, note, location and extras. Returns matches in input
 * order, or best match first with `byRelevance` (ties keep input order).
 */
export function searchEvents<T>(
  items: readonly T[],
  query: string,
  toSearchable: (item: T) => SearchableEvent,
  byRelevance = false,
): T[] {
  const rows: Row<T>[] = items.map((item) => {
    const s = toSearchable(item);
    return {
      item,
      name: s.name,
      note: s.note ?? "",
      location: join(s.location),
      extras: join(s.extras),
    };
  });
  const ranked = rankByRelevance(rows, query, ["name", "note", "location", "extras"], {
    name: 3,
    note: 1,
    location: 1,
    extras: 1,
  });
  if (byRelevance) return ranked.map((r) => r.item);
  const hits = new Set(ranked);
  return rows.filter((r) => hits.has(r)).map((r) => r.item);
}

/** Search suggestions reach this many days into the past; the future is unlimited. */
export const SEARCH_SUGGESTION_PAST_DAYS = 14;

/** Events that end on or after `today` minus the suggestion window. */
export function recentOrUpcoming<T extends { date: string; dateEnd?: string | null }>(
  events: T[],
  today: IsoDate,
): T[] {
  const cutoff = addDays(today, -SEARCH_SUGGESTION_PAST_DAYS);
  return events.filter((ev) => (ev.dateEnd ?? ev.date).slice(0, 10) >= cutoff);
}
