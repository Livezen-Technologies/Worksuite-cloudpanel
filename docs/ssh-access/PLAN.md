# SSH Access Management: plan

Builds the owner's SSH Access Management spec (temporary, approved, logged staff access to servers) on what the panel
already has. Read `AUDIT.md` first: it lists the existing pieces this reuses and corrects the spec where the repo
differs (Laravel, not CodeIgniter; an SSH gateway and an xterm terminal already exist; `user_ssh_keys` and the
hash-chained `audit_logs` already cover two proposed tables).

**Phase 1 (this branch) grants no shell.** It ships the access model, the lifecycle, the permissions, the screens, the
expiry job and the activity log. An "active" access in phase 1 is a record that says who may reach which server, why
and until when. Nothing on a node changes and no credential is issued, which the UI says on every SSH screen.

## 1. Phases

| Phase | Content | Node change | Gate |
|---|---|---|---|
| **1. Access model** (this branch) | Tables, RBAC permissions, lifecycle (pending → approved → active → expired; revoked, rejected), approve/reject/extend/revoke, emergency revoke-all, policies (default + per environment/group/server), server SSH tab, Security › SSH Access Management, scheduled expiry, activity log + hash-chained audit, `authorizeConnection()` decision function (fail closed, unit tested, not yet called by anything) | None | Owner decisions D1–D4 before phase 2 |
| **2. Certificates and external SSH** | OpenSSH user CA (§5), `ssh_certificates`, agent commands `ssh.configure` / `ssh.grant` / `ssh.revoke` (§4), per-grant Unix account, step-up MFA, server assignment for "Server Admin: Assigned", "Copy access configuration" with a real cert, SSH gateway routes `host` targets | Agent release (signed, `AGENT-SIGNING.md`), sshd drop-in, one Unix account per active grant | Agent signing key in place; owner D1, D2, D5 |
| **3. Web terminal and evidence** | Host web terminal on the existing xterm/relay stack (multiple tabs, countdown, reconnect inside the window, banner, recording indicator), recordings (asciicast, existing pipeline), command log (auditd `execve` for `ws-*` accounts, sudo I/O log), SFTP transfer log (`sftp-server -l INFO`), Live sessions tab, terminate session | auditd rules, sudoers drop-ins | Phase 2 live on one non-production node for a week |
| **4. Long tail** | Session playback UI, recordings on S3-compatible storage with retention, CSV exports per table, policies by project and organisation, staff "request extension" flow, IP allow lists from mesh SSH lock, concurrent-session limits, emergency recovery drill | — | — |

## 2. Data model: the 11 proposed tables

| Proposed | Decision | Phase |
|---|---|---|
| `ssh_access_requests` | **Merged into `ssh_access_grants`.** A request is a grant in `pending`; a separate table would copy every field and split one lifecycle across two rows. | 1 |
| `ssh_access_grants` | **New.** org, server, user (grantee), requested_by, access_level, connection_methods, purpose (required), ticket_ref, project_id, user_ssh_key_id, policy_id + policy snapshot, duration_minutes, starts_at, activated_at, expires_at, status, decided_by/at/notes, revoked_by/at/reason, extensions count, original_expires_at | 1 |
| `ssh_access_policies` | **New.** name, scope (`organization` / `environment` / `server_group` / `server`) + scope value, allowed levels, allowed methods, max duration, approval required (always / privileged / production / never), require MFA, allow sudo, allowed source CIDRs, max concurrent sessions, max extensions, enabled. One default per organisation, created on demand. | 1 |
| `ssh_public_keys` | **Existing `user_ssh_keys`** (per person, fingerprint, last used, Account › SSH keys). Grants reference one by `user_ssh_key_id`. | 1 |
| `ssh_certificates` | **New in phase 2.** grant_id, serial (monotonic per CA), key_id, principals, valid_after/before, key fingerprint, ca_fingerprint, revoked_at. Feeds the KRL. | 2 |
| `ssh_sessions` | **Extend `terminal_sessions`** (add `server_id`, `ssh_access_grant_id`, `kind` = container/host, `method` = web/ssh/sftp, source IP). The relay protocol, single-use tokens, status poll, close reasons and recording upload already work on that table. | 2–3 |
| `ssh_session_recordings` | **Existing recording columns** on `terminal_sessions` (`recording_path`, `recording_stored`, `recording_bytes`), asciicast v2 on `security.relay.recording_disk`. Phase 4 moves the disk to S3. | 3 |
| `ssh_command_logs` | **New in phase 3.** session_id, grant_id, ts, uid, cwd, argv (redacted), exit status where auditd gives it, sudo flag. | 3 |
| `ssh_file_transfer_logs` | **New in phase 3.** session_id, grant_id, ts, direction, path, bytes, result. | 3 |
| `ssh_approval_logs` | **Merged into `ssh_access_events`** (events `approved`, `rejected` with approver, time and notes). | 1 |
| `ssh_audit_logs` | **`ssh_access_events` + `audit_logs`.** `ssh_access_events` is the structured, append-only timeline (grant, server, user, actor, event, from → to status, notes, meta) that the screens filter by server, user, purpose and event. Every event is also written to the hash-chained `audit_logs` (action `ssh.*`) so it is tamper-evident and verifiable. The model refuses updates and deletes. | 1 |

