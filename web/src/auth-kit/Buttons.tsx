'use client';

import type { ReactNode } from 'react';
import { cx } from './strength';

export function Spinner({ size = 16, light = false }: { size?: number; light?: boolean }) {
  return (
    <span
      className="inline-block shrink-0 animate-spin rounded-full border-2 motion-reduce:animate-[spin_1.6s_linear_infinite]"
      style={{
        width: size,
        height: size,
        borderColor: light ? 'rgba(255,255,255,.35)' : 'var(--p-raised)',
        borderTopColor: light ? '#fff' : 'var(--p-primary)',
      }}
      aria-hidden
    />
  );
}

export type ButtonTone = 'primary' | 'teal' | 'outline' | 'ghost';

const toneCls: Record<ButtonTone, string> = {
  primary:
    'bg-[var(--p-primary)] text-white shadow-[0_1px_2px_rgba(11,27,63,0.12),inset_0_1px_0_rgba(255,255,255,0.14)] hover:bg-[var(--p-primary-hover)]',
  teal: 'bg-[var(--p-teal)] text-white shadow-[0_1px_2px_rgba(11,27,63,0.12)] hover:brightness-110',
  outline: 'border border-[var(--ws-auth-input-line)] bg-[var(--p-surface)] text-[var(--p-text)] hover:bg-[var(--p-raised)]',
  ghost: 'text-[var(--p-brand)] hover:bg-[var(--p-raised)]',
};

/** The one button shape: 48px, full width, a spinner while busy (and aria-busy), a press on click. */
export function Button({
  children,
  busy,
  disabled,
  tone = 'primary',
  onClick,
  type = 'submit',
  className,
  name,
  value,
}: {
  children: ReactNode;
  busy?: boolean;
  disabled?: boolean;
  tone?: ButtonTone;
  onClick?: () => void;
  type?: 'submit' | 'button';
  className?: string;
  name?: string;
  value?: string;
}) {
  return (
    <button
      type={type}
      name={name}
      value={value}
      onClick={onClick}
      disabled={busy || disabled}
      aria-busy={busy || undefined}
      className={cx(
        'mt-1 inline-flex h-12 w-full items-center justify-center gap-2 rounded-[10px] px-5 text-[15px] font-semibold transition-[background-color,transform,filter] duration-150 active:scale-[0.99] disabled:cursor-not-allowed disabled:opacity-60 disabled:active:scale-100',
        toneCls[tone],
        className,
      )}
    >
      {busy && <Spinner light={tone === 'primary' || tone === 'teal'} />}
      {children}
    </button>
  );
}

export function Divider({ children = 'or' }: { children?: ReactNode }) {
  return (
    <div className="flex items-center gap-3 text-[12px] font-medium uppercase tracking-[0.08em] text-[var(--p-muted)]" role="separator">
      <span className="h-px flex-1 bg-[var(--p-line)]" />
      {children}
      <span className="h-px flex-1 bg-[var(--p-line)]" />
    </div>
  );
}

const providerCls =
  'flex h-11 items-center justify-center gap-2.5 rounded-[10px] border border-[var(--ws-auth-input-line)] bg-[var(--p-surface)] px-4 text-[14px] font-semibold text-[var(--p-text)] shadow-[0_1px_2px_rgba(11,27,63,0.05)] transition-colors duration-150 hover:bg-[var(--p-raised)] disabled:cursor-not-allowed disabled:opacity-60';

export const PasskeyIcon = () => (
  <svg viewBox="0 0 24 24" className="size-[18px]" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden>
    <circle cx="9" cy="8" r="4" />
    <path d="M3 20c0-3 3-5 6-5M17 11v8M15 15h4" />
  </svg>
);

/** "Sign in with a passkey": runs WebAuthn in the page, so it is a button, never a link. */
export function PasskeyButton({ onClick, busy, verb = 'Sign in', className }: { onClick: () => void; busy?: boolean; verb?: string; className?: string }) {
  return (
    <button type="button" onClick={onClick} disabled={busy} aria-busy={busy || undefined} className={cx(providerCls, className)}>
      {busy ? <Spinner /> : <PasskeyIcon />}
      {verb} with a passkey
    </button>
  );
}

export type SocialProvider = 'google' | 'microsoft' | 'apple' | 'facebook';

export const providerLabel: Record<SocialProvider, string> = { google: 'Google', microsoft: 'Microsoft', apple: 'Apple', facebook: 'Facebook' };

