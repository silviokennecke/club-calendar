import { useId } from "react";

interface PermissionCheckProps {
  checked: boolean;
  disabled?: boolean;
  indeterminate?: boolean;
  /** Accessible name (scope and role). */
  label: string;
  /** Why the box is fixed ("Benötigt für: …"); also read out by screen readers. */
  hint?: string;
  onChange?: (checked: boolean) => void;
}

/** One cell of a permission matrix: a checkbox with a named, optionally explained state. */
export function PermissionCheck({
  checked,
  disabled,
  indeterminate,
  label,
  hint,
  onChange,
}: PermissionCheckProps) {
  const hintId = useId();
  return (
    <label className="ap-checkhit" title={hint}>
      <input
        type="checkbox"
        aria-label={label}
        aria-checked={indeterminate ? "mixed" : checked}
        aria-describedby={hint ? hintId : undefined}
        checked={checked}
        disabled={disabled}
        ref={(el) => {
          if (el) el.indeterminate = !!indeterminate;
        }}
        onChange={(e) => onChange?.(e.target.checked)}
      />
      {hint && (
        <span id={hintId} className="ap-sr">
          {hint}
        </span>
      )}
    </label>
  );
}
