'use client';

import type { ReactNode } from 'react';
import { WorkSuiteLogo } from './Logo';
import { ThemeSwitch } from './ThemeSwitch';

/**
 * The WorkSuite auth page frame, shared by OneAuth and by any app that must still draw a local
 * (break-glass) sign-in page.
 *
 *   ≥ lg  the brand panel (navy, the mark, what a WorkSuite ID is) on the left, the form column on the right
 *   < lg  the form alone, the logo in the column's header; flat on a phone (no card edge to waste 32px on)
 *
 * Pages are rendered inside the host app's own <main> (the frame draws none). The form column holds the header (logo · back link · theme switch), the card, and the legal footer.
 * Everything is passed in, so the frame carries no routing, no data fetching and no product copy of its own.
 */

export interface LegalLink {
  href: string;
  label: string;
}

/** The legal links every auth page carries (worksuitecloud.com's own pages). */
export const DEFAULT_LEGAL: LegalLink[] = [
  { href: 'https://worksuitecloud.com/legal/privacy/', label: 'Privacy' },
  { href: 'https://worksuitecloud.com/legal/terms/', label: 'Terms' },
  { href: 'https://worksuitecloud.com/security/', label: 'Security' },
  { href: 'https://worksuitecloud.com/support/', label: 'Help' },
];

export function AuthFooter({ links = DEFAULT_LEGAL, owner = 'Livezen Technologies' }: { links?: LegalLink[]; owner?: string }) {
  return (
    <footer className="flex shrink-0 flex-wrap items-center gap-x-[18px] gap-y-2 pt-2 text-[12.5px] text-[var(--p-muted)]">
      <span>
        © {new Date().getFullYear()} {owner}
      </span>
      <nav aria-label="Legal" className="contents">
        {links.map((l) => (
          <a key={l.href} href={l.href} className="rounded text-[var(--p-muted)] hover:text-[var(--p-text)] hover:underline">
            {l.label}
          </a>
        ))}
      </nav>
    </footer>
  );
}

export interface BrandPanelCopy {
  /** The small label over the headline ("WorkSuite ID"). */
  eyebrow: string;
  headline: string;
  body: string;
  /** Short facts with a tick each. Only things that are live. */
  points?: string[];
  /** The host the person should see in the address bar. */
  host?: string;
}

export const DEFAULT_PANEL: BrandPanelCopy = {
  eyebrow: 'WorkSuite ID',
  headline: 'One account for every WorkSuite app',
  body: 'Sign in once to use WorkSuite on the web, desktop, Office, mobile and OS, and manage your plan, billing and licenses in one place.',
  points: ['Single sign-on across your WorkSuite apps', 'Passkeys and two-step verification', 'You choose which apps can use your account'],
  host: 'auth.worksuitecloud.com',
};

export function AuthBrandPanel({ copy = DEFAULT_PANEL, homeHref = 'https://worksuitecloud.com/' }: { copy?: BrandPanelCopy; homeHref?: string }) {
  return (
    <aside className="ws-auth-panel relative flex h-full min-h-[600px] w-full flex-col overflow-hidden px-10 py-10 xl:px-14" data-testid="brand-panel">
      <div aria-hidden className="ws-auth-grid pointer-events-none absolute inset-0" />
      <a href={homeHref} aria-label="WorkSuite home" className="relative z-10 w-fit rounded-md">
        <WorkSuiteLogo light />
      </a>

      <div className="relative z-10 my-auto flex max-w-[460px] flex-col gap-5">
        <span className="inline-flex w-fit items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3 py-1 font-mono text-[11.5px] uppercase tracking-[0.16em] text-[#7fe9f7]">
          <span className="size-1.5 rounded-full bg-[#00daf2]" aria-hidden />
          {copy.eyebrow}
        </span>
        <h2 className="text-[36px] font-semibold leading-[1.1] tracking-[-0.03em] xl:text-[44px]">{copy.headline}</h2>
        <p className="text-[15.5px] leading-[1.6] text-[var(--ws-auth-panel-muted)]">{copy.body}</p>
        {copy.points && copy.points.length > 0 && (
          <ul className="mt-1 flex flex-col gap-2.5 text-[14.5px] text-[#dbe4f6]">
            {copy.points.map((p) => (
              <li key={p} className="flex items-center gap-3">
                <span className="grid size-6 shrink-0 place-items-center rounded-full bg-white/10 text-[#7fe9f7]" aria-hidden>
                  <svg viewBox="0 0 16 16" className="size-3.5" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
                    <path d="M3 8.5l3.2 3L13 4.5" />
                  </svg>
                </span>
                {p}
              </li>
            ))}
          </ul>
        )}
      </div>

      {copy.host && (
        <p className="relative z-10 inline-flex items-center gap-2 font-mono text-[12px] text-[var(--ws-auth-panel-muted)]">
          <svg viewBox="0 0 24 24" className="size-3.5" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden>
            <rect x="5" y="11" width="14" height="9" rx="2" />
            <path d="M8 11V8a4 4 0 0 1 8 0v3" />
          </svg>
          {copy.host}
        </p>
      )}

      {/* The mark's blocks at panel scale, bottom right. */}
      <div aria-hidden className="absolute bottom-0 right-0 grid size-[190px] grid-cols-3 grid-rows-3 opacity-90 xl:size-[230px]">
        <span className="bg-[#0a2a5e]" />
        <span className="col-span-2 bg-[#0a6cff]" />
        <span className="bg-[#00daf2]" />
        <span className="bg-[#000d26]" />
        <span className="bg-[#0a6cff]" />
        <span className="bg-[#0a2a5e]" />
        <span className="bg-[#00daf2]" />
        <span className="bg-[#0a6cff]" />
      </div>
    </aside>
  );
}

