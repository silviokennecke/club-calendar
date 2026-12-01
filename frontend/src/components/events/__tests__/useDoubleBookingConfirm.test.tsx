import { describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@/lib/api";
import { useDoubleBookingConfirm, type DoubleBookingExtra } from "../useDoubleBookingConfirm";

const conflict = {
  kind: "overlap",
  severity: "error",
  resourceId: "r1",
  resourceName: "Halle",
  calendarName: "Vorstand",
  date: "2026-10-24",
  dateEnd: null,
  timeBegin: "14:00",
  timeEnd: "16:00",
  isAllDay: false,
  isDraft: false,
};

function conflictError(
  canOverride: boolean | undefined,
  items: Record<string, unknown>[] = [conflict],
) {
  return new ApiError("conflict", 422, "resource_conflict", undefined, {
    conflicts: items,
    canOverride,
  });
}

function Harness({
  send,
  onResult,
}: {
  send: (extra: DoubleBookingExtra) => Promise<string>;
  onResult: (r: string) => void;
}) {
  const { withConfirm, dialog } = useDoubleBookingConfirm();
  return (
    <>
      <button
        onClick={() =>
          withConfirm(send).then(
            (r) => onResult(`ok:${r}`),
            (e: ApiError) => onResult(`err:${e.code}`),
          )
        }
      >
        go
      </button>
      {dialog}
    </>
  );
}

describe("useDoubleBookingConfirm", () => {
  it("asks and resends the same request with the flag", async () => {
    const send = vi
      .fn<(e: DoubleBookingExtra) => Promise<string>>()
      .mockRejectedValueOnce(conflictError(true, [conflict, { ...conflict, eventName: "Sitzung" }]))
      .mockResolvedValueOnce("saved");
    const onResult = vi.fn();
    const user = userEvent.setup();
    render(<Harness send={send} onResult={onResult} />);
    await user.click(screen.getByText("go"));
    expect(await screen.findByText("Trotzdem doppelt buchen?")).toBeInTheDocument();
    expect(screen.getByTestId("double-booking-list").children).toHaveLength(2);
    expect(screen.getByText(/Sitzung/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Trotzdem buchen" }));
    await waitFor(() => expect(onResult).toHaveBeenCalledWith("ok:saved"));
    expect(send).toHaveBeenNthCalledWith(1, {});
    expect(send).toHaveBeenNthCalledWith(2, { confirmDoubleBooking: true });
  });

  it("rethrows the original error when cancelled", async () => {
    const send = vi.fn().mockRejectedValue(conflictError(true));
    const onResult = vi.fn();
    const user = userEvent.setup();
    render(<Harness send={send} onResult={onResult} />);
    await user.click(screen.getByText("go"));
    await user.click(await screen.findByRole("button", { name: "Abbrechen" }));
    await waitFor(() => expect(onResult).toHaveBeenCalledWith("err:resource_conflict"));
    expect(send).toHaveBeenCalledTimes(1);
  });

  it("shows no dialog without canOverride", async () => {
    const send = vi.fn().mockRejectedValue(conflictError(false));
    const onResult = vi.fn();
    const user = userEvent.setup();
    render(<Harness send={send} onResult={onResult} />);
    await user.click(screen.getByText("go"));
    await waitFor(() => expect(onResult).toHaveBeenCalledWith("err:resource_conflict"));
    expect(screen.queryByText("Trotzdem doppelt buchen?")).not.toBeInTheDocument();
  });

  it("fails with the 403 of the confirmed request", async () => {
    const send = vi
      .fn()
      .mockRejectedValueOnce(conflictError(true))
      .mockRejectedValueOnce(new ApiError("no", 403, "forbidden"));
    const onResult = vi.fn();
    const user = userEvent.setup();
    render(<Harness send={send} onResult={onResult} />);
    await user.click(screen.getByText("go"));
    await user.click(await screen.findByRole("button", { name: "Trotzdem buchen" }));
    await waitFor(() => expect(onResult).toHaveBeenCalledWith("err:forbidden"));
  });
});
