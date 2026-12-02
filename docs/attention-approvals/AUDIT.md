# Attention Center, Approval Center and SSH enhancement: audit of what exists

Owner spec: "WorkSuite CloudPanel – Attention Center, Approval Center & SSH Access Enhancement" (2026-12-02), kept
outside the repo at `LHCP-deploys/specs/panel-attention-approval-ssh.md`. The spec asks for an audit of the panel and
the agent before anything is built, and says its tables and technology are recommendations. This audit reads
`origin/main` at a4ac6d4 (panel 1.63.0, SSH Access Management phase 1). The repo-level corrections from
`docs/ssh-access/AUDIT.md` §0 still hold: the backend is Laravel 12, there is no Redis, and the SSH gateway is the
existing Go relay.

## 1. Why the Overview shows 95 active alerts, 10 of them "emergency"

The Overview's "active alerts" tile counts `alerts` rows with status `open` (`DashboardService::kpis.alerts_open`).
The header bell lists the same rows. Three producers write container alerts, and none of them knows why a container
stopped.

| Producer | Schedule | What it raises for a container | Resolves when |
|---|---|---|---|
| `UptimeService::checkInfrastructure()` (`uptime:check`) | every 5 min | **Critical** for any container whose `state` is `exited` or `dead`, or whose `health` is `unhealthy`. It ignores the exit code, the restart policy, the labels and whether someone stopped it. Title "`<name>` is exited". | The container runs and is healthy again, or its row disappears (`closeOrphanedIncidents`) |
| `AlertService` rule `container_unhealthy` (`alerts:evaluate`) | every minute | **Warning** per unhealthy container | health is no longer `unhealthy` |
| DEVOPS check `container.state` (`devops:check fast`, `source = devops`) | every 2 min, only when `DEVOPS_ENABLED` | **Critical** for exited, dead or created containers of an app whose status is `running`, for OOM kills and restart loops; **warning** for unhealthy | the check returns ok |

Then `UptimeService::followUpOpenIncidents()` (`monitoring:follow-up`, every 5 min) runs over **every** open alert
except DEVOPS ones:

- after `monitoring.escalate_after_minutes` (default 60) it sets `severity = emergency`, whatever the severity was,
  and sends "ESCALATED: …";
- after that it re-sends "**Still down:** `<title>` — **Open for** `<age>`" every `notify_cooldown_minutes` (default
  30). This is the text the owner sees in the "Ops log": `notifyOrg()` sends it to every enabled notification channel
  of the organisation. "Ops log" is the name of a channel record, not a string in the code.

The result for a container that exits on purpose:

1. Uptime raises a critical alert within 5 minutes.
2. The container never runs again (it is a migration, an asset build or a one-off `docker run`), so the alert never
   resolves. The row survives because Docker keeps the stopped container, so the orphan sweep never sees it as gone.
3. An hour later it becomes **emergency** and is re-announced every 30 minutes for as long as the container exists.
   After a week that is about 340 "Still down" messages for one migration container.
4. The same container can also hold a DEVOPS alert and an `AlertService` alert, so one container can account for up
   to three of the 95.

The five containers in the screenshot fit this pattern:

| Container | What it is (from the name) | Why it alerts today | Under the new rules |
|---|---|---|---|
| `wsdomain-migrate-1` | compose service `migrate`, a one-shot migration | Unhealthy while migrating (an image healthcheck that only a long-running service passes), then exited. Critical, then emergency. | Exit 0 of a container named `migrate` is **expected**: the alert is resolved. Unhealthy is ignored for one-shot containers. Exit ≠ 0 would still be High ("migration failed"). |
| `wsdomain-assets-1` | compose service `assets`, builds or copies assets and exits | Exited, so critical, then emergency | Expected if it exited 0 with restart policy `no` (the compose default) or carries the label. |
| `wsmail-mail-hr-events-1` | compose service `hr-events`, an event or batch job | Exited, so critical, then emergency | Expected if exit 0 with restart `no`; **still Critical** if it has `restart: always`/`unless-stopped` and nobody stopped it from the panel. That is the rule the owner asked for, and §5 D3 suggests a softer reading for this case. |
| `goofy_lalande` | Docker's generated name: a `docker run` without `--name`, typically a manual one-off | Exited, so critical, then emergency | Exit 0 with restart `no` (the `docker run` default) is expected. |
| `lic_manager_prod-admin-1` | the License Manager admin service | Running but unhealthy, critical then emergency | A real finding, so it stays, but as **High**. It is never raised as critical and never escalated to emergency (escalation now applies to critical alerts only). |

