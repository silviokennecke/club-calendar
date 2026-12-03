import { useMemo, useRef, useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import {
  Banner,
  Button,
  ConfirmDialog,
  EmptyState,
  ErrorSummary,
  Field,
  FormDialog,
  IconButton,
  LinkButton,
  NativeSelect,
  Skeleton,
  TextInput,
  UnsavedChangesDialog,
  toast,
} from "@/components/ui/shared";
import { EntityPermissionMatrix } from "@/components/permissions/EntityPermissionMatrix";
import { PermissionMatrix, type MatrixColumn } from "@/components/permissions/PermissionMatrix";
import { ClubSettingsLayout } from "@/components/settings/ClubSettingsLayout";
import { clubSettingsRoutes } from "@/components/settings/clubSettingsRoutes";
import { apiDelete, apiGet, apiPatch, apiPost, apiPut } from "@/lib/api";
import {
  entriesWithGlobal,
  globalScopes,
  invalidateMyPermissions,
  rolesKey,
  sameScopes,
  useCan,
  useMyPermissions,
  useRoles,
  useScopeGraph,
  useScopeRegistry,
  type Role,
  type RoleScopeEntry,
  type Scope,
  type ScopeLevel,
} from "@/lib/permissions";
import { useUnsavedChanges } from "@/lib/useUnsavedChanges";
import { usePageTitle } from "@/lib/usePageTitle";
import { useParams, useSearchParams } from "react-router-dom";
import { HelpTabs } from "@/components/help/HelpTabs";
import type { Calendar, Resource } from "@/lib/types";

type Mode = "global" | "calendar" | "resource";

const MODES: Mode[] = ["global", "calendar", "resource"];
const LEVELS: ScopeLevel[] = ["club", "calendar", "resource"];
const codeOf = (error: unknown) => (error as { code?: string } | null)?.code;

type NameProblem = "nameRequired" | "duplicate" | "immutable";

/**
 * Club settings "Rollen": rights matrix (rows = scopes, columns = roles). System roles are read-only,
 * custom roles are edited as global entries; changes of all columns are saved together.
 */
export default function RolesPage() {
  const { t } = useTranslation();
  usePageTitle(t("permissions.title"));
  const { clubId = "" } = useParams<{ clubId: string }>();
  const qc = useQueryClient();
  const perms = useMyPermissions(clubId);
  const allowed = useCan("club.permissions.manage", { clubId });
  const roles = useRoles(clubId, allowed);
  const registry = useScopeRegistry();
  const graph = useScopeGraph();
  const base = `/api/clubs/${clubId}/roles`;

  const [drafts, setDrafts] = useState<Record<string, Set<Scope>>>({});
  const [saving, setSaving] = useState(false);
  const [creating, setCreating] = useState(false);
  const [renaming, setRenaming] = useState<Role | null>(null);
  const [deleting, setDeleting] = useState<Role | null>(null);
  const headingRef = useRef<HTMLHeadingElement>(null);
  const [params, setParams] = useSearchParams();
  const scopeParam = params.get("scope");
  const mode: Mode = MODES.find((m) => m === scopeParam) ?? "global";
  const requestedEntity = params.get("entity");
  const [entityDirty, setEntityDirty] = useState(false);
  const dirty = Object.keys(drafts).length > 0;
  const guard = useUnsavedChanges(dirty || entityDirty);

  const calendars = useQuery<Calendar[]>({
    queryKey: ["calendars", clubId, "all"],
    queryFn: () => apiGet<Calendar[]>(`/api/clubs/${clubId}/calendars?includeArchived=true`),
    enabled: allowed && mode === "calendar",
  });
  const resources = useQuery<Resource[]>({
    queryKey: ["resources", clubId],
    queryFn: () => apiGet<Resource[]>(`/api/clubs/${clubId}/resources`),
    enabled: allowed && mode === "resource",
  });
  const entities = (mode === "calendar" ? calendars.data : resources.data) ?? [];
  const entityId =
    mode === "global"
      ? ""
      : (entities.find((e) => e.id === requestedEntity)?.id ?? entities[0]?.id ?? "");

  const list = roles.data ?? [];
  const roleName = (r: Role) =>
    r.systemKey ? t(`permissions.systemRoles.${r.systemKey}`) : r.name;

  const groups = useMemo(
    () =>
      LEVELS.map((level) => ({
        level,
        scopes: (registry.data?.scopes ?? []).filter((s) => s.level === level).map((s) => s.scope),
      })).filter((g) => g.scopes.length > 0),
    [registry.data],
  );

  const columns: MatrixColumn[] = list.map((role) => {
    if (role.system) {
      const fixed = new Set(
        registry.data?.systemRoles.find((s) => s.systemKey === role.systemKey)?.scopes ??
          role.resolved,
      );
      return {
        id: role.id,
        name: roleName(role),
        subtitle: t("permissions.matrix.memberCount", { count: role.userCount }),
        fixed,
        explicit: fixed,
      };
    }
    return {
      id: role.id,
      name: role.name,
      subtitle: t("permissions.matrix.memberCount", { count: role.userCount }),
      explicit: drafts[role.id] ?? globalScopes(role),
      changed: role.id in drafts,
      actions: (
        <>
          <IconButton
            icon="edit"
            label={t("permissions.matrix.renameRole", { name: role.name })}
            onClick={() => setRenaming(role)}
          />
          <IconButton
            icon="trash"
            variant="danger"
            label={t("permissions.matrix.deleteRole", { name: role.name })}
            onClick={() => setDeleting(role)}
          />
        </>
      ),
    };
  });

  function change(roleId: string, next: Set<Scope>) {
    const role = list.find((r) => r.id === roleId);
    if (!role) return;
    setDrafts((d) => {
      const { [roleId]: _drop, ...rest } = d;
      void _drop;
      return sameScopes(next, globalScopes(role)) ? rest : { ...rest, [roleId]: next };
    });
  }

  async function save() {
    const ids = Object.keys(drafts);
    setSaving(true);
    const results = await Promise.allSettled(
      ids.map((id) => {
        const role = list.find((r) => r.id === id) as Role;
        return apiPut<Role | undefined>(`${base}/${id}/scopes`, {
          entries: entriesWithGlobal(role, drafts[id]),
        });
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
    setDrafts((d) => Object.fromEntries(Object.entries(d).filter(([id]) => failed.has(id))));
    setSaving(false);
    if (failed.size === 0) toast.success(t("permissions.save.done"));
    else
      toast.error(
        t(failed.size === ids.length ? "permissions.save.failed" : "permissions.save.failedSome"),
      );
    void qc.invalidateQueries({ queryKey: rolesKey(clubId) });
    void invalidateMyPermissions(qc, clubId);
  }

  async function confirmDelete(role: Role) {
    try {
      await apiDelete(`${base}/${role.id}`);
    } catch {
      toast.error(t("permissions.deleteDialog.failed"));
      return;
    }
    setDrafts((d) => Object.fromEntries(Object.entries(d).filter(([id]) => id !== role.id)));
    toast.success(t("permissions.deleteDialog.done", { name: role.name }));
    await qc.invalidateQueries({ queryKey: rolesKey(clubId) });
    void invalidateMyPermissions(qc, clubId);
    setTimeout(() => headingRef.current?.focus(), 0);
  }

  if (perms.isLoading) {
    return (
      <div className="ap-wrap--narrow ap-stack" aria-busy="true">
        <p className="ap-sr" role="status">
          {t("permissions.loading")}
        </p>
        <Skeleton style={{ display: "block", height: 56 }} />
      </div>
    );
  }
  if (!allowed) {
    return (
      <div className="ap-wrap--narrow">
        <EmptyState
          icon="lock"
          headingLevel="h1"
          title={t("permissions.forbidden.title")}
          text={t("permissions.forbidden.text")}
          actions={
            <LinkButton variant="secondary" icon="arrow-left" to={clubSettingsRoutes(clubId).club}>
              {t("permissions.forbidden.back")}
            </LinkButton>
          }
        />
      </div>
    );
  }

  let content;
  if (roles.isLoading || registry.isLoading || (!graph && !registry.isError)) {
    content = (
      <div className="ap-stack" aria-busy="true">
        <p className="ap-sr" role="status">
          {t("permissions.loading")}
        </p>
        <Skeleton style={{ display: "block", height: 56 }} />
        <Skeleton style={{ display: "block", height: 240 }} />
      </div>
    );
  } else if ((roles.isError && !roles.data) || !graph) {
    content = (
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
  } else if (mode === "global") {
    content = (
      <PermissionMatrix graph={graph} groups={groups} columns={columns} onChange={change} />
    );
  } else if (entityId) {
    content = (
      <EntityPermissionMatrix
        key={mode}
        clubId={clubId}
        level={mode}
        entityId={entityId}
        guardNavigation={false}
        onDirtyChange={setEntityDirty}
      />
    );
  } else if (calendars.isLoading || resources.isLoading) {
    content = <Skeleton style={{ display: "block", height: 160 }} />;
  } else {
    content = (
      <p className="t-body t-muted" role="status">
        {t(
          mode === "calendar"
            ? "permissions.scopeSwitch.noCalendars"
            : "permissions.scopeSwitch.noResources",
        )}
      </p>
    );
  }

  return (
    <ClubSettingsLayout
      wide
      tabs={false}
      actions={
        <Button icon="plus" onClick={() => setCreating(true)} disabled={!graph}>
          {t("permissions.create")}
        </Button>
      }
    >
      <h2 className="ap-sr" ref={headingRef} tabIndex={-1}>
        {t("permissions.title")}
      </h2>
      <p className="t-body t-muted t-prose">{t("permissions.intro")}</p>
      <div className="ap-stack">
        <HelpTabs
          idPrefix="roles-scope"
          label={t("permissions.scopeSwitch.label")}
          tabs={MODES.map((m) => ({ id: m, label: t(`permissions.scopeSwitch.${m}`) }))}
          value={mode}
          onChange={(next) => {
            if (next === mode) return;
            guard.guard(() => {
              setDrafts({});
              setParams(next === "global" ? {} : { scope: next }, { replace: true });
            });
          }}
        />
        {mode !== "global" && entities.length > 0 && (
          <Field id="roles-entity" label={t(`permissions.scopeSwitch.${mode}Pick`)}>
            <NativeSelect
              value={entityId}
              onChange={(e) =>
                setParams({ scope: mode, entity: e.target.value }, { replace: true })
              }
            >
              {entities.map((e) => (
                <option key={e.id} value={e.id}>
                  {e.name}
                </option>
              ))}
            </NativeSelect>
          </Field>
        )}
      </div>
      <div
        role="tabpanel"
        id={`roles-scope-panel-${mode}`}
        aria-labelledby={`roles-scope-tab-${mode}`}
      >
        {content}
      </div>
      {dirty && mode === "global" && (
        <div className="ap-savebar" role="region" aria-label={t("permissions.save.submit")}>
          <span role="status">
            {t("permissions.save.changed", { count: Object.keys(drafts).length })}
          </span>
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
      <UnsavedChangesDialog {...guard.dialog} />

      {creating && graph && (
        <RoleNameDialog
          mode="create"
          roles={list}
          roleName={roleName}
          onClose={() => setCreating(false)}
          onSubmit={async (name, templateId) => {
            const template = list.find((r) => r.id === templateId);
            let scopes: RoleScopeEntry[] = [];
            if (template?.system) {
              const fixed =
                registry.data?.systemRoles.find((s) => s.systemKey === template.systemKey)
                  ?.scopes ?? template.resolved;
              scopes = [...graph.minimal(fixed)].map((scope) => ({ scope, entityId: null }));
            } else if (template) {
              scopes = template.scopes;
            }
            await apiPost(base, { name, scopes });
            toast.success(t("permissions.createDialog.done", { name }));
            await qc.invalidateQueries({ queryKey: rolesKey(clubId) });
            void invalidateMyPermissions(qc, clubId);
          }}
        />
      )}
      {renaming && (
        <RoleNameDialog
          mode="rename"
          role={renaming}
          roles={list}
          roleName={roleName}
          onClose={() => setRenaming(null)}
          onSubmit={async (name) => {
            await apiPatch(`${base}/${renaming.id}`, { name });
            toast.success(t("permissions.renameDialog.done"));
            await qc.invalidateQueries({ queryKey: rolesKey(clubId) });
          }}
        />
      )}
      {deleting && (
        <ConfirmDialog
          open
          onOpenChange={(o) => !o && setDeleting(null)}
          icon="trash"
          title={t("permissions.deleteDialog.title", { name: deleting.name })}
          description={t("permissions.deleteDialog.text")}
          consequence={t("permissions.deleteDialog.members", { count: deleting.userCount })}
          confirmLabel={t("permissions.deleteDialog.confirm")}
          onConfirm={() => confirmDelete(deleting)}
        />
      )}
    </ClubSettingsLayout>
  );
}

interface RoleNameDialogProps {
  mode: "create" | "rename";
  role?: Role;
  roles: Role[];
  roleName: (r: Role) => string;
  onClose: () => void;
  /** Throws on failure; `duplicate_name` and `system_role_immutable` are shown here. */
  onSubmit: (name: string, templateId: string) => Promise<void>;
}

function RoleNameDialog({ mode, role, roles, roleName, onClose, onSubmit }: RoleNameDialogProps) {
  const { t } = useTranslation();
  const key = mode === "create" ? "createDialog" : "renameDialog";
  const [name, setName] = useState(role?.name ?? "");
  const [templateId, setTemplateId] = useState("");
  const [problem, setProblem] = useState<NameProblem | null>(null);
  const [failed, setFailed] = useState(false);
  const [saving, setSaving] = useState(false);
  const [signal, setSignal] = useState(0);

  async function submit() {
    const trimmed = name.trim();
    if (!trimmed) {
      setProblem("nameRequired");
      setSignal((n) => n + 1);
      return;
    }
    setSaving(true);
    try {
      await onSubmit(trimmed, templateId);
      onClose();
    } catch (error) {
      const code = codeOf(error);
      if (code === "duplicate_name" || code === "system_role_immutable") {
        setProblem(code === "duplicate_name" ? "duplicate" : "immutable");
        setSignal((n) => n + 1);
      } else if (code !== "quota_exceeded") {
        setFailed(true);
      }
    } finally {
      setSaving(false);
    }
  }

  const message = problem ? t(`permissions.problem.${problem}`) : undefined;
  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && !saving && onClose()}
      title={t(`permissions.${key}.title`)}
      description={t(`permissions.${key}.text`, { name: role?.name })}
      onSubmit={() => void submit()}
      actions={
        <>
          <Button variant="secondary" onClick={onClose} disabled={saving}>
            {t("common.cancel")}
          </Button>
          <Button type="submit" loading={saving}>
            {t(`permissions.${key}.submit`)}
          </Button>
        </>
      }
    >
      <ErrorSummary
        title={t("permissions.problem.errorSummary")}
        errors={message ? [{ fieldId: "role-name", message }] : []}
        focusSignal={signal}
      />
      {failed && <Banner tone="danger">{t("permissions.problem.saveFailed")}</Banner>}
      <Field id="role-name" label={t(`permissions.${key}.name`)} required error={message}>
        <TextInput
          value={name}
          maxLength={60}
          autoComplete="off"
          onChange={(e) => {
            setName(e.target.value);
            setProblem(null);
            setFailed(false);
          }}
        />
      </Field>
      {mode === "create" && (
        <Field id="role-template" label={t("permissions.createDialog.template")}>
          <NativeSelect value={templateId} onChange={(e) => setTemplateId(e.target.value)}>
            <option value="">{t("permissions.createDialog.templateNone")}</option>
            {roles.map((r) => (
              <option key={r.id} value={r.id}>
                {roleName(r)}
              </option>
            ))}
          </NativeSelect>
        </Field>
      )}
    </FormDialog>
  );
}
