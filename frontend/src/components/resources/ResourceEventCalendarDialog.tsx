import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Button, Field, FormDialog, NativeSelect } from "@/components/ui/shared";

export interface WritableCalendar {
  id: string;
  name: string;
}

interface Props {
  calendars: WritableCalendar[];
  /** Calendar selected first (falls back to the first one). */
  initialId?: string | null;
  onCancel: () => void;
  onConfirm: (calendarId: string) => void;
}

/** Asks for which calendar an event at the resource's location is created. */
export function ResourceEventCalendarDialog({ calendars, initialId, onCancel, onConfirm }: Props) {
  const { t } = useTranslation();
  const [value, setValue] = useState(
    calendars.some((c) => c.id === initialId) ? initialId! : (calendars[0]?.id ?? ""),
  );
  return (
    <FormDialog
      open
      onOpenChange={(open) => !open && onCancel()}
      title={t("resourceCalendar.create.title")}
      description={t("resourceCalendar.create.description")}
      onSubmit={() => value && onConfirm(value)}
      actions={
        <>
          <Button type="button" variant="secondary" onClick={onCancel}>
            {t("resourceCalendar.create.cancel")}
          </Button>
          <Button type="submit">{t("resourceCalendar.create.confirm")}</Button>
        </>
      }
    >
      <Field label={t("resourceCalendar.create.calendar")}>
        <NativeSelect value={value} onChange={(e) => setValue(e.target.value)}>
          {calendars.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </NativeSelect>
      </Field>
    </FormDialog>
  );
}