**How many of the 95 clear: an estimate from the code only.** Production data was not read. Every
alert that comes from an exited container whose exit code is 0 and which has a one-shot name, restart policy `no`,
the compose `oneoff` label or the new label is resolved. So is every unhealthy alert on such a container, and every
duplicate. Every non-critical alert that was escalated to emergency goes back down. The 10 emergency alerts are, by
construction, alerts that have been open for more than an hour. From the screenshot, at least 4 of the 5 named
containers clear and the fifth drops to High. The rest of the 95 are unknown without the data. Running
`php artisan attention:reclassify-alerts` (a dry run by default) on production prints the exact list and counts before
anything changes. The same rules also run on every `uptime:check`, so after a deploy expected exits resolve on their
own within 5 minutes.

### Where container state comes from

- **Agent heartbeat every 15 s** (`AgentService::heartbeat` → `reconcileContainers`). For each container the agent
  reports `state`, `health`, `labels` (all of them, including `com.docker.compose.project`, `.service` and
  `.oneoff`), the `restart_policy` name from `docker inspect` (`no` / `always` / `unless-stopped` / `on-failure`;
  `protocol.go: RestartPolicy`), and since agent 1.3.0 also `exit_code`, `restart_count`, `oom_killed` and
  `finished_at`. Containers that Docker no longer lists are deleted, along with their rows.
- **There is no Docker events stream.** "Stopped by an operator" is not reported by Docker. The panel knows about it
  only when the stop went through the panel: a `container.stop` agent command, which is how `ContainerService`,
  application stop and `environments:sleep` stop a container. Its completion sets the row to `exited`
  (`CommandBus::complete`) and records nothing else. Phase 1 adds `containers.stopped_by_panel_at`.
- **Exit codes**: `docker stop` ends with 0 (graceful), 143 (SIGTERM) or 137 (SIGKILL after the timeout), so a
  non-zero code alone does not prove a crash. That is why a panel stop is checked before the exit code.
- **One-shot evidence available without an agent change**: container or compose-service name, restart policy `no` or
  empty (the `docker run` and compose default), `com.docker.compose.oneoff=True` (`docker compose run`), and labels.
  Scheduled jobs (`ScheduledJobService`, engine `app_command` / `server_command`) run commands through the agent or
  `docker exec`, not as separate long-lived containers. A job container created by an operator can carry the new label
  `worksuite.panel.scheduled-job=true`.
- **Docker semantics worth knowing**: with `restart: always` or `unless-stopped`, Docker restarts a container that
  crashes (state `restarting`, `restart_count` grows). Such a container sitting at `exited` was therefore
  almost always stopped by hand (`docker stop`, `docker compose stop`) or never came back after a daemon restart.
  The owner's rule keeps this Critical; PLAN D3 suggests treating it as Medium "stopped outside the panel" when the
  exit code is 0/137/143.

## 2. Alerts, incidents, "Needs attention" and notifications today

