# Attention Center, Approval Center and SSH enhancement: plan

Read `AUDIT.md` first. In short: alerts already exist and come from several producers, approvals exist without a
screen, maintenance windows exist, and SSH Access phase 1 shipped in 1.63.0. This plan builds on all of them instead of
starting a parallel system, and it starts with the alert noise because that is what the owner sees today.

## 1. Phases

| Phase | Content | Gate |
|---|---|---|
| **1 (this branch, 1.64.0)** | Container exit classification and noise fix; `attention:reclassify-alerts` (dry run by default); escalation to emergency only for critical alerts; Attention Center core (rules, cases fed from alerts, dedupe, cooldown, auto-resolve, maintenance suppression, assignment, priority, SLA/overdue, activity, dashboard, lists, detail, rules page, settings); Approval Center core (types, mode, exemptions, requests on the existing `approvals`, actions with notes, no decision by the requester, SSH requests and follow-up cases, dashboard, list, detail, settings); super-admin SSH mode (open-ended, recorded, revocable) with the external SSH command generator; header and sidebar counters; `attention.*`, `approvals.view/configure`, `ssh.super_access` permissions | Owner decisions D1–D4 before phase 2 |
| **2** | Notifications move from alerts to cases (one message per case, cooldown per rule, escalation by SLA, not by age); assignment policies (by category, on-call); `attention_rule_execution_logs` (summarised per hour); Docker events from the agent (`die`, `stop`, `kill`, `oom`, with the actor where Docker gives it) so "stopped by operator" is known for stops outside the panel too; the rules that need new data (below); real-time counters over the relay's WebSocket instead of 30 s polling; **SSH phase 2** (CA, `ssh.configure`/`grant`/`revoke`, certificates per grant, gateway host routing): this is what turns Connect on | Agent release (signed); D1, D2, D5 of `docs/ssh-access/PLAN.md` |
| **3** | Approval workflows (multi-step chains, approver groups, escalation to a second approver); wiring the remaining approval types into their actions; SSH phase 3 (host web terminal, recordings, command and file-transfer logs) | — |

### Rules seeded now and rules that need data first

Seeded in phase 1 because the data exists: container unexpected exit (Critical), container unhealthy (High), restart
loop (Critical), OOM (High), server offline (Critical), agent disconnected (High, the heartbeat alert), CPU above 90%
for 5 min (High), memory above 85% for 5 min (High), disk above 80% (Medium, Critical at 95%), SSL expiring (Medium)
and expired (Critical), app HTTP health (Critical, uptime), deployment failed (High) and stuck over 15 min (High),
backup failed (High) and overdue (High), approval pending (Medium, High once overdue), and "other monitoring alert"
(edge, tunnel, mail guard and system services alerts keep their own severity).

They need new data first: SMART failure, network failure after retries, unexpected reboot, security updates pending,
Docker unavailable (partly: `servers.docker_error` exists), job queue delay, failed SSH logins, sshd config change,
privilege escalation, firewall change outside the panel, audit logging unavailable, storage node down (`storage_nodes`
has a status but no probe), domain renewal (`domains` has no registrar expiry), DNS invalid (partly: `dns_status`),
hosting subscription expiring, invoice overdue, payment verification pending and provisioning failed. Each one lands as
a rule row the day its producer exists: the case engine takes any alert or signal with a rule key.

## 2. How the pieces fit

```
producers (unchanged)                       Attention Center                      Approval Center
uptime:check ─┐                             attention:sync (every minute)          approvals (+type, title, notes…)
alerts:evaluate ├─► alerts ──(rule key)──► attention_cases ◄── approval.pending ─── approval_actions
devops:check ─┘      attention_case_id      dedupe per rule+subject                 ▲
edge, tunnel, mail…                         auto-resolve when its alerts close      │ SshAccessService (pending staff
                                            maintenance → suppressed                │ access opens a request; approve /
                                            activities + audit_logs                 │ reject / withdraw / expire close it)
```

- **Container exits** (`App\Support\ContainerExit::classify`), in this order:
  1. **Stopped from the panel**: a `container.stop` completed (`stopped_by_panel_at`), or the app is
     stopped or asleep. Expected.
  2. **OOM killed**: unexpected (OOM rule).
  3. **Exit 0 of a one-shot**: the name or compose service matches `migrate|migration|init|setup|seed|one-shot|oneshot|job|cron|task`,
     or the restart policy is `no` or empty, or it has `com.docker.compose.oneoff=True`,
     `worksuite.panel.expected-exit=true` or `worksuite.panel.scheduled-job=true`. Expected.
  4. **Anything else that exited**: a non-zero code, or exit 0 of a `restart: always`/`unless-stopped` service.
     Unexpected, Critical (see D3).
  5. While running, **unhealthy** is ignored on one-shot containers and High otherwise.
  The label is the documented escape hatch for anything the heuristics miss.
