import type { ReactNode } from 'react';

export type AlertTone = 'error' | 'ok' | 'warn' | 'info';

const toneStyle: Record<AlertTone, { bg: string; ink: string; icon: string }> = {
  error: { bg: 'var(--p-danger-bg)', ink: 'var(--p-danger)', icon: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Zm-1 4.5h2v6h-2v-6Zm0 7.5h2v2h-2v-2Z' },
  ok: { bg: 'var(--p-ok-bg)', ink: 'var(--p-ok-ink)', icon: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Zm-1.2 12.6-3.6-3.6 1.4-1.4 2.2 2.2 4.8-4.8 1.4 1.4-6.2 6.2Z' },
  warn: { bg: 'var(--p-warn-bg)', ink: 'var(--p-warn-ink)', icon: 'M12 3 2 20h20L12 3Zm-1 6h2v5h-2V9Zm0 6.5h2v2h-2v-2Z' },
  info: { bg: 'var(--p-raised)', ink: 'var(--p-brand)', icon: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Zm-1 4.5h2v2h-2v-2Zm0 3.5h2v6h-2v-6Z' },
};

/**
 * A message box. Errors are role="alert" (announced on arrival); the rest are role="status".
 * `detail` is the small monospace line support asks for (error code · request id).
 */
export function Alert({ tone = 'info', children, detail }: { tone?: AlertTone; children: ReactNode; detail?: ReactNode }) {
  const t = toneStyle[tone];
  return (
    <div
      role={tone === 'error' ? 'alert' : 'status'}
      data-tone={tone}
      className="flex items-start gap-2.5 rounded-[10px] px-3.5 py-3 text-[13px] leading-relaxed"
      style={{ background: t.bg, color: t.ink }}
    >
      <svg viewBox="0 0 24 24" className="mt-px size-4 shrink-0" fill="currentColor" aria-hidden>
        <path d={t.icon} />
      </svg>
      <div className="min-w-0">
        {children}
        {detail && <div className="mono mt-1 break-all text-[11.5px]">{detail}</div>}
      </div>
    </div>
  );
}

/** The page heading and its one-line explanation. */
export function AuthTitle({ children, sub }: { children: ReactNode; sub?: ReactNode }) {
  return (
    <div className="mb-3">
      <h1 className="text-[26px] font-bold leading-[1.2] tracking-[-0.025em] sm:text-[28px]">{children}</h1>
      {sub && <p className="mt-2 text-[14px] leading-relaxed text-[var(--p-muted)]">{sub}</p>}
    </div>
  );
}

/** The small print at the foot of a form. */
export function Small({ children }: { children: ReactNode }) {
  return <p className="text-[12.5px] leading-relaxed text-[var(--p-muted)]">{children}</p>;
}

/** A plain text link in the theme's link colour. Apps with a router wrap their own Link in the same classes. */
export const linkCls = 'rounded font-semibold text-[var(--p-brand)] underline-offset-2 hover:underline';

export function TextLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <a href={href} className={linkCls}>
      {children}
    </a>
  );
}
