import { afterEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { FilterBar } from "../FilterBar";

const groups = [
  { id: "g1", label: "Jugend" },
  { id: "g2", label: "Erwachsene" },
];

function mockMobile(matches: boolean) {
  vi.stubGlobal(
    "matchMedia",
    (query: string) =>
      ({
        matches,
        media: query,
        addEventListener: () => {},
        removeEventListener: () => {},
      }) as unknown as MediaQueryList,
  );
}

function setup(selected: string[] = []) {
  const onToggleGroup = vi.fn();
  const onReset = vi.fn();
  render(
    <FilterBar
      searchSlot={<input aria-label="Suche" />}
      groups={groups}
      selectedGroups={selected}
      onToggleGroup={onToggleGroup}
      onReset={onReset}
    />,
  );
  return { onToggleGroup, onReset, user: userEvent.setup() };
}

describe("FilterBar", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("shows the chip row on desktop", () => {
    mockMobile(false);
    setup();
    expect(screen.getByRole("button", { name: "Jugend" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Gruppen filtern/ })).not.toBeInTheDocument();
  });

  it("replaces the chips by a filter menu on phones", async () => {
    mockMobile(true);
    const { user, onToggleGroup } = setup();
    expect(screen.queryByRole("button", { name: "Jugend" })).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Gruppen filtern" }));
    await user.click(screen.getByRole("menuitemcheckbox", { name: "Jugend" }));
    expect(onToggleGroup).toHaveBeenCalledWith("g1");
    expect(screen.getByRole("menuitemcheckbox", { name: "Erwachsene" })).toBeInTheDocument();
    await user.keyboard("{Escape}");
    expect(screen.queryByRole("menuitemcheckbox")).not.toBeInTheDocument();
  });

  it("announces the selection count and offers a reset", async () => {
    mockMobile(true);
    const { user, onReset } = setup(["g1", "g2"]);
    const button = screen.getByRole("button", { name: /Gruppen filtern, 2 Gruppen ausgewählt/ });
    expect(button).toHaveTextContent("2");
    await user.click(button);
    expect(screen.getByRole("menuitemcheckbox", { name: "Jugend" })).toHaveAttribute(
      "aria-checked",
      "true",
    );
    await user.click(screen.getByRole("button", { name: "Filter zurücksetzen" }));
    expect(onReset).toHaveBeenCalled();
  });
});
