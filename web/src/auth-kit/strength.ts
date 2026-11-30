/**
 * Password strength, 0–4, for the meter under a new password. A hint for the person typing, never the rule:
 * OneAuth enforces its own policy (length 12+) and answers PASSWORD_WEAK itself.
 *
 * Pure and framework-free so the shared auth kit and `lib/auth` use the same scale.
 */
export function passwordStrength(pw: string): number {
  if (!pw) return 0;
  let score = 0;
  if (pw.length >= 12) score += 1;
  if (pw.length >= 16) score += 1;
  if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) score += 1;
  if (/\d/.test(pw) && /[^A-Za-z0-9]/.test(pw)) score += 1;
  return Math.min(4, score);
}

export const STRENGTH_WORDS = ['Too short', 'Weak', 'Fair', 'Good', 'Strong'] as const;

/** Joins class names, dropping the empty ones. */
export const cx = (...c: (string | false | null | undefined)[]) => c.filter(Boolean).join(' ');

/** Only a #rrggbb colour is ever used as an accent (G11): anything else falls back to OneAuth's own. */
export function safeAccent(v: unknown): string | null {
  return typeof v === 'string' && /^#[0-9a-f]{6}$/i.test(v) ? v.toLowerCase() : null;
}

/** Only an https image address is ever drawn as an app icon. */
export function safeIcon(v: unknown): string | null {
  return typeof v === 'string' && /^https:\/\/[^\s"'<>]{1,500}$/.test(v) ? v : null;
}
