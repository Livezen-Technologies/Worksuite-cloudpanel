/**
 * The WorkSuite mark and wordmark (the site's own geometry). `light` is for the navy brand panel.
 */
export function WorkSuiteLogo({ light = false, className = '' }: { light?: boolean; className?: string }) {
  return (
    <span className={`flex items-center gap-1.5 ${className}`}>
      <svg viewBox="0 0 140 160" className="h-[26px] w-auto" aria-hidden>
        <rect x="40" y="18" width="95" height="94" fill="#0a6cff" />
        <rect x="2" y="62" width="43" height="46" fill="#00daf2" />
        <rect x="45" y="109" width="45" height="46" fill="#00daf2" />
        <rect x="45" y="64" width="45" height="45" fill={light ? '#001842' : 'var(--p-surface)'} />
      </svg>
      <span className="text-[22px] leading-none tracking-[-0.045em]">
        <span className={light ? 'font-extrabold text-white' : 'font-extrabold'}>work</span>
        <span className={light ? 'font-medium text-[#a9b8d6]' : 'font-medium text-[var(--p-muted)]'}>suite</span>
      </span>
    </span>
  );
}
