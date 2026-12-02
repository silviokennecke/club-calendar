import { useState } from "react";
import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { Banner, Button, FormDialog, toast } from "@/components/ui/shared";
import { apiPut } from "@/lib/api";
import { isForbidden, isLastAdmin, isLastMember, isRoleGone } from "@/lib/club";
import { roleDisplayName, type Role } from "@/lib/permissions";
import { clubSettingsRoutes } from "@/components/settings/clubSettingsRoutes";
import type { ClubMember } from "@/lib/types";

interface MemberRolesDialogProps {
  clubId: string;
  member: ClubMember;
  roles: Role[];
  /** Only admins may add the Admin role (taking it away needs no admin). */
  holdsAdmin: boolean;
  onClose: () => void;
  /** After a successful save. */
  onSaved: () => void;
  /** After a refusal that changes what the list shows (last admin, vanished role). */
  onRefused: () => void;
}

/** "Rollen von <Name>": checkbox list of all roles of the club; Member is the fixed base. */
export function MemberRolesDialog({
  clubId,
  member,
  roles,
  holdsAdmin,
  onClose,
  onSaved,
  onRefused,
}: MemberRolesDialogProps) {
  const { t } = useTranslation();
  const initial = new Set((member.roles ?? []).map((r) => r.id));
  const [picked, setPicked] = useState<Set<string>>(initial);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const choices = roles.filter((r) => r.systemKey !== "member");

  function toggle(id: string, on: boolean) {
    setPicked((prev) => {
      const next = new Set(prev);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });
    setProblem(null);
  }

  async function save() {
    setSaving(true);
    try {
      await apiPut(`/api/clubs/${clubId}/members/${member.id}/roles`, { roleIds: [...picked] });
      toast.success(t("club.members.rolesSaved", { name: member.name }));
      onSaved();
      onClose();
    } catch (error) {
      if (isLastAdmin(error)) {
        setProblem(t("club.members.lastAdmin"));
        onRefused();
      } else if (isForbidden(error)) {
        setProblem(t("club.members.adminOnly"));
      } else if (isLastMember(error)) {
        setProblem(t("club.members.lastMember"));
      } else if (isRoleGone(error)) {
        setProblem(t("club.members.roleGone"));
        onRefused();
      } else if ((error as { code?: unknown } | null)?.code !== "quota_exceeded") {
        // quota_exceeded already shows the shared toast
        setProblem(t("club.members.roleFailed"));
      }
    } finally {
      setSaving(false);
    }
  }

  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && !saving && onClose()}
      title={t("club.members.rolesTitle", { name: member.name })}
      description={t("club.members.rolesText")}
      onSubmit={() => void save()}
      actions={
        <>
          <Button variant="secondary" onClick={onClose} disabled={saving}>
            {t("common.cancel")}
          </Button>
          <Button type="submit" loading={saving}>
            {t("club.members.rolesSave")}
          </Button>
        </>
      }
    >
      {problem && <Banner tone="danger">{problem}</Banner>}
      <fieldset className="ap-stack ap-stack--sm" style={{ border: 0, padding: 0, margin: 0 }}>
        <legend className="ap-sr">{t("club.members.rolesTitle", { name: member.name })}</legend>
        <label className="ap-check">
          <input type="checkbox" checked disabled />
          <span>
            <b>{t("permissions.systemRoles.member")}</b>
            <br />
            <span className="t-small">{t("club.members.baseRoleHint")}</span>
          </span>
        </label>
        {choices.map((r) => {
          const had = initial.has(r.id);
          const lockedAdmin = r.systemKey === "admin" && !holdsAdmin && !had;
          return (
            <label key={r.id} className="ap-check">
              <input
                type="checkbox"
                checked={picked.has(r.id)}
                disabled={lockedAdmin}
                onChange={(e) => toggle(r.id, e.target.checked)}
              />
              <span>
                <b>{roleDisplayName(t, r)}</b>
                <br />
                <span className="t-small">
                  {t("club.members.scopeCount", { count: r.resolved.length })}
                  {lockedAdmin && ` · ${t("club.members.adminOnly")}`}
                </span>
              </span>
            </label>
          );
        })}
      </fieldset>
      <p className="t-small">
        <Link to={clubSettingsRoutes(clubId).roles} target="_blank" rel="noreferrer">
          {t("club.members.viewRights")}
        </Link>
      </p>
    </FormDialog>
  );
}
