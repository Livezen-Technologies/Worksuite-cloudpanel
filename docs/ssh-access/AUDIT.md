# SSH Access Management: audit of what exists

Owner spec: "WorkSuite Panel – SSH Access Management Enhancement" (2026-12-02), kept outside the repo at
`LHCP-deploys/specs/panel-ssh-access-management.md`. The spec says the architecture, endpoints and tables are
proposals and asks for this audit first. Read on `origin/main` at 19401d2 (panel 1.62.1).

## 0. Corrections to the spec

| Spec says | Repo has | Consequence |
|---|---|---|
| CodeIgniter 4 backend (§12) | **Laravel 12** (`api/`, `artisan`, Eloquent, Sanctum) | Everything is built the Laravel way: migrations, Eloquent models, `routes/api.php`, artisan commands, PHPUnit feature tests. |
| Tailwind CSS Plus v4 | Tailwind v4 + the vendored WorkSuite UI shell (`@worksuite/react`, `web/vendor/worksuite-ui/`) and the panel's own component set (`web/src/components`) | The new screens use the panel components below, not new kit markup. |
| Redis | Not used by the panel (cache `array`/file, queue `sync`/database) | Session revocation does not need Redis: the agent's control connection already pushes commands (§2). |
| "OpenSSH (or Teleport) gateway" | A Go **relay** with an **SSH listener** already exists (`agent/internal/relay/sshgw.go`) | The gateway is extended, not added. Teleport would duplicate it. |
| Proposed `ssh_public_keys` | `user_ssh_keys` exists (per person, fingerprint, last used) | Reused; not duplicated. |
| Proposed `ssh_audit_logs` | `audit_logs` is hash-chained per organisation and verifiable (`AuditLogger::verify`) | Every SSH action is written there too; the SSH table is the structured, filterable timeline. |

## 1. The server page

`web/src/pages/admin/ServerDetail.tsx` (route `/admin/servers/:id`). Tabs are a const array:
Overview, Containers, Applications, Networks, Volumes, Storage, Monitoring, Logs, **Security**, **Firewall**, Backups,
Cleanup, Tunnel, Routes, **Agent**, Settings.

- **Security** today: the server's audit events (`GET /audit-logs?server_id=`) and a fixed "Agent transport" card. No
  SSH content. Antivirus per-server controls live in `ServerSecurityService` (`servers.security` JSON).
- **Firewall**: `components/ServerFirewallPanel.tsx` → `Admin/ServerFirewallController` (nftables per host, `firewall.*`
  permissions). Mesh "SSH lock" (`MeshController::lockSsh`, agent `mesh.go`) restricts port 22 to mesh CIDRs with a
  confirm-or-roll-back timer. That is the existing network control for sshd and the place IP restrictions for staff SSH
  should come from.
- **Agent**: version, heartbeat, restart/update/revoke (`ServerController::agent`, `revokeAgent`).
- **Pattern to follow**: a tab renders a self-contained panel component (`ServerFirewallPanel`, `CleanupPanel`,
  `TunnelPanel`) that owns its queries. The SSH tab is `components/ssh/ServerSshPanel.tsx` in the same way.

## 2. The agent and how actions run on a node

- **Agent** (`agent/`, Go, runs as root, outbound only). Heartbeat every 15 s; commands are pulled with the heartbeat
  or **pushed over the relay control connection** (`agent/internal/relay/relay.go: pushCommand`), which is what makes
  sub-second session kill possible.
- **Command channel**: `App\Services\CommandBus::dispatch()` queues an `agent_commands` row. On delivery it is signed
  `HMAC-SHA256(hmac_key, id.type.canonical_json(payload).issued_at)` (`App\Support\CommandSigner`,
  `agent/internal/signing`). The agent refuses commands older than 10 minutes, types outside its closed list
  (`CommandBus::TYPES`, ~120 types), types disabled in `/etc/dockermgr/policy.json` (fails closed, can only narrow),
  and ids already in its journal. **There is no SSH/sshd command type today** (no CA trust, no principal, no session
  kill on the host).
- **Agent identity**: mTLS client certificates from the panel's own X.509 CA (`AgentCertificateService`,
  `AgentCertificate`). This is an X.509 CA for agents, **not an OpenSSH user CA**; none exists.
- **Signed agent releases**: ed25519 release key, procedure in `docs/devops-agent/AGENT-SIGNING.md`. Any new agent
  command for SSH needs an agent release, so it depends on that procedure.

## 3. Existing shell, terminal and SSH code

| Piece | What it does | Files |
|---|---|---|
| Web terminal | xterm.js 5.5 + fit addon, browser ↔ relay WebSocket, single-use token, time limit, "End session" | `web/src/components/Terminal.tsx`, `TerminalSessions.tsx` |
| Terminal sessions | `terminal_sessions` (user, container, shell_user, expires_at, connected_at, ended_at, close_reason, ip, recording) | `TerminalService`, `TerminalSession`, `Admin/TerminalSessionController` |
| Relay | Go service: browser WebSocket, agent control connection, status polling ("end session" within one poll), asciicast v2 recording upload | `agent/cmd/relay`, `agent/internal/relay/*`, `routes/relay.php`, `Relay/RelayController` |
| Agent side | `terminal.open`: Docker exec of a fixed shell, **non-root**, in one container, ends at `expires_at` | `agent/internal/executor/terminal.go` |
| SSH gateway | `ssh -p 2222 <container>@panel`: key → user via `user_ssh_keys`, becomes an ordinary terminal session (same permission, approval, recording) | `SshGatewayService`, `agent/internal/relay/sshgw.go`, `config/security.php ssh_gateway` (off by default) |
| Personal SSH keys | Paste or generate ed25519/ECDSA/RSA≥2048 keys, fingerprint, last used, max 20 | `user_ssh_keys`, `SshKeyController`, `App\Support\SshKeys`, `components/SshKeys.tsx` |
| Org deploy keys | `ssh_keys` (organisation-owned, encrypted private key) for git/builds | `SshKey` |
| Recordings | asciicast v2 on a configurable disk (`security.relay.recording_disk`), size cap | `TerminalService::storeRecording` |

