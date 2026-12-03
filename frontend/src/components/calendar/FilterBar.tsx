import {
  useId,
  useRef,
  useState,
  type KeyboardEvent as ReactKeyEvent,
  type ReactNode,
} from "react";
import { useTranslation } from "react-i18next";
import { Button, FilterPillGroup, Icon } from "@/components/ui/shared";
import { useIsMobile } from "@/lib/useMediaQuery";

interface FilterBarProps {
  /** The search (`CalendarSearch`). */
  searchSlot: ReactNode;
  /** Applied search term of the list view; shows "Filter zurücksetzen". */
  search?: string;
  groups: { id: string; label: string }[];
  selectedGroups: string[];
  onToggleGroup: (id: string) => void;
  onReset: () => void;
  /** Extra actions at the end of the bar (e.g. "Termine exportieren" in archived calendars). */
  actions?: ReactNode;
}

interface GroupMenuProps {
  groups: { id: string; label: string }[];
  selected: string[];
  onToggle: (id: string) => void;
  onReset: () => void;
}

/** Phone variant of the group filter: icon button with a count badge and a multi-select menu. */
function GroupFilterMenu({ groups, selected, onToggle, onReset }: GroupMenuProps) {
  const { t } = useTranslation();
  const [open, setOpen] = useState(false);
  const panelId = `flt-${useId().replace(/:/g, "")}`;
  const titleId = `${panelId}-title`;
  const wrapRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const panelRef = useRef<HTMLDivElement>(null);
  const count = selected.length;

  function items(): HTMLElement[] {
    return Array.from(panelRef.current?.querySelectorAll<HTMLElement>("button") ?? []);
  }

  function focusSoon(index: number) {
    setTimeout(() => items()[index]?.focus(), 0);
  }

  function onTriggerKey(e: ReactKeyEvent<HTMLButtonElement>) {
    if (e.key !== "ArrowDown") return;
    e.preventDefault();
    if (open) items()[0]?.focus();
    else {
      setOpen(true);
      focusSoon(0);
    }
  }

  function onPanelKey(e: ReactKeyEvent<HTMLDivElement>) {
    if (e.key === "Escape") {
      e.stopPropagation();
      setOpen(false);
      triggerRef.current?.focus();
      return;
    }
    const list = items();
    const index = list.indexOf(document.activeElement as HTMLElement);
    let next: number | null = null;
    if (e.key === "ArrowDown") next = (index + 1) % list.length;
    else if (e.key === "ArrowUp") next = (index - 1 + list.length) % list.length;
    else if (e.key === "Home") next = 0;
    else if (e.key === "End") next = list.length - 1;
    if (next === null) return;
    e.preventDefault();
    list[next]?.focus();
  }

  return (
    <div
      className="ap-filterwrap"
      ref={wrapRef}
      onBlur={(e) => {
        const to = e.relatedTarget as Node | null;
        if (open && to && !wrapRef.current?.contains(to)) setOpen(false);
      }}
      onKeyDown={(e) => {
        if (e.key === "Escape" && open && e.target === triggerRef.current) setOpen(false);
      }}
    >
      <button
        ref={triggerRef}
        type="button"
        className="ap-iconbtn ap-filterbtn"
        aria-haspopup="true"
        aria-expanded={open}
        aria-controls={open ? panelId : undefined}
        aria-label={
          count > 0
            ? `${t("calendar.filter.button")}, ${t("calendar.filter.selectedCount", { count })}`
            : t("calendar.filter.button")
        }
        onClick={() => setOpen(!open)}
        onKeyDown={onTriggerKey}
      >
        <Icon glyph="filter" size={20} />
        {count > 0 && (
          <span className="ap-filterbadge" aria-hidden="true">
            {count}
          </span>
        )}
      </button>
      {open && (
        <div
          className="ap-menu ap-filtermenu"
          id={panelId}
          role="region"
          aria-labelledby={titleId}
          ref={panelRef}
          onKeyDown={onPanelKey}
        >
          <div className="ap-menu-title" id={titleId} role="presentation">
            {t("calendar.filter.menuTitle")}
          </div>
          {groups.map((g) => {
            const on = selected.includes(g.id);
            return (
              <button
                key={g.id}
                type="button"
                role="menuitemcheckbox"
                aria-checked={on}
                className="ap-menuitem"
                onClick={() => onToggle(g.id)}
              >
                {on ? (
                  <Icon glyph="check" size={18} />
                ) : (
                  <i aria-hidden="true" style={{ width: 18, flex: "none" }} />
                )}
                <span>{g.label}</span>
              </button>
            );
          })}
          {count > 0 && (
            <>
              <hr />
              <button type="button" className="ap-menuitem" onClick={onReset}>
                <span>{t("calendar.filter.reset")}</span>
              </button>
            </>
          )}
        </div>
      )}
    </div>
  );
}

/**
 * Search and target group filter (design: ap-toolbar). Chips are toggle buttons
 * (aria-pressed); on phones they move into a filter menu next to the search.
 * "Filter zurücksetzen" appears while a filter or search is active.
 */
export function FilterBar({
  search = "",
  searchSlot,
  groups,
  selectedGroups,
  onToggleGroup,
  onReset,
  actions,
}: FilterBarProps) {
  const { t } = useTranslation();
  const mobile = useIsMobile();
  const active = selectedGroups.length > 0 || search.trim() !== "";
  const menu = mobile && groups.length > 0;
  return (
    <div className="ap-toolbar">
      {menu ? (
        <div className="ap-toolbar-search ap-toolbar-search--filter">
          <div className="ap-toolbar-grow">{searchSlot}</div>
          <GroupFilterMenu
            groups={groups}
            selected={selectedGroups}
            onToggle={onToggleGroup}
            onReset={onReset}
          />
        </div>
      ) : (
        <div className="ap-toolbar-search">{searchSlot}</div>
      )}
      {groups.length > 0 && !menu && (
        <FilterPillGroup
          label={t("calendar.filter.label")}
          hideLabel
          items={groups}
          selected={selectedGroups}
          onChange={onToggleGroup}
        />
      )}
      {active && !menu && (
        <Button variant="ghost" onClick={onReset}>
          {t("calendar.filter.reset")}
        </Button>
      )}
      {actions && (
        <div className="ap-actions" style={{ marginLeft: "auto" }}>
          {actions}
        </div>
      )}
    </div>
  );
}
