import { Link, useLocation } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { Icon } from "@/components/ui/shared";
import { useMyPermissions } from "@/lib/permissions";
import { activeNavKey, buildTabs, tabForNavKey } from "./navigation";

interface TabbarProps {
  clubId: string;
  /** Null for a plain member (no calendars): the bar then holds only "Mein Verein". */
  calendarId: string | null;
}

/** Mobile bottom tabs: Kalender, Termine, Veröffentlichen, Mehr. */
export function Tabbar({ clubId, calendarId }: TabbarProps) {
  const { t } = useTranslation();
  const { pathname } = useLocation();
  const tabs = buildTabs(clubId, calendarId, useMyPermissions(clubId).data);
  const navTab = tabForNavKey(activeNavKey(pathname, clubId, calendarId));
  // Without a "Mein Verein" tab it is reached through "Mehr".
  const activeTab = navTab === "me" && !tabs.some((tab) => tab.key === "me") ? "more" : navTab;

  return (
    <nav className="ap-tabbar" aria-label={t("shell.tabsLabel")}>
      {tabs.map((tab) => (
        <Link
          key={tab.key}
          className="ap-tab"
          to={tab.href}
          aria-current={activeTab === tab.key ? "page" : undefined}
        >
          <span className="ap-tabicon">
            <Icon glyph={tab.icon} size={22} />
          </span>
          {t(tab.labelKey)}
        </Link>
      ))}
    </nav>
  );
}