## 3. Lifecycle

Stored states: `pending`, `approved`, `active`, `expired`, `revoked`, `rejected`. Shown states derived on read:
`connected` (active with a live session; phase 2+) and `expiring soon` (active, ≤ 15 minutes left).

```
create ──► pending ──approve──► approved ──starts_at reached──► active ──expires_at──► expired
   │          │                    │                              │
   │          ├─reject──► rejected  ├─revoke──► revoked             ├─revoke──► revoked
   │          ├─revoke (withdraw)─► revoked                         └─extend (stays active, new expires_at)
   │          └─approval TTL passed──► expired
   └─(creator may approve and policy does not require a second person)──► approved / active at once
```

Rules (all enforced in `SshAccessService`, all tested):
- **Who approves**: anyone holding `ssh.approve`, never the grantee and never the requester (second person).
  An access is created already approved only when the creator holds `ssh.approve` and the policy does not require
  approval for this level and environment (so an approver may give themselves non-production, non-privileged access,
  D10). Default policy: approval for production servers and for administrator/custom (sudo) access, so a super admin
  giving anyone, themselves included, sudo on production still needs a second person, and the creator of a request
  can never approve it.
- **Window**: `expires_at = (starts_at or the approval time) + duration`; a late approval does not move a scheduled
  window, and a request whose window has passed can no longer be approved. Durations 15 m, 30 m, 1 h, 2 h, 4 h, 8 h,
  24 h, capped by the policy. Pending requests expire after `platform.approval_ttl_hours` (24 h) or when their
  scheduled window has passed, whichever is first.
- **Extend**: active only, by `ssh.extend` holders (staff without it get "ask an approver"); one of the same
  durations; the total from activation may not exceed the policy maximum (default 24 h) and the policy's maximum
  number of extensions (default 2). Old and new expiry are logged.
- **Revoke**: the grantee may revoke their own access in any open state (withdraw a request, end early); revoking
  someone else's needs `ssh.revoke`. Reason required. Super admins have **revoke all** (every open access in the
  organisation, reason required; logged once per access).
- **Terminal states** (`expired`, `revoked`, `rejected`) accept no transition. Every transition runs inside a row lock
  (`lockForUpdate`) so a revoke racing the expiry job or a double approve leaves exactly one result.
- **Read-time truth**: an `active` row whose `expires_at` passed is reported and treated as expired even before the
  job runs, so the one-minute schedule is never a window of extra access.

## 4. Expiry that ends established sessions (phase 2 design)

Certificate expiry alone does not end a session that is already open (sshd checks the certificate only at
authentication). The design does not rely on it:

1. **One Unix account per grant** (`ws-<8 hex of the grant id>`), created by the agent when the grant becomes active,
   member of group `ws-access`, home on tmpfs or under `/home/ws-access`, no password, shell `/bin/bash` or the
   restricted monitoring wrapper. The certificate's only principal is that account. The account belongs to one grant,
   so killing "the grant's sessions" is killing that account's processes, with no guessing about which sshd child is
   whose.
2. **`ssh.revoke {grant_id, account, serial}`** (new agent command, signed like every other, pushed over the relay
   control connection; falls back to the next heartbeat): add the serial to the KRL (`RevokedKeys`), empty the
   principals file, `loginctl terminate-user` + `pkill -KILL -u <account>`, lock the account (`usermod -L -e 1`),
   remove sudoers drop-in, then delete the account and home after the evidence has been shipped. Result reports
   the processes killed.
