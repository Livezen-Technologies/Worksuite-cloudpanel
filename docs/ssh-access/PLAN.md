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
| **2. Certificates and external SSH** (slice 1, panel side, in 1.68.0: §10) | OpenSSH user CA (§5), `ssh_certificates`, agent commands `ssh.configure` / `ssh.grant` / `ssh.revoke` (§4), per-grant Unix account, step-up MFA, server assignment for "Server Admin: Assigned", "Copy access configuration" with a real cert, SSH gateway routes `host` targets | Agent release (signed, `AGENT-SIGNING.md`), sshd drop-in, one Unix account per active grant | Agent signing key in place; owner D1, D2, D5 |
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

## 10. Phase 2, slice 1: the CA, certificates and node enforcement, panel side (1.68.0)

Owner, 2026-12-03: "SSH phase 2 … the rest". D1, D2 and D5 were not answered one by one, so this slice builds
**D1 and D5 as recommended** (see the rows below). D2 (server assignment) is not needed yet and is not built.

### Switch and fail-closed rules

- Everything here sits behind `SSH_ACCESS_ENFORCE` (`config('security.ssh_access.enforce')`, **off by default**).
  - When it is off, the panel behaves exactly as in phase 1: records only, no agent command, no certificate.
  - When it is on, the rules below apply to accesses with **external SSH or SFTP**.
  - The web terminal on the host needs no account in this phase; it arrives with phase 3.
- **CA (D1).** There is one OpenSSH user CA per install.
  - Key: ed25519, created on first use.
  - Its private key is encrypted with `SSH_CA_KEK` (`base64:` + 32 bytes, AES-256-GCM), never with `APP_KEY`. It is decrypted only in memory to sign, then wiped.
  - No KEK, or an undecryptable key, means no CA. External SSH and SFTP are then refused (`ssh_ca_unavailable`, 409).
  - Tables: `ssh_certificate_authorities` (status current/next/retired, `next_serial`) and `ssh_certificates`.
- **Node readiness.** `POST /servers/{id}/ssh/enforcement` (`ssh.policies`) sends `ssh.configure` and puts the server in `pending`.
  - When the agent reports success, the server becomes `ready`. A failure becomes `failed`, and an old agent's "unknown command type" is reworded to "agent too old".
  - Until a server is `ready`, creating or approving an SSH/SFTP access on it is refused (`ssh_not_enforceable`, 409).
- **One Unix account per grant**, named `ws-<first 8 hex of the grant id>`.
  - Activation sends `ssh.grant`, and the grant goes `pending` → `enforced` when the agent confirms (or `failed`).
  - An extension sends `ssh.grant` again with the new expiry. The old window's certificate goes on the KRL, so the holder downloads a new one.
- **End of access.** Expiry or revocation of an activated grant revokes all its certificates (KRL) and sends `ssh.revoke`. The grant goes to `kill_pending`.
  - If the agent confirms, the grant becomes `revoked`, and the event records the processes killed.
  - If the agent reports failure, or has not confirmed after `SSH_REVOKE_CONFIRM_SECONDS` (default 120), the grant becomes `unconfirmed`. A `revocation_unconfirmed` event and a critical alert on the server follow (the alert feeds the Attention Center).
- **Certificates.** `POST /ssh/access/{id}/certificate` (holder only, active, `enforced`) issues a certificate for the access's registered key.
  - Principal: the grant's account only.
  - Validity: from 60 s before issue to the grant's `expires_at`.
  - Extensions: `permit-pty` only (no port, agent or X11 forwarding, no user rc).
  - `source-address` comes from the policy's CIDRs. Restricted monitoring gets `force-command /usr/local/sbin/ws-monitor`.
  - Serials are monotonic per CA, taken under a row lock on the CA row (no aggregate).
  - A new download revokes the previous certificate, so there is one live certificate per grant.
  - The response includes an `~/.ssh/config` block.
- **Step-up MFA (D5).** A certificate for a production server, sudo-level (admin/custom) access, or a policy with `require_mfa` needs a current TOTP code in the same request.
  - Without an authenticator app the answer is 403 `mfa_required`; a wrong code is 422. Passkey step-up is not built yet.
  - The person's current role must still allow the method (IAM Deny overrides apply).
