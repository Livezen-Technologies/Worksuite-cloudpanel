import { safeAccent, safeIcon } from './strength';

/** What OneAuth says about the app a flow is for (`GET /api/v1/flow/client`, G11 CLIENT_BRANDING). */
export interface AppBrand {
  name: string;
  /** https only; anything else is ignored and the initial is drawn instead. */
  icon?: string | null;
  /** #rrggbb only. */
  accent?: string | null;
  /** The app's web address, shown under its name. */
  host?: string | null;
  /** A deployment's organisation, shown in place of the host. */
  organization?: string | null;
}

/**
 * "to continue to <App>" (decision 7): the app's icon (or its initial on its accent), its name, and its
 * organisation or web address. The data must come from OneAuth's own answer for the flow's client — never
 * from a query parameter — so a link cannot make this line name an app of its own choosing. The accent tints
 * the edge and the initial only, never text, so contrast never depends on a client's colour.
 */
export function AppBrandHeader({ brand, lead = 'to continue to' }: { brand: AppBrand | null; lead?: string }) {
  if (!brand) return null;
  const accent = safeAccent(brand.accent);
  const icon = safeIcon(brand.icon);
  const second = brand.organization ?? brand.host;
  return (
    <div
      className="mb-5 flex items-center gap-3 rounded-[12px] border border-[var(--p-line)] bg-[var(--p-ground)] px-3 py-2.5"
      style={accent ? { borderLeftColor: accent, borderLeftWidth: 3 } : undefined}
      data-accent={accent ?? undefined}
      data-testid="app-brand"
    >
      {icon ? (
        <img src={icon} alt="" className="size-10 shrink-0 rounded-[10px] bg-[var(--p-surface)] object-contain" referrerPolicy="no-referrer" />
      ) : (
        <span aria-hidden className="grid size-10 shrink-0 place-items-center rounded-[10px] text-[16px] font-bold text-white" style={{ background: accent ?? 'var(--p-primary)' }}>
          {brand.name.trim().charAt(0).toUpperCase() || '?'}
        </span>
      )}
      <div className="min-w-0 text-[13.5px] leading-snug">
        <p className="text-[12.5px] text-[var(--p-muted)]">{lead}</p>
        <p className="truncate text-[15px] font-semibold">{brand.name}</p>
        {second && <p className="truncate text-[12.5px] text-[var(--p-muted)]">{second}</p>}
      </div>
    </div>
  );
}
