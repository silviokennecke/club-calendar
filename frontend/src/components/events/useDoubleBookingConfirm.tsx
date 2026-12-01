import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "@/components/ui/shared";
import { conflictsFromError, type ResourceConflict } from "@/lib/events";
import { DoubleBookingDialog } from "./DoubleBookingDialog";

export interface DoubleBookingExtra {
  confirmDoubleBooking?: true;
}

interface Pending {
  conflicts: ResourceConflict[];
  decide: (confirmed: boolean) => void;
}

/**
 * Wraps a request: on 422 `resource_conflict` with `canOverride` the user is asked and the SAME
 * request is sent again with `confirmDoubleBooking: true`. Cancelling rethrows the original error.
 * Render `dialog` once in the component that owns the request.
 */
export function useDoubleBookingConfirm(): {
  withConfirm: <T>(send: (extra: DoubleBookingExtra) => Promise<T>) => Promise<T>;
  dialog: ReactNode;
} {
  const { t } = useTranslation();
  const [pending, setPending] = useState<Pending | null>(null);
  const pendingRef = useRef<Pending | null>(null);
  pendingRef.current = pending;

  // A stuck promise must not outlive the component.
  useEffect(() => () => pendingRef.current?.decide(false), []);

  const withConfirm = useCallback(
    async <T,>(send: (extra: DoubleBookingExtra) => Promise<T>): Promise<T> => {
      try {
        return await send({});
      } catch (err) {
        const conflicts = conflictsFromError(err);
        if (!conflicts || (err as { canOverride?: boolean }).canOverride !== true) throw err;
        const confirmed = await new Promise<boolean>((resolve) =>
          setPending({
            conflicts,
            decide: (ok) => {
              setPending(null);
              resolve(ok);
            },
          }),
        );
        if (!confirmed) throw err;
        try {
          return await send({ confirmDoubleBooking: true });
        } catch (second) {
          if ((second as { status?: number } | null)?.status === 403)
            toast.error(t("events.doubleBooking.forbidden"));
          throw second;
        }
      }
    },
    [t],
  );

  const dialog = pending ? (
    <DoubleBookingDialog
      conflicts={pending.conflicts}
      onConfirm={() => pending.decide(true)}
      onCancel={() => pending.decide(false)}
    />
  ) : null;

  return { withConfirm, dialog };
}