- **Kept out of logs.** The certificate body is in neither the audit log nor the event meta, which record the serial, key fingerprint and validity only. The CA private key is never logged.
- **Tests.**
  - `api/tests/Unit/OpenSshTest.php` has OpenSSH's own `ssh-keygen` parse the certificates (which verifies the CA signature) and test the KRL. It skips if `ssh-keygen` is missing.
  - `api/tests/Feature/SshEnforcementTest.php` covers the lifecycle above.
  - `web/src/test/sshEnforcement.test.tsx` covers the UI.

### Agent side: the next slice (not in this PR)

Go is not installed on the build Mac, so the agent half could not be compiled or tested. Writing root-level sshd and
account code that has never been compiled into the shared agent was judged too risky. With enforcement off nothing is
sent; with it on, today's agents reject the commands as unknown, the server shows "not enforceable", and SSH/SFTP
accesses are refused. That is fail-closed.

The contract the agent must implement:

All three commands are signed like every command, added to the agent's closed type list, and can be disabled in
`policy.json`.

| Command | Payload | Agent must |
|---|---|---|
| `ssh.configure` | `ca_public_keys` (list of `ssh-ed25519 …` lines: current, plus next during a rotation), `krl` (base64 OpenSSH KRL), `group` (`ws-access`), `monitoring_command`, `confirm_within_seconds` (120) | See "`ssh.configure` steps" below. |
| `ssh.grant` | `grant_id`, `account`, `principal` (= account), `group`, `access_level` (monitoring/standard/admin/custom), `sudo` (`none`/`all`/`policy`), `sftp_only` (bool), `force_command` (or null), `expires_at` (RFC 3339 UTC), `source_cidrs`, `krl` | See "`ssh.grant` steps" below. |
| `ssh.revoke` | `grant_id`, `account`, `serials` (revoked now), `reason`, `krl` | See "`ssh.revoke` steps" below. |

**`ssh.configure` steps**

1. Write `/etc/ssh/worksuite_ca.pub`, `/etc/ssh/worksuite_krl` and `/etc/ssh/worksuite_principals/`.
2. Write the drop-in `/etc/ssh/sshd_config.d/50-worksuite.conf` (§5):
   - `TrustedUserCAKeys`, `RevokedKeys`, `AuthorizedPrincipalsFile /etc/ssh/worksuite_principals/%u`;
   - for `Match Group ws-access`: no TCP, agent or X11 forwarding and no tunnels.
3. Run `sshd -t`, then reload sshd.
4. Roll back if `sshd -t` fails or nothing confirms in time. Never touch root login or existing keys (D3).
5. Install the monitoring wrapper.

**`ssh.grant` steps** (idempotent per `grant_id`)

1. Create the account: no password, member of `ws-access`.
2. Write the principals file.
3. Write a sudoers drop-in for `all` (`log_input,log_output`); `policy` means the policy's command list.
4. Use the SFTP-only shell for `sftp_only`.
5. Install the KRL.
6. Arm a local dead-man timer at `expires_at` that runs the same steps as `ssh.revoke`.

**`ssh.revoke` steps** (idempotent)

1. Install the KRL.
2. Empty the principals file.
3. Run `loginctl terminate-user` and `pkill -KILL -u <account>`.
4. Lock the account with `usermod -L -e 1`.
5. Remove the sudoers drop-in.
6. ~~Delete the account and its home~~. Changed in 1.70.0 (§11): the account stays locked and its home is kept; it is never deleted by the agent.
7. Report `{"processes_killed": n, "account_locked": true, "home_kept": true}`.

The agent release follows `docs/devops-agent/AGENT-SIGNING.md`.

### Still to do in phase 2

- The agent half above, then a week on one non-production node before `SSH_ACCESS_ENFORCE` is turned on in production.
- Pushing `ssh.revoke` over the relay control connection for sub-second kills. Today it arrives with the next heartbeat (≤ 15 s), and the agent's dead-man timer covers expiry even when the panel is unreachable.
- CA rotation endpoint (add next → switch → retire). The data model and `ca_public_keys` already carry current + next.
- Passkey step-up; server assignment for "Server Admin: Assigned" (D2); the SSH gateway routing `host` targets.

### New owner decision

