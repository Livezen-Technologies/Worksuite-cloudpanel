'use client';

import { useId, useState, type InputHTMLAttributes, type ReactNode } from 'react';
import { cx, passwordStrength, STRENGTH_WORDS } from './strength';

/**
 * Inputs for the WorkSuite auth theme. Every field is a real <label> + <input> pair, errors are tied to the
 * input with aria-describedby and aria-invalid, and nothing but the look is decided here: names, types and
 * autocomplete tokens are the caller's, so a page keeps the exact form contract it had.
 */

/** One input look for every field: 44px, 10px radius, an inset hairline, a soft 4px focus ring. */
export const inputCls =
  'h-11 w-full rounded-[10px] border bg-[var(--ws-auth-input)] px-3.5 text-[15px] text-[var(--p-text)] shadow-[inset_0_1px_1px_rgba(11,27,63,0.04)] outline-none transition-[border-color,box-shadow] duration-150 placeholder:text-[color:color-mix(in_srgb,var(--p-muted)_80%,transparent)] hover:border-[color:color-mix(in_srgb,var(--p-brand)_45%,var(--ws-auth-input-line))] focus:border-[var(--p-brand)] focus:shadow-[0_0_0_4px_var(--ws-auth-ring)] focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60';

const lineColour = (error: unknown) => (error ? 'var(--p-danger)' : 'var(--ws-auth-input-line)');

function FieldMessage({ id, error, hint }: { id: string; error?: string | null; hint?: ReactNode }) {
  if (error)
    return (
      <p id={`${id}-err`} className="flex items-start gap-1.5 text-[12.5px] leading-snug text-[var(--p-danger)]">
        <svg viewBox="0 0 16 16" className="mt-px size-3.5 shrink-0" fill="currentColor" aria-hidden>
          <path d="M8 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13Zm-.75 3.25h1.5v4.5h-1.5v-4.5Zm0 5.75h1.5V12h-1.5v-1.5Z" />
        </svg>
        <span>{error}</span>
      </p>
    );
  if (hint)
    return (
      <p id={`${id}-hint`} className="text-[12.5px] leading-snug text-[var(--p-muted)]">
        {hint}
      </p>
    );
  return null;
}

export type FieldProps = {
  id: string;
  label: string;
  error?: string | null;
  hint?: ReactNode;
  /** Beside the label, right-aligned (e.g. "Forgot password?"). */
  aside?: ReactNode;
} & InputHTMLAttributes<HTMLInputElement>;

export function Field({ id, label, error, hint, aside, className, style, ...input }: FieldProps) {
  const describedBy = error ? `${id}-err` : hint ? `${id}-hint` : undefined;
  return (
    <div className="flex flex-col gap-1.5">
      <div className="flex items-baseline justify-between gap-3">
        <label htmlFor={id} className="text-[13.5px] font-semibold">
          {label}
        </label>
        {aside && <span className="text-[13px]">{aside}</span>}
      </div>
      <input
        id={id}
        className={cx(inputCls, className)}
        style={{ borderColor: lineColour(error), ...style }}
        aria-invalid={error ? true : undefined}
        aria-describedby={describedBy}
        {...input}
      />
      <FieldMessage id={id} error={error} hint={hint} />
    </div>
  );
}

/** The strength meter: four bars and a word, announced politely as it changes. */
export function StrengthMeter({ id, value }: { id: string; value: string }) {
  const s = passwordStrength(value);
  const colours = ['var(--p-danger)', 'var(--p-danger)', 'var(--p-warn-ink)', 'var(--p-teal)', 'var(--p-ok-ink)'];
  return (
    <div id={id} className="flex items-center gap-2.5" aria-live="polite" data-strength={s}>
      <div className="flex flex-1 gap-1" aria-hidden>
        {[1, 2, 3, 4].map((n) => (
          <span
            key={n}
            className="h-1.5 flex-1 rounded-full transition-colors duration-200"
            style={{ background: n <= s ? colours[s] : 'var(--p-raised)' }}
          />
        ))}
      </div>
      <span className="min-w-[64px] text-right text-[12px] font-semibold" style={{ color: colours[s] }}>
        <span className="sr-only">Password strength: </span>
        {STRENGTH_WORDS[s]}
      </span>
    </div>
  );
}

