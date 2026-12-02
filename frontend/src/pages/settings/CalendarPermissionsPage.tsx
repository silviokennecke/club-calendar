import { useTranslation } from "react-i18next";
import { Banner } from "@/components/ui/shared";
import { EntityPermissionMatrix } from "@/components/permissions/EntityPermissionMatrix";
import { SettingsLayout } from "@/components/settings/SettingsLayout";
import { useSettingsPage } from "@/components/settings/useSettingsPage";
import { useCan } from "@/lib/permissions";

/** Calendar settings "Berechtigungen": extra rights of the roles on this one calendar. */
export default function CalendarPermissionsPage() {
  const { t } = useTranslation();
  const page = useSettingsPage();
  const allowed = useCan("club.permissions.manage", { clubId: page.clubId });
  return (
    <SettingsLayout wide>
      {page.permissionsLoading ? null : !allowed ? (
        <Banner tone="info" icon="lock">
          {t("permissions.forbidden.text")}
        </Banner>
      ) : (
        <section className="ap-stack" aria-labelledby="cal-perm-h">
          <h2 className="t-h3" id="cal-perm-h">
            {t("permissions.entity.calendarTitle")}
          </h2>
          <p className="t-body t-muted t-prose">{t("permissions.entity.calendarText")}</p>
          {page.calendar && (
            <EntityPermissionMatrix
              key={page.calendar.id}
              clubId={page.clubId}
              level="calendar"
              entityId={page.calendar.id}
            />
          )}
        </section>
      )}
    </SettingsLayout>
  );
}