| # | Question | Recommendation |
|---|---|---|
| D16 (accepted 2026-12-03) | Super-administrator open-ended access (1.64.0) has no expiry, so a certificate couldn't be bounded. Issue one? | **No** (built: open-ended grants stay records and get no certificate or node account). A super admin who needs SSH takes a time-boxed access like everyone else (it is approved at once for them), so every credential still expires and lands on the KRL. Break-glass stays the owner's root key (D6). |

## 11. Spec v2 audit and the agent slice (1.70.0)

Input: the owner's "Panel SSH access v2" PDF, D1–D22, and the code at 1.69.0.

### 11.1 The SSH flow at 1.69.0

| Step | What happened at 1.69.0 |
|---|---|
| Request | A person picks a server, a level (monitoring/standard/admin/custom), methods (web/ssh/sftp), a duration and a purpose. The policy snapshot is stored on the grant. |
| Approval | Anyone holding `ssh.approve` (`all`) could approve anywhere, at any level. D10/D16 auto-approve for exempt approvers. |
| Activation | The grant became `active` when approved. With `SSH_ACCESS_ENFORCE` on, `ssh.grant` was queued and `enforcement` tracked the agent's result. With it off (the default), `active` meant nothing was created anywhere, but the UI still said **Active**. |
| Connection | The "Super Administrator Access" card printed `ssh -i ~/.ssh/<key> root@<ip>` commands for open-ended access that is never provisioned. The web terminal button existed but had no host terminal behind it. |
| Revocation | Status changed; `ssh.revoke` was queued when enforced. The §10 contract deleted the account and home. |
| Activity | Panel-side events only. "Live sessions" and "Session recordings" tiles promised features that do not exist. |
| Agent | No `ssh.*` handlers at all. Every `ssh.*` command was rejected as an unknown type, so the server showed "not enforceable". |

### 11.2 What the spec asks for that was missing

**Missing on the server (agent):**
- The `ssh.configure`, `ssh.grant` and `ssh.revoke` handlers.
- A dead-man expiry that works while the panel is unreachable.
- A local, date-named log on the server.
- Shipping sign-in and sign-out events to the panel.

**Missing in the panel:**
- A Server Manager scoped to *specific servers*.
- Per-server approval limits.
- Profiles (standard / sudo / emergency root).
- Rules against self-approval and against changing the profile on approve.
- Statuses that only say Active once the server confirmed.
- Connection actions only when provisioned.
- External SSH instructions built on the person's own key plus a certificate.
- Truthful coverage: access events are not terminal recording.

**Still needs infrastructure this PR does not build:**
- The in-app host terminal: a panel→agent PTY over the relay, or the SSH gateway.
- Terminal recording and command capture.
- Live session tracking, because sessions go straight to sshd.
- Sub-second revocation over the relay control channel. Today revocation arrives with the next heartbeat (≤ 15 s), and the dead-man timer covers expiry.
- CA rotation.

### 11.3 What 1.70.0 builds

**Panel**

- **Server Manager:**
  - New table `ssh_server_managers` (server_id, user_id), and a template role `server_manager` in `config/rbac.php`.
  - The role holds `ssh.view/view_all/request/approve/extend/revoke` as `assigned`, plus `ssh.connect.*`. It has no `servers.*`, `ssh.policies`, `ssh.assign` or `ssh.emergency`.
  - `Authorizer::isAssigned` now treats a Server resource as "is this user a Server Manager of it". This is the existing IAM role / permission / override system, not a second one; overrides and custom roles work unchanged.
  - The `perm:` middleware passes no resource, so `SshAccessService` checks the server scope itself (`canOn`, `assertServerVisible`, scoped lists).
  - Every refusal is written as a `denied` event plus an `ssh.denied` audit entry.
  - Managers reach their servers through Security › SSH › Servers (`GET /ssh/servers`), because they hold no `servers.view`.
- **Limits per server:**
  - New policy columns `manager_max_profile` (none / standard / sudo, default standard), `manager_may_revoke` and `allow_emergency`.
  - Only a full-reach `ssh.policies` holder writes policies or assigns managers.
  - A Server Manager's limit is read from the *current* policy at decision time, and sudo is capped to standard when the policy forbids sudo.
- **Profiles:** standard = monitoring/standard levels; sudo = admin/custom; emergency root = an emergency grant. The levels and the agent contract are unchanged.
- **Approve:**
  - Never by the grantee or the requester. A Server Manager's own request is never auto-approved.
  - Never above the approver's limit.
  - Never at another level: the client sends the level it showed, and a mismatch is refused.
  - The dialog shows the requested profile next to the most the approver may grant.