- **Cases** have one open case per `fingerprint` (rule key + subject). A recurrence inside the rule's cooldown reopens the
  last case instead of opening a new one, so a flapping container keeps one history. A case resolves on its own when
  every alert linked to it has resolved; its activity says "Recovered" and who or what resolved the alerts. A case
  covered by a maintenance window is marked suppressed, kept, and left out of the counters. Overdue means
  `due_at = opened + SLA(priority)` has passed while the case is not resolved.
- **Approvals**: an approval type's `mode` is `role` (default; today's behaviour: the role grant's `+approval` decides),
  `always` or `never`. `exempt_roles` (default `super_admin`) skips it. Approve and reject need `approvals.decide`
  and a note on reject, and the requester can do neither. The requester may cancel. For SSH the type points at
  the SSH policy: the policy says whether a second person is needed; an exempt creator who holds `ssh.approve` counts
  as that person.

## 3. Super administrator access and the SSH model

Spec §5 asks that a super admin needs "no approval, no task description and no expiry". Phase 1 implements it as a
**separate, explicit mode**, not as a loosening of the staff lifecycle:

- `POST /servers/{id}/ssh/super-access` creates an **open-ended grant**: `open_ended = true`, `expires_at = null`,
  `duration_minutes = 0`, the purpose filled in by the panel ("Super administrator access"), access level
  `admin`, every method, and the chosen Linux user (root, admin, ubuntu or another valid name). It is
  active at once and needs no approval request. It needs `ssh.super_access` **and** the `super_admin` role, so a
  custom role cannot carry it by accident (D1).
- It is **still a grant row**: recorded (`super_access_opened` in `ssh_access_events` and `audit_logs`), listed with the
  others, counted, and **revocable** by the holder, by anyone with `ssh.revoke`, and by "Revoke all". Asking twice
  returns the open grant (one per person and server), so there is never a pile of unlimited rows.
- **Individually keyed**: the grant carries the person's own registered key (`user_ssh_key_id`). In SSH phase 2 the
  CA issues a **short-lived certificate for that key, renewed automatically** while the grant is open (D2:
  8 h validity, reissued on use, KRL on revoke), never a shared root password or a reusable unrestricted key. "No
  expiry" means the grant has none, while each certificate still does. MFA at connect (SSH D5) applies to super
  admins as well.
- Staff are unchanged: purpose, duration, policy and second person. The request now also appears in the Approval
  Center and opens a follow-up case.

Against SSH `docs/ssh-access/PLAN.md` D1–D10:

| SSH decision | Effect of super-admin mode |
|---|---|
| D1 CA key on the panel host | Unchanged. Super-admin certificates come from the same CA. |
| D2 server assignment | Not needed for super admins (all servers); still needed for Server Admin "Assigned". |
| D3 no change to `PermitRootLogin` | **Matters most here.** The "Root" choice means the certificate's principal maps to root through `AuthorizedPrincipalsFile` for root only for super-admin certificates. Recommendation: issue `ws-<id>` with password-less sudo instead of real root login, and show "root (via sudo)". That keeps D3 intact. |
| D4 password-less sudo | Applies. Every sudo is I/O-logged. |
| D5 MFA at connect | Applies to super admins too (spec §14 "MFA for privileged SSH"). |
| D6 break-glass | Unchanged: the owner's own root key per node, outside the panel. |
| D7 API Manager | Unchanged: the super-access endpoint stays panel-only. |
| D8 customer organisations | Unchanged: platform staff only. |
| D9 retention | The same retention, and super-admin sessions are recorded like everyone's (spec §10). |
| D10 self-approval | **Superseded for super admins** by open-ended mode and by the `super_admin` exemption on the SSH approval type. Infra/DevOps keep D10 (production or sudo needs a second person). |

### What a real "Connect" needs (SSH phase 2)

