import Fuse from "fuse.js";

/** Lower-cases and strips diacritics so "Müller" and "muller" compare equal. */
function normalize(value: unknown): string {
  return String(value ?? "")
    .normalize("NFD")
    .replace(/\p{M}/gu, "")
    .toLowerCase();
}

/** 0 = a field starts with the query, 1 = contains it, 2 = loose fuzzy match only. */
function matchTier(values: string[], query: string): number {
  if (values.some((v) => v.startsWith(query))) return 0;
  if (values.some((v) => v.includes(query))) return 1;
  return 2;
}

function tierOf<T extends object>(
  item: T,
  keys: readonly (keyof T)[],
  primary: keyof T | undefined,
  q: string,
): number {
  if (primary === undefined) {
    return matchTier(
      keys.map((k) => normalize(item[k])),
      q,
    );
  }
  const first = matchTier([normalize(item[primary])], q);
  if (first < 2) return first;
  const rest = keys.filter((k) => k !== primary).map((k) => normalize(item[k]));
  return 2 + matchTier(rest, q);
}

/**
 * Returns the items that match `query` in one of `keys`, best match first.
 * Prefix matches rank above substring matches, which rank above loose fuzzy
 * matches (typos); within a tier the Fuse score decides, ties keep input order.
 * With `weights`, the highest-weighted key decides the tier first (a hit there
 * outranks hits in other keys) and the weights also steer the Fuse score.
 */
export function rankByRelevance<T extends object>(
  items: readonly T[],
  query: string,
  keys: readonly (keyof T)[],
  weights?: Partial<Record<keyof T, number>>,
): T[] {
  const q = normalize(query.trim());
  if (!q || keys.length === 0) return [];
  const primary = weights
    ? [...keys].sort((a, b) => (weights[b] ?? 1) - (weights[a] ?? 1))[0]
    : undefined;
  const fuse = new Fuse([...items], {
    keys: keys.map((k) => ({ name: k as string, weight: weights?.[k] ?? 1 })),
    includeScore: true,
    ignoreLocation: true,
    ignoreDiacritics: true,
    threshold: 0.35,
  });
  return fuse
    .search(q)
    .map((hit, index) => ({
      item: hit.item,
      score: hit.score ?? 1,
      index,
      tier: tierOf(hit.item, keys, primary, q),
    }))
    .sort((a, b) => a.tier - b.tier || a.score - b.score || a.index - b.index)
    .map((r) => r.item);
}