| Piece | Where | Notes |
|---|---|---|
| `alerts` | `Alert` model; columns from four migrations | One table for every incident: `severity` info/warning/critical/emergency, `status` open/acknowledged/resolved, `source` rule/devops/null, `check_key`, `fingerprint`, `evidence`, `occurrences`, `last_seen_at`, `last_notified_at`, `notify_count`, `escalated_at`, `suppressed`, `snoozed_until`, `acknowledged_by`, `resolved_by`. **No assignee, no SLA/due date and no activity history.** |
| `alert_rules` | `AlertRule`, seeded per organisation from `platform.default_alert_rules` | Metrics cpu, ram, disk, heartbeat, container_unhealthy, backup_failed, backup_overdue and ssl_expiry; threshold, duration, severity, scope (organisation/group/server), channel list, enabled. There is no cooldown or priority. |
| Other producers that write `alerts` directly | `EdgeFailoverService`, `EdgeWatchdogService`, `CleanupService` (disk), `SystemServiceService`, `CloudflareTunnelService`, `MailGuardService`, `ScheduledJobService` (long-running or failed jobs), `UptimeService` (site down) | Each has its own wording and its own dedupe (one open alert per resource). |
| DEVOPS checks | `app/Devops/Checks/*` (11 checks), `CheckRunner`, `devops_check_results` | Deterministic checks with evidence and advice; the incident is deduplicated by `fingerprint`. Escalation does not touch them. |
| Actions | `AlertController` ack/resolve/snooze; Overview, Monitoring and AI DevOps pages | Ack, resolve and snooze exist. Assignment does not. |
| Maintenance windows | `maintenance_windows` (server, group or whole tenant, `suppress_alerts`), CRUD in Operations | `AlertService` skips servers in a window; `UptimeService` records but silences. **Reused** for case suppression. |
| "Needs attention" card (Overview) | `DashboardService::attention()` | **Not alerts.** It lists the six servers with the lowest `health_score` (`Server::healthReasons()`). |
| Notifications | `NotificationService` channels log/email/slack/teams/telegram/webhook; `NotificationChannel` per organisation | There is no per-person inbox; the shell's bell shows open alerts. |
| Audit | `audit_logs`, hash-chained per organisation, `AuditLogger::verify` | Reused for every case and approval action. |

## 3. Approvals, RBAC and maintenance

- **`approvals` + `ApprovalService::gate()`** park a destructive action (`server.delete`, `application.delete`,
  `container.remove`, `volume.delete`, `database.delete`, `network.host`, `terminal.open`) when the role grant carries
  `+approval` and the organisation setting `security.require_approval_destructive` is on. A second person with
  `approvals.decide` approves, the registered executor runs the action, and the requester can never approve
  (`approve()`). `reject()` does not check the requester, so a requester can reject their own request, which the spec
  forbids. There is **no screen** for these approvals: only `GET /approvals` and the approve/reject endpoints exist,
  and the web app has no page that lists them. **There are no types, no notes, no history rows and no exemptions.**
- **Deployment approvals**: `deployments/{id}/approve` uses `approvals.decide` and the org setting
  `require_production_deploy_approval`. They live on `deployments.status = awaiting_approval`, not in `approvals`.
- **RBAC**: `config/rbac.php` declares the permissions and the role grants (`all|own_org|assigned|read`, `+approval`);
  `super_admin` is `'*'`, i.e. every permission with `all` and no `+approval`. `ReferenceDataSeeder` writes the matrix
  and a migration re-runs it for new permissions. Routes use `perm:` middleware; services check again through
  `Authorizer`.

## 4. SSH Access Management as shipped in 1.63.0

`ssh_access_grants` (one lifecycle: pending → approved → active → expired, revoked, rejected), `ssh_access_policies`
(organisation default plus environment, group or server scope, with `approval`
always/production_or_privileged/never), `ssh_access_events` (append-only, mirrored into `audit_logs`),
`SshAccessService` (second-person rule, row locks, read-time expiry, `authorizeConnection()` failing closed, `ssh:expire`
every minute), the `ssh.*` permissions, the server SSH tab (`ServerSshPanel`) and Security › SSH Access Management.
Nothing reaches a node: phase 1 records and decides, and the gateway, CA and host shell are SSH phase 2/3
(`docs/ssh-access/PLAN.md`). `ssh_access_grants.expires_at` is already nullable; `duration_minutes` is not.