1. The OpenSSH user CA (SSH D1) and `ssh_certificates`.
2. Agent commands `ssh.configure` (trust the CA, principals, KRL; `sshd -t`, then roll back if unconfirmed),
   `ssh.grant` and `ssh.revoke` (accounts, kill sessions, KRL), shipped in a **signed agent release**
   (`docs/devops-agent/AGENT-SIGNING.md`).
3. Host targets in the relay's SSH gateway (`agent/internal/relay/sshgw.go`): today it only routes `container@panel`.
   It must route `host` targets to the node, authorising each connection with `SshAccessService::authorizeConnection()`
   (already written and tested, open-ended aware).
4. A host mode for the web terminal (xterm, relay token, recording) for the "Web terminal" button.
5. Step-up MFA in the panel.

Until then the Connect button is disabled and says that it arrives with the SSH gateway. The generated commands
show what the user will run, built from the server's address, the gateway host and port, the Linux user and their
key file. They contain no password and no key material.

## 4. Permissions

| Permission | Super Admin | Infra Admin, DevOps | Support | Viewer | Owner (customer org) |
|---|---|---|---|---|---|
| `attention.view` – Attention Center | all | all | all | read | — |
| `attention.manage` – acknowledge, assign, comment, resolve | all | all | all | — | — |
| `attention.rules` – automation rules and settings | all | all | — | — | — |
| `approvals.view` – Approval Center | all | all | all | read | own_org |
| `approvals.decide` (exists) – approve / reject | all | all | — | — | own_org |
| `approvals.configure` – approval types and exemptions | all | — | — | — | — |
| `ssh.super_access` – open-ended access (also needs the `super_admin` role) | all | — | — | — | — |

## 5. Owner decisions

**Owner, 2026-12-02: "accept all" — D1–D12 accepted as recommended below.**

| # | Question | Recommendation |
|---|---|---|
| D1 | Who may use open-ended SSH access? | `super_admin` only, enforced by role as well as by permission (phase 1 does this). Never through a custom role. |
| D2 | Credential for open-ended access in SSH phase 2 | The person's own key plus a CA certificate valid 8 h, renewed automatically while the grant is open and the person has passed MFA in the last 12 h; revocation through the KRL. No shared root password and no unrestricted long-lived key. |
| D3 | A `restart: always`/`unless-stopped` container sitting at `exited` with code 0/137/143 and not restarting: Docker only leaves it there after a manual stop. Critical (the owner's rule, phase 1) or Medium "stopped outside the panel"? | **Medium**, with the case text "stopped outside the panel; start it or label it". Crashes of such containers show up as restart loops (Critical) anyway. Phase 2 Docker events then tell a manual stop from a crash for certain. |
| D4 | Thresholds: phase 1 seeds the spec's values (CPU >90% 5 min, memory >85% 5 min, disk >80% Medium / >95% Critical) and writes them to the default alert rules, which were CPU 10 min, RAM 90% and disk 85%. | Keep the spec's values. Each one is editable under Attention › Automation rules. |
| D5 | Case assignment | Manual in phase 1. Phase 2: an on-call person per category (Infrastructure, Deployments, Security & SSH, Hosting, Finance), with unassigned Critical cases going to the super admins. |
| D6 | SLA per priority (time to resolve) | **Owner 2026-12-02: 4 h for every priority** (was proposed 1 h / 4 h / 24 h / 72 h); editable per organisation under Attention › Settings. Shipped in 1.64.1. |
| D7 | Notifications | Phase 2 moves them to cases: one message on open, on priority change and on resolve, re-sent only per rule cooldown and when overdue. Phase 1 keeps the alert notifications but stops "ESCALATED" for anything that is not critical. |
| D8 | Approval exemptions | `super_admin` exempt from every type (default). Infra/DevOps not exempt. Owners of customer organisations keep today's behaviour. |
| D9 | Which unwired approval types to wire first | Production rollback, firewall rule changes, refunds and credits, then production DNS changes. Each is one `gate()` call at the action and an executor. |
| D10 | Pending approvals | A follow-up case opens immediately (Medium), turns High when overdue (4 h), and the request expires at 24 h (`platform.approval_ttl_hours`). |
| D11 | Customer organisations and the Attention Center | Staff only in phase 1 (cases about the platform's servers). Customer owners see the Approval Center for their own organisation's parked actions. |
| D12 | Clean-up on production | Run `php artisan attention:reclassify-alerts` (dry run), read the list, then `--apply` once. Even without `--apply`, `uptime:check` resolves expected exits within 5 minutes of the deploy. |
