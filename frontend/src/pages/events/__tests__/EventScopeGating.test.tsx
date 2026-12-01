import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@/lib/api";
import EventFormModal from "../EventFormModal";
import EventsListPage from "../EventsListPage";
import { BASE, PATTERN, makeEvent, renderRoute } from "./testUtils";
import { mockApiGetWithout } from "@/test/clubRole";

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();

vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  apiGet: (...a: unknown[]) => apiGet(...a),
  apiPost: (...a: unknown[]) => apiPost(...a),
  apiPatch: (...a: unknown[]) => apiPatch(...a),
}));

const published = makeEvent({ id: "e1", name: "Herbstfest", date: "2026-10-24" });
const draft = makeEvent({ id: "e2", name: "Entwurfstermin", date: "2026-10-25", isDraft: true });

function setup(without: Parameters<typeof mockApiGetWithout>[2]) {
  for (const fn of [apiGet, apiPost, apiPatch]) fn.mockReset();
  mockApiGetWithout(
    apiGet,
    (path: string) => {
      if (path === "/api/clubs/c1/calendars/k1")
        return Promise.resolve({ id: "k1", clubId: "c1", name: "Kalender" });
      if (path === "/api/calendars/k1/events/e1") return Promise.resolve(published);
      if (path === "/api/calendars/k1/events/e2") return Promise.resolve(draft);
      if (path === "/api/calendars/k1/events") return Promise.resolve([published, draft]);
      return Promise.resolve([]);
    },
    without,
  );
  apiPost.mockResolvedValue({ conflicts: [], blocking: false });
}

beforeEach(() => setup([]));

describe("event form without calendar.events.publish", () => {
  beforeEach(() => setup(["calendar.events.publish"]));

  it("makes a published event read-only", async () => {
    renderRoute(`${PATTERN}/events/:eventId`, `${BASE}/events/e1`, <EventFormModal />);
    expect(await screen.findByText(/veröffentlichte Termine nicht ändern/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Termin speichern/ })).not.toBeInTheDocument();
  });

  it("keeps a draft editable but offers no publishing", async () => {
    renderRoute(`${PATTERN}/events/:eventId`, `${BASE}/events/e2`, <EventFormModal />);
    expect(await screen.findByRole("button", { name: /Termin speichern/ })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Veröffentlicht/ })).toBeDisabled();
  });
});

describe("event form double booking", () => {
  it("confirms and resends with the flag", async () => {
    apiPatch
      .mockRejectedValueOnce(
        new ApiError("conflict", 422, "resource_conflict", undefined, {
          canOverride: true,
          conflicts: [
            {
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
            },
          ],
        }),
      )
      .mockResolvedValueOnce({ id: "e1" });
    const user = userEvent.setup();
    renderRoute(`${PATTERN}/events/:eventId`, `${BASE}/events/e1`, <EventFormModal />);
    await user.type(await screen.findByLabelText(/^Name/), "!");
    await user.click(screen.getByRole("button", { name: /Termin speichern/ }));
    await user.click(await screen.findByRole("button", { name: "Trotzdem buchen" }));
    await waitFor(() => expect(apiPatch).toHaveBeenCalledTimes(2));
    expect(apiPatch.mock.calls[0][1]).not.toHaveProperty("confirmDoubleBooking");
    expect(apiPatch.mock.calls[1][1]).toMatchObject({ confirmDoubleBooking: true });
  });
});

describe("events list without calendar.drafts.read", () => {
  it("hides the draft filter", async () => {
    setup(["calendar.drafts.read"]);
    renderRoute(`${PATTERN}/events`, `${BASE}/events`, <EventsListPage />);
    await screen.findByText("Herbstfest");
    // The create button shows once the permissions are loaded.
    await screen.findByRole("link", { name: /Termin anlegen|Neuer Termin/ });
    const tabs = screen.getByRole("group", { name: "Nach Status filtern" });
    expect(within(tabs).getAllByRole("button")).toHaveLength(2);
    expect(within(tabs).queryByRole("button", { name: /^Entw/ })).not.toBeInTheDocument();
  });

  it("shows it with the scope", async () => {
    renderRoute(`${PATTERN}/events`, `${BASE}/events`, <EventsListPage />);
    const tabs = await screen.findByRole("group", { name: "Nach Status filtern" });
    expect(await within(tabs).findByRole("button", { name: /^Entw/ })).toBeInTheDocument();
  });
});