/** The card the form sits in: flat on a phone, a raised card from sm up; rises in once on load. */
export function AuthCard({ children, className = '' }: { children: ReactNode; className?: string }) {
  return <div className={`ws-auth-card ws-auth-rise w-full rounded-[18px] px-0 py-2 sm:px-9 sm:py-9 ${className}`}>{children}</div>;
}

export function AuthLayout({
  children,
  back,
  wide = false,
  aside,
  panel = DEFAULT_PANEL,
  homeHref = 'https://worksuitecloud.com/',
  legal = DEFAULT_LEGAL,
  notice,
  showPanel = true,
}: {
  children: ReactNode;
  /** A back link in the column header; null for none. */
  back?: { href: string; label: string } | null;
  wide?: boolean;
  /** Below the card (e.g. a "need help?" box). */
  aside?: ReactNode;
  panel?: BrandPanelCopy;
  homeHref?: string;
  legal?: LegalLink[];
  /** A full-width strip above everything (the preview notice, a maintenance note). */
  notice?: ReactNode;
  showPanel?: boolean;
}) {
  return (
    <div className="ws-auth flex min-h-[100dvh] flex-col">
      {notice}
      <div className="flex flex-1">
        {showPanel && (
          <div className="hidden w-[46%] max-w-[700px] shrink-0 lg:flex">
            <AuthBrandPanel copy={panel} homeHref={homeHref} />
          </div>
        )}
        <div className="flex min-w-0 flex-1 flex-col px-4 py-4 sm:px-8 sm:py-6">
          <header className="flex h-10 shrink-0 items-center justify-between gap-3">
            <a href={homeHref} aria-label="WorkSuite home" className={`rounded-md ${showPanel ? 'lg:invisible' : ''}`}>
              <WorkSuiteLogo />
            </a>
            <div className="flex items-center gap-2 sm:gap-3">
              {back && (
                <a href={back.href} className="inline-flex items-center gap-1.5 rounded px-1 text-[13.5px] font-semibold leading-none text-[var(--p-brand)] hover:underline">
                  <span aria-hidden>←</span>
                  <span className="hidden sm:inline">{back.label}</span>
                  <span className="sm:hidden">{back.label.replace(/^Back to /, '')}</span>
                </a>
              )}
              <ThemeSwitch />
            </div>
          </header>
          <div className={`mx-auto flex w-full flex-1 flex-col ${wide ? 'max-w-[540px]' : 'max-w-[468px]'}`}>
            <div className="flex flex-1 flex-col pb-8 pt-6 sm:pb-[8vh] sm:pt-[5vh]">
              <div className="my-auto w-full">
                <AuthCard>{children}</AuthCard>
              </div>
              {aside && <div className="mt-6 sm:px-9">{aside}</div>}
            </div>
            <AuthFooter links={legal} />
          </div>
        </div>
      </div>
    </div>
  );
}
