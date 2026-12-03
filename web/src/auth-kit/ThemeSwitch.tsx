'use client';

import { useEffect, useState } from 'react';

/**
 * Light / dark for the auth pages. Same contract as the site's ThemeToggle and the apps: `data-theme` on
 * <html> when somebody has chosen (saved as `ws-theme`), absent when they have not — then the system decides,
 * and keeps deciding as it changes. An app that applies the saved choice before first paint (a 1-line script
 * in <head>) gets no flash; the component itself never guesses before it has mounted.
 */
const KEY = 'ws-theme';
type Choice = 'light' | 'dark';

const systemDark = () => typeof window !== 'undefined' && window.matchMedia?.('(prefers-color-scheme: dark)').matches;

export function ThemeSwitch({ className = '', light = false }: { className?: string; light?: boolean }) {
  const [theme, setTheme] = useState<Choice | null>(null);

  useEffect(() => {
    let saved: string | null = null;
    try {
      saved = localStorage.getItem(KEY);
    } catch {
      /* storage blocked: follow the system */
    }
    const attr = document.documentElement.dataset.theme;
    setTheme(saved === 'dark' || saved === 'light' ? saved : attr === 'dark' || attr === 'light' ? attr : systemDark() ? 'dark' : 'light');
    const mq = window.matchMedia?.('(prefers-color-scheme: dark)');
    if (!mq) return;
    const onChange = (e: MediaQueryListEvent) => {
      try {
        if (localStorage.getItem(KEY)) return;
      } catch {
        /* follow the system */
      }
      setTheme(e.matches ? 'dark' : 'light');
    };
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);

  const next: Choice = theme === 'dark' ? 'light' : 'dark';
  const choose = () => {
    document.documentElement.dataset.theme = next;
    try {
      localStorage.setItem(KEY, next);
    } catch {
      /* private mode: applies to this page only */
    }
    setTheme(next);
  };

  return (
    <button
      type="button"
      onClick={choose}
      aria-label={theme ? `Switch to ${next} mode` : 'Switch colour theme'}
      title={theme ? `Switch to ${next} mode` : 'Switch colour theme'}
      data-testid="theme-switch"
      className={`grid size-9 shrink-0 place-items-center rounded-[10px] border transition-colors ${
        light ? 'border-white/20 text-white hover:bg-white/10' : 'border-[var(--p-line)] text-[var(--p-text)] hover:bg-[var(--p-raised)]'
      } ${className}`}
    >
      <svg viewBox="0 0 24 24" className="size-[18px]" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
        {theme === 'dark' ? (
          <path d="M20 14.3A8.2 8.2 0 1 1 9.7 4a6.6 6.6 0 0 0 10.3 10.3Z" />
        ) : theme === 'light' ? (
          <>
            <circle cx="12" cy="12" r="4" />
            <path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.2 5.2l1.4 1.4M17.4 17.4l1.4 1.4M18.8 5.2l-1.4 1.4M6.6 17.4l-1.4 1.4" />
          </>
        ) : null}
      </svg>
    </button>
  );
}
