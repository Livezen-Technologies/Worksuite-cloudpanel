import { Icons, type IconComponent } from '@worksuite/react'

/**
 * Named icons for navigation and buttons. They map onto the WorkSuite icon set (`Icons` from `@worksuite/react`,
 * Lucide), the only icon set WorkSuite apps use, so the panel and the shared shell share one icon language.
 * The name keys and the component's props are unchanged, so call sites are untouched.
 */
export const ICONS: Record<string, IconComponent> = {
  logo: Icons.Server,
  search: Icons.Search,
  bell: Icons.Bell,
  menu: Icons.Menu,
  close: Icons.X,
  sun: Icons.Sun,
  moon: Icons.Moon,
  copy: Icons.Copy,
  check: Icons.Check,
  chevron: Icons.ChevronRight,
  logout: Icons.LogOut,
  grid: Icons.LayoutGrid,
  server: Icons.Server,
  box: Icons.Box,
  rocket: Icons.Rocket,
  store: Icons.Store,
  layers: Icons.Layers,
  image: Icons.Image,
  share: Icons.Share2,
  disk: Icons.HardDrive,
  globe: Icons.Globe,
  shield: Icons.ShieldCheck,
  db: Icons.Database,
  archive: Icons.Archive,
  pulse: Icons.Activity,
  file: Icons.FileText,
  clock: Icons.Clock,
  users: Icons.Users,
  tag: Icons.Tag,
  wallet: Icons.Wallet,
  card: Icons.CreditCard,
  chart: Icons.ChartColumn,
  refund: Icons.ReceiptText,
  pause: Icons.Pause,
  gear: Icons.Settings,
  user: Icons.CircleUser,
  eye: Icons.Eye,
  pencil: Icons.SquarePen,
  trash: Icons.Trash2,
  duplicate: Icons.Copy,
  download: Icons.Download,
  dots: Icons.Ellipsis,
  funnel: Icons.Funnel,
  columns: Icons.Columns3,
  adjust: Icons.SlidersHorizontal,
  list: Icons.List,
  table: Icons.Table,
  bookmark: Icons.Bookmark,
  refresh: Icons.RefreshCw,
  play: Icons.Play,
  stop: Icons.Square,
  up: Icons.ChevronUp,
  down: Icons.ChevronDown,
  left: Icons.ChevronLeft,
  warn: Icons.TriangleAlert,
  inbox: Icons.Inbox,
  plus: Icons.Plus,
  density: Icons.Rows2,
}

export function Icon({ name, size = 18, className }: { name: keyof typeof ICONS | string; size?: number; className?: string }) {
  const Glyph = ICONS[name]
  if (!Glyph) {
    // An unknown name reserves its space rather than collapsing the layout.
    return <span aria-hidden="true" style={{ width: size, height: size }} className={`inline-block ${className ?? ''}`} />
  }

  return <Glyph aria-hidden="true" width={size} height={size} className={className} />
}