- **Statuses:**
  - `display_status` is one of requested / approved / provisioning / active / failed / expired / revoked / rejected.
  - **Active only when the agent confirmed `ssh.grant`.** With enforcement off, or for web-only and open-ended grants, an open access shows **Approved**.
  - Counts at the top: Active users (provisioned), Pending requests, Active sessions "Not tracked", and Approved but not provisioned.
- **Connect:**
  - Shown only for an active (provisioned) access, and only to its holder.
  - External SSH gives macOS/Linux, Windows (PowerShell OpenSSH) and SFTP commands. They use the person's own key file (named after the registered key) plus `-o CertificateFile=` for the short-lived certificate. No private key, placeholder key or root command is ever shown.
  - The in-app terminal is a disabled button with the reason.
- **Super Administrator Access (1.64.0):** stays a record. Its commands are gone, the card is removed from the UI, and the API returns `commands: []`, `provisioned: false`.
- **Emergency root (D28):** `POST /servers/{id}/ssh/emergency`.
  - Super Admin role, `ssh.emergency`, a current TOTP, at most 60 minutes, the person's own key, and the server must be enforceable.
  - Creates a personal `ws-…` account with full sudo (I/O logged), external SSH only, auto-opened, and raises a critical alert.
  - It cannot be extended and no Server Manager can approve it. It is never a direct root login.
- **Activity:**
  - The panel timeline plus agent events, with a source filter (panel/agent) and the source in the CSV export.
  - A "What is recorded" card: access events on; the server log and sign-ins only when the server is enforceable; terminal recording and command capture shown as not available.
- **Agent events in:**
  - The heartbeat accepts `ssh_events` (≤ 500 per beat).
  - Only whitelisted event names and fields are stored, deduplicated by `(server_id, agent_event_id)`.
  - A grant id is linked only when the grant is on the same server.
  - Events are stored with `source=agent` and also written to the hash-chained audit log.

**Agent** (Go; `agent/internal/executor/sshaccess.go`, `sshlog.go`)

- **Command types:**
  - `ssh.configure`, `ssh.grant` and `ssh.revoke` are in the closed type list, HMAC-signed like every command, and can be disabled in `policy.json` (`disabled_types`).
  - Each runs only fixed binaries with fixed argument shapes: `sshd`, `useradd`, `usermod`, `groupadd`, `visudo`, `pgrep`, `pkill`, `loginctl`, `systemctl`, `journalctl`. There is no shell.
  - Every field is validated first: account `^ws-[0-9a-f]{8}$`, UUIDs, CA key type and blob, KRL magic and size, CIDRs, expiry ≤ 48 h, profile/sudo consistency.
- **`ssh.configure`:**
  - Requires `Include /etc/ssh/sshd_config.d/*.conf`.
  - Refuses when another CA, KRL or principals file is already configured.
  - Probes the sshd banner before changing anything, then snapshots every file it will touch.
  - Writes the CA, the KRL, the monitoring wrapper and `50-worksuite.conf`. That file is the only sshd config it writes: CA trust, the KRL, `AuthorizedPrincipalsFile /etc/ssh/worksuite_principals/%u`, and `Match Group ws-access` with no forwarding, no tunnels and no authorized_keys.
  - Runs `sshd -t`, reloads, probes the banner again and checks `sshd -T` for the CA.
  - Any failure restores the snapshot. A pending file with a deadline (confirm timer, default 120 s) makes the runner loop roll back a configure that was interrupted half-way.
  - Root login, `sshd_config` and existing keys are never touched (D3).
- **`ssh.grant`** (idempotent):
  - Creates a no-password account (`useradd -p '*' -e <expiry+1d>`) under `/home/ws-access/`, or updates an account it owns (checked by the grant id in GECOS).
  - Writes the principals line with `restrict`, `from=` and `command=` options as the profile needs, and installs the KRL.
  - Sudo goes through a sudoers drop-in checked by `visudo -cf` before it is moved into place, with `log_input,log_output` (D4). A custom policy with no command list fails closed.
  - SFTP-only accounts use `ws-sftp` and `ForceCommand internal-sftp`.
  - The grant is recorded in the agent's state for the dead-man timer.