3. **Local dead-man timer**: `ssh.grant` carries `expires_at`; the agent arms a timer and runs the same revoke
   itself at expiry even if the panel or the network is down. The panel's job is the second line, not the only one.
4. **Panel side**: the `ssh:expire` job (phase 1, every minute) moves rows to `expired`; from phase 2 it also queues
   `ssh.revoke` and marks `enforcement = kill_pending` until the agent confirms. Unconfirmed after 2 minutes raises
   an alert (existing `AlertService`) and the Live sessions tab shows the node as "revocation unconfirmed".
5. **Certificate validity** equals the grant window (≤ 24 h), so a stolen certificate is useless after expiry even
   on a node that missed the revoke; the KRL covers the time before.

## 5. Certificate authority (phase 2 design)

- **One OpenSSH user CA per panel install** (ed25519), not per organisation: the panel already holds root on every
  node through the agent, so per-org CAs add key management without reducing blast radius. Private key encrypted at
  rest with its own key-encryption key (`SSH_CA_KEK`, not `APP_KEY`), never leaves the panel host, never logged.
- **Trust on nodes** through `ssh.configure`: writes `/etc/ssh/sshd_config.d/50-worksuite.conf`
  (`TrustedUserCAKeys /etc/ssh/worksuite_ca.pub`, `RevokedKeys /etc/ssh/worksuite_krl`,
  `AuthorizedPrincipalsFile /etc/ssh/worksuite_principals/%u`, and for `Match Group ws-access`:
  `AllowTcpForwarding no`, `X11Forwarding no`, `PermitTunnel no`, `AllowAgentForwarding no`), runs `sshd -t`, reloads,
  and **rolls back if `sshd -t` fails or the agent cannot confirm within 2 minutes** (the mesh SSH-lock confirm
  pattern). Existing root keys and the owner's access are untouched (D3).
- **Rotation**: the trust file holds the current and the next CA public key; rotate by adding next, switching
  issuance, removing old after 24 h.
- **Certificates**: issued at activation, `key_id = "wsg:<grant id> <email>"`, serial monotonic, principal = the grant's
  account, `valid_after = now − 60 s`, `valid_before = expires_at`; extensions only `permit-pty` (no forwarding, no
  agent, no X11, no user-rc); critical options `source-address` from the policy CIDRs and, for restricted monitoring,
  `force-command` to the monitoring wrapper. Re-issued on extend; the old serial goes into the KRL.
- **Access levels → node**: restricted monitoring = forced command wrapper with an allow-list (`ps`, `top`, `df`,
  `journalctl -u`, `docker ps`, `docker logs` …); standard = ordinary user, no sudo; administrator = sudoers drop-in
  `ws-<id> ALL=(ALL) ALL` with `Defaults log_input,log_output` (password-less sudo is D4); custom = a policy's
  explicit sudo command list. Root login for staff is never issued.

## 6. Fail-closed rules

- Any permission, policy or server lookup that fails refuses the request; there is no default-allow path.
- A policy that cannot be parsed, is disabled, or does not allow the requested level, method or duration refuses
  creation and refuses `authorizeConnection()`.
- `authorizeConnection(grant, user, method, ip)` (phase 1 code, phase 2 caller) answers yes only if: status is `active`,
  now is inside `[activated_at, expires_at)`, the user is the grantee, the method was granted, the grant's server
  exists and is not in maintenance, and the snapshot policy allows the source IP. Any exception → no.
- External SSH requires a registered public key; no key, no certificate.
- Phase 2: if the agent cannot confirm `ssh.configure`, the node shows "SSH access not enforceable" and new grants on
  it are refused; if `ssh.revoke` is not confirmed, an alert fires and the node is listed until it is.
- Audit write failure aborts the transition (event and audit entry are written in the same transaction).
- Emergency: "Revoke all" from the central page; break-glass recovery (D6) is the owner's existing root key on each
  node, never a panel feature.

## 7. Permissions (wired in phase 1)

`config/rbac.php`, group "SSH access"; a migration re-runs the reference seeder; custom roles can use them.

