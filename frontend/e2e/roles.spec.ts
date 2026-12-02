import { test, expect } from "@playwright/test";
import { API, createVerifiedUser, inviteAndAccept, login, seedClub } from "./helpers";

test.describe("Rollen", () => {
  test.use({ locale: "de-DE", timezoneId: "Europe/Berlin" });

  test("eigene Rolle anlegen, Rechte setzen und einem Mitglied zuweisen", async ({
    page,
    request,
  }) => {
    const email = await createVerifiedUser(request, "Rollen Admin");
    const { clubId, headers } = await seedClub(request, email, "Rollen Verein");
    const memberEmail = await createVerifiedUser(request, "Rollen Mitglied");
    await inviteAndAccept(request, clubId, headers, memberEmail, "member");

    await login(page, email);
    await page.waitForURL(/\/clubs/);
    await page.goto(`/clubs/${clubId}/settings/roles`);

    await page.getByRole("button", { name: "Rolle anlegen" }).first().click();
    await page.getByLabel(/^Name/).fill("Kassenwart");
    await page.getByRole("dialog").getByRole("button", { name: "Rolle anlegen" }).click();
    await expect(page.getByText("Rolle Kassenwart angelegt.")).toBeVisible();

    // Matrix: the first group checkbox of the new column grants the whole club group.
    const group = page.getByRole("checkbox", { name: /Kassenwart/ }).first();
    await group.check();
    await page.getByRole("button", { name: "Änderungen speichern" }).click();
    await expect
      .poll(async () => {
        const roles = (await (
          await request.get(`${API}/api/clubs/${clubId}/roles`, { headers })
        ).json()) as {
          name: string;
          scopes: unknown[];
        }[];
        return roles.find((r) => r.name === "Kassenwart")?.scopes.length ?? 0;
      })
      .toBeGreaterThan(0);

    await page.goto(`/clubs/${clubId}/members`);
    const row = page.getByRole("row").filter({ hasText: memberEmail });
    await row.getByRole("button", { name: /Rollen von .* bearbeiten/ }).click();
    await page
      .getByRole("dialog")
      .getByRole("checkbox", { name: /Kassenwart/ })
      .check();
    await page.getByRole("button", { name: "Rollen speichern" }).click();
    await expect(page.getByText(/Die Rollen von .* wurden gespeichert\./)).toBeVisible();
    await expect(row).toContainText("Kassenwart");
  });
});
