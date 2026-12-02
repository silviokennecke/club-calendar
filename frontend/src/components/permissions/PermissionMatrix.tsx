import type { ReactNode } from "react";
import { useTranslation } from "react-i18next";
import type { Scope, ScopeGraph, ScopeLevel } from "@/lib/permissions";
import { Tag } from "@/components/ui/shared";
import { PermissionCheck } from "./PermissionCheck";

export interface MatrixGroup {
  level: ScopeLevel;
  scopes: Scope[];
}

export interface MatrixColumn {
  id: string;
  name: string;
  subtitle?: string;
  /** Read-only column showing a fixed resolved set (system roles). */
  fixed?: ReadonlySet<Scope>;
  /** Explicitly chosen scopes of an editable column. */
  explicit: ReadonlySet<Scope>;
  changed?: boolean;
  actions?: ReactNode;
}

interface PermissionMatrixProps {
  graph: ScopeGraph;
  groups: MatrixGroup[];
  columns: MatrixColumn[];
  onChange: (columnId: string, next: Set<Scope>) => void;
}

/**
 * Rights matrix: rows = scopes in level groups, columns = roles. The dependency logic lives in
 * `ScopeGraph` (`lib/permissions/graph.ts`), so a transposed matrix can reuse it.
 */
export function PermissionMatrix({ graph, groups, columns, onChange }: PermissionMatrixProps) {
  const { t } = useTranslation();
  const scopeName = (s: Scope) => t(`permissions.scopes.${s}.name`);

  return (
    <div
      className="ap-matrix-scroll"
      role="region"
      tabIndex={0}
      aria-label={t("permissions.matrix.caption")}
    >
      <table className="ap-matrix">
        <caption className="ap-sr">{t("permissions.matrix.caption")}</caption>
        <thead>
          <tr>
            <th scope="col">{t("permissions.matrix.scope")}</th>
            {columns.map((col) => (
              <th key={col.id} scope="col" data-changed={col.changed ? "true" : undefined}>
                <div className="ap-matrix-col">
                  <span>{col.name}</span>
                  {col.subtitle && <span className="t-cap t-muted">{col.subtitle}</span>}
                  {col.changed && <Tag tone="brand">{t("permissions.matrix.changed")}</Tag>}
                  {col.actions && <span className="ap-row">{col.actions}</span>}
                </div>
              </th>
            ))}
          </tr>
        </thead>
        {groups.map((group) => (
          <tbody key={group.level}>
            <tr className="ap-matrix-group">
              <th scope="row">
                <b>{t(`permissions.levels.${group.level}.title`)}</b>
                <span className="t-cap t-muted">{t(`permissions.levels.${group.level}.text`)}</span>
              </th>
              {columns.map((col) => {
                if (col.fixed) return <td key={col.id} />;
                const cells = group.scopes.map((s) => graph.cell(s, col.explicit));
                const all = cells.every((c) => c.checked);
                const some = cells.some((c) => c.checked);
                const title = t(`permissions.levels.${group.level}.title`);
                return (
                  <td key={col.id} data-changed={col.changed ? "true" : undefined}>
                    <PermissionCheck
                      checked={all}
                      indeterminate={some && !all}
                      disabled={cells.every((c) => c.locked)}
                      label={t("permissions.matrix.groupLabel", { group: title, role: col.name })}
                      onChange={() =>
                        onChange(col.id, graph.setGroup(col.explicit, group.scopes, !all))
                      }
                    />
                  </td>
                );
              })}
            </tr>
            {group.scopes.map((scope) => (
              <tr key={scope}>
                <th scope="row">
                  <b>{scopeName(scope)}</b>
                  <span className="t-cap t-muted">
                    {t(`permissions.scopes.${scope}.description`)}
                  </span>
                </th>
                {columns.map((col) => {
                  const label = t("permissions.matrix.cellLabel", {
                    scope: scopeName(scope),
                    role: col.name,
                  });
                  if (col.fixed) {
                    return (
                      <td key={col.id} data-fixed="true">
                        <PermissionCheck
                          checked={col.fixed.has(scope)}
                          disabled
                          label={label}
                          hint={t("permissions.matrix.fixedBySystem")}
                        />
                      </td>
                    );
                  }
                  const cell = graph.cell(scope, col.explicit);
                  const hint = cell.locked
                    ? t("permissions.matrix.requiredFor", {
                        scopes: cell.reasons.map(scopeName).join(", "),
                      })
                    : undefined;
                  return (
                    <td key={col.id} data-changed={col.changed ? "true" : undefined}>
                      <PermissionCheck
                        checked={cell.checked}
                        disabled={cell.locked}
                        label={label}
                        hint={hint}
                        onChange={() => onChange(col.id, graph.toggle(col.explicit, scope))}
                      />
                    </td>
                  );
                })}
              </tr>
            ))}
          </tbody>
        ))}
      </table>
    </div>
  );
}
