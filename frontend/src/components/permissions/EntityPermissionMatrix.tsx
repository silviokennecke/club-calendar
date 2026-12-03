import { useEffect, useMemo, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { Banner, Button, Skeleton, Tag, UnsavedChangesDialog, toast } from "@/components/ui/shared";
import { apiPut } from "@/lib/api";
import {
  globalScopes,
  invalidateMyPermissions,
  roleDisplayName,
  rolesKey,
  sameScopes,
  useRoles,
  useScopeGraph,
  useScopeRegistry,
  type Role,
  type RoleScopeEntry,
  type Scope,
} from "@/lib/permissions";
import { useUnsavedChanges } from "@/lib/useUnsavedChanges";
import { PermissionCheck } from "./PermissionCheck";

interface EntityPermissionMatrixProps {
  clubId: string;
  level: "calendar" | "resource";
  /** The calendar or resource whose additional permissions are edited. */
  entityId: string;
  /** Warn before in-app navigation with unsaved changes (off when the host handles it). */
  guardNavigation?: boolean;
  onDirtyChange?: (dirty: boolean) => void;
}

const FIXED = { checked: true, locked: true } as const;
/** Cell state for select-all: globally granted cells count as selected but cannot be toggled. */
function stateOf(cell: unknown): { checked: boolean; locked: boolean } {
  return cell === "global" ? FIXED : (cell as { checked: boolean; locked: boolean });
}

type Drafts = Record<string, Record<string, Set<Scope>>>;

/**
 * Rights of all roles on ONE calendar or resource (rows = roles, columns = the scopes of the level).
 * Cells already granted globally or required by another scope of the entity are locked; the rest are
 * entity entries that add to the role's global rights. Drafts are kept per entity until saved.
 */
export function EntityPermissionMatrix({
  clubId,
  level,
  entityId,
  guardNavigation = true,
  onDirtyChange,
}: EntityPermissionMatrixProps) {
  const { t } = useTranslation();
  const qc = useQueryClient();
  const roles = useRoles(clubId);
  const registry = useScopeRegistry();
  const graph = useScopeGraph();
  const [drafts, setDrafts] = useState<Drafts>({});
  const [saving, setSaving] = useState(false);

  const list = roles.data;
  const scopes = useMemo(
    () => (registry.data?.scopes ?? []).filter((s) => s.level === level).map((s) => s.scope),
    [registry.data, level],
  );
  const scopeName = (s: Scope) => t(`permissions.scopes.${s}.name`);
  const roleName = (r: Role) => roleDisplayName(t, r, list);

  const changedRoles = useMemo(
    () => new Set(Object.values(drafts).flatMap((byRole) => Object.keys(byRole))),
    [drafts],
  );
  const dirty = changedRoles.size > 0;
  const guard = useUnsavedChanges(dirty && guardNavigation);
  useEffect(() => {
    onDirtyChange?.(dirty);
  }, [dirty, onDirtyChange]);
  useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);

  if (roles.isLoading || registry.isLoading || (!graph && !registry.isError)) {
    return (
      <div className="ap-stack" aria-busy="true">
        <p className="ap-sr" role="status">
          {t("permissions.loading")}
        </p>
        <Skeleton style={{ display: "block", height: 160 }} />
      </div>
    );
  }
  if (!list || !graph) {
    return (
      <Banner
        tone="danger"
        title={t("permissions.loadError.title")}
        action={
          <Button
            variant="secondary"
            icon="refresh"
            onClick={() => {
              void roles.refetch();
              void registry.refetch();
            }}
          >
            {t("permissions.loadError.retry")}
          </Button>
        }
      >
        {t("permissions.loadError.text")}
      </Banner>
    );
  }

  const target = t(`permissions.entity.target.${level}`);

  function globalOf(role: Role): Set<Scope> {
    const fixed = role.system
      ? (registry.data?.systemRoles.find((s) => s.systemKey === role.systemKey)?.scopes ??
        role.resolved)
      : [];
    return graph!.resolve([...fixed, ...globalScopes(role)]);
  }
  const savedOf = (role: Role) =>
    new Set(role.scopes.filter((e) => e.entityId === entityId).map((e) => e.scope));
  const explicitOf = (role: Role) => drafts[entityId]?.[role.id] ?? savedOf(role);

  function apply(updates: [Role, Set<Scope>][]) {
    setDrafts((d) => {
      const byRole = { ...(d[entityId] ?? {}) };
      for (const [role, next] of updates) {
        if (sameScopes(next, savedOf(role))) delete byRole[role.id];
        else byRole[role.id] = next;
      }
      const { [entityId]: _drop, ...rest } = d;
      void _drop;
      return Object.keys(byRole).length > 0 ? { ...rest, [entityId]: byRole } : rest;
    });
  }

  const rows = list.map((role) => {
    const global = globalOf(role);
    const explicit = explicitOf(role);
    const cells = new Map(
      scopes.map((s) => [s, global.has(s) ? ("global" as const) : graph.cell(s, explicit)]),
    );
    const editable = scopes.filter((s) => !global.has(s));
    return { role, global, explicit, cells, editable };
  });

  async function save() {
    const ids = [...changedRoles];
    setSaving(true);
    const results = await Promise.allSettled(
      ids.map((id) => {
        const role = list!.find((r) => r.id === id) as Role;
        const touched = Object.entries(drafts).filter(([, byRole]) => id in byRole);
        const touchedIds = new Set(touched.map(([entity]) => entity));
        const entries: RoleScopeEntry[] = [
          ...role.scopes.filter((e) => e.entityId === null || !touchedIds.has(e.entityId)),
          ...touched.flatMap(([entity, byRole]) =>
            [...byRole[id]].map((scope) => ({ scope, entityId: entity })),
          ),
        ];
        return apiPut<Role | undefined>(`/api/clubs/${clubId}/roles/${id}/scopes`, { entries });
      }),
    );
    const failed = new Set<string>();
    results.forEach((r, i) => {
      if (r.status === "rejected") failed.add(ids[i]);
      else if (r.value?.id) {
        qc.setQueryData<Role[]>(rolesKey(clubId), (old) =>
          old?.map((x) => (x.id === r.value?.id ? (r.value as Role) : x)),
        );
      }
    });
    setDrafts((d) =>
      Object.fromEntries(
        Object.entries(d)
          .map(([entity, byRole]) => [
            entity,
            Object.fromEntries(Object.entries(byRole).filter(([id]) => failed.has(id))),
          ])
          .filter(([, byRole]) => Object.keys(byRole).length > 0),
      ),
    );
    setSaving(false);
    if (failed.size === 0) toast.success(t("permissions.save.done"));
    else
      toast.error(
        t(failed.size === ids.length ? "permissions.save.failed" : "permissions.save.failedSome"),
      );
    void qc.invalidateQueries({ queryKey: rolesKey(clubId) });
    void invalidateMyPermissions(qc, clubId);
  }

  return (
    <div className="ap-stack">
      <div
        className="ap-matrix-scroll"
        role="region"
        tabIndex={0}
        aria-label={t("permissions.entity.caption")}
      >
        <table className="ap-matrix ap-matrix-entity">
          <caption className="ap-sr">{t("permissions.entity.caption")}</caption>
          <thead>
            <tr>
              <th scope="col">{t("permissions.entity.role")}</th>
              <th scope="col" className="ap-matrix-all">
                <span className="ap-sr">{t("permissions.entity.roleAll")}</span>
              </th>
              {scopes.map((scope) => {
                const open = rows.filter((r) => r.editable.includes(scope));
                const states = rows.map((r) => stateOf(r.cells.get(scope)));
                const all = states.length > 0 && states.every((c) => c.checked);
                const some = states.some((c) => c.checked);
                return (
                  <th key={scope} scope="col" title={t(`permissions.scopes.${scope}.description`)}>
                    <div className="ap-matrix-col">
                      <span>{scopeName(scope)}</span>
                      <PermissionCheck
                        checked={all}
                        indeterminate={some && !all}
                        disabled={open.every((r) => stateOf(r.cells.get(scope)).locked)}
                        label={t("permissions.entity.scopeLabel", { scope: scopeName(scope) })}
                        onChange={() =>
                          apply(
                            open.map((r) => [r.role, graph.setGroup(r.explicit, [scope], !all)]),
                          )
                        }
                      />
                    </div>
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => {
              const { role } = row;
              const open = row.editable.map((s) => stateOf(row.cells.get(s)));
              const states = scopes.map((s) => stateOf(row.cells.get(s)));
              const all = states.length > 0 && states.every((c) => c.checked);
              const some = states.some((c) => c.checked);
              const changed = role.id in (drafts[entityId] ?? {});
              return (
                <tr key={role.id}>
                  <th scope="row" data-changed={changed ? "true" : undefined}>
                    <b>{roleName(role)}</b>
                    <span className="t-cap t-muted">
                      {t("permissions.matrix.memberCount", { count: role.userCount })}
                    </span>
                    {changed && <Tag tone="brand">{t("permissions.matrix.changed")}</Tag>}
                  </th>
                  <td data-changed={changed ? "true" : undefined}>
                    <PermissionCheck
                      checked={all}
                      indeterminate={some && !all}
                      disabled={open.every((c) => c.locked)}
                      label={t("permissions.entity.roleLabel", { role: roleName(role) })}
                      onChange={() =>
                        apply([[role, graph.setGroup(row.explicit, row.editable, !all)]])
                      }
                    />
                  </td>
                  {scopes.map((scope) => {
                    const cell = row.cells.get(scope);
                    const label = t("permissions.matrix.cellLabel", {
                      scope: scopeName(scope),
                      role: roleName(role),
                    });
                    if (cell === "global") {
                      return (
                        <td key={scope} data-fixed="true">
                          <PermissionCheck
                            checked
                            disabled
                            label={label}
                            hint={t("permissions.entity.global", {
                              target,
                              source: t(
                                `permissions.entity.source.${role.system ? "system" : "custom"}`,
                              ),
                            })}
                          />
                        </td>
                      );
                    }
                    const state = cell as { checked: boolean; locked: boolean; reasons: Scope[] };
                    return (
                      <td key={scope} data-changed={changed ? "true" : undefined}>
                        <PermissionCheck
                          checked={state.checked}
                          disabled={state.locked}
                          label={label}
                          hint={
                            state.locked
                              ? t("permissions.matrix.requiredFor", {
                                  scopes: state.reasons.map(scopeName).join(", "),
                                })
                              : undefined
                          }
                          onChange={() => apply([[role, graph.toggle(row.explicit, scope)]])}
                        />
                      </td>
                    );
                  })}
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      {dirty && (
        <div className="ap-savebar" role="region" aria-label={t("permissions.save.submit")}>
          <span role="status">{t("permissions.save.changed", { count: changedRoles.size })}</span>
          <span className="ap-actions">
            <Button variant="secondary" onClick={() => setDrafts({})} disabled={saving}>
              {t("permissions.save.discard")}
            </Button>
            <Button onClick={() => void save()} loading={saving}>
              {t("permissions.save.submit")}
            </Button>
          </span>
        </div>
      )}
      {guardNavigation && <UnsavedChangesDialog {...guard.dialog} />}
    </div>
  );
}