Super admins today: `'*'` gives them every `ssh.*` permission, but the policy still makes a super admin's production or
sudo access pending until a second person approves (D10). The spec now wants the opposite for super admins: no
approval, no task and no expiry.

## 5. The spec's 14 tables against the repo

| Spec table | Exists? | Decision |
|---|---|---|
| `attention_rules` | Partly: `alert_rules` (metric thresholds only) | **New**, one row per spec rule key with priority, threshold, critical threshold, duration, cooldown, SLA and enabled. For the metric rules, saving a threshold writes the matching default `alert_rules` row, so there is one threshold, not two. |
| `attention_cases` | No: `alerts` are incidents without assignee, SLA or history | **New.** A case groups the alerts for one rule and subject (`fingerprint`); `alerts.attention_case_id` links them. **Alerts stay the producers' record**, and cases do not copy them. |
| `attention_case_activities` | No | **New**, append-only, plus `audit_logs`. |
| `attention_rule_execution_logs` | `devops_check_results` covers DEVOPS checks | **Deferred to phase 2.** One row per rule per minute per organisation would outgrow the cases themselves. Phase 1 keeps `last_run_at` and the counts on the rule and in the sync command's output. |
| `approval_types` | No | **New**, per organisation: `mode` role/always/never, `exempt_roles`, ttl and enabled. `wired` says whether the panel already sends that action through approval. |
| `approval_workflows` | No | **Deferred.** One approver step (second person with `approvals.decide`) is what exists; multi-step chains are phase 3. |
| `approval_requests` | **`approvals`** | **Extended, not duplicated**: type, title, summary, priority, subject, `decision_notes`, `cancelled_*`. The existing parked actions show up in the Approval Center. |
| `approval_actions` | No | **New**, append-only: requested / approved / rejected / cancelled / expired / comment, with notes. |
| `approval_role_exemptions` | No | **A JSON column `approval_types.exempt_roles`** (one short list per type; nothing queries across it). |
| `ssh_access_policies` | **Yes (1.63.0)** | Reused. |
| `ssh_access_grants` | **Yes (1.63.0)** | Reused, plus `open_ended` and `linux_user` for super-admin access. |
| `ssh_sessions` | `terminal_sessions` (container shells) | SSH phase 2–3: extend `terminal_sessions` (`docs/ssh-access/PLAN.md` §2). |
| `ssh_session_recordings` | recording columns on `terminal_sessions` | SSH phase 3. |
| `ssh_audit_logs` | `ssh_access_events` + `audit_logs` | Reused. |

## 6. Spec features against the repo

| Spec | Today | Phase 1 of this work |
|---|---|---|
| §1 sidebar Attention, Approvals | 9 sections | Two sections with the spec's sub-navigation and live counts |
| §2 Attention dashboard (6 counters, tabs, rows) | none | built |
| §3 rules, thresholds, priorities, cooldowns | `alert_rules` for 8 metrics | Rules for the signals that have data: containers, heartbeat, CPU, memory, disk, SSL, deployment failed/stuck, backup failed/overdue, agent offline, HTTP health, approvals pending. The rest are listed in PLAN with what feeds them. |
| §3 never alert on intentional exits | violated (see §1) | fixed first |
| §4 Approval Center | backend only, no UI | types, request list, detail, approve/reject with notes, history, settings |
| §5–7 super admin SSH and external commands | not possible (policy forces a second person) | open-ended keyed access, command generator; Connect is disabled until the gateway exists |
| §8 staff flow | SSH phase 1 | unchanged, plus an approval request and a follow-up case |
| §9 shared event engine | none | approval ↔ case ↔ SSH links in the services; a general event bus is phase 2 |
| §10 SSH logging for everyone | events only (no sessions yet) | super admins' accesses are recorded like everyone's; sessions come with SSH phase 2–3 |
| §12 Redis, Teleport, S3 | not used | not introduced (see `docs/ssh-access/AUDIT.md` §0) |
| §15 header counters | shell bell only | Attention and Approvals counters in the bar |
