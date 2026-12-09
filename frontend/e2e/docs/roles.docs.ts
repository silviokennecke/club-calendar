import { test, expect, type Locator, type Page } from "@playwright/test";
import {
  API,
  PASSWORD,
  backendConsole,
  createVerifiedUser,
  inviteAndAccept,
  seedClub,
} from "../helpers";
import { LANGS, prepare, shot, signIn, type Lang } from "./shots";

/** Waits until the element's bounding box is identical on consecutive animation frames. */
async function expectStable(locator: Locator) {
  const handle = await locator.elementHandle();
  await handle!.evaluate(
    (el) =>
      new Promise<void>((resolve) => {
        let last = "";
        let same = 0;
        const tick = () => {
          const r = el.getBoundingClientRect();
          const key = `${r.x},${r.y},${r.width},${r.height}`;
          same = key === last ? same + 1 : 0;
          last = key;
          if (same >= 5) resolve();
          else requestAnimationFrame(tick);
        };
        tick();
      }),
  );
}

/** Club with custom roles, two members, a youth calendar and two resources. */
async function seed(page: Page, lang: Lang) {
  const request = page.request;
  const email = await createVerifiedUser(request, "Max Mustermann");
  const { clubId, calendarId, headers } = await seedClub(request, email, "SV Musterstadt");
  const post = async (path: string, data: object) => {
    const res = await request.post(`${API}${path}`, { headers, data });
    expect(res.ok(), `${path}: ${await res.text()}`).toBeTruthy();
    return (await res.json()) as { id: string };
  };
  const me = await request.patch(`${API}/api/auth/me`, { headers, data: { language: lang } });
  expect(me.ok()).toBeTruthy();
  const rename = await request.patch(`${API}/api/clubs/${clubId}/calendars/${calendarId}`, {
    headers,
    data: { name: "Schießbetrieb" },
  });
  expect(rename.ok()).toBeTruthy();
  const youth = await post(`/api/clubs/${clubId}/calendars`, { name: "Jugendabteilung" });
  const g = (scope: string) => ({ scope, entityId: null });
  await post(`/api/clubs/${clubId}/roles`, {
    name: "Kassenwart",
    scopes: [g("club.members.invite")],
  });
  const trainer = await post(`/api/clubs/${clubId}/roles`, {
    name: "Jugendtrainer",
    scopes: [g("calendar.read")],
  });
  await post(`/api/clubs/${clubId}/roles`, {
    name: "Pressewart",
    scopes: [g("calendar.read"), g("calendar.events.write"), g("calendar.events.publish")],
  });
  for (const [name, memberEmail, role] of [
    ["Anna Beispiel", "anna.beispiel@example.com", "editor"],
    ["Ben Beispiel", "ben.beispiel@example.com", "viewer"],
  ] as const) {
    const known = await request.post(`${API}/api/auth/register`, {
      data: { name, email: memberEmail, password: PASSWORD, language: lang },
    });
    if (known.ok()) backendConsole("app:user:verify", memberEmail);
    await inviteAndAccept(request, clubId, headers, memberEmail, role);
  }
  void trainer;
  const hall = await post(`/api/clubs/${clubId}/locations`, {
    name: "Schützenhaus Waldblick",
    street: "Waldstraße 12",
    postalCode: "12345",
    city: "Musterstadt",
  });
  await post(`/api/clubs/${clubId}/resources`, {
    locationId: hall.id,
    name: "Schützenhaus Waldblick",
    allowDoubleBooking: false,
    bufferMinutes: 60,
  });
  const ev = await request.post(`${API}/api/calendars/${calendarId}/events`, {
    headers,
    data: {
      name: "Training Luftgewehr",
      date: "2026-10-06",
      timeBegin: "18:00",
      timeEnd: "20:00",
      isDraft: false,
      locationId: hall.id,
    },
  });
  expect(ev.ok(), await ev.text()).toBeTruthy();
  return { email, clubId, calendarId, youthId: youth.id };
}

