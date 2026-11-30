'use client';

import type { ReactNode } from 'react';

/** The slim progress bar over a stepped form: "Step 2 of 4". */
export function StepProgress({ at, of }: { at: number; of: number }) {
  return (
    <div className="mb-5 flex flex-col gap-2">
      <div
        className="h-1 w-full overflow-hidden rounded-full bg-[var(--p-line)]"
        role="progressbar"
        aria-valuemin={1}
        aria-valuemax={of}
        aria-valuenow={at}
        aria-label={`Step ${at} of ${of}`}
      >
        <div className="auth-progress h-full rounded-full bg-[var(--p-brand)]" style={{ width: `${(at / of) * 100}%` }} />
      </div>
      <span className="text-[12px] font-medium text-[var(--p-muted)]">
        Step {at} of {of}
      </span>
    </div>
  );
}

/** A numbered strip of named steps (sign-up: Account created · Verify email · Set up workspace). */
export function Stepper({ at, steps = ['Account created', 'Verify email', 'Set up workspace'] }: { at: number; steps?: string[] }) {
  return (
    <ol className="grid gap-2 text-[12px]" style={{ gridTemplateColumns: `repeat(${steps.length}, minmax(0, 1fr))` }}>
      {steps.map((s, i) => {
        const n = i + 1;
        const state = n < at ? 'done' : n === at ? 'now' : 'todo';
        const style =
          state === 'done'
            ? { background: 'var(--p-ok-bg)', color: 'var(--p-ok-ink)', fontWeight: 600 }
            : state === 'now'
              ? { background: 'var(--p-raised)', color: 'var(--p-brand)', fontWeight: 700 }
              : { background: 'var(--p-ground)', color: 'var(--p-muted)' };
        return (
          <li key={s} className="flex items-start gap-1.5 rounded-[10px] p-2.5" style={style} aria-current={state === 'now' ? 'step' : undefined}>
            <span aria-hidden>{state === 'done' ? '✓' : n}</span>
            <span>
              <span className="sr-only">{state === 'done' ? 'Done: ' : state === 'now' ? 'Current: ' : ''}</span>
              {s}
            </span>
          </li>
        );
      })}
    </ol>
  );
}

/** One step's body, faded and slid in when `stepKey` changes (still under reduced motion). */
export function StepPanel({ stepKey, dir = 1, children }: { stepKey: string | number; dir?: 1 | -1; children: ReactNode }) {
  return (
    <div key={stepKey} className={`auth-step ${dir < 0 ? 'auth-step-back' : ''}`}>
      {children}
    </div>
  );
}

/** The round back arrow at the top of a step. */
export function BackButton({ onClick, label = 'Back' }: { onClick: () => void; label?: string }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-label={label}
      className="-ml-2 mb-2 inline-flex size-9 items-center justify-center rounded-full text-[var(--p-text)] transition-colors hover:bg-[var(--p-raised)]"
    >
      <svg viewBox="0 0 24 24" className="size-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
        <path d="M19 12H5M12 19l-7-7 7-7" />
      </svg>
    </button>
  );
}

const Avatar = ({ letter, size = 24 }: { letter: string; size?: number }) => (
  <span
    className="inline-flex shrink-0 items-center justify-center rounded-full bg-[var(--p-primary)] font-bold text-white"
    style={{ width: size, height: size, fontSize: Math.round(size / 2) }}
    aria-hidden
  >
    {letter}
  </span>
);

const initialOf = (s: string) => s.trim().charAt(0).toUpperCase() || '?';

/** The account chip: an initial and what was entered, as a pill. Clickable when `onClick` is given. */
export function AccountChip({ text, initial, onClick, label }: { text: string; initial?: string; onClick?: () => void; label?: string }) {
  const inner = (
    <>
      <Avatar letter={initialOf(initial ?? text)} />
      <span className="min-w-0 truncate">{text}</span>
      {onClick && (
        <svg viewBox="0 0 24 24" className="size-4 shrink-0" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden>
          <path d="M6 9l6 6 6-6" />
        </svg>
      )}
    </>
  );
  const cls = 'inline-flex max-w-full items-center gap-2 self-start rounded-full border border-[var(--p-line)] py-1 pl-1 pr-3 text-[14px] font-medium text-[var(--p-text)]';
  return onClick ? (
    <button type="button" onClick={onClick} aria-label={label ?? `${text} — change`} className={`${cls} transition-colors hover:bg-[var(--p-raised)]`}>
      {inner}
    </button>
  ) : (
    <span className={cls}>{inner}</span>
  );
}

export interface ChooserAccount {
  email: string;
  name?: string | null;
  /** e.g. "Signed in" / "Signed out". */
  status?: string | null;
}

/**
 * The account chooser: the accounts this browser knows, each a button, and "Use another account". OneAuth
 * today remembers one session per browser, so the pages pass at most one; the component already takes a list
 * for when `prompt=select_account` is built (owner decision in docs/UNIFIED-AUTH-AUDIT.md).
 */
export function AccountChooser({
  accounts,
  onChoose,
  onOther,
  otherLabel = 'Use another account',
}: {
  accounts: ChooserAccount[];
  onChoose: (a: ChooserAccount) => void;
  onOther: () => void;
  otherLabel?: string;
}) {
  const row =
    'flex w-full items-center gap-3 px-4 py-3 text-left transition-colors hover:bg-[var(--p-raised)] focus-visible:relative';
  return (
    <ul className="divide-y divide-[var(--p-line)] overflow-hidden rounded-[12px] border border-[var(--p-line)]" aria-label="Choose an account">
      {accounts.map((a) => (
        <li key={a.email}>
          <button type="button" className={row} onClick={() => onChoose(a)}>
            <Avatar letter={initialOf(a.name || a.email)} size={36} />
            <span className="min-w-0 flex-1">
              {a.name && <span className="block truncate text-[14px] font-semibold">{a.name}</span>}
              <span className={`block truncate ${a.name ? 'text-[13px] text-[var(--p-muted)]' : 'text-[14px] font-semibold'}`}>{a.email}</span>
            </span>
            {a.status && <span className="shrink-0 text-[12px] text-[var(--p-muted)]">{a.status}</span>}
          </button>
        </li>
      ))}
      <li>
        <button type="button" className={row} onClick={onOther}>
          <span className="grid size-9 shrink-0 place-items-center rounded-full border border-dashed border-[var(--ws-auth-input-line)] text-[var(--p-muted)]" aria-hidden>
            <svg viewBox="0 0 24 24" className="size-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
              <path d="M12 5v14M5 12h14" />
            </svg>
          </span>
          <span className="text-[14px] font-semibold">{otherLabel}</span>
        </button>
      </li>
    </ul>
  );
}
