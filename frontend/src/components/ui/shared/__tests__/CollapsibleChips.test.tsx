import { describe, it, expect, afterEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { CollapsibleChips } from "..";

function mockLayout(scrollHeight: number, chipHeight = 36) {
  Object.defineProperty(HTMLElement.prototype, "scrollHeight", {
    configurable: true,
    get: () => scrollHeight,
  });
  Object.defineProperty(HTMLElement.prototype, "offsetHeight", {
    configurable: true,
    get: () => chipHeight,
  });
}

afterEach(() => {
  // @ts-expect-error remove the instance mocks
  delete HTMLElement.prototype.scrollHeight;
  // @ts-expect-error remove the instance mocks
  delete HTMLElement.prototype.offsetHeight;
});

const chips = (
  <div>
    <button type="button">Bogen</button>
    <button type="button">Erwachsene</button>
  </div>
);

describe("CollapsibleChips", () => {
  it("shows no toggle when the chips fit on one line", () => {
    mockLayout(44);
    render(
      <CollapsibleChips total={2} noun="Gruppen">
        {chips}
      </CollapsibleChips>,
    );
    expect(screen.queryByRole("button", { name: /anzeigen/i })).toBeNull();
  });

  it("toggles when the chips wrap, with aria state", async () => {
    mockLayout(200);
    render(
      <CollapsibleChips total={12} selectedCount={2} noun="Gruppen">
        {chips}
      </CollapsibleChips>,
    );
    const toggle = screen.getByRole("button", { name: /Alle Gruppen anzeigen \(12, 2 gewählt\)/ });
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    const controls = toggle.getAttribute("aria-controls");
    expect(document.getElementById(controls!)).not.toBeNull();
    await userEvent.click(toggle);
    const less = screen.getByRole("button", { name: "Weniger anzeigen" });
    expect(less).toHaveAttribute("aria-expanded", "true");
  });
});