for (const lang of LANGS) {
  test.describe(`docs screenshots roles (${lang})`, () => {
    test.setTimeout(120000);
    test.use({ locale: lang === "de" ? "de-DE" : "en-US", timezoneId: "Europe/Berlin" });

    test("roles", async ({ page }) => {
      await prepare(page, lang, 900);
      const s = await seed(page, lang);
      await signIn(page, lang, s.email);

      await page.goto(`/clubs/${s.clubId}/roles`);
      await expect(page.getByText("Kassenwart").first()).toBeVisible();
      // Permissions, roles, calendars and resources load separately; a late refetch must not hit the open dialog.
      await page.waitForLoadState("networkidle");
      await shot(page, lang, "roles-matrix");

      await page
        .getByRole("button", { name: lang === "de" ? "Rolle anlegen" : "Create role" })
        .first()
        .click();
      const dlg = page.getByRole("dialog");
      await expect(dlg).toBeVisible();
      const roleName = lang === "de" ? "Schriftführer" : "Secretary";
      const nameInput = dlg.getByLabel(/^(Name)/);
      await nameInput.fill(roleName);
      await expect(nameInput).toHaveValue(roleName);
      await expect(dlg).toBeVisible();
      await expectStable(dlg);
      await shot(page, lang, "roles-create-dialog");

      await page.goto(`/clubs/${s.clubId}/members`);
      const row = page.getByRole("row").filter({ hasText: "anna.beispiel@example.com" });
      await row
        .getByRole("button", {
          name: lang === "de" ? /Rollen von .* bearbeiten/ : /Edit roles of/,
        })
        .click();
      await expect(page.getByRole("dialog")).toBeVisible();
      await page
        .getByRole("dialog")
        .getByRole("checkbox", { name: /Jugendtrainer/ })
        .check();
      await shot(page, lang, "member-roles-dialog");

      await page.goto(`/clubs/${s.clubId}/calendars/${s.youthId}/settings/permissions`);
      await expect(page.getByRole("checkbox").first()).toBeVisible();
      await shot(page, lang, "calendar-permissions");

      await page.setViewportSize({ width: 1280, height: 1500 });
      await page.goto(`/clubs/${s.clubId}/settings/resources`);
      await page
        .getByRole("button", { name: lang === "de" ? /bearbeiten/ : /^Edit resource/ })
        .first()
        .click();
      const rd = page.getByRole("dialog");
      await expect(rd.getByRole("checkbox").first()).toBeVisible();
      await rd.getByRole("checkbox").first().scrollIntoViewIfNeeded();
      await shot(page, lang, "resource-permissions");
    });

    test("double-booking", async ({ page }) => {
      await prepare(page, lang, 900);
      const s = await seed(page, lang);
      await signIn(page, lang, s.email);
      await page.goto(`/clubs/${s.clubId}/settings/resources`);
      await page.locator('a[href*="/resources/"][href$="/calendar"]').first().click();
      await page.waitForURL(/\/resources\/.+\/calendar/);
      await expect(page.getByText(/Training Luftgewehr/).first()).toBeVisible();
      await page
        .getByRole("button", { name: lang === "de" ? "Termin anlegen" : "Create event" })
        .first()
        .click();
      await page
        .getByRole("dialog")
        .getByRole("button", { name: lang === "de" ? "Weiter" : "Continue" })
        .click();
      const form = page.getByRole("dialog");
      await form
        .getByLabel(/^(Name|Name)/)
        .first()
        .fill("Jugendtraining");
      await form.getByLabel(lang === "de" ? /^Startdatum/ : /^Start date/).fill("2026-10-06");
      await form.getByLabel(lang === "de" ? /^Startzeit/ : /^Start time/).fill("19:00");
      await form.getByLabel(lang === "de" ? /^Endzeit/ : /^End time/).fill("20:30");
      await form
        .getByRole("button", { name: lang === "de" ? /^Veröffentlicht/ : /^Published/ })
        .click();
      await form
        .getByRole("button", { name: lang === "de" ? "Termin speichern" : "Save event" })
        .click();
      await expect(page.getByTestId("double-booking-list")).toBeVisible();
      await shot(page, lang, "double-booking-confirm");
    });
  });
}
