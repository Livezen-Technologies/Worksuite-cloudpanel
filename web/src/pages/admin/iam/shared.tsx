import { Badge } from '../../../components/Badge'
import type { R } from '../../../lib/util'

/** Users, roles and permissions (docs/iam/PLAN.md): types and small pieces shared by the IAM pages. */

export type RoleKind = 'system' | 'template' | 'custom'
export interface RoleSummary { name: string; label: string; scope: string; description: string | null; kind: RoleKind; custom: boolean; archived: boolean; service: boolean; members: number; permission_count?: number }
export interface CatalogPermission { name: string; label: string; group: string; action: string; cell: string; standard: boolean }
export interface CatalogModule { key: string; label: string; permissions: CatalogPermission[] }
export interface Catalog { actions: { key: string; label: string }[]; modules: CatalogModule[]; total: number }
export interface Grant { constraint: string; requires_approval: boolean }
export type Grants = Record<string, Grant>

export const REACH: Record<string, string> = { all: 'Everything', own_org: 'Own organisation', assigned: 'Assigned only', read: 'Read only' }
export const SCOPES = [['platform', 'Staff', 'For your own team running the platform'], ['customer', 'Customers', 'For people in a hosting customer’s organisation'], ['both', 'Both', 'Can be given to staff and customers']] as const
export const pretty = (s: string) => s.replace(/[_.]/g, ' ').replace(/^\w/, (c) => c.toUpperCase())

export function toRole(r: R | string): RoleSummary {
  if (typeof r === 'string') return { name: r, label: pretty(r), scope: 'platform', description: null, kind: 'template', custom: false, archived: false, service: false, members: 0 }
  return {
    name: String(r.name), label: String(r.label ?? pretty(String(r.name))), scope: String(r.scope ?? 'platform'), description: (r.description as string | null) ?? null,
    kind: (r.kind as RoleKind) ?? (r.custom ? 'custom' : 'template'), custom: !!r.custom, archived: !!r.archived, service: !!r.service, members: Number(r.members ?? 0),
    permission_count: r.permission_count === undefined ? undefined : Number(r.permission_count),
  }
}

export function KindBadge({ kind }: { kind: RoleKind }) {
  return kind === 'system' ? <Badge tone="y">System</Badge> : kind === 'custom' ? <Badge tone="b">Custom</Badge> : <Badge tone="n">Template</Badge>
}

/** The status shown for a member: suspended, expired (an invitation past its date), invited (not yet accepted) or active. */
export const memberStatus = (r: R) => (r.status === 'suspended' ? 'suspended' : r.invite_status === 'expired' ? 'expired' : r.invited ? 'invited' : String(r.status ?? 'active'))

export function Avatar({ name, size = 32 }: { name?: unknown; size?: number }) {
  const initials = String(name ?? '?').split(' ').filter(Boolean).map((x) => x[0]).join('').slice(0, 2).toUpperCase()
  return <span aria-hidden="true" style={{ width: size, height: size }} className="rounded-full bg-sel text-accent-fg text-xs font-bold flex items-center justify-center flex-none">{initials}</span>
}

/** "password+mfa" → "Password + 2FA", "sso" → "WorkSuite SSO". */
export function signIn(r: R): string {
  const m = String(r.sign_in_method ?? 'password').toLowerCase()
  const base = m.split('+')[0]
  const label = base === 'passkey' ? 'Passkey' : base === 'sso' || base === 'oidc' ? 'WorkSuite SSO' : 'Password'
  return r.mfa_enabled || m.includes('mfa') ? `${label} + 2FA` : label
}
