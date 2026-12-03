import type { ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { Banner } from "@/components/ui/shared";
import { ClubSettingsTabs } from "@/components/layout/SettingsTabs";
import { useClubSettingsPage } from "./useClubSettingsPage";
import { usePageTitle } from "@/lib/usePageTitle";

interface ClubSettingsLayoutProps {
  /** Wide frame (places with map) instead of the narrow one. */
  wide?: boolean;
  /** Buttons next to the heading. */
  actions?: ReactNode;
  /** The signed-in user may not change this page's data (shows the read-only notice). */
  readOnly?: boolean;
  /** Own heading for a standalone page (default: "Vereinseinstellungen" with the tab bar). */
  title?: string;
  /** Show the tab bar of places and groups (default true; pages with their own title omit it). */
  tabs?: boolean;
  children: ReactNode;
}

/**
 * Frame of the club settings pages (locations, target groups): heading with the club, the tabs and
 * the content. Club data has no archived state; missing scopes make a page read-only.
 */
export function ClubSettingsLayout({
  wide,
  actions,
  readOnly,
  title,
  tabs = true,
  children,
}: ClubSettingsLayoutProps) {
  const { t } = useTranslation();
  const heading = title ?? t("settings.club.title");
  usePageTitle(heading);
  const page = useClubSettingsPage();

  return (
    <div className={wide ? "ap-wrap" : "ap-wrap--narrow"}>
      <header className="ap-pagehead">
        <div>
          <h1 className="t-h1">{heading}</h1>
          <p className="t-body">{page.club?.name}</p>
        </div>
        {actions && <div className="ap-actions">{actions}</div>}
      </header>
      {tabs && <ClubSettingsTabs clubId={page.clubId} />}
      <div className="ap-stack ap-stack--lg">
        {readOnly && !page.permissionsLoading && (
          <Banner tone="info" icon="lock">
            {t("shell.roleReadOnly")}
          </Banner>
        )}
        {children}
      </div>
    </div>
  );
}