export const providerIcon: Record<SocialProvider, ReactNode> = {
  google: (
    <svg viewBox="0 0 24 24" className="size-[18px]" aria-hidden>
      <path fill="#4285F4" d="M22.5 12.3c0-.8-.1-1.5-.2-2.2H12v4.2h5.9a5 5 0 0 1-2.2 3.3v2.7h3.5c2.1-1.9 3.3-4.7 3.3-8z" />
      <path fill="#34A853" d="M12 23c3 0 5.5-1 7.3-2.7l-3.5-2.7c-1 .7-2.3 1.1-3.8 1.1-2.9 0-5.4-2-6.3-4.6H2.1v2.8A11 11 0 0 0 12 23z" />
      <path fill="#FBBC05" d="M5.7 14.1a6.6 6.6 0 0 1 0-4.2V7.1H2.1a11 11 0 0 0 0 9.8l3.6-2.8z" />
      <path fill="#EA4335" d="M12 5.4c1.6 0 3.1.6 4.2 1.7l3.1-3.1A11 11 0 0 0 2.1 7.1l3.6 2.8C6.6 7.3 9.1 5.4 12 5.4z" />
    </svg>
  ),
  microsoft: (
    <svg viewBox="0 0 24 24" className="size-[18px]" aria-hidden>
      <path fill="#F25022" d="M3 3h8.5v8.5H3z" />
      <path fill="#7FBA00" d="M12.5 3H21v8.5h-8.5z" />
      <path fill="#00A4EF" d="M3 12.5h8.5V21H3z" />
      <path fill="#FFB900" d="M12.5 12.5H21V21h-8.5z" />
    </svg>
  ),
  apple: (
    <svg viewBox="0 0 24 24" className="size-[18px]" fill="currentColor" aria-hidden>
      <path d="M16.4 12.6c0-2.4 2-3.6 2.1-3.7a4.6 4.6 0 0 0-3.6-2c-1.5-.2-3 .9-3.7.9-.8 0-2-.9-3.2-.8a4.8 4.8 0 0 0-4 2.4c-1.7 3-.4 7.4 1.2 9.8.8 1.2 1.8 2.5 3 2.4 1.2 0 1.7-.8 3.1-.8 1.5 0 1.9.8 3.2.8 1.3 0 2.2-1.2 3-2.4.9-1.4 1.3-2.7 1.3-2.8 0 0-2.4-1-2.4-3.8zM14 5.4c.7-.8 1.1-1.9 1-3-1 0-2.1.6-2.8 1.4-.6.7-1.2 1.8-1 2.9 1 .1 2.1-.5 2.8-1.3z" />
    </svg>
  ),
  facebook: (
    <svg viewBox="0 0 24 24" className="size-[18px]" aria-hidden>
      <path fill="#1877F2" d="M24 12a12 12 0 1 0-13.9 11.9v-8.4H7.1V12h3V9.4c0-3 1.8-4.7 4.5-4.7 1.3 0 2.7.2 2.7.2v2.9h-1.5c-1.5 0-2 .9-2 1.9V12h3.3l-.5 3.5h-2.8v8.4A12 12 0 0 0 24 12z" />
      <path fill="#fff" d="m16.6 15.5.5-3.5h-3.3V9.7c0-1 .5-1.9 2-1.9h1.5V4.9s-1.4-.2-2.7-.2c-2.7 0-4.5 1.7-4.5 4.7V12h-3v3.5h3v8.4a12 12 0 0 0 3.7 0v-8.4h2.8z" />
    </svg>
  ),
};

/**
 * The provider buttons, one per provider the service says is on. Each is a link (a full navigation: the
 * provider's page must be the top-level document). Draws nothing for an empty list.
 */
export function SocialButtons({
  providers,
  passkey,
}: {
  providers: { id: SocialProvider; href: string }[];
  /** A passkey row after the providers, when offered. */
  passkey?: { onClick: () => void; busy?: boolean; verb?: string } | null;
}) {
  if (!providers.length && !passkey) return null;
  return (
    <div className="flex flex-col gap-2.5">
      {providers.map((p) => (
        <a key={p.id} href={p.href} className={providerCls}>
          {providerIcon[p.id]}
          Continue with {providerLabel[p.id]}
        </a>
      ))}
      {passkey && <PasskeyButton onClick={passkey.onClick} busy={passkey.busy} verb={passkey.verb} />}
    </div>
  );
}
