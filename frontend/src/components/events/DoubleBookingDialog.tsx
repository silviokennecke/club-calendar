import { useTranslation } from "react-i18next";
import { ConfirmDialog } from "@/components/ui/shared";
import type { ResourceConflict } from "@/lib/events";
import { useWhen } from "./useWhen";

interface Props {
  conflicts: ResourceConflict[];
  onConfirm: () => void;
  onCancel: () => void;
}

/** Confirmation of a double booking: lists every conflict of the refused request. */
export function DoubleBookingDialog({ conflicts, onConfirm, onCancel }: Props) {
  const { t } = useTranslation();
  const when = useWhen();
  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => {
        if (!open) onCancel();
      }}
      tone="primary"
      icon="alert"
      title={t("events.doubleBooking.title")}
      description={t("events.doubleBooking.description")}
      confirmLabel={t("events.doubleBooking.confirm")}
      onConfirm={onConfirm}
    >
      <ul className="m-0 max-h-60 list-disc overflow-y-auto pl-5" data-testid="double-booking-list">
        {conflicts.map((c, i) => (
          <li key={`${c.resourceId}-${c.eventId ?? c.date}-${c.timeBegin}-${i}`}>
            {[
              `${c.resourceName}: ${c.calendarName}`,
              when(c),
              c.eventName ?? t("events.doubleBooking.busy"),
            ].join(" · ")}
          </li>
        ))}
      </ul>
    </ConfirmDialog>
  );
}