| Permission | Super Admin | Server Admin (`infra_admin`, `devops`) | Staff (`support`) | Viewer |
|---|---|---|---|---|
| `ssh.view` – SSH tab, own accesses, own logs | all | all | all | read |
| `ssh.view_all` – everyone's accesses and logs | all | all ¹ | — | read |
| `ssh.request` – create/request access for yourself | all | all | all | — |
| `ssh.assign` – create access for someone else | all | all | — | — |
| `ssh.approve` – approve / reject | all | all | — | — |
| `ssh.extend` – extend (staff: ask an approver) | all | all | — | — |
| `ssh.revoke` – revoke anyone's (own is always allowed) | all | all ¹ | — | — |
| `ssh.policies` – configure policies | all | all | — | — |
| `ssh.emergency` – revoke every open access | all | — | — | — |
| `ssh.connect.web` / `ssh.connect.ssh` / `ssh.connect.sftp` – methods that may be granted to the person | all | all | all | — |
| Manage user permissions | existing `users.manage` (Users & Teams, Role editor) | | | |
| Execute privileged commands | access level + policy (`allow_sudo`), not a role grant | | | |

¹ Spec says "Assigned". Bound to `all` in phase 1 because servers have no assignment yet (D2).

## 8. Endpoints (phase 1)

All under `/api/v1`, Sanctum + tenant, `perm:` middleware plus service-level checks on every call.

| Method | Path | Permission |
|---|---|---|
| GET | `/servers/{id}/ssh/access` (list + stat cards) | `ssh.view` (own only without `ssh.view_all`) |
| POST | `/servers/{id}/ssh/access` | `ssh.request` (self) / `ssh.assign` (others) |
| GET | `/servers/{id}/ssh/activity` | `ssh.view` |
| GET | `/ssh/overview`, `/ssh/access`, `/ssh/access/{id}`, `/ssh/activity` (`?format=csv`) | `ssh.view` |
| GET | `/ssh/options` (levels, durations, methods, people, keys, what you may do) | `ssh.view` |
| POST | `/ssh/access/{id}/approve`, `/reject` | `ssh.approve` |
| POST | `/ssh/access/{id}/extend` | `ssh.extend` |
| POST | `/ssh/access/{id}/revoke` | own, or `ssh.revoke` |
| POST | `/ssh/access/revoke-all` | `ssh.emergency` |
| GET / POST / PATCH | `/ssh/policies`, `/ssh/policies/{id}` | `ssh.view` / `ssh.policies` |

Spec §10's session endpoints (`/servers/{id}/ssh/sessions`, `/ssh/sessions/{id}/terminate|logs|recording`) arrive
with phase 3. Artisan: `ssh:expire` every minute.

## 9. Owner decisions

| # | Question | Recommendation |
|---|---|---|
| D1 | Where does the SSH CA private key live? | On the panel host, encrypted with a separate `SSH_CA_KEK`; one CA per install. A separate signer or HSM adds little while the agent already gives the panel root on every node. |
| D2 | "Server Admin: Assigned" needs server assignment. Add a `server_members` table (like `application_members`) or use server groups? | Server groups: assign people to a group, the existing `server_group_id` scopes them. Until then Server Admins see all (phase 1). |
| D3 | May the agent change `PermitRootLogin` / password login on nodes? | No. Phase 2 only adds a drop-in for `ws-access`; hardening root login is a separate, per-node, confirmed change because it can lock the owner out. |
| D4 | Administrator level: sudo with or without password? Accounts have no password. | Password-less sudo, every sudo logged with I/O logging, only for administrator level and only with approval + MFA step-up. |
| D5 | Step-up MFA for production and privileged access: TOTP/passkey at request time, at connect time, or both? | At connect time (phase 2), within the last 10 minutes; requesting stays cheap. Staff without a second factor cannot get privileged or production access. |
| D6 | Emergency recovery when the panel is down | Owner's own root key per node stays the break-glass path; document it in `docs/runbooks`; never a panel bypass. |
| D7 | Publish the SSH endpoints through the API Manager gateway? | Not in phase 1–2. They stay panel-only (admin route names are outside `GatewayAuthenticator::ROUTE_PREFIXES`). Register them once a gateway client needs them. |
| D8 | Customer organisations (role `owner`) using SSH access on their own VPS | Not now: platform staff only. Revisit with the VPS product. |
| D9 | Retention of SSH events and recordings | Events follow the organisation's audit retention (default 365 days); recordings 90 days on S3 (phase 4). |
| D10 | Self-approval for super admins on non-production, non-privileged access | Allowed (policy `approval: production_or_privileged`); production or sudo always needs a second person. |
