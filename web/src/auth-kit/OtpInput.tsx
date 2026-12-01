'use client';

import { useRef, type ClipboardEvent, type KeyboardEvent } from 'react';

/**
 * A one-time code: six boxes that behave as one field. Typing advances, Backspace goes back, the arrows move,
 * and pasting "123 456" from an email fills every box. `autocomplete=one-time-code` on the first box lets iOS
 * and Android offer the code they just received; an autofill that lands all six there is spread across.
 * `onComplete` fires once the last digit lands, so nobody has to find a button after typing a code.
 */
export function OtpInput({
  value,
  onChange,
  onComplete,
  disabled,
  invalid,
  label = 'Verification code',
  length = 6,
}: {
  value: string;
  onChange: (v: string) => void;
  onComplete?: (v: string) => void;
  disabled?: boolean;
  invalid?: boolean;
  label?: string;
  length?: number;
}) {
  const refs = useRef<(HTMLInputElement | null)[]>([]);
  const digits = Array.from({ length }, (_, i) => value[i] ?? '');

  const set = (next: string) => {
    const clean = next.replace(/\D/g, '').slice(0, length);
    onChange(clean);
    if (clean.length === length) onComplete?.(clean);
    refs.current[Math.min(clean.length, length - 1)]?.focus();
  };

  const onKey = (i: number, e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Backspace' && !digits[i] && i > 0) {
      e.preventDefault();
      set(value.slice(0, i - 1));
    } else if (e.key === 'ArrowLeft' && i > 0) refs.current[i - 1]?.focus();
    else if (e.key === 'ArrowRight' && i < length - 1) refs.current[i + 1]?.focus();
  };

  const onPaste = (e: ClipboardEvent<HTMLInputElement>) => {
    e.preventDefault();
    set(e.clipboardData.getData('text'));
  };

  const half = Math.ceil(length / 2);
  return (
    <fieldset className="flex flex-col gap-2" disabled={disabled}>
      <legend className="mb-2 text-[13.5px] font-semibold">{label}</legend>
      <div className="flex items-center gap-1.5 sm:gap-2">
        {digits.map((d, i) => (
          <span key={i} className="contents">
            {i === half && length > 4 && <span aria-hidden className="mx-0.5 h-0.5 w-2 shrink-0 rounded bg-[var(--p-line)]" />}
            <input
              ref={(el) => {
                refs.current[i] = el;
              }}
              value={d}
              inputMode="numeric"
              autoComplete={i === 0 ? 'one-time-code' : 'off'}
              pattern="[0-9]*"
              maxLength={i === 0 ? length : 1}
              aria-label={`Digit ${i + 1} of ${length}`}
              aria-invalid={invalid || undefined}
              onKeyDown={(e) => onKey(i, e)}
              onPaste={onPaste}
              onFocus={(e) => e.currentTarget.select()}
              onChange={(e) => {
                const typed = e.target.value.replace(/\D/g, '');
                if (!typed) {
                  set(value.slice(0, i) + value.slice(i + 1));
                  return;
                }
                set(value.slice(0, i) + typed + value.slice(i + typed.length));
              }}
              className="mono h-14 w-full min-w-0 rounded-[10px] border bg-[var(--ws-auth-input)] text-center text-[22px] font-semibold text-[var(--p-text)] outline-none transition-[border-color,box-shadow] duration-150 focus:border-[var(--p-brand)] focus:shadow-[0_0_0_4px_var(--ws-auth-ring)] sm:h-[60px]"
              style={{ borderColor: invalid ? 'var(--p-danger)' : d ? 'color-mix(in srgb, var(--p-brand) 50%, var(--ws-auth-input-line))' : 'var(--ws-auth-input-line)' }}
            />
          </span>
        ))}
      </div>
    </fieldset>
  );
}
