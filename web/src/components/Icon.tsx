import {
  Activity, Archive, Box, Check, ChevronRight, CircleUser, Clock, Copy, Database, FileText, Globe, HardDrive,
  Image, Layers, LayoutDashboard, LogOut, Menu, Moon, Rocket, Search, Bell, Server, Settings, Share2,
  ShieldCheck, Store, Sun, Tag, Users, X,
} from 'lucide-react'
import type { ComponentType, SVGProps } from 'react'

type IconComponent = ComponentType<SVGProps<SVGSVGElement> & { size?: number | string; strokeWidth?: number | string }>

/**
 * Named icons for navigation and buttons, drawn from Lucide: the icon set of
 * WorkSuite UI (@worksuite/icons), so the panel and the shared header,
 * launcher and sidebar speak one icon language. The name keys and the
 * component's props are unchanged, so call sites are untouched.
 */
const ICONS: Record<string, IconComponent> = {
  logo: Box,
  search: Search,
  bell: Bell,
  menu: Menu,
  close: X,
  sun: Sun,
  moon: Moon,
  copy: Copy,
  check: Check,
  chevron: ChevronRight,
  logout: LogOut,
  grid: LayoutDashboard,
  server: Server,
  box: Box,
  rocket: Rocket,
  store: Store,
  layers: Layers,
  image: Image,
  share: Share2,
  disk: HardDrive,
  globe: Globe,
  shield: ShieldCheck,
  db: Database,
  archive: Archive,
  pulse: Activity,
  file: FileText,
  clock: Clock,
  users: Users,
  tag: Tag,
  gear: Settings,
  user: CircleUser,
}

export function Icon({ name, size = 18, className }: { name: keyof typeof ICONS | string; size?: number; className?: string }) {
  const Glyph = ICONS[name]
  if (!Glyph) {
    // An unknown name reserves its space rather than collapsing the layout.
    return <span aria-hidden="true" style={{ width: size, height: size }} className={`inline-block ${className ?? ''}`} />
  }

  return <Glyph aria-hidden="true" width={size} height={size} className={className} />
}
