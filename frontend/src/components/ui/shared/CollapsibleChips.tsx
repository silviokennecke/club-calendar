import { useCallback, useId, useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { Button } from "./Button";

const PAD = 4;
const TOLERANCE = 2;

interface Props {
  children: ReactNode;
  /** Number of chips (shown in the toggle label). */
  total: number;
  /** Selected chips; shown in the toggle label so a selection in a hidden row stays visible. */
  selectedCount?: number;
  /** Toggle label noun, e.g. "Gruppen". */
  noun: string;
}

/**
 * Shows chips in one row; when they wrap, the rest is clipped and a toggle expands them.
 * Whole rows only (wrapped chips never get cut). Focus on a clipped chip expands the list.
 */
export function CollapsibleChips({ children, total, selectedCount = 0, noun }: Props) {
  const { t } = useTranslation();
  const id = useId();
  const clipRef = useRef<HTMLDivElement>(null);
  const [expanded, setExpanded] = useState(false);
  const [lineHeight, setLineHeight] = useState(0);
  const [fullHeight, setFullHeight] = useState(0);

  const measure = useCallback(() => {
    const clip = clipRef.current;
    if (!clip) return;
    const chip = clip.querySelector<HTMLElement>("button, a");
    setLineHeight(chip ? chip.offsetHeight : 0);
    setFullHeight(clip.scrollHeight);
  }, []);

  useLayoutEffect(() => {
    measure();
    const clip = clipRef.current;
    if (!clip || typeof ResizeObserver === "undefined") return;
    const observer = new ResizeObserver(measure);
    observer.observe(clip);
    return () => observer.disconnect();
  }, [measure, total, children]);

  const collapsedHeight = lineHeight + 2 * PAD;
  const overflowing = lineHeight > 0 && fullHeight > collapsedHeight + TOLERANCE;
  const open = expanded || !overflowing;

  const onFocus = (e: React.FocusEvent<HTMLDivElement>) => {
    if (open || !overflowing) return;
    const el = e.target as HTMLElement;
    if (el.offsetTop - PAD >= lineHeight) setExpanded(true);
  };

  const style = overflowing ? { maxHeight: expanded ? fullHeight : collapsedHeight } : undefined;

  return (
    <div className="ap-chipfold">
      <div
        id={id}
        ref={clipRef}
        className="ap-chipfold-clip"
        style={style}
        onFocusCapture={onFocus}
      >
        {children}
      </div>
      {overflowing && (
        <Button
          variant="ghost"
          className="ap-chipfold-toggle"
          icon={expanded ? "chevron-up" : "chevron-down"}
          aria-expanded={expanded}
          aria-controls={id}
          onClick={() => setExpanded((v) => !v)}
        >
          {expanded
            ? t("common.showLess")
            : selectedCount > 0
              ? t("common.showAllSelected", { noun, count: total, selected: selectedCount })
              : t("common.showAll", { noun, count: total })}
        </Button>
      )}
    </div>
  );
}