**Gap**: all of this is **container** shells. Nothing opens a shell on the **host**, issues SSH certificates, writes
`TrustedUserCAKeys`/`AuthorizedPrincipalsFile`, or kills a host sshd session. The terminal stack (xterm, relay,
recording, single-use tokens, status poll) is reusable for the host web terminal; the SSH gateway is reusable as the
"external SSH" entry point.

## 4. RBAC, roles, approvals, MFA

- **Permissions** are declared in `config/rbac.php` (`permissions` with label + group, `roles` with grants
  `all|own_org|assigned|read` and optional `+approval`). `ReferenceDataSeeder` writes them to `permissions`,
  `roles`, `role_permissions`; a migration re-runs the seeder so a new permission reaches existing installs
  (pattern: `2026_11_12_120000_sync_rbac_for_customers.php`). The matrix is read from the tables (`App\Support\Rbac`).
- **Custom roles**: `Admin/RoleController` + `pages/admin/RoleEditor.tsx` let super admins build roles from any
  permission, so new SSH permissions appear there automatically (this is "manage user permissions" by role).
- **Checks**: `perm:` route middleware (`RequirePermission`, any-of with `|`, read-only on safe methods) and
  `Authorizer::authorize()` for resource checks. The `assigned` constraint means **application membership**
  (`application_members`); there is **no server assignment** model, so "Server Admin: Assigned" from spec §3 has
  nothing to bind to yet.
- **Spec roles → existing roles**: Super Admin = `super_admin`; Server Admin = `infra_admin`, `devops`;
  Staff = `support`; Auditor = `viewer`. Customer roles (`owner`, `developer`, `billing`) are org-tenant roles.
- **Approvals**: `ApprovalService` (second person, requester cannot approve, `approvals.decide`, TTL
  `platform.approval_ttl_hours` = 24, single use). It is built for "park an action, run it on approval"; SSH access
  needs a lifecycle with scheduled start, extension and expiry, so it gets its own state machine and reuses the rules
  (second person, TTL), not the `approvals` table.
- **MFA**: TOTP (`Totp`, `mfa_enabled`) and passkeys (`hasSecondFactor()`); organisation setting
  `security.require_mfa` forces enrolment. **There is no step-up** (no "MFA within the last N minutes" check on an
  action). Spec §11 "MFA for production and privileged access" needs one.

## 5. Audit, logs, retention

- `AuditLogger::log()` → `audit_logs`, hash-chained per organisation, gateway caller recorded, `verify()`; filtered
  by `action` prefix, `server_id` (resource), user; CSV export (`AuditLogController`). Pruned by `audit:prune` after
  `general.audit_retention_days` (default 365).
- Rows are append-only in practice (no update/delete endpoint). Staff cannot edit them.
- Logs live in the panel's database, i.e. **off the accessed server** already (spec §11).

## 6. Scheduling, settings, API Manager

- **Scheduler**: `routes/console.php` `Schedule::command(...)->everyMinute()->withoutOverlapping()`; closest analogue
  `firewall:expire-ips` (expire rows whose `expires_at` passed).
- **Settings**: per-organisation JSON (`$org->setting('security.require_mfa')`), edited under Settings › Security.
- **API Manager**: `openapi/generate.py` publishes only route names `app.*`, `me.*`, `jobs.*`, `enterprise.*`, `auth.*`
  (`GatewayAuthenticator::ROUTE_PREFIXES`); admin routes are not exposed through the gateway. `docs/api-manager.md`
  holds the registration data. SSH admin routes stay panel-only until the owner decides (PLAN §9, D7).

## 7. UI building blocks to reuse (Tailwind v4 + WorkSuite tokens, light and dark)

`Card`, `PageHeader`, `StatTile`, `Field`, `Empty`, `Toggle` (`components/Card.tsx`); `Tabs`; `DataTable` (search,
filters, saved views, export, row actions); `Badge`/`StatusBadge`/`toneFor` (status words, never colour alone);
`Modal`, `Drawer`, `ConfirmDialog` (`Overlay.tsx`); `WizardShell`, `WizardChoice`, `WizardSection` (the add-server and
new-app wizards); `Select` (Headless UI listbox); `CopyButton`; `useList`/`useOne`/`useAction` (idempotency key, toast,
cache invalidation). Icons through `components/Icon.tsx` (Lucide via WorkSuite UI). Admin menu: `ADMIN_SECTIONS` in
`pages/admin/AdminLayout.tsx`; the Security section has Firewall and Antivirus.

## 8. Gaps this work has to close

1. No host-level access model: who may reach which server, for how long, for what purpose.
2. No SSH certificate authority and no agent command to trust one or to kill a host session.
3. No server assignment for "Server Admin: Assigned".
4. No step-up MFA.
5. No host shell (web or SSH) at all; the existing terminal is container-only, non-root by design.
6. Audit entries exist but there is no per-access timeline, filter by task/purpose, or SSH-specific retention.