export type PasswordFieldProps = {
  id: string;
  label: string;
  value: string;
  onChange: (v: string) => void;
  error?: string | null;
  /** Draw the strength meter (new passwords only). */
  meter?: boolean;
  autoComplete: 'current-password' | 'new-password';
  aside?: ReactNode;
  autoFocus?: boolean;
  hint?: ReactNode;
  /** The input's name, for a native form post (break-glass pages). Omitted by the OneAuth pages, as before. */
  name?: string;
};

/** A password with Show/Hide and, for a new password, the strength meter. */
export function PasswordField({ id, label, value, onChange, error, meter = false, autoComplete, aside, autoFocus, hint, name }: PasswordFieldProps) {
  const [shown, setShown] = useState(false);
  const meterId = `${id}-meter`;
  const describedBy = error ? `${id}-err` : meter && value ? meterId : hint ? `${id}-hint` : undefined;
  return (
    <div className="flex flex-col gap-1.5">
      <div className="flex items-baseline justify-between gap-3">
        <label htmlFor={id} className="text-[13.5px] font-semibold">
          {label}
        </label>
        {aside && <span className="text-[13px]">{aside}</span>}
      </div>
      <div className="relative">
        <input
          id={id}
          name={name}
          type={shown ? 'text' : 'password'}
          value={value}
          onChange={(e) => onChange(e.target.value)}
          autoComplete={autoComplete}
          autoFocus={autoFocus}
          className={cx(inputCls, 'pr-[72px]')}
          style={{ borderColor: lineColour(error) }}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy}
          required
        />
        <button
          type="button"
          onClick={() => setShown((s) => !s)}
          className="absolute inset-y-0 right-1.5 my-auto inline-flex h-8 items-center gap-1 rounded-[8px] px-2 text-[12.5px] font-semibold text-[var(--p-brand)] transition-colors hover:bg-[var(--p-raised)]"
          aria-label={shown ? 'Hide password' : 'Show password'}
          aria-pressed={shown}
        >
          <svg viewBox="0 0 24 24" className="size-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden>
            {shown ? (
              <path d="M3 3l18 18M10.6 10.6a2 2 0 0 0 2.8 2.8M9.9 5.1A10 10 0 0 1 12 5c5 0 9 4.5 10 7a13 13 0 0 1-3.2 4.2M6.2 6.2A13 13 0 0 0 2 12c1 2.5 5 7 10 7a9.7 9.7 0 0 0 4-.9" />
            ) : (
              <>
                <path d="M2 12c1-2.5 5-7 10-7s9 4.5 10 7c-1 2.5-5 7-10 7S3 14.5 2 12Z" />
                <circle cx="12" cy="12" r="3" />
              </>
            )}
          </svg>
          {shown ? 'Hide' : 'Show'}
        </button>
      </div>
      {meter && value && !error && <StrengthMeter id={meterId} value={value} />}
      <FieldMessage id={id} error={error} hint={meter && value ? undefined : hint} />
    </div>
  );
}

/** A checkbox with its sentence. */
export function Checkbox({
  id,
  checked,
  onChange,
  children,
  error,
  name,
}: {
  id?: string;
  checked: boolean;
  onChange: (v: boolean) => void;
  children: ReactNode;
  error?: boolean;
  name?: string;
}) {
  const auto = useId();
  const cid = id ?? auto;
  return (
    <label htmlFor={cid} className="flex cursor-pointer items-start gap-2.5 text-[13px] leading-snug">
      <input
        id={cid}
        name={name}
        type="checkbox"
        checked={checked}
        onChange={(e) => onChange(e.target.checked)}
        className="mt-0.5 size-4 shrink-0 rounded accent-[var(--p-primary)]"
        aria-invalid={error || undefined}
      />
      <span style={{ color: error ? 'var(--p-danger)' : 'var(--p-text)' }}>{children}</span>
    </label>
  );
}
