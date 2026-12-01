import { useTranslation } from "react-i18next";
import { useLocale } from "@/components/calendar/useLocale";
import { formatWeekdayDate, type ResourceConflict } from "@/lib/events";

/** Formats the date and time span of a resource conflict. */
export function useWhen() {
  const { t } = useTranslation();
  const locale = useLocale();
  return (c: ResourceConflict) => {
    const from = formatWeekdayDate(c.date.slice(0, 10), locale);
    const to =
      c.dateEnd && c.dateEnd !== c.date ? formatWeekdayDate(c.dateEnd.slice(0, 10), locale) : null;
    if (c.isAllDay)
      return to
        ? `${from} – ${to}, ${t("events.conflicts.allDay")}`
        : `${from}, ${t("events.conflicts.allDay")}`;
    return to
      ? `${from} ${c.timeBegin} – ${to} ${c.timeEnd}`
      : `${from}, ${c.timeBegin}–${c.timeEnd}`;
  };
}