- **`ssh.revoke`** (idempotent):
  - Installs the KRL, empties the principals file, then `usermod -L -e 1`, `loginctl terminate-user` and `pkill -KILL -u`, and removes the sudoers drop-in.
  - **Never `userdel`: the home directory is kept.** Accounts the agent does not own are never touched.
  - Reports `{processes_killed, account_locked, home_kept}`.
- **Dead-man:** the runner loop (every 20 s) locks every grant whose expiry has passed, panel or no panel, and logs `node_expired_locally`.
- **Logs:**
  - JSON Lines at `/var/log/work-suite/ssh/YYYY-MM-DD.jsonl` (UTC date). Directory 0750, files 0640 root:adm, or root-only when `adm` is missing. Files are kept 180 days and pruned by the agent.
  - Every line is also queued in an outbox (capped at 8 MB) that the next heartbeat ships and drops on success.
  - sshd sign-ins (accepted, failed, closed) for `ws-…` accounts are read from journald with a cursor. The certificate key id is reduced to the grant id and the e-mail address is dropped.
  - No line carries a key, certificate, token or password.

**The Go code is uncompiled.** Go is not installed on the build Mac. The code is stdlib plus the existing `go.mod` modules, written gofmt-style, with unit tests using a fake command runner. It must be built with `go vet ./... && go test ./...` and `gofmt -l` before release, then run for a week on a non-production node before `SSH_ACCESS_ENFORCE` is turned on (still off by default).

### 11.4 Supported now vs. needs server-side infrastructure

| Capability | 1.70.0 |
|---|---|
| Request / approve / reject / extend / revoke with Server Manager scope and limits | Supported (panel) |
| Personal Linux account, certificate login, sudo profiles, lock at end, dead-man expiry | Built in the agent, **uncompiled**; live once the agent is built and enforcement is on |
| Date-named log on the server, shipped to the panel | Built in the agent, uncompiled |
| SSH sign-in / sign-out events | Built (journald), uncompiled |
| Emergency root | Supported (panel); provisioning needs the agent |
| In-app host terminal | Not available: needs a PTY over the relay or the SSH gateway |
| Terminal recording / command capture | Not available: needs the terminal or a recording proxy |
| Live session list | Not tracked |
| Sub-second revoke | Next heartbeat (≤ 15 s) |

### 11.5 New owner decisions (all accepted 2026-12-03: "accept D27–D32")

| # | Question | Recommendation |
|---|---|---|
| D27 (accepted 2026-12-03) | Server Manager scope: the PDF says "specific servers"; D2 recommended server groups. | **Per-server assignment** (built: `ssh_server_managers`). It reuses the IAM `assigned` constraint; groups can feed assignments later. Server Managers get SSH rights only, no server administration. |
| D28 (accepted 2026-12-03) | "Emergency root" in the PDF vs. D6 (owner's root key is break-glass) and D16 (no open-ended certificate). | **Emergency root = a Super Admin's own time-boxed account with full sudo** (built). It needs a TOTP step-up, lasts at most 60 minutes, cannot be extended, uses external SSH with their own key, raises a critical alert and is locked by the dead-man timer. It is never a direct root login and never open-ended. D6 stays the true break-glass when the panel is down. Retire the existing open-ended super-access records (revoke them); the UI no longer offers them. |
| D29 (accepted 2026-12-03) | Infrastructure Admin and DevOps still hold SSH rights on *all* servers. | Keep them for now (no surprise lock-out). Once Server Managers are assigned, switch those roles' `ssh.approve/extend/revoke` to `assigned` with an override, so only Super Admins decide everywhere. |
| D30 (accepted 2026-12-03) | Self-approval. | **Server Managers never approve their own request** (built). D10/D16 auto-approval for all-reach approvers on non-production, non-privileged access is kept. Confirm, or turn it off so every access has a second person. |
| D31 (accepted 2026-12-03) | Custom sudo policy (`sudo: policy`) has no command list in the policy model yet. | The agent fails closed (refuses the grant). Add a per-policy command list before offering "custom" on enforced servers. |
| D32 (accepted 2026-12-03) | Home directories of locked accounts are kept for ever. | Add a retention: delete homes of accounts locked more than 90 days, after their events have shipped, as a separate confirmed agent job. |

