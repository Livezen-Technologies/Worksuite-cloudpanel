# Changelog

All notable changes to WorkSuite CloudPanel.

Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Dates are the dates the work landed on `main`.

## [Unreleased]

## [1.77.4] — 2026-12-26

### Security

- **Finance, the Customers admin and package changes are for platform staff only (WSCP-A2, Critical).** Until
  now anyone holding `billing.manage` in their own organisation (every customer owner, and a customer's Billing
  Manager) could use the Finance admin API: list and open every customer's invoices, payments, refunds,
  subscriptions and billing profiles, record payments and approve refunds on them, adjust balances and change the
  platform-wide finance settings. The same people could read every customer in the Customers admin (accounts,
  companies, contacts, people, groups) and create, change or delete hosting packages. A new `platform` route
  middleware now lets only someone acting in a platform (staff) organisation into `/finance/*`,
  `/customer-accounts/*`, `/companies/*`, `/customer-groups/*`, `/customer-group-fields`, `/contacts/*` and
  `POST`/`PATCH`/`DELETE /plans`; everyone else gets 403. The routes' own permission checks still apply, so a
  Billing Manager on the platform team keeps Finance. Customers keep their own billing at `/app/billing` and the
  package list (`GET /plans`); the customer console never called these routes.
  - Tests: `FinanceModuleTest::test_finance_is_closed_to_customer_owners_and_billing_managers`,
    `CustomerAdminTenancyTest`, `SecurityGateTest::test_customers_cannot_open_finance_customer_or_package_admin`.

## [1.77.3] — 2026-12-26

### Security

- **A customer's server can no longer take other customers' work (WSCP-A1, Critical).** Until now any customer
  organisation owner (the role public sign-up creates) could mark their own server "shared pool", and the panel
  would then place other customers' apps, image builds (with their Git tokens and registry passwords), VPSs and
  Enterprise deployments on it. Now:
  - Placement uses one rule everywhere (`Server::placeableFor`, used by the app scheduler, the builder picker, VPS
    placement and VPS regions, and Enterprise placement): an organisation's work runs on its own servers or on the
    shared pool, and the shared pool is only the shared-pool servers a platform (staff) organisation owns. A
    customer's server whose row already says `shared_pool` is ignored for everyone else.
  - Only platform staff can change a server's shared pool flag, roles, scheduling weight, CPU overcommit or reserved
    CPU/RAM/disk, or add the `ingress` or edge tag (an ingress is sent every tenant's routes and DNS tokens; edge
    addresses go into Enterprise DNS). A customer who tries gets 403; sending the value a field already has is not
    a change, so the server forms still save. Only a server a platform organisation owns can join the shared pool.
  - Customers' own servers keep running their own apps as before.
  - Tests: `SharedPoolTenancyTest`, `SecurityGateTest::test_a_customer_server_never_joins_the_shared_pool`; the
    VPS and partner fixtures now model the platform as a staff organisation.

## [1.77.2] — 2026-12-16

### Fixed

- **Theme & animation QA fixes (TH-001–TH-008).** Container logs on the application page render the `lines` array the API returns, in the dark code block (`bg-code`; `bg-code-bg` did not exist, so logs were unreadable in light mode). Selected tabs and toggles on `bg-sel` use `text-accent-fg` for dark-mode contrast. Form fields, checkboxes and radios get a dedicated `--input-ring` border (#76829a light, #6b7a90 dark, ≥3:1 on card, page and sunken backgrounds) while dividers and button borders stay light. Selected filter-chip counts are full white (75% white was 4.26:1). Overview loading skeleton draws all 10 KPI tiles and Images reserves the registry row, so pages settle with CLS < 0.1 (measured 0.00–0.04 at 390/412/834/1440 px). Header alerts mapping extracted and tested (status=active already returns open + acknowledged). New tests: `src/test/themeQa.test.tsx` (logs, alerts, token contrast), `e2e-ui/theme-qa.spec.ts` (launcher clamp at phone widths, CLS, field-edge contrast), PHP `test_status_active_lists_open_and_acknowledged_alerts`.

## [1.77.1] — 2026-12-11

### Changed

- **WorkSuite UI 0.7.9: launcher polish and the runtime cloud-domain fix** (Worksuite-UI `main` 6f678a4). Every vendored `@worksuite/*`
  tarball moves from 0.7.7 to 0.7.9 (`web/vendor/worksuite-ui`, `SHA256SUMS`, `overrides`, lock). 0.7.9: launcher tiles show the
  short app name (the full name stays in `aria-label` and `title`), hover / pressed / current app look distinct,
  the focus ring shows on keyboard focus only, and every tile uses one fill and border strength (48 px tiles).
  0.7.8: the prebuilt browser bundles no longer fall back to worksuitecloud.com on dev; the cloud domain comes from
  the page (`data-cloud-domain` or `window.__WS_CLOUD_DOMAIN__`). No app code changes; launcher tests and specs
  name 0.7.9.

## [1.77.0] — 2026-12-11

### Changed

- **WorkSuite UI 0.7.7: full-width, responsive admin portal and console** (owner 2026-12-10, every WorkSuite dashboard
  full width; Worksuite-UI#47). Every vendored `@worksuite/*` tarball moves from 0.3.0 to 0.7.7, with the packages
  0.7.7 adds, `@worksuite/shell` and `@worksuite/brand` (`web/vendor/worksuite-ui`, `SHA256SUMS`, all in
  `overrides`). Pages fill the window at every size: 16 px padding on phones, 24 px from 640 px, 32 px from 1920 px,
  no max width; below 1024 px a section's pages are tabs above the page; tables scroll inside their card. The
  deprecated `fluid` prop is gone from both layouts.
- **Unified WorkSuite header** (WorkSuite UI 0.6): both layouts use AppShell `topBar` with `WorkSuiteHeader`
  (`src/components/WorkSuiteTopBar.tsx`) instead of the kit's classic bar: the CloudPanel lockup and badge, "Go to a
  screen…", the attention and approval counters (admin), quick actions, the bell, the launcher (staff feed; customers
  their own apps from `/app/worksuite/apps`, no tiles when it fails), the theme switch and the WorkSuite user menu,
  always last (organization switch, account, billing or users and settings, sign-out).
- **Organization plan card** (WorkSuite UI 0.7.1): the console passes `GET /app/billing` as AppShell `orgPlan`
  (OrgPlanCard: organization, plan, status, RAM and renewal, apps in use, "Manage plan" for owners, admins and
  billing); the removed `billing` card rendered nothing on 0.7.
- Tests: `worksuiteShell.test.tsx` follows the new bar and plan card and matches menus inside `aside`
  (`aside nav[aria-label=…]`, since short sections and phones also get tabs); `e2e-ui/shell.spec.ts` uses the bar's
  "Open navigation" and the drawer's links; new `e2e-ui/full-width.spec.ts` (375–2560 px, light and dark: no sideways
  scroll, fills the window beside the rail, 16/24/32 px padding, axe, screenshots).

## [1.76.0] — 2026-12-09

### Security
- `react-router` 7.18.4 → 7.18.7 (GHSA-2rq8-3rm6-2w8f, GHSA-qhgm-jj2j-75wj; `deps_audit`).

### Added
- Required `security` gate check: API security tests (`api/tests/Security/`) and web sign-in tests
  (`web/src/security/`): auth, authorization, injection and API hardening.
- Commerce rule: hosting plans (small/standard/pro) are Store products in Cloud Admin (provisioning module
  `worksuite_app`, settings `{app: "cloudpanel", plan: "<code>"}`); WorkSuite Finance takes every payment.
  New Store provisioning hook `POST /api/v1/service/plans` (Bearer `CLOUDPANEL_STORE_API_TOKEN`, at least 32
  characters, constant-time) with `activate|renew|suspend|unsuspend|cancel`, idempotent per (ref, action, period_end);
  entitlements in the new `store_entitlements` table (entitlement only, never money). Customer Billing tab shows the
  plan and usage and links "Manage plan" to Account › Store and invoices to WorkSuite Finance.

### Changed
- `FINANCE_BILLING` defaults to `on`, and is always `on` unless `CLOUDPANEL_LEGACY_BILLING=true` (default off).
  Customer plan change and cancel answer 409 `plan_in_store` with the Store link.
- Hourly metering stays as usage counters only; how usage is billed is an owner decision (Finance usage API not built).

### Deprecated
- CloudPanel's own invoicing and the Stripe/PayPal gateways: only with `CLOUDPANEL_LEGACY_BILLING=true`; otherwise no
  gateway is built and `POST /api/v1/webhooks/stripe` and `/webhooks/paypal` answer 404.

### Removed
- Stripe/PayPal settings from `config/billing.php` (now `config/legacy_billing.php`, empty unless the legacy switch is
  on); no provider keys in `.env.example`.

### Fixed
- **Enterprise: "Address and TLS" froze at "TLS issuing" on deployments waiting for their set-up wizard.** A deployment
  reaches `awaiting_setup` as soon as its containers run, often while the certificate is still being issued; from then
  on the sync only asked the app for its status and never looked at the address again, so the step (and the 75%
  progress bar in Cloud) stayed at "DNS verified, TLS issuing" after the certificate was out. Seen on livezen-trial and
  skyschool, 2026-12-07. The sync now re-checks the platform address (and a custom domain) while awaiting set-up too.
### Security

- **SSO-ONEAUTH: session cookie instead of browser storage** (new switch `PANEL_SESSION_COOKIE`, default `off` =
  unchanged). With `on`, sign-in answers no longer carry the panel token: it lives only in the httpOnly, Secure,
  SameSite=Lax `panel_session` cookie, unsafe requests need `X-Requested-With` and a same-origin `Origin` (CSRF), and
  the staff token during a support session waits in an httpOnly cookie instead of `sessionStorage`. Bearer headers keep
  working for API tokens and MCP clients. See `docs/sso-oneauth.md`.
- **One emergency path under `WSC_SSO_POLICY=oneauth_required`**: only the `WSC_SSO_BREAKGLASS` emails (empty = off)
  keep password sign-in; platform staff never linked to OneAuth no longer do. Each break-glass sign-in is audited as
  `auth.breakglass_used`. Customer accounts are unchanged (owner decision pending).

## [1.75.0] — 2026-12-06

### Security

- **Launcher for customers from WorkSuite Account `me/apps`**, not the anonymous staff feed: new
  `GET /api/v1/app/worksuite/apps` calls `https://account.worksuitecloud.com/api/v1/me/apps` server-side with the
  session's OneAuth access token (the one already kept, encrypted, for directory look-ups) and maps `{mine, available}`
  to the launcher's registry. Staff keep the staff feed. When `me/apps` answers `no_token`, `refused`, 401, 502 or nothing, the launcher shows the kit's "Applications could
  not be loaded" state: no hard-coded tiles, never the staff feed.

### Changed

- **WorkSuite UI 0.3.0** (vendored release tarballs, tag commit `3a11de3`): the customer portal's plan box is now the
  shell's billing card (`AppShell billing`), fed by the existing `GET /app/billing` (plan, subscription badge, RAM and
  renewal line, app-slot usage, Manage plan → `/app/billing`); the staff console shows none. Settings is pinned to the
  foot of the portal's rail (`/app/account`). `check-shell` now also requires the `@worksuite/react` AppShell.

### Added

- WorkSuite release standard: `release.config.json`, `tools/wsrel/wsrel.mjs`, `roadmap.yaml` → `docs/roadmap.md`,
  `releases/`, `scripts/check-standards.mjs`, `INTRODUCTION.md`, and a test gate with Playwright + axe end-to-end tests
  (mocked APIs; light, dark and RTL; phone, tablet and desktop).

## [1.75.0] — 2026-12-07

### Added

- **WorkSuite CMS hosting** (owner, 2026-12-07: "Add WorkSuite CMS as a product with three web hosting packages
  integrated into the WorkSuite Cloud panel … Basic $2.99 (no e-commerce), Pro $4.99, Ultimate $9.99 (e-commerce).
  Allow customers to install WorkSuite CMS and set up their websites using the same setup process as WorkSuite
  Enterprise Server."). An enterprise deployment now has a **`kind`**: `server` (default, every existing deployment
  and caller) or `cms`. A CMS site runs on the same machine (project, placement, managed MariaDB, the public app on
  `<slug>.worksuite.lk` with DNS-01 TLS, configure from the Cloud set-up wizard, Domain & DNS, backups) with a lighter
  template, `config/enterprise.php` → `kinds.cms`: the `worksuite-cms` image (`ENTERPRISE_CMS_IMAGE`, docker-loaded on
  the node like worksuite-server), one web container on port 80 with health `/api/health`, **no worker, no Redis**,
  volumes `ent-<slug>-writable` + `ent-<slug>-keys`, and the CMS's own variables (`app_baseURL`,
  `database_default_*`).
  - `POST deployments` takes `kind: cms` + `plan {code: basic|pro|ultimate, ecommerce, label?, limits?{pages,
    products, storage_gb}}` (no `size` needed); limits come from the plan (`kinds.cms.plans`, proposed values) or a
    `package` (worker/Redis figures are zeroed). The plan reaches the site as `WSCMS_PLAN`, `WSCMS_FEATURE_STORE`,
    `WSCMS_LIMIT_PAGES`, `WSCMS_LIMIT_PRODUCTS`, `WSCMS_LIMIT_STORAGE_MB` (read by worksuite-cms Cms 2.97.0).
  - `configure` runs `wscms-exec cms:bootstrap --json` (same exit codes as enterprise:bootstrap); the status probe is
    `wscms-exec cms:status --json`.
  - **`POST deployments/{ref}/plan`** `{plan, package?}`: rewrites the plan variables, resizes the web container
    (disk never shrinks) and redeploys it; step `plan`; webhook `deployment.plan_changed`. 409 on a server.
  - `GET options` lists `kinds` and the CMS plans; the deployment view carries `kind` and `plan`.
  - Guards: licence refresh/activate answer 409 for a CMS site; the Updates tab refuses one (redeploy on a newer
    worksuite-cms tag instead) and `enterprise:updates` skips them; the Settings tab keeps the CMS and plan variables
    read-only; health counts only app + database.
  - Migration `2026_12_16_090000_enterprise_deployment_kind_and_plan` (`kind` default `server`, `plan` json).

## [1.74.0] — 2026-12-05

### Added

- **WorkSuite Finance cut-over (centralization C9)**, behind `FINANCE_BILLING=off|shadow|on` (default `off`, which
  is today's behaviour exactly). Runbook: `docs/finance-cutover.md`.
  - **Finance client**: OneAuth client_credentials (`worksuite-cloudpanel`, scopes `wsc_billing.service`,
    `.service_read`, `.usage`, `.events`; token cached, renewed on 401) or a gateway `wsk_…` key.
  - **Profile links**: each organisation's `cloudpanel` product link read from Finance (`GET /v1/service/profiles`)
    and from every event; `finance:links-sync` nightly; staff see verified / unverified / none per customer.
  - **Signed events**: `POST /api/v1/webhooks/finance` (X-WS-Signature HMAC, 5-minute tolerance, secret rotation),
    pull fallback every 5 minutes with ack, stored once per event id (`finance_events`), retried, dead letters with a
    staff retry. `on`: `order.paid` / `subscription.*` set the plan, status and period; `past_due` and `restricted`
    (no new apps or resizes up); `suspended` uses the CUS-2 suspension switch (now `CustomerSuspension`, shared with
    staff); `reactivated` lifts only a Finance suspension; `cancelled` ends at the period end. `shadow`: recorded, not
    applied. Test-mode events never apply when `on`.
  - **Plans through Finance** (`on`): plan change = a Finance service order (quote → place, bank transfer; 202 with
    the invoice to pay) or a package change of the Finance subscription; cancel at period end in Finance.
  - **Usage feed**: every `app_hours.<size>` / `replica_hours.<size>` row posted to `POST /v1/usage/records` with a
    stable id (`cp-usage-<id>`, shadow `cp-shadow-usage-<id>`), batches of 500, waiting / late / rejected handling;
    `app_hours.` (empty size) mappable with `FINANCE_USAGE_EMPTY_SIZE`. Shadow posts only to a Finance that reports
    test mode and halts itself on a live answer.
  - **Stripe off** (`on`): payment driver `finance` (no card, no collection), Stripe/PayPal webhooks answer 410,
    CloudPanel's invoice and dunning runs skip, its billing writes answer 409 `billing_moved`.
  - **Freeze**: `finance:cutover freeze` (or Finance → Cut-over) blocks every CloudPanel billing write (409
    `billing_frozen`) and pauses the invoice and dunning runs, without a restart.
  - **Archive (O9)**: `finance:cutover archive` renders every CloudPanel invoice to PDF and exports the totals
    (`manifest.json`, `imported-totals.csv`) for Finance's importer, read-only.
  - **Shadow report**: `finance:cutover shadow-report --month=` compares CloudPanel's invoice with Finance's rated
    usage and plan fee per customer, before tax, plus metered hours.
  - `finance:cutover status | verify | links | pull | retry | usage`, and the staff page Admin → Finance →
    **Finance cut-over**; the customer Billing page shows a WorkSuite Finance notice once `on`.
  - Migration `2026_12_15_090000_finance_cutover` (additive): `finance_state`, `finance_account_links`,
    `finance_events`, `finance_usage_sends`, and `subscriptions.finance_subscription_id` / `finance_order_id` /
    `finance_order_plan`.

## [1.73.0] — 2026-12-03

### Added

- **Store** (STORE-001, #180) — a new Store section at `/admin/store` to run a
  product catalogue and point of sale.
  - Products with SKU, barcode, selling and cost price, tax rate, unit, image
    and status (active, draft, archived). Stock is tracked with a low-stock
    alert level and adjusted up or down from the product list.
  - Categories (one level of sub-categories) and brands.
  - Each product can be sold online, at the POS, or both.
  - The POS tab scans a barcode or SKU into a cart, totals it with tax, and
    "Complete sale" takes the items out of stock.
  - Summary tiles for products, POS products, low and out of stock, and
    categories and brands.

### Security

- Symfony components updated to 7.4.23 to clear `composer audit` advisories in
  filesystem, http-foundation, http-kernel, routing, serializer and yaml (#180).

## [1.72.0] — 2026-12-03

### Added
- **Dynamic customer groups, and the discount a group carries reaching the
  invoice (#161).** Groups existed but were filled by hand and priced nothing.

  - A **dynamic group** now holds a rule set, and a nightly
    `customers:recompute-groups` (02:40, before the billing run) materialises
    membership into `customer_group_members` with `source='rule'`. Reads stay a
    plain join, so a complicated rule cannot slow the directory down. A
    customer added by hand is never swept out by a rule.
  - **Nothing a client sends reaches SQL.** `App\Support\CustomerRules` maps a
    rule's field through a fixed whitelist of thirteen columns and computed
    counts, its operator through a fixed set of eleven, and binds every value.
    An unknown field is a 422, not an ignored clause -- a rule that quietly
    matches everyone is how a discount group ends up holding the whole book.
    Rules are validated on save, not first run, and may nest three deep.
  - **Preview before recompute.** `POST customer-groups/{id}/preview-rules`
    returns the count and the first 25 matches and writes nothing, so a
    mis-typed rule cannot move anyone. The group editor builds rules from the
    server's own field list and shows the preview beside them.
  - **Finance reads the group.** An invoice now carries `discount_cents` and
    the `customer_group_id` that granted it, and the discount appears as a
    line of its own, so tax is charged on what the customer owes rather than
    the gross. Where two groups discount, the largest wins; where two override
    the same plan's price, the cheaper wins. The rule has one home,
    `CustomerService::pricingFor()`, rather than being re-derived per caller.
  - **The people under an account, and what each may actually do.**
    `GET customer-accounts/{id}/users` resolves every member's role to its
    permission list, counts the other accounts that person belongs to, and
    flags the last remaining owner. The customer profile's Members tab shows
    both. The invite, re-role and remove writes route to the existing member
    endpoints -- same last-owner guard, same audit trail, one implementation --
    and adding somebody who already has a login attaches a membership rather
    than making a second identity.

## [1.71.0] — 2026-12-03

### Added
- **Invite wizard: look the person up in WorkSuite first (docs/iam/PLAN.md D17, D25; #289).** Off by default
  (`ONEAUTH_DIRECTORY_LOOKUP=false`).
  - The Identity step gets **Look up in WorkSuite**: the exact address is checked in the organisation's WorkSuite
    (OneAuth) directory and shows the account's name (filling an empty Name), or "No WorkSuite account found; they'll
    register through the invitation". Someone already a member, or with an open invitation, is said at once and
    Continue stays off.
  - When the look-up can't run, the step says why (switched off, the panel's WorkSuite sign-in can't look people up,
    the organisation isn't linked, sign in with your WorkSuite account, not an owner or admin there) and the plain
    invite-by-e-mail path works as before.
  - The panel calls OneAuth with the signed-in admin's **own** OneAuth access token, never a service credential, and
    sends the organisation's OneAuth id as `tenant_id`. The token is kept only from a "WorkSuite account" sign-in by a
    confidential client with `wsc_orgs`, encrypted, on that one panel session; it goes with the session, and a 401
    from OneAuth drops it.
  - `GET` / `POST /api/v1/users/directory-lookup` (`users.manage`). The panel keeps its own budget below OneAuth's
    (20 per person, 100 per organisation per 10 minutes); a 429 carries `Retry-After` and `retry_after`. Every look-up
    is audited as `users.directory_lookup` with an HMAC of the address, never the address or the token.
- **Each organisation's WorkSuite (OneAuth) organisation id (D25).** Staff set it on the customer's Settings & notes
  tab, or with `php artisan iam:oneauth-org` (lists unlinked organisations, shows, sets, `--clear`). One panel
  organisation per OneAuth organisation; changes are audited as `customer.oneauth_org_linked`.

### Fixed
- Two invitations for the same address at the same moment now answer 409 ("already has an invitation") instead of a
  server error.

## [1.70.0] — 2026-12-03

### Added
- **SSH access, spec v2 (docs/ssh-access/PLAN.md §11).**
  - **Server Managers.** Assign them per server. The new `server_manager` role holds SSH permissions only, as
    `assigned`, through the existing IAM roles and overrides. A Server Manager sees, approves, extends and revokes
    access on their servers only. Every attempt elsewhere is refused and logged as `denied`.
  - **Approval limits.** A Super Admin sets per server (on the policy) how far a Server Manager may approve (nothing,
    standard or sudo), whether they may revoke, and whether emergency root is offered.
  - **Approval rules.** No self-approval, and a Server Manager's own request is never auto-approved. No approval above
    the limit, and no changing the requested profile. The approval dialog shows the requested profile next to the most
    the approver may grant.
  - **Emergency root** for Super Admins. It needs a two-factor code, lasts at most 1 hour, uses their own key and
    cannot be extended. It raises a critical alert and is never a direct root login.
  - **The server's SSH tab is now Access, Requests, Activity and Policy**, with counts at the top. Connect appears
    only for a provisioned access. It gives macOS/Linux, Windows and SFTP commands built on the person's own key and a
    certificate. The in-app terminal and session recording are clearly marked "not available yet".
  - **Agent events in the timeline.** The heartbeat carries `ssh_events`, stored once each with source `agent`. The
    activity log filters by source.
- **Agent: `ssh.configure`, `ssh.grant`, `ssh.revoke`** (Go, **not yet compiled or run**: Go is not installed on the
  build Mac).
  - The sshd drop-in is checked with `sshd -t`, rolled back on any failure, and protected by a confirm timer.
  - Each access gets its own account with certificate login and sudo profiles (I/O logged).
  - A dead-man timer locks expired accounts even when the panel is unreachable.
  - Logs go to `/var/log/work-suite/ssh/YYYY-MM-DD.jsonl` (0640 root:adm, kept 180 days) and are shipped to the
    panel, together with sshd sign-ins read from journald.
  - All three types are signed and can be disabled in `policy.json`. `SSH_ACCESS_ENFORCE` stays off by default.

### Changed
- **Statuses are now truthful.** An access shows Active only when its server confirmed the account. Otherwise it is
  Approved, Provisioning or Failed. "Live sessions" reads "Not tracked".
- **Revocation and expiry lock the account and keep its home directory** (`usermod -L -e 1`). The account is never
  deleted.
- **Open-ended Super Administrator Access is a record only.** Its root commands and card are gone.
## [1.69.2] — 2026-12-03

### Changed
- **Server → Settings → Capacity & placement, tidied.** The two switches are cards with a one-line explanation; the
  deployment lock turns red while it is on. Usage is four even tiles (RAM, CPU, containers, disk free) instead of a
  ragged row. The nine fields are grouped (Placement · Kept for the system · Stop placing new apps above), units sit
  inside the boxes (cores, MB, GB, %, ×) so labels stay short and no label wraps, and defaults show as placeholders.
  Save stays off until something changes, Reset puts the form back, and the explanation moved next to the buttons.
  Same fields, same API call.

## [1.69.1] — 2026-12-03

### Fixed
- **Security finding 8 (D21):** an invitation that hasn't been accepted no longer makes the person a member. Until
  they accept, an invited existing account can't switch into the organisation, isn't offered it, and has no role or
  permissions there (an Allow override alone grants nothing); a token bound to it is refused. Staff powers, project
  access, SSH access and notifications skip pending rows too. Accepting, resending and revoking work as before.
- **Last-owner guards count accepted owners only.** A pending owner invitation no longer lets the only accepted owner
  be demoted or removed (Users & Teams, the customer team page and the staff customer page), and a pending owner is
  not protected by the guard. The last-Super-Admin guard already counted accepted members only.

## [1.69.0] — 2026-12-02

### Added
- **Invite wizard (IAM phase 2).** Invite user is now three steps, Identity → Access → Review, shows the invitation
  link once and says plainly when the e-mail did not go out. It invites by e-mail; a OneAuth account look-up needs a
  WorkSuite Cloud endpoint first (docs/iam/PLAN.md §10, D17).
- **Invitation statuses.** Invitations expire after 7 days (`invite_expires_at`), show as pending, expired or failed
  delivery, have their own Expired tab and can be resent (a new 7 days) or revoked. Inviting someone who is already a
  member or already invited is refused with the reason.
- **Bulk actions on Users & Teams.** Select people to suspend, reactivate, change role, resend or revoke invitations,
  or export them; every row goes through the same checks as the single action and the results list who was skipped
  and why (`POST /api/v1/users/bulk`) (#284).
- **Role revision history, export/import and compare.** Custom roles keep a revision for every change, with what was
  added or removed and by whom; any role exports as JSON and imports as a new custom role (unknown permissions are
  refused); Compare shows only the permissions two roles grant differently (#284).

### Fixed
- **Security finding 7:** staff powers (`seesAllTenants`) now come from the membership of the organisation the request
  acts in, not the first membership row. **Finding 9:** invitation links no longer extend when the membership changes.

## [1.68.0] — 2026-12-02

### Added
- **SSH access, phase 2 (panel side).** Behind `SSH_ACCESS_ENFORCE` (off by default):
  - The panel has its own OpenSSH user CA, with its key encrypted by `SSH_CA_KEK`.
  - A server must confirm its SSH configuration before external SSH or SFTP access can be given on it. The server's SSH tab shows this state, with "Enable SSH enforcement".
  - Each access gets its own account on the server, created on activation and removed with its sessions at expiry or revocation.
  - The holder downloads a certificate that ends with the access ("Get certificate"), after entering a two-factor code for production, sudo or MFA-policy access.
  - Revocations the server doesn't confirm within 2 minutes raise a critical alert (#283).
- New endpoints: `GET|POST /servers/{id}/ssh/enforcement` and `POST /ssh/access/{id}/certificate` (#283).

### Changed
- The SSH screens say whether access is enforced or records only, and policy hints describe what is now enforced (source addresses in the certificate, MFA at certificate download).

### Security
- Fails closed: no KEK, no confirmed server configuration, no registered key or a wrong code means no certificate.
- One live certificate per access. Certificates allow a terminal only (no port, agent or X11 forwarding).
- Certificate bodies and the CA key never go into the audit log.
- The agent half (`ssh.configure`, `ssh.grant`, `ssh.revoke`) is the next slice: until it ships, enabling enforcement leaves every server "not enforceable" (docs/ssh-access/PLAN.md §10).

## [1.67.0] — 2026-12-02

### Added
- **Per-person permission overrides (IAM phase 2).** On a member's page, Permissions now shows every permission with
  three choices: Inherit (the role decides), Allow or Deny, each with a reach, an optional approval requirement, an
  optional expiry and a required reason that goes into the audit log. The API is
  `PUT|PATCH /api/v1/users/{id}/overrides/{permission}` (#282).
- **Effective Permissions.** `GET /api/v1/users/{id}/effective-permissions` and the Permissions tab explain each
  result in the order the panel decides it: platform restriction → organisation/app entitlement → explicit deny →
  personal allow → role (#282).
- The permission matrix recognises the spec's extended actions (Assign, Import, Export, Publish, Restore, Manage
  permissions, Bypass approval); a column shows only when a module has a permission for it. SSH "no approval, task or
  time limit" now sits under Bypass approval (#282).

### Security
- Every permission check (route middleware, `Authorizer`, `/me`, API-token abilities, SSH grantee checks, the
  assignee pickers) now uses the person's effective permissions, so a Deny takes effect on the next request. Writes
  flush the per-request cache.
- No escalation through overrides: you can only Allow what you effectively hold (same reach, approval kept), never for
  yourself, never on someone whose effective access exceeds yours, never on a service account, never for a role-only
  permission (`ssh.super_access`, `enterprise.deploy`), and never beyond the customer entitlement for a customer
  account. People managed in WorkSuite Cloud can be denied locally but not granted. Role edits and role assignment
  measure the actor's effective permissions too.
- The last active Super Admin who can still manage people is protected: denying them `users.manage`, demoting,
  suspending or removing them returns 409.

## [1.66.0] — 2026-12-02

### Added
- **Stopped containers show why they stopped.** The container list shows the last exit code next to "exited" (red
  for a non-zero code or an OOM kill), and the container drawer and an Attention case about a container show the last
  exit (code, OOM kill, when), the restart policy, Docker's restart count and the panel's assessment. Servers whose
  agent is older than 1.59.0 show "Not reported" (#281).
- `attention:reclassify-alerts` lists each alert's exit code and restart policy, and names the servers whose agent
  reports no exit code (with the agent version), so the alerts it has to keep can be cleared by updating those agents
  and running it again.

### Changed
- **Agent 1.66.0 always reports a stopped container's restart policy.** Docker gives an empty policy for a container
  created without one, which behaves as "no"; the agent dropped the empty value, so the panel could not prove that an
  `exited 0` container was a finished one-shot and kept its alert. The agent now sends "no", and the panel reads an
  empty policy from any agent 1.59.0 or newer the same way. Exit code 0 with restart policy "no" or "on-failure"
  resolves as a finished one-shot; a non-zero exit, an OOM kill, or a stopped "always"/"unless-stopped" service stays
  critical with the exit code in the alert. Agents older than 1.59.0 still report nothing, and their containers are
  judged exactly as before (#281).

## [1.65.3] — 2026-12-02

### Changed
- **The Attention Center is in the Dashboard menu, and the menus are split into labelled sections** (owner, 2026-12-02). Attention no longer has its own rail entry: the Dashboard menu lists Overview and Attention Center (with the open-case count), then Monitoring, Uptime and AI DevOps, then every Attention view (all, mine, critical, by area) and its setup (automation rules, activity logs, settings). The Dashboard rail icon shows the dot when cases are open, and it is lit on every Attention page. Attention URLs are unchanged.
- The rail is grouped — Overview (Dashboard) · Infrastructure (Deploy, Resources, Hosting) · Operations & security (Security, Operations, Approvals) · Business (Finance, Customers) — with dividers on the rail and captions in the phone menu. The longer section menus have small headings: Deploy (Applications, Containers), Resources (Compute, Data & storage, Networking), Hosting (Domains, Sites & mail, Sales & partners), Finance (Overview, Billing, Setup), Customers (Customers, Directory) and Settings (People & access, Panel). No page was removed or renamed.

## [1.65.2] — 2026-12-02

### Changed
- **Tab rows end with a "More" menu instead of scrolling sideways** (owner, 2026-12-02). The shared `Tabs` component shows the tabs that fit the width and puts the rest in a More menu at the end, recalculating as the window resizes, so long rows such as the server page (17 tabs) work on laptops, tablets and phones. The selected tab always stays visible. This applies to every page that uses `Tabs`.

## [1.65.1] — 2026-12-02

### Fixed
- **The Attention Center opens cases again on production.** Since 1.64.0 `attention:sync` failed every minute on PostgreSQL ("FOR UPDATE is not allowed with aggregate functions") when numbering a new case, so no case was ever opened. Numbering now locks the organisation row instead. A unit test keeps `lockForUpdate()` away from aggregates, since the SQLite test suite cannot see this.

## [1.65.0] — 2026-12-02

### Added
- **Users & Teams overview** (owner spec "Centralized User, Role & Permission Management", phase 1 — `docs/iam/PLAN.md`). Cards for total, active, invited and suspended members; tabs for All users, Active users, Invitations and Suspended; a role filter, search and **Export CSV** (`GET /api/v1/users/stats`, `GET /api/v1/users/export`; the export is audited and safe to open in a spreadsheet). The service account is labelled "Service" and counted apart. Row actions (role change, resend invite, password and two-factor reset, suspend, remove) work as before.
- **Role Manager** (Settings › Role Manager, `/admin/roles`) replaces the narrow Roles card: every role with a **System**, **Template** or **Custom** badge and how many people have it; create, duplicate, archive, restore and delete custom roles. System roles (Super Admin, Organisation Owner, the enterprise service account) and templates can't be changed, archived or deleted — duplicate them to make your own.
- **Permission matrix** on each role's page: modules down the side, actions across (View, Manage, Create, Edit, Delete, Execute, Approve, Configure, plus each module's own actions), with a box only where the module supports the action, "N of M permissions enabled", per-module and global Select all / Clear, and reach (everything, own organisation, assigned, read only) and approval per permission. Permissions you don't hold are greyed out. New permissions (such as Attention and Approvals) appear automatically (`GET /api/v1/permissions`).
- **User details page** (`/admin/users/{id}`) with Overview, Roles, Permissions, Apps, Security and Activity tabs, built from what the panel records (role, effective permissions, assigned projects and apps, sign-in and two-factor, passkeys, sessions and API tokens, SSH access, the latest audit entries). Tabs without data say so.
- Role changes and member removals are written to the audit log.

### Security
- **No privilege escalation when giving a role.** Inviting someone or changing their role now needs your own role to hold everything that role grants, at least as far and with approval where yours needs it. Only platform staff can give a staff role. Before, an organisation owner could make a member Infrastructure Admin, DevOps or Viewer — a staff role that sees every customer.
- **Nobody acts on a member whose role reaches further than theirs** (change role, suspend, reset, remove). Before, an organisation owner could remove a Super Admin.
- **The last active Super Admin can't be demoted, suspended or removed** (including removing yourself).
- **Custom roles can't widen a grant or drop an approval** the author's own role has: reach and approval are now checked, not only the permission name.

## [1.64.1] — 2026-12-02

### Changed
- **Attention cases are due 4 hours after they open, whatever their priority** (owner, 2026-12-02; was 1 h / 4 h / 24 h / 72 h for Critical / High / Medium / Low). An organisation can still set its own times under Attention › Settings. Open cases of organisations without their own times are re-dated to first seen + 4 hours.

## [1.64.0] — 2026-12-02

### Fixed
- **Containers that stop on purpose no longer raise critical or emergency alerts** (`docs/attention-approvals/`).
  The uptime check made every exited container critical, kept it open for as long as Docker kept the row, escalated
  it to emergency after an hour and re-sent "Still down" every 30 minutes. A container exit is now classified
  (`App\Support\ContainerExit`): a stop from the panel, an app that is stopped or asleep, exit code 0 of a one-shot
  (name or compose service with migrate, init, setup, seed, job, cron, task; the label
  `worksuite.panel.expected-exit=true` or `worksuite.panel.scheduled-job=true`; a `docker compose run` container),
  and exit code 0 with restart policy "no" or "on-failure" are expected and never alert. A non-zero exit, an OOM
  kill, or the exit of a restart-always/unless-stopped service stays Critical ("exited unexpectedly"). An unhealthy
  running container is a warning, never critical, and one-shots are not judged on health. Open alerts for expected
  exits resolve on the next check (within 5 minutes). Only critical incidents escalate to emergency.
  - `php artisan attention:reclassify-alerts` lists what it would resolve or downgrade among the open container
    alerts; it is a dry run unless `--apply` is given (`--org=` limits it to one organisation).
  - Stopping a container from the panel records `stopped_by_panel_at`; starting or restarting it clears it.

### Added
- **Attention Center** (Admin › Attention): one case per problem instead of a stream of alerts. Alerts, failed or
  stuck deployments and waiting approvals open cases, deduplicated by subject; a case resolves itself when its
  signal recovers, and a recurrence within the rule's cooldown reopens it. Cases carry a priority, an owner, a due
  time from the SLA (critical 1 h, high 4 h, medium 24 h, low 72 h by default), and a full history. A case inside a
  maintenance window is kept but marked and left out of the counters.
  - Overview with six counters (open, critical, overdue, assigned to me, auto-resolved in 24 h, pending approval)
    and tabs; preset lists (all, mine, critical, infrastructure, deployments, security & SSH, hosting & domains,
    finance & billing); case detail (acknowledge, assign, priority, comment, resolve with a note); 17 automation
    rules seeded from the spec (priority, threshold, critical threshold, duration, cooldown, auto-resolve, on/off;
    a saved threshold also updates the matching monitoring rule); activity log; SLA settings.
  - `attention:sync` runs every minute.
- **Approval Center** (Admin › Approvals): every request that needs a second person in one place, with four counters
  (pending, urgent, approved today, rejected today), pending/approved/rejected/history tabs, request detail with
  history, approve (optional note) and reject (note required), and cancel by the requester. The requester can
  never decide. 31 approval types from the spec, eight of them wired to existing gated actions (SSH temporary
  access, server removal, application delete, container remove, container terminal, database delete, host
  network, volume delete); each type can require approval per role, always or never, exempt roles (super
  administrators by default) and set an expiry. A waiting request opens an Attention case that closes when the
  request is decided, cancelled or expires.
  - SSH access requests go through the Approval Center: the grant and its approval row stay in step.
- **Super Administrator Access** on the server SSH tab: a super administrator records open-ended access with no
  approval, task description or time limit, as a chosen Linux user and tied to their own key. It is still one
  recorded, revocable grant. The panel shows ready-to-copy external SSH commands (macOS/Linux, Windows, key only,
  SFTP, and `ssh -J` through the gateway), never a password or key. Connect stays disabled until the SSH gateway
  arrives (SSH phase 2).
- Header counters for open cases (critical highlighted) and pending approvals, and live badges in the Attention and
  Approvals menus.
- New permissions `attention.view`, `attention.manage`, `attention.rules`, `approvals.view`, `approvals.configure`
  and `ssh.super_access`, enforced on every route.

## [1.63.2] — 2026-12-02

### Fixed
- **The app launcher loads again.** Since 1.62.0 the shell fetched the public launcher feed (`account.worksuitecloud.com/launcher/v1/apps`) with cookies, and browsers refuse a credentialed request when the feed answers `Access-Control-Allow-Origin: *`, so the launcher showed "Applications could not be loaded". The feed is now fetched without credentials.

## [1.63.1] — 2026-12-02

### Changed
- **Every page uses the full width** (owner, 2026-12-02). The admin console and the customer panel turn on the WorkSuite shell's `fluid` layout, so pages fill the window instead of a centred column capped at `--ws-content-max-width` with empty margins on wide screens. Page padding is unchanged. The public status page keeps its reading width.

## [1.63.0] — 2026-12-02

### Added
- **SSH Access Management, phase 1: temporary, approved and logged access to servers** (`docs/ssh-access/`).
  A new **SSH** tab on every server (stat cards for active access, live sessions, pending approval and expired
  access; Access keys, Live sessions, Requests, Activity logs and Settings) and **Security › SSH Access
  Management** (Overview, All SSH Access, Active Sessions, Access Requests, SSH Public Keys, Access Policies, User
  Permissions, Session Recordings, Activity Logs, Settings). "Create SSH access" walks through server and person,
  access level (restricted monitoring, standard user, administrator/sudo, custom policy), web terminal / external
  SSH / SFTP, 15 minutes to 24 hours, an optional scheduled start and ticket, and a required purpose.
  - Lifecycle pending → approved → active → expired, plus revoked and rejected. Production servers and sudo access
    need a second person (never the person who gets the access or who asked); approvers may extend; anyone may end
    their own access; super administrators can revoke every open access at once. Accesses end by themselves
    (`ssh:expire` every minute; an access past its end already counts as expired before the job runs), and
    requests nobody decides within 24 hours expire.
  - Policies per environment, server group or server (levels, methods, longest access, extensions, approval, sudo,
    source addresses); the most specific one decides, and a disabled policy refuses access (fail closed). Each
    access keeps the policy it was granted under.
  - New permissions `ssh.view`, `ssh.view_all`, `ssh.request`, `ssh.assign`, `ssh.approve`, `ssh.extend`,
    `ssh.revoke`, `ssh.policies`, `ssh.emergency`, `ssh.connect.web|ssh|sftp`, granted to Super Admin,
    Infrastructure Admin and DevOps (server admins), Support Engineer (staff: own access, requests only) and
    Viewer (read only); usable in custom roles.
  - Every action is kept in an append-only SSH activity log (filters, CSV export) and in the hash-chained audit log.
  - **Records only in this release:** nothing is issued on a server (no account, certificate, shell or SSH login);
    every SSH screen says so. Certificates, the host web terminal, session kill and recordings are planned in
    `docs/ssh-access/PLAN.md`, with the owner decisions they need.
- **AI DevOps agent: audit and implementation plan** (`docs/devops-agent/PLAN.md`). Docs only: maps the owner's AI DevOps Agent & MCP spec onto what the panel already has, and sets out phases 1–3 and the owner decisions.

## [1.62.1] — 2026-12-01

### Changed
- **The console look of the WorkSuite shell** (WorkSuite UI 7dcfea6; #269): a dark top bar with the **Admin** badge
  in /admin (**Console** in the customer portal) and the CLOUDPANEL tag, "Go to a screen…" search, and a labelled icon
  rail on the left: one entry per section (Dashboard, Deploy, Resources, Hosting, Security, Operations, Finance,
  Customers, with Settings at the bottom; Dashboard, Manage, Operate and Account in the portal), its pages listed
  beside it. "Show menu" / "Hide menu" folds the page list away. A page outside the menu (one customer) still lights
  its section.

### Fixed
- The text on the shell's dark top bar (product tag, your name, search) is readable in the light theme (#269).

## [1.62.0] — 2026-12-01

### Changed
- **The shared WorkSuite shell everywhere you are signed in** (WorkSuite UI `@worksuite/react`, vendored in
  `web/vendor/worksuite-ui/`; #269). /admin and the customer portal (/app) now use the same header, app launcher and
  sidebar as every other WorkSuite app: search (⌘K: servers, containers and apps from `/search`), quick actions (+),
  notifications (active, unacknowledged alerts for staff), help, language, light / dark / system theme, organisation
  switcher and the user menu (panel account, users, settings, billing, Create an organization in the portal).
  The sidebar lists every admin section with its pages (the separate area rail is gone); the control-plane status and
  the portal's plan box sit at its foot. The theme is the shared `ws-theme` (your earlier choice carries over once).
- **Icons are WorkSuite's** (Lucide through `@worksuite/react`); Heroicons are no longer used.
- **The public site** (Product, Pricing, Templates…) uses the WorkSuite colours, type, logo and theme.
- The panel's colour names (`--bg`, `--accent`…) now point at the WorkSuite design tokens.

### Added
- **Sign in with your WorkSuite account (OneAuth), off by default** (`ONEAUTH_SIGNIN_ENABLED=false`; #269).
  When turned on, the sign-in page offers "WorkSuite account" (OIDC authorization code + PKCE S256 against
  `ONEAUTH_ISSUER`, default `https://auth.worksuitecloud.com/t/worksuite`, client `ONEAUTH_CLIENT_ID`, default
  `cloudpanel-web`). It links your WorkSuite account to an existing panel account only when OneAuth vouches for the
  same, verified e-mail address, then follows the OneAuth subject; it never creates an account, and an account linked
  to another WorkSuite account is refused. You can turn it off for your account under Sign-in apps. Password,
  passkey and the other sign-in apps keep working. Calls through the API gateway from a OneAuth user now also map to
  the panel account linked this way. See `docs/api-manager.md`.
- **`openapi/cloudpanel-v1.yaml`**: an OpenAPI 3.1 document of the routes the API gateway may serve, generated from the
  route table by `openapi/generate.py`.
- **`docs/api-manager.md`**: the registration data for WorkSuite API Manager and OneAuth (API key, audience, paths,
  scopes, flags, OAuth clients, calls and events).

### Removed
- `@worksuite/admin-shell` and its tarball, the panel's own header (`Shell`), admin frame (`AdminShell`), app launcher,
  command palette and theme toggle (`lib/theme`).

### Fixed

- `php artisan apim:gateway-link` no longer fails on PostgreSQL when the service user is given by e-mail address ([#269](https://github.com/Livezen-Technologies/Worksuite-cloudpanel/pull/269)).

## [1.61.0] — 2026-12-01

### Changed
- **One profile menu: the shared `UserProfileMenu`** (`@worksuite/admin-shell` 0.1.9, `web/vendor/worksuite-admin-shell-0.1.9.tgz`;
  owner spec 2026-12-01 "Standardized user profile menu"). Both the /admin bar (`AdminShell`) and the customer portal's
  bar (`Shell`) use it, and the portal's own account dropdown (with its Theme and Organization sub-menus,
  `SubMenu` / `MenuChoice`) is gone. Header card with the role and organisation as two truncating pills (the
  "Super Admin · Livezen Technologies" line no longer wraps); My Profile and Account & Security on the WorkSuite account
  (OneAuth); the panel's own account page; Users & Teams and Settings (admin), Billing (portal; admin for super admins);
  Switch organization (both, from `me.organizations`); Create an organization (portal); Appearance light / dark / system
  (portal, the same `useTheme` state); Help & Support; Sign out (ends the panel session and OneAuth's, as before).

## [1.60.0] — 2026-12-01

### Changed
- **Admin on `@worksuite/admin-shell` 0.1.8: shared launcher list and sections** (owner, 2026-12-01: "do the per-app
  header updates"; launcher decision D2). The vendored shell goes 0.1.5 → 0.1.8 (`web/vendor/worksuite-admin-shell-0.1.8.tgz`;
  `web/vendor/` must survive the deploy rsync, as before).
- **Rail polish** (owner, 2026-12-01: "Polish the sidebar icons and standardize their size, style, spacing, and
  alignment"): the /admin rail is the shell's, and 0.1.8 gives every admin the same rail — Heroicons outline icons
  at stroke 1.5 (the rocket, globe and shield no longer read heavier or lighter), a 20 px icon centred in a fixed
  40 × 32 box (was 24 px), 11 px medium labels clamped to two lines, a tighter pitch (6 px padding, 2 px gap), the same
  hover / active state for "Hide menu" and the sections, and a visible keyboard focus ring. Launcher tiles show their
  embedded icons. `components/AppLauncher.tsx` now uses the
  shell's `fetchLauncherApps` / `parseLauncherFeed` (feed URL, parser and the 12-tile fallback shared by every WorkSuite
  admin; this file's 6-tile copy is gone) and shows the tiles under "Staff tools" / "Products". Icons now come through
  from the feed; each tile's url is followed as given (the launcher sign-in link when OneAuth's switch is on).

## [1.59.0] — 2026-12-01

### Added
- **AI DevOps, phase 1c: agent DevOps reads and signed agent releases** (docs/devops-agent/AGENT-SIGNING.md; owner
  decision D11). Agent build planned as "1.3.0"; build it as 1.59.0 or newer, because frontdoor-01 already reports
  1.49.1 and a lower number would look older to the panel's outdated check.
  - The heartbeat reports each container's **restart count, last exit code, OOM kill**, start and stop times; the panel
    stores them (one migration on `containers`) and `container.state` names an OOM kill and a restart loop. Older
    agents omit them and nothing is read as zero.
  - Agent command **`host.disk_usage`**: the largest directories under a fixed list of roots, sizes only. DevOps MCP
    tool `server.disk_usage`.
  - Agent command **`app.probe`**: one probe from a catalogue compiled into the agent, with a fixed argv and user
    (`worksuite.migrate_pending`, `worksuite.enterprise_status`, `php.version`); the payload carries a container
    and a probe name only. DevOps MCP tool `app.migrations`. Both tools queue one command at a time, never to an
    offline server, and answer on the next call.
  - **Signed releases**: `agent/cmd/release-sign` creates the ed25519 release key on the owner's machine, signs the
    built binaries into `release.json` and verifies them. `agent:publish` now checks every signature (with
    `AGENT_UPDATE_PUBLIC_KEY`) and sha256 before copying anything, keeps the previous binary, and refuses unsigned
    binaries unless `--allow-unsigned`. Once the fleet has a keyed build, Servers → Update agent works instead of an
    SSH binary swap. The key itself is an owner step: nothing secret was generated.

## [1.58.0] — 2026-12-01

### Added
- **AI DevOps, phase 1b: the staff DevOps MCP server and AI incident analysis** (docs/devops-agent/PLAN.md; owner
  decisions D4, D5, D8). Read only throughout: no tool changes a server, there is no shell, and the model never gets a
  tool that acts.
  - **MCP** at `POST /api/v1/admin/devops/mcp` (Streamable HTTP, protocol 2025-06-18) for platform administrators:
    17 typed tools (`server.list`, `server.health`, `server.metrics`, `docker.list_containers`, `docker.inspect`,
    `docker.logs`, `deployment.list`, `deployment.logs`, `enterprise.status`, `dns.lookup`, `ssl.inspect`, `http.probe`,
    `backup.status`, `incident.list`, `incident.get`, `incident.analyze`, `check.results`), JSON Schema with no extra
    arguments, every call an `ai_actions` row with its redacted result. Network probes only reach domains the panel
    serves. A panel session works; an MCP OAuth token works when a platform administrator approved the client (the
    panel's OAuth server now adds `devops.read` for them, recomputed on every refresh; staff sign in through OneAuth).
  - **Analyse with AI** on an incident (`POST /devops/incidents/{id}/analyze`, and `incident.analyze`): one call to the
    panel's model at effort low, with no tools, returning probable cause, confidence, evidence and next read-only
    checks, stored on the incident with its cost. Optional `DEVOPS_AUTO_ANALYZE` (off) analyses new critical incidents.
  - **Secrets never reach the model**: known values first (env vars marked secret or named like one, stored secrets,
    enterprise callback secrets, the panel's own keys) are replaced by name (`[redacted:DB_PASSWORD]`), then patterns
    (private keys, JWTs, Authorization headers, credentials in URLs, `password=` pairs, Anthropic/OpenAI/GitHub/AWS/
    Slack/Stripe/Google key shapes).
  - **Prompt injection**: log lines, HTTP answers and check evidence travel in an `{"untrusted": true}` envelope and the
    system prompt says such content is data; an injected "delete the database" ends as text a person reads.
  - **AI usage and budget**: every model call (assistant and DevOps) is recorded in the new `ai_usage` table with tokens
    and cost (list prices in `platform.ai.prices`). DevOps analysis has a monthly budget, `DEVOPS_AI_BUDGET_USD`
    (default $150): the staff channels hear once a month at 80%, analysis stops at 100%, the checks never stop.
    The AI DevOps page shows spend, the model and the MCP address.

### Fixed
- **The customer assistant's "Never send secret values to AI" setting is enforced.** It was stored and shown, but
  `get_logs` sent container log lines to the model as they were. With the setting on (the default), the account's own
  secret values and the patterns above are redacted first.

## [1.57.0] — 2026-12-01

### Added
- **AI DevOps, phase 1a: read-only checks and incidents** (docs/devops-agent/PLAN.md; owner, 2026-12-01: "DevOps plan as
  recommended"). Admin → Dashboard → **AI DevOps** lists what eleven deterministic checks found across the fleet, with the
  evidence each saw and what to do. Recommendation mode: nothing here changes a server, dispatches an agent command or
  calls a model.
  - Checks, every 2 minutes (`devops:check fast`): agent heartbeat and Docker reachability; containers restarting,
    stopped while their app should run, or unhealthy; databases near their memory limit (the PMM OOM kill of
    2026-11-29); each app's latest deployment failed, rolled back or stuck; enterprise updates failed or stuck; live
    domains failing DNS inside the 1.56.0 grace (critical in its last two hours) or behind a faulty Cloudflare.
  - Every 15 minutes (`devops:check slow`): disk use per mount and the root disk's **time to full** from the last day of
    samples (the Download Center disk of 2026-11-22); **WorkSuite migrations not applied** (the three-day stuck
    migrations of 2026-12-01), from `enterprise:status --json` on enterprise servers and from the signed
    `/api/health?detail=migrations` on servers listed in `DEVOPS_MONITOR_TARGETS` (worksuite Core 1.97.0; an older
    release is reported as unknown, never as a failure); **redirect loops** over http and https (onesource.pmm.lk);
    certificates missing or close to expiry; backups overdue, failed, or with a failed or missing restore test.
  - A failing check opens one incident per target (an alert with `source = devops`) in the staff organisation,
    updates it while it lasts, raises it from warning to critical when it gets worse, and resolves it when the check
    passes or the target is gone. Customers never see these incidents, and the reminder/escalation job leaves them
    alone. Notifications to the staff channels are off until `DEVOPS_NOTIFY=true`.
  - `DomainProbe::redirects()` follows a URL one hop at a time and reports `ok`, `loop`, `too_many` or `error`.
  - API (platform staff only): `GET /devops/overview`, `/devops/incidents`, `/devops/incidents/{id}`, `/devops/checks`,
    `POST /devops/checks/run` (one read-only check now). One migration: `alerts` gain source, check, fingerprint,
    evidence, occurrences and last seen; new `devops_check_results`.
  - Settings: `DEVOPS_CHECKS_ENABLED` (default on), `DEVOPS_NOTIFY` (default off), `DEVOPS_ORGANIZATION_ID`,
    `DEVOPS_MONITOR_TARGETS` (`name=https://host,…`) and `DEVOPS_MONITOR_SECRET` (the same value as `monitor.secret`
    in each target's `.env`).

## [1.56.0] — 2026-12-01

### Added
- **Custom domains proxied through the customer's own Cloudflare (orange cloud) now verify** (owner, 2026-12-01: "fix
  the panel's proxied custom domain handling"; found on onesource.pmm.lk) (#261).
  - When a domain's A/AAAA records resolve only into Cloudflare's published ranges, the address no longer has to be
    ours. Control is proven in the same check by the ownership TXT `_livezen-verify.<name>`, or by the ACME
    delegation CNAME for a domain added before ownership checks. The domain is then verified with
    `dns_mode = proxied` and keeps its router. Without that proof it stays pending, as before.
  - HTTP-01 domains with no certificate yet stay pending while proxied. The tab asks for DNS only (grey cloud)
    until HTTPS is active, because the first order through a proxy fails and uses up the Let's Encrypt rate
    limit. DNS-01 (the edges' delegated CNAME) and domains that already have a certificate verify at once.
  - A proxied www CNAME counts as well, because Cloudflare flattens it to its own addresses.
  - **Cloudflare ranges** live in `config/platform.php` (`cloudflare.ipv4/ipv6`).
    `php artisan dns:refresh-cloudflare-ips` stores a newer copy (scheduled Mondays 04:40). It never accepts a
    list that is malformed or less than half the current one.
- **Proxy check and Flexible detection.** The edges route `https://<proxied domain>/.well-known/livezen-check/<nonce>`
  (priority 995000, above the scanner block) to the panel's `/api/v1/hooks/livezen-check/<nonce>`, which
  answers an HMAC of the nonce. The panel fetches it through Cloudflare, every 30 min and on Validate DNS. The
  result is stored on the domain (`proxy_check`), and it only reports, never changes `dns_status`:
  - reaches the platform;
  - **Flexible** (Cloudflare answers with a redirect to the very URL it was asked for, which is the loop);
  - 525/526, 52x, 404 (route not loaded yet), "went somewhere else", or no connection.
- **Domain & DNS tab.** A "Cloudflare proxy" badge, and a notice to use **SSL/TLS → Full (strict)** that warns
  **Flexible causes a redirect loop**. A red "Flexible SSL: redirect loop" badge and alert appear when the
  check detects it. Records behind the proxy show "proxied (Cloudflare)" instead of "missing". Validate DNS:
  - passes the address check for a proxied, verified domain;
  - skips propagation for it;
  - adds a "Cloudflare proxy (SSL/TLS mode)" check.
- **`CROWDSEC_TRUST_CLOUDFLARE`** (off by default): the CrowdSec bouncer trusts Cloudflare's ranges and reads the
  visitor from `CF-Connecting-IP`, so a ban hits the visitor rather than a whole Cloudflare PoP. The header is
  ignored from anyone outside those ranges.

### Changed
- **A live domain keeps its router through DNS failures (grace).** For a verified domain that is serving an active
  certificate, a failed check no longer sets it pending at once. It stays routed until **24 h**
  (`DOMAIN_DNS_GRACE_HOURS`) have passed since the first failure **and** **3** checks in a row
  (`DOMAIN_DNS_GRACE_MIN_FAILURES`) have failed. Only then is the router dropped.
  - This covers a removed ownership TXT and records that point somewhere that is neither us nor Cloudflare too.
  - The organisation and staff get an email when the grace starts, when it ends early (recovered) and when it runs
    out. Two new templates: `domain_dns_grace` and `domain_dns_grace_staff`.
  - The tab shows "DNS failing (kept online)" with the cut-off time.
  - `domains:check-dns` re-checks a domain in grace every run.
  - `DOMAIN_DNS_GRACE_HOURS=0` restores the old behaviour.

### Fixed
- **Enterprise "Make primary" now moves every app's `APP_URL`, not only the web app's.** The queue worker, and any
  other app of the deployment that carries `APP_URL`, is updated and redeployed too, so queued emails and
  notifications link to the new primary host.
  - Deployments switched before this fix can be listed with `php artisan enterprise:app-url-drift`.
    `--fix` aligns each worker with the web app and redeploys it.

## [1.55.0] — 2026-12-01

### Changed
- **Sign-in pages on the unified WorkSuite auth kit** (F3 in worksuite-cloud `docs/UNIFIED-AUTH-AUDIT.md`; owner,
  2026-11-30: "the login follow-ups"). Login, register, forgot, reset, invite, verify-email and the SSO callback now
  look like the WorkSuite ID pages:
  - the navy brand panel from `lg` up, carrying each page's own copy;
  - the kit's card, fields, Show/Hide password, strength meter on new passwords, alerts and buttons;
  - the Privacy · Terms · Security · Help footer;
  - dark mode from the panel's own theme (`dmp.theme`, with a toggle in the header).

  The kit is copied into `web/src/auth-kit`, not `src/vendor`, because the root `.gitignore` drops every `vendor/`.
  Its `tokens.css` is scoped to `.ws-auth`, so nothing outside these pages changes.
- **One wording.** The WorkSuite Cloud button is now **"Continue with WorkSuite ID"**, with the WorkSuite mark. When
  the page leads with it (`oneauth_preferred` / `oneauth_required`), it is the primary button. Google, GitHub,
  Microsoft and OIDC buttons are unchanged, one per row.
- **`WSC_SSO_POLICY=oneauth_required`.** The sign-in page no longer offers "Create an account" or "Forgot password?".
  The password form for the `WSC_SSO_BREAKGLASS` account stays, behind **"Administrator sign-in"**. Under `preferred`
  it stays behind "Use a password instead", and `?local=1` still opens it straight away. This is a UI change only:
  the routes, the API and the server-side policy are unchanged.
- **Unchanged:** endpoints, payloads, autocomplete tokens, CAPTCHA, rate limits, local 2FA (code, recovery code or
  passkey), the silent WorkSuite ID attempt, and the passkey sign-in.

## [1.54.0] — 2026-11-30

### Changed
- The admin (/admin) is on the shared WorkSuite admin layout, the one every WorkSuite admin uses
  (`@worksuite/admin-shell` v0.1.5, the Cloud Admin's frame). Same pages, routes and links.
  - Top bar: WorkSuite logo, **Admin** and sky **PANEL** badges, the search (⌘K palette with servers,
    containers and apps, unchanged), agent status light, organisation link (very wide screens),
    install-an-application, the 9-dot launcher (staff only, same feed), the alerts bell, light/dark,
    and the account menu (Account, Settings, Sign out).
  - The nine areas are the rail; the area's pages are the section menu, which can be hidden ("Hide menu",
    remembered in this browser). Phones get one drawer with every area and page.
  - The section descriptions and the static "Control plane: All systems operational" card are gone (the
    status light in the bar is the real one).
  - The customer portal (/app) keeps its own frame for now.

## [1.53.0] — 2026-11-29

### Added
- Enterprise Security tab → Blocked IPs, for Cloud Admin (`docs/ENTERPRISE_API.md` "Blocked IPs"):
  - `POST security/blocked/unblock` lifts one or many blocks (up to 100). A CrowdSec ban is deleted on every ingress through the agent's `crowdsec.decisions` command; a manual block is removed from the deployment's block list. Every key is checked before anything changes.
  - `POST security/blocked/allow` unblocks an address and puts it on the deployment's allow list, with an optional note and expiry. CrowdSec's allow-list parser covers the deployment's hosts, so it is not banned there again.
  - `POST security/blocked` blocks an address or range on the deployment for 1 h, 24 h, 7 d, 30 d or permanently. The panel, enrolled servers and private ranges are always refused. An allow-listed address, or one that covers the admin's own address, needs `override`.
  - `GET security/allowlist` and `DELETE security/allowlist/{id}`.
  - Each action writes an audit entry on the deployment with the Cloud Admin person, the address and the note.
- `GET security` now returns the deployment's allow list, `can_manage`, each TLS domain's id and certificate expiry, and only active manual blocks, keyed `manual:<id>`.

## [1.52.0] — 2026-11-29

### Added
- Launcher sign-in: a WorkSuite launcher tile lands in CloudPanel already signed in (OIDC third-party-initiated login; worksuite-cloud `docs/sso-launcher-login.md`). Nothing changes until OneAuth's `LAUNCHER_LOGIN_INITIATION` switch is on; no panel setting. See `docs/sso-phase-b.md`. (#257)
  - New browser route `GET /api/v1/auth/wsc/start`, `staff-panel`'s `initiate_login_uri`. It 302s into the same WorkSuite Cloud sign-in as the "Sign in with WorkSuite Cloud" button, with the same server-side state, and comes back to `/auth/wsc/callback`.
  - With `iss` (the launcher's link) the sign-in is never silent, so an admin with a WorkSuite ID session goes straight through and one without signs in once on WorkSuite ID.
  - `iss` must be the configured issuer or an accepted one. Otherwise the sign-in page says "That sign-in link is not for CloudPanel" and nothing starts.
  - `target_link_uri` is followed only on the panel's own origin (the redirect URI's). Other hosts, ports or schemes, `//host`, backslashes and `javascript:` are dropped, and the sign-in lands on the usual home page. `login_hint` is passed on.
  - No CloudPanel role in Cloud Admin still shows "You don't have access to CloudPanel". The sign-in page does not retry silently while it shows any WorkSuite Cloud notice.

## [1.51.0] — 2026-11-28

### Added
- API Management STEP 2: the panel can trust calls that come through the WorkSuite API gateway (`api.worksuitecloud.com`, api_maanger `docs/WIRING.md` §1). The gateway replaces the caller's key or token with its own signed `Authorization: WS-API-Gateway <jwt>` (ES256, 30 s, bound to the method and path). This is **off by default** (`APIM_GATEWAY_ENABLED=false`): while it is off, a request with that scheme gets `401 GATEWAY_DISABLED` and nothing else changes. When it is on:
  - The assertion is checked against the gateway's published keys (`APIM_GATEWAY_JWKS_URL`, cached 5 minutes), issuer, audience `cloudpanel`, a 60 s lifetime with 30 s clock skew, method and path, a one-time request id (shared cache, 2 minutes) and the gateway's own addresses (`APIM_GATEWAY_TRUSTED_CIDRS`; empty trusts nothing). A refused call gets 401 with the reason code and `WWW-Authenticate: WS-API-Gateway`.
  - A OneAuth user acts as the panel user linked to that WorkSuite Cloud account, never a new one; a key or service account acts as the service user that `php artisan apim:gateway-link` names for its API console organisation.
  - The gateway scopes (`panel.apps.read|write`, `panel.backups.write`, `panel.domains.write`, `panel.vps.write`, `panel.enterprise.read|deploy`) grant at most their panel abilities, and a user still needs the role permission. Only the customer panel, your account, jobs and the enterprise API accept it; the admin API refuses it.
  - The partner API (`/partner/v1`) accepts the gateway in place of the `X-Livezen-*` signature for a partner client bound with `php artisan apim:gateway-partner`, with `panel.partner.*` scopes; the Idempotency-Key rule stays.
  - Every audited action through the gateway records the gateway request id, caller, credential, client, project, environment and node.
  Direct sign-in and API tokens work exactly as before, flag on or off. Numbered 1.51.0 because open PR #255 takes 1.50.0.

## [1.50.0] — 2026-11-28

### Added
- SSO Phase B (staff sign-in with WorkSuite Cloud), off until an env line changes. Deploying it changes nothing. See `docs/sso-phase-b.md`. (#255)
  - `WSC_OIDC_ISSUER` is the move switch: every endpoint comes from that issuer's discovery document, a sign-in remembers the issuer it started under, and its id_token must carry that issuer. Discovery and keys are cached per issuer.
  - Provisioning events and logout tokens are accepted under both WorkSuite issuers (`WSC_OIDC_ACCEPTED_ISSUERS`), so provisioning keeps working after the move.
  - Back-channel logout at `POST /api/v1/auth/wsc/backchannel-logout`: signing out of Cloud Admin ends the panel sessions made by that WorkSuite Cloud sign-in. Sessions made with a password are never touched. Sessions now record the sign-in's `sid`.
  - `WSC_SSO_POLICY` (`local`, `oneauth_optional` default, `oneauth_preferred`, `oneauth_required`) with `WSC_SSO_BREAKGLASS`. Under `oneauth_required` the API refuses password, passkey and other sign-in apps, and password reset, for staff linked to WorkSuite Cloud.
  - `APP_LOCAL_2FA` (`always` default, `when_idp_lacks_mfa`): skip the panel's own two-factor code after a WorkSuite Cloud sign-in that already used MFA. The audit log records which happened.

## [1.49.1] — 2026-11-27

### Fixed
- VPN gateways: the agent brings a VPN interface up with `ip` and `wg` directly instead of `wg-quick`. On Ubuntu 26.04 (frontdoor-01) the `wg-quick` AppArmor profile cannot run `ip` or `wg` under the agent's NoNewPrivileges — verified on the host — and `wg-quick` still exits 0, so 1.48.0 would have reported a VPN as up when it was not. The agent now also checks the interface really exists before reporting success, and a failed change restores the previous peers with `wg setconf`.

## [1.49.0] — 2026-11-27

### Added
- The enterprise edges (frontdoor-01 and frontdoor-02) now answer scanner probes themselves with 403, so the requests never reach the app node. Bots probing for `/.env`, `/.git/…`, `/.DS_Store`, `wp-login.php`, `xmlrpc.php`, phpMyAdmin and similar were costing the single-vCPU pmm node enough CPU that it intermittently answered 503 "service busy". Each enterprise domain gets a `-scanners` router at priority 990000 with a `PathRegexp` matcher and an `ipAllowList` that nobody passes. The patterns come from `platform.traefik.edge_blocked_paths` (Go regular expressions, matched case-insensitively), and `TRAEFIK_EDGE_BLOCK_SCANNERS=false` turns the block off. A pattern that would match anything under `/.well-known/` (ACME challenges, OIDC, security.txt and the like) or an ordinary app path is dropped when the config is rendered. panel-01 and the other non-edge ingress servers render exactly as before. (#254)
- `php artisan proxy:prune-certs [--dry-run] [--keep=10] [--domain=<name>]` deletes the superseded certificate rows the sync piled up. Only `replaced` and `expired` rows are candidates. Rows whose expiry falls within a day of each other count as one renewal, and the command keeps the first row seen for each renewal, for the newest `--keep` renewals. Active, issuing and failed rows are never touched, and running it again deletes nothing. (#254)

### Fixed
- A domain served by both edges no longer gets a new certificate row on every `proxy:sync-certs` (#254). Each edge holds its own Let's Encrypt certificate, and their expiries are seconds apart. The sync replaced the active row whenever the reporting edge's expiry differed, so pmm.worksuite.lk had about 460 rows, computerage.worksuite.lk about 890 and salonashi.worksuite.lk about 540. The active row now records what each ingress holds (new `certificates.observations` column: fingerprint, validity and when it was last seen) and the earliest expiry among them. A new row is written only when an ingress actually renews (a different certificate with a later expiry). Other changes:
  - Reports from an ingress that no longer routes the domain are ignored. panel-01 still holds old copies for domains that moved to the edges, such as admin.salonashi.com.
  - An ingress that has not been heard from for 72 hours stops counting (`TRAEFIK_CERT_OBSERVATION_STALE_HOURS`).
  - An `issuing` placeholder is cleared, and the domain returns to HTTPS active as soon as a matching certificate is seen.
  - An expired certificate is no longer written again on every sync.

## [1.48.0] — 2026-11-27

### Added
- VPN phase 2 — deploying a VPN network to its gateway. Agent: new `vpn.apply` and `vpn.status` commands. Each network gets its own WireGuard interface (`wsv` + 12 characters of its id) and private key, made on the gateway and never sent anywhere; IP forwarding; and its own nftables table that denies VPN devices by default — they may reach the gateway only for DNS and ping, never each other, the server mesh and its container range (split tunnel), and in a full tunnel also the internet but no other private range; forwarded traffic is NATed to the gateway. Rules are checked with `nft --check` first, and a failure at any step restores the previous config and rules (or removes the interface on a first deploy). Panel: Deploy, Stop and Refresh status on each VPN network (`POST /vpn/networks/{id}/deploy|stop|status`), a confirmation that says what will change on the gateway, the status and agent error in the list, devices online from the last status, audit entries, and protocol/gateway/range/port locked while a network runs. OpenVPN networks cannot be deployed yet. Needs the 1.48.0 agent on the gateway.

## [1.47.0] — 2026-11-27

### Added
- VPN networks (VPN phase 1, see `docs/vpn/PLAN.md`): Private network now has Server mesh and VPN networks tabs. A Create VPN network wizard (network, gateway, addressing, review) saves a WireGuard or OpenVPN network with its gateway server, private range, port, transport, split or full tunnel and private DNS. The API (`GET/POST /vpn/networks`, `PATCH/DELETE /vpn/networks/{id}`, `GET /vpn/networks/suggest`) checks that ranges are private, start on their network address and overlap neither the mesh, the mesh container range, another VPN network nor a known Docker network, and that a gateway port is not taken or the mesh's. Changes are audited and scoped to the organisation. Networks are records only: nothing is installed on the gateway yet.

### Fixed
- Certificates for customer-owned domains on Enterprise deployments served by the two edges (for example `onesource.pmm.lk`) never issued. Each edge orders its own certificate, so HTTP-01 failed on both: Let's Encrypt validated on whichever edge DNS sent it to, and that edge did not hold the token (403 unauthorized). These domains now use DNS-01 through CNAME delegation. The customer adds `_acme-challenge.<name> CNAME <label>.acme.worksuite.lk`, where the label is derived from the domain id. Both edges' `le-dns-cloudflare` resolver follows the CNAME and writes the TXT in worksuite.lk with the token they already hold. The delegation CNAME appears in the domain's DNS records in place of the `_acme-challenge` TXT, and the `_livezen-verify` ownership TXT stays. A domain without a certificate waits for the CNAME before it verifies. A missing CNAME never takes a domain with a live certificate offline. DNS validation has a new "Certificate delegation (CNAME)" check that says exactly what to add or change. The zone and label come from `ACME_DELEGATION_ZONE` (default `ENTERPRISE_DOMAIN`, worksuite.lk) and `ACME_DELEGATION_SUBDOMAIN` (default `acme`), and the zone must be a DNS zone the panel manages. Non-enterprise domains and panel-01's ingress are unchanged.

### Added
- Every DNS list shows every record the customer has to create, including the `_acme-challenge` delegation CNAME, with its type, name, value, purpose (routing, ownership, www or certificate) and the status the last DNS check found (verified, missing or not checked). This covers the project's Connected domains (each domain's records under its row), DNS records, DNS validation and the domain API (`records[].purpose` and `records[].status`). Cloud Admin's Enterprise deployment `domains[].records` now carries `purpose` and `status` too.
- `php artisan domains:acme-delegate [--dry-run]` moves Enterprise custom domains on the edges that are still on HTTP-01 and have never had a certificate to delegated DNS-01. It prints the CNAME each one needs. It is idempotent and never touches a domain with an active certificate.

## [1.46.1] — 2026-11-27

### Fixed
- Volumes & Storage showed no project or application for any volume on a real fleet: the agent reports how many containers use a volume, not which, so no mount records exist. Owner, project and applications are now inferred from Docker's naming when no record links them — `db-<name>-data` is that database's volume and `<stack>_<name>` belongs to the containers of that Compose stack on the same server. On panel-01 this names 38 of 155 volumes; anonymous hash volumes stay blank.

## [1.46.0] — 2026-11-27

### Added
- Databases: a four-step New database wizard (engine, settings, placement, review) on the shared wizard frame. Engines as cards with version quick picks, a checked name, environment, memory limit and project, server cards with Database servers first, the server's real networks with `internal` preselected, and pre-flight checks before creating.
- Databases: table, list and grid views (the shared DataTable) with search, filters (Failed, Never backed up), export, and per-database actions: Back up now, Restore from backup, Copy credentials reference, Copy host name, Delete (typed confirmation; production still needs an approval).
- Networks: the same Owner, Project and Application columns (an environment network's project and the apps in that environment), a `project_id` filter, and 200 rows instead of 100.
- Volumes & Storage: Owner, Project and Application columns. The API now returns `owner_name`, `project_name` and `applications` (the apps whose containers mount the volume) and filters by `project_id`.

### Fixed
- New database sent `postgresql`, which the API rejects (`postgres`), so PostgreSQL could not be created from the panel.
- A database on a server without an `internal` network failed at creation ("network internal not found"); the wizard now shows the server's networks and stops when there is none.
- Volumes & Storage listed only the first 100 volumes; it now loads 200.

## [1.45.0] — 2026-11-27

### Added
- Servers: a category for each server — Servers, DNS, Hosting, Database, Backup, Storage or Cache (default Hosting). It is set in Add server and the server's Settings, shows as a tag on the card and in the overview, filters the list (`GET /servers?category=`), and "Group by → Category" splits the Servers page into those sections in that order.

### Fixed
- `web/package.json` now carries the version again: 1.44.0 raised `VERSION` by hand and left it at 1.43.0.

## [1.44.0] — 2026-11-27

### Added
- Logs & Terminal: Project, Application and Container selects. The project narrows on the server (`GET /containers?project_id=`, matching a container's own project or its app's), the application narrows within it ("No application" finds databases, Redis and workers), and both tabs share the picker. Container rows now carry `project_id` and `project_name`.

### Fixed
- The container picker loaded only the first 100 containers, so on a larger fleet some never appeared; it now asks for 200 and a project narrows further.

## [1.43.0] — 2026-11-25

### Added
- Firewall: rate-limit exemptions. A new IP list, "Never rate-limited", for admin offices, MCP servers and other machine clients, edited on the Firewall screen beside the allow and block lists; the always-allowed admin ranges (FIREWALL_ALWAYS_ALLOW) are exempt automatically. "Paths never rate-limited" (default `/mcp`) does the same for paths on every domain. Exempt traffic gets its own Traefik router above the domain's routers and path rules with every middleware except the rate limits, so IP blocks, application locks, allow-list mode, CrowdSec and the WAF still apply. Behind a CDN (forwarded depth above 0) only paths can be exempted, because Traefik cannot see the visitor's address there.

## [1.42.0] — 2026-11-24

### Fixed
- **The Updates tab did not show a newly loaded worksuite-server image.** Versions were read only from the nodes
  tagged `enterprise` (livezen-panel-01), while the deployments run on the node they were placed on (livezen-node-05,
  where the images are `docker load`ed). The list now also takes every node an enterprise deployment of the
  organisation runs on, the deployment's own node first. A deployment's available versions carry `on_node`: a tag
  seen only on another node is still listed, with "Not on <node> yet", but is never `latest` or an auto-update
  target, and updating to it is refused with the node named instead of the old "not loaded on the enterprise nodes".
  (#243)
- **Why one deployment showed no updates while another in the same organisation did.** `available()` only differs
  per deployment by the version it runs: a deployment placed on node-05 from a tag loaded there (and not on
  panel-01) runs a version at least as new as every tag panel-01 has, so nothing was "newer". It now sees node-05's
  tags.

### Added
- **New images show up by themselves.** `enterprise:images` (scheduler, every 2 minutes) asks each node an
  enterprise deployment runs on, and the enterprise nodes, for its images through the agent (the same host-mode
  `cron.exec` scan), so the cache is fresh before anyone opens the tab. Nodes not heard from for 10 minutes are
  skipped, and a scan still waiting for its agent is reused instead of queueing another.
- **Refresh on the Updates tab (API).** `POST enterprise/deployments/{ref}/updates/refresh` scans the deployment's
  node and the enterprise nodes now, waits up to 20 s (`ENTERPRISE_IMAGES_REFRESH_TIMEOUT`) for the agents and
  returns the tab state from the fresh lists, with what each node answered (`refresh.nodes[].state`
  scanned / failed / timeout). Updating to a tag not yet seen on the deployment's node scans that node first
  (up to 10 s) when it was not scanned in the last 30 s.

## [1.41.1] — 2026-11-23

### Fixed
- **Enterprise run summary e-mails linked to a 404.** The "Open the deployment" link was built by plain substitution
  into `ENTERPRISE_ADMIN_URL`, and the documented form `…/admin/enterprise/deployments/{external_id}` is a path Cloud
  Admin (a static export) does not have: its detail is `…/deployments/?id=<uid>`. `link()` now turns a path-form
  setting into the `?id=` form (keeping any query), URL-encodes the substituted values, ignores a setting that is not
  an http(s) address, and falls back to the panel project when the placeholder has no value (no `external_id`) or
  the setting is empty. Old links in mail already sent are forwarded by Cloud Admin 0.23.1's 404 page.
- **Secrets in the summary.** Step details, failures, the reason and the run log now go through the provisioning
  redactor (`EnterpriseProvisioningService::redact`: database / Redis passwords, secret env values,
  `password=` / `token:` / `api_key=` style pairs) before they are put in the e-mail.

### Changed
- **The summary e-mail reads first time.** Subjects say what happened: `✓ computerage.worksuite.lk updated to
  3.1.0-4558`, `✗ … update to 3.1.0-4558 failed — nothing changed` (the pre-update backup failed), `✗ … failed —
  rolled back to 3.0.9-4410, data restored`, `✓ … is ready for the setup wizard`, `✓ … restarted`, `✗ … backup
  failed`. The host is the eyebrow, the heading is the outcome, and the summary sentence says what state the server
  is in now ("still runs 3.0.9-4410", "is back on … and its data was restored").
- **Failures first, as boxes, with the fix.** Each failure is a red box (title, error, "How to fix") above
  everything else, in the HTML and in the plain-text part; the preview line is the first failure.
- **The steps are a real table** (step, a coloured result pill, detail; backup jobs indented under their set)
  instead of space-padded text in a dark code block that wrapped badly on phones. Inline styles only, no external
  CSS; dark mode through the existing layout's classes (plus `[data-ogsc]` for Outlook.com). The run log keeps the
  code block, labelled UTC and cut to its last 40 lines so the newest lines survive.
- **Times in the recipient's timezone.** Started / finished use `users.timezone` when it is set, with UTC beside it
  (`22 Nov 2026, 23:50:33 Asia/Colombo (18:20 UTC)`); otherwise, and for staff copies, UTC labelled as before.
- Run names no longer repeat the host ("Provisioning on x" rather than "Provisioning of x on x").
- Layout: `EmailTemplateService::render()` accepts two structured blocks, `_alerts` and `_steps` (never admin copy,
  escaped by the layout); the two templates declare `blocks` and gain the variables `outcome`, `headline`,
  `first_failure` and `log`. Template count and keys are unchanged (38). Admin overrides of these two templates made
  before this release still render; reset them to get the new copy.

### Tests
- `EnterpriseRunSummaryTest`: the four summaries (provisioned, update succeeded, pre-update backup failed with
  "restic is not installed", rolled back with data restored) render with the subjects above, failures before the
  table in both parts, a plain-text part without markup, UTC / local times; the link uses `?id=` with the live
  setting, path-form settings are rewritten, values are encoded, and the default never yields a path-form
  `deployments/<uuid>`; no secret from a backup error reaches the e-mail. `RUN_MAIL_RENDER_DIR=<dir>` writes the
  rendered HTML/text for review.

## [1.41.0] — 2026-11-22

### Added
- **Enterprise: installs set up outside the wizard are adopted.** A deployment in `awaiting_setup` is now part of
  `enterprise:sync` and gets the same `enterprise:status --json` probe active ones get (every
  `status_every_minutes`). When the app answers `bootstrapped: true` — e.g. an existing WorkSuite install migrated in,
  as salonashi.worksuite.lk was, where the wizard never ran — the deployment is moved to `active` the way finishing
  the wizard does: `setup` and `live` steps succeeded, `activated_at` set, the `deployment.status` webhook to Cloud,
  and an `enterprise.deployment.adopted` audit entry. `bootstrapped: false` (a fresh install mid-wizard) changes
  nothing. Before this the main session had to mark such a deployment active by hand.
- The deployment view carries `bootstrapped` (true / false / null from the last `app_status`).

### Changed
- **licence-activate / licence-refresh accept `awaiting_setup` once bootstrapped.** They used to refuse anything but
  active/configuring ("a licence can be activated once it is active"). Now awaiting_setup is allowed when the app's
  last `enterprise:status` says bootstrapped; otherwise the 409 says whether the app reported `bootstrapped=false` or
  has not reported yet. Provisioning, failed, stopped and the rest are still refused.
- A status probe can now sit in the agent queue while a deployment awaits set-up; a test that took the first
  `cron.exec` as the bootstrap now picks it by command.

## [1.40.0] — 2026-11-22

### Added
- Enterprise server packages from Cloud Admin. `POST /enterprise/deployments` and `POST deployments/{ref}/resize` (and the Scale up tab's `POST deployments/{ref}/scale`)
  accept `package` {code, label, app_cpus, app_ram_mb, worker_cpus, worker_ram_mb, db_ram_mb, redis_ram_mb,
  fpm_max_children, disk_gb} in place of a `size` key. The limits are stored on the deployment (`size = package`,
  `limits.package = code`), placement and resize check the node's free CPU/RAM exactly as for sizes, and disk can
  only grow. Bounds live in `enterprise.package_limits`; `GET /enterprise/options` reports `packages: true` and them.
  The `small` / `medium` / `large` keys keep working for existing deployments and older Cloud versions. As with any
  resize, MariaDB / Redis memory is set at creation only.

## [1.39.0] — 2026-11-22

### Changed
- Enterprise deployments send ONE email per run, after the whole run, instead of one per container and
  backup job. The per-item "<app> vN is live", "Deployment of <app> failed", "Backup of <target> failed"
  and staff "new application deployed" emails are no longer sent for the containers, databases and
  backup jobs of an Enterprise deployment; normal projects are unchanged.
  A summary ("Enterprise run succeeded" / "Enterprise run failed" templates) goes out when provisioning
  ends (ready for setup, active, or failed), when an update run ends (succeeded, rolled back incl. the
  data restore, failed), when a manual redeploy / restart / start / stop finishes, and when a backup set
  of the deployment finishes (manual always, scheduled only on failure). It names the hostname, the run,
  who triggered it and why, from→to version, start/end/duration, the result, the pre-update backup and
  recovery point, and a table of every step, container and backup job with its error; failures come
  first with their fix hint (e.g. "restic is not installed" → install restic on the node).
  Recipients are the members who got the per-item emails; opting out of the summary, or of every
  email it replaces, stops it. Each run is emailed once (`enterprise_run_reports.run_key`).
  `ENTERPRISE_ADMIN_URL` (with `{id}`/`{external_id}`) sets the deployment link; otherwise it points
  at the deployment's project in the panel.

## [1.38.2] — 2026-11-22

### Fixed
- Container rows keep their id when Docker recreates a container. The agent inventory matched rows by
  docker_id only, so a container recreated under the same name (a hand migration, `docker rm` + run)
  got a new row and the old one was deleted, leaving `databases.container_id` pointing at nothing.
  Inventory now reuses the same-named row on the same server when its old docker_id is no longer reported.
- A database with a missing or stale `container_id` finds its container by name (`db-<slug>`) on its own
  server and repairs the link. Enterprise deployments no longer show the database/redis as `absent`, and
  logs, retry, migration and the project dashboard use the same lookup. A same-named container on another
  server is never picked.

## [1.38.1] — 2026-11-22

### Fixed
- Edge backend TLS (XNODE-3b): a second `edge.tls` sync for the same certificate failed with
  "node-<serial>.key already exists", because the create-only key write was sent on every sync.
  The key now goes out once per serial: `edge_tls_certs.key_delivered_serial` records the serial
  the node confirmed, later syncs skip the key, and a renewed certificate sends its new key once.
  Rows already confirmed (`live_ports` set) are backfilled as delivered, so the next sync works.

## [1.38.0] — 2026-11-22

### Added
- **Verified HTTPS on the edge → app-node hop** (XNODE-3b, behind `EDGE_BACKEND_TLS`, default off). The panel keeps an internal CA (P-256, 10 years; private keys stored with the `encrypted` cast in the new `edge_tls_certs` table) and issues each app node a server certificate (SAN `DNS:<server id>.edge.internal` + `IP:<public ip>`, `EDGE_BACKEND_TLS_CERT_DAYS` 365, reissued on IP change and by the daily `edge:tls-renew` at `EDGE_BACKEND_TLS_RENEW_DAYS` 30 left). Each app node hosting edge-routed apps runs one `ws-edge-tls` terminator (Caddy `EDGE_BACKEND_TLS_IMAGE` caddy:2.8.4-alpine, `--watch`, on `proxy`, files in the `ws-edge-tls` volume via fs.write + explicit fs.chmod) that publishes one TLS host port per app (`source.edge_tls_port`, `EDGE_BACKEND_TLS_PORT_BASE` 41000 + span 10000), filtered by `edge.ports` to the same edge IPs, and proxies to `app-<name>:<port>`. Edges route to `https://<node ip>:<tls port>` through a per-node `serversTransport` with `serverName` and the CA inline in `rootCAs` (no insecureSkipVerify); health check unchanged. An edge switches an app to https only after the agent confirmed the terminator (`live_ports`); until then it keeps the plain port while the app's container still publishes it, so switching a running app is zero-downtime. With the flag on, deploys no longer publish the plain host port. `edge:tls-sync [--force]` pushes the terminators by hand. No agent change (any agent with `edge.ports`, i.e. 1.37.0+). With the flag off nothing renders or is sent differently.

### Changed
- `EDGE_BACKEND_TLS=true` no longer makes edge-routed apps unroutable; it enables XNODE-3b (an app with neither a confirmed terminator nor a published plain port is reported as "waiting for ws-edge-tls").

## [1.37.0] — 2026-11-22

### Changed
- **Ingress → app node routing over public IPs, no WireGuard** (XNODE-3, owner decision 2026-11-22; replaces XNODE-1's mesh path). An app homed on a non-ingress node (while a dedicated ingress or enterprise edge exists) now publishes its container port on the host at a fixed port (`source.edge_port`, `EDGE_BACKEND_PORT_BASE` 51000 + crc32(app id) mod `EDGE_BACKEND_PORT_SPAN` 10000, next free one on a clash, kept across deploys; such apps always deploy in place since two containers cannot share it), and the ingress/edge Traefik routes the domain to `http://<node public ip>:<port>` with a backend health check (`EDGE_BACKEND_HEALTH_PATH` default `/`, `_INTERVAL` 10s, `_TIMEOUT` 3s). A remote node with no public IP: routers dropped and the reason recorded, as before. Apps no longer get `mesh_network` turned on automatically, and enterprise placement refuses a remote node without a public IP instead of one off the mesh. MeshService itself is unchanged.
- **Hop security: plain HTTP behind a source-IP filter, first step.** The node's agent filters each such port to the IPs of the ingress servers that serve the app (edges for enterprise apps, the other ingress servers otherwise) with the new agent command `edge.ports` (agent 1.37.0+): its own nftables table `dockermgr_edge` at prerouting -150, ahead of Docker's DNAT, which UFW and DOCKER-USER cannot do for published ports. Sent before `container.create` on every deploy and after every proxy push when the rules change; reloaded by the agent at start (reboot). HTTPS on the hop (panel CA + per-app cert) is TODO (XNODE-3b): `EDGE_BACKEND_TLS=true` makes these apps unroutable with a stated reason rather than silently sending plain HTTP.

### Added
- **Enterprise edge DNS watchdog** (XNODE-4, Cloudflare free plan, no Load Balancing). `edge:watchdog`, scheduled every minute, off by default (`EDGE_WATCHDOG_ENABLED=false`). Each run probes every enterprise edge: agent heartbeat AND an HTTPS request to the edge's IP with an enterprise hostname as SNI/Host (`EDGE_WATCHDOG_HOST`, default the first verified enterprise domain; `EDGE_WATCHDOG_PATH` `/`; `EDGE_WATCHDOG_TIMEOUT` 5 s; below `EDGE_WATCHDOG_MAX_OK_STATUS` 500 is up). After `EDGE_WATCHDOG_FAIL_AFTER` (2) consecutive failures the edge's A records are deleted from every enterprise domain's managed zone; after `EDGE_WATCHDOG_RESTORE_AFTER` (2) passes they are recreated. The last edge record of a domain is never removed; when every edge fails nothing changes and one alert is raised. Each change is audited (`edge.watchdog.removed` / `.restored`) and raises/resolves a critical alert through the notification channels. SCL-8 `edge:failover` leaves enterprise domains to the watchdog when it is on.
- Enterprise domains on the edges are published **proxied** (orange cloud) when the zone's provider supports it; their DNS check accepts an edge record in the managed zone instead of a public lookup (which returns Cloudflare's addresses, or misses an edge the watchdog took out). The panel has no separate enterprise meetings host, so nothing is DNS-only.

## [1.36.0] — 2026-11-22

### Added
- **Enterprise Updates: restore the pre-update data on an automatic rollback** (owner decision 2026-11-22). New setting `restore_data_on_rollback` (default on, in `update_settings`). When a run (manual, scheduled or auto) is unhealthy and has rolled back to the previous tag, it moves to a new active status `restoring_data` and restores its pre-update backup through the existing project restore (fresh safety backup of the current state first, then database + files), then finishes `rolled_back`. Runs carry `data_restore {state, backup_id, restore_job_ids, safety_backup_ids, error}` and `data_restored`, in `GET updates`, the run log, the `deployment.update` webhook and the audit (`enterprise.deployment.update.data_restore`). A failed or timed-out data restore (`ENTERPRISE_UPDATE_RESTORE_TIMEOUT`, 90 min) leaves the run `rolled_back` with `data_restore.state: failed`, an explicit error, and the safety backups kept. Migration `2026_11_29_090000_enterprise_update_data_restore` adds `enterprise_updates.data_restore`.

## [1.35.0] — 2026-11-22

### Added
- **Ingress routes apps on other nodes over the private network** (XNODE-1). The ingress server's Traefik now sends a domain whose app lives on another node to that app's fixed `dmp-mesh` address (`http://10.89.<n>.x:<port>`) over WireGuard, instead of a container name only its own Docker network can resolve. An app it cannot reach (its node, or the ingress, is not on the private network) is left out of the pushed config and logged, rather than published pointing nowhere; other sites are unaffected. Apps created on, or moved to, a non-ingress node while a dedicated ingress exists get `mesh_network` turned on before their first deploy; apps on the ingress host are unchanged. Remote scaling copies (`<app>-pool`) keep routing via `mesh_ip:hostPort` as before.

- **Enterprise edge ingress nodes** (XNODE-2). Ingress servers also tagged `enterprise-edge` (`TRAEFIK_EDGE_TAG`) serve only the Enterprise deployments' domains, and the other ingress servers keep every other domain; with no edge server nothing changes (panel-01's config is byte-identical). Enterprise domains then publish an A record for every edge (redundancy) instead of the app node's address, and the provisioned hostname takes its certificate by DNS-01 (`ENTERPRISE_EDGE_DNS_PROVIDER`, default `cloudflare`, with the managed zone's credentials), since HTTP-01 cannot work with two edges behind one name. A customer's own domain goes DNS-01 only when it sits in one of our managed zones; otherwise it stays HTTP-01, which can fail on whichever edge the CA reaches.

### Changed
- Enterprise placement skips (and an explicit `node_id` refuses) a non-ingress node that is not on the private network, with a clear reason.

## [1.34.0] — 2026-11-22

### Added
- **Enterprise Updates: customer notice before an automatic update** (owner decision 2026-11-22). New setting `notice_hours` (0/6/24/48/72, default 24) on `PUT deployments/{ref}/updates/settings`. In `auto` mode `enterprise:updates` sends a new `deployment.update_scheduled` webhook (`version`, `current_version`, `window_start`, `window_end`, `timezone`, `notice_hours`, `notify_at`) once per version and window, for the first window that can still be announced `notice_hours` ahead; Cloud emails the customer contacts from it. An auto run now only starts in a window that was announced in time, so a customer is never updated without notice; `notice_hours: 0` keeps the old behaviour. `GET updates` adds `next_notice {version, window_start, notify_at, announced}`. No migration (kept in `update_settings`).

### Added
- **Enterprise Updates** (`docs/ENTERPRISE_API.md` "Updates"): `GET/PUT deployments/{ref}/updates[/settings]`, `POST updates` (now or at a time), `POST updates/{id}/cancel`, `POST updates/{id}/restore {confirm, reason}`. Every run takes a project backup first (DB dump + data volumes), redeploys on the new tag, waits for the health gate and rolls back to the previous tag on failure; nothing changes when the backup fails. Per-deployment settings off / notify / auto, channel `latest` or a `major.minor` line, and a maintenance window (days, time, time zone, length). `enterprise:updates` runs every minute; auto updates are idempotent per deployment and version. `deployment.update` and `deployment.update_available` webhooks, audit entries for every action. New table `enterprise_updates`, column `enterprise_deployments.update_settings` (migration `2026_11_28_090000_enterprise_updates`).

### Fixed
- **Project backups of enterprise deployments held no data**: an application backup snapshotted `app-<name>-data`, but enterprise apps keep their data in the named volumes of `source.mounts` (`ent-<slug>-writable`, `-uploads`), and the project's MariaDB was never dumped. Application backups now take the app's named mounts, a project backup also dumps the project's SQL/document databases, and web + worker sharing the same volumes are backed up once. Restores use the same paths.
- Enterprise API `POST deployments/{ref}/licence-activate {key}`: activates a WorkSuite Server key (WS-XXXX ×5) in the web container as root via `license:refresh --key -` (key on stdin; never in the command line, the stored command or the audit log, only its last four). `licence-refresh` and `licence-activate` now keep the app's JSON answer (masked key, status, edition, expiry, users) on the `licence_refresh` step as `result`, for Cloud's Licence tab. The default `ENTERPRISE_LICENCE_REFRESH_COMMAND` (`spark license:refresh`) needs WorkSuite Core 1.47.0, which adds that command.

## [1.33.1] — 2026-11-21

### Fixed

- **Enterprise "Configure WorkSuite" failed with exit 2 and an empty error** (computerage.worksuite.lk). The
  bootstrap, status and licence-refresh execs ran as 33:33, but `worksuite-entrypoint` must start as root (it
  writes `.env` and chowns, then drops to www-data itself). `enterprise.exec_user` now defaults to `0:0`; since the
  agent's container mode refuses root, a root exec is dispatched in host mode as `docker exec -u 0:0 <web>`.
  Note: the prod hot fix `ENTERPRISE_EXEC_USER=0:0` on 1.33.0 is refused by the agent's container mode.

### Added

- **Failure diagnostics on Enterprise deployments.** A failed step now keeps `code`, `hint` (fixing guide),
  `detail` (redacted 60-line output tail, base64 payload and credentials removed) and the bootstrap's `fields`;
  `errors[]` exposes them (docs/ENTERPRISE_API.md lists the codes). The step message is never empty.
- Retrying the `bootstrap` step returns 409 `bootstrap_needs_payload` with a hint to restart the setup wizard;
  `configure` stays accepted from a bootstrap-failed deployment.

## [1.33.0] — 2026-11-21

### Added

- **Scheduled maintenance windows.** `applications.maintenance_scheduled_start`, `maintenance_scheduled_end` and
  `maintenance_notice`, set with `maintenance_schedule {start, end, message}` (or `null` to clear) on the Enterprise
  settings PATCH, or `PUT`/`DELETE /api/v1/{app/apps|applications}/{id}/maintenance-schedule` next to lock/unlock.
  Returned as `maintenance.schedule` (Enterprise settings) and `maintenance_schedule` (lock state). The new
  `maintenance:apply-schedules` command (every minute) locks the app at `start` the same way the maintenance toggle
  does (reason = the notice, expected back = `end`) and, at `end`, unlocks it only if it locked it itself
  (`maintenance_auto_locked`); a lock made by hand is left alone. Idempotent; audited as `app.maintenance.schedule`,
  `.schedule.clear`, `.auto_lock`, `.auto_unlock`, `.schedule.expired`. A manual unlock during an open window ends
  the window, so it is not re-locked a minute later.
- `GET /api/v1/hooks/maintenance-notice/{app}` (public, cached 60 s): `{scheduled: {start, end, message} | null,
  active}` for the app's in-app notice. CORS only for the app's own verified domains over https.
- Enterprise web apps get `WS_MAINTENANCE_NOTICE_URL` (panel-managed, read-only) pointing at that endpoint; older
  deployments get it the first time a window is scheduled (it then needs a redeploy to reach the container).
- `MAINTENANCE_PAGE_SUPPORT_EMAIL` and `MAINTENANCE_PAGE_STATUS_URL` (both unset by default): optional "Contact
  support" button and "System status" link on the maintenance page.

### Changed

- **Maintenance page redesigned** to the WorkSuite Cloud canvas (C01 desktop / C03 mobile): dark by default with a
  light variant, the WorkSuite mark inline as SVG, a "Maintenance in progress" badge, a maintenance-window card with
  started / expected back shown in the visitor's own time zone, the team's note, and a "your work is safe" callout.
  Still one self-contained 503 response with no external requests (system font stack, no web fonts). The mockup's
  progress percentage, service-status table, update timeline, notify-me form, calendar link and incident number are
  not shown: the panel has no real data for them.

## [1.32.0] — 2026-11-20

### Added

- **Branded maintenance page for locked apps** (Enterprise maintenance mode uses it). The public now gets an HTTP 503
  with `Retry-After` and a self-contained WorkSuite page — "We're making improvements", the admin's reason
  (HTML-escaped), when it started, the expected end, a status line, auto-refresh every 60 s, light/dark — instead of
  Traefik's bare 403. Served by the panel at `GET /api/v1/hooks/maintenance/{app}` (cached 15 s). With clients
  connecting directly, a takeover router `dmp-<domain>-maintenance` (priority 99000: above the app's routers, below IP
  blocks and the public-pages takeovers) sends everyone outside the allow list and `FIREWALL_ALWAYS_ALLOW` to it, so
  staff on kept ranges still reach the app; behind a CDN (`TRAEFIK_FORWARDED_DEPTH` > 0) an errors middleware wraps the
  allow list and swaps its 403 body for the page. Only the `websecure` routers change, so ACME and backend health
  checks are untouched. Unlocking removes the routing.
- `applications.maintenance_until`: optional expected end, accepted as `until` on app/project lock and as
  `maintenance_until` on the Enterprise settings PATCH, returned as `maintenance.until`; drives `Retry-After`
  (else `MAINTENANCE_PAGE_RETRY_AFTER`, default 300 s). Cleared on unlock. Re-locking a locked app keeps its start time.
- `MAINTENANCE_PAGE_ADMIN_LINK` (default off): shows "Admin? Sign in to CloudPanel" linking to `APP_URL`.

## [1.31.0] — 2026-11-20

### Added

- **Enterprise part F**: the deployment page's CloudPanel tabs for Cloud Admin, under
  `/api/v1/enterprise/deployments/{ref}/…` — `dns` (project DNS & Domains), `firewall` (+ ips, rate-limits, lock/unlock),
  `security` (TLS, access, CrowdSec/blocked IPs, firewall events, members, audit), `settings` (env with secrets masked
  and panel keys read-only, timezone, maintenance, redeploy), `backups` (+ run, schedule, details, restore, download),
  `monitor` (CPU/RAM/disk/network series, health, uptime, alerts), `resources` and `scale` (resize, web copies, quotas).
  Each delegates to the existing project controller for the deployment's project through a per-call
  `ProjectGrant`; what the panel cannot do answers 501 `PANEL_UNSUPPORTED`. See docs/ENTERPRISE_API.md.

## [1.30.0] — 2026-11-20

### Added

- **Enterprise part E** for Cloud Admin's deployment screens: `GET /enterprise/versions` (worksuite-server tags on the
  enterprise nodes, checked directly on the node when the inventory is stale), `GET /enterprise/nodes` (free CPU/RAM/disk),
  `resize` (preset or custom limits, FPM children follow), `metrics` (CPU/RAM series, disk), domains add / verify /
  primary / remove, `licence-refresh`, per-step `retry` and single-container restart. Deployments also report `limits`,
  `login`, `domains`, `health` and `urls.panel`/`urls.login`; DNS/TLS states read ok/pending/failed; not-founds carry
  `deployment_not_found` / `domain_not_found`.

### Changed

- Enterprise addresses default to `<slug>.worksuite.lk` (`ENTERPRISE_DOMAIN`). Slugs that already exist as records in that
  managed zone are refused, and the domain step shows the zone publish result (created / present / conflict).

### Fixed

- Enterprise web and worker containers start: they get back the capabilities (CHOWN, DAC_OVERRIDE, FOWNER, SETGID,
  SETUID) their entrypoint needs to prepare the writable volume under cap_drop ALL.
- Redeploying a failed enterprise deployment puts it back to provisioning instead of leaving it failed.
- Agent inventory on busy nodes: container stats are read one-shot (no second-sample wait in dockerd), the image,
  network and volume lists are taken first, stats stop when their time budget is spent, volume sizes are cached
  for 10 minutes, and a list Docker could not answer is sent as unknown instead of empty. Needs the agent rollout.
- The panel no longer empties a node's image list when a heartbeat reports no images while containers run,
  nor its networks on an empty network list (what older agents sent when the list call timed out).

## [1.29.0] — 2026-11-20

### Added

- **Enterprise provisioning API** for Cloud Admin (`/api/v1/enterprise`, token ability `enterprise.deploy`):
  create a dedicated WorkSuite Server deployment (project "Enterprise · <customer>" with managed MariaDB 10.11,
  Redis, the `web` and `cron` containers of the `worksuite-server:<version>` image on the least-loaded
  enterprise node, `<slug>.worksuitecloud.com` with automatic TLS), follow its steps, read redacted logs,
  run the setup wizard's `enterprise:bootstrap` inside the server (with an optional own domain),
  restart / stop / start / redeploy, delete (keeps data) and an explicit purge. Signed status webhooks
  (`X-Enterprise-Signature`, HMAC-SHA256, per-deployment secret) go to Cloud Admin on every status change.
  `php artisan enterprise:service-account` creates the service account and its token. (#222)
- Projects carry tags; enterprise deployments show an **Enterprise** badge in Projects.
- Apps can run a command other than the image default and share named volumes (used by the enterprise web and cron containers).

## [1.28.0] — 2026-11-20

### Added

- **Admin account sync with WorkSuite Cloud (staff SSO part 2).** Panel access for staff is now granted per app in
  Cloud Admin. Sign-in with WorkSuite Cloud requires the `wsc_app_role` claim (`super_admin`, `infra_admin` or
  `devops`), finds the user by `wsc_sub`, else links an existing user by email (case-insensitive), else creates
  one with no usable password, and sets their role in the staff organisation. A suspended membership still cannot
  sign in. Staff accounts are created in `WSC_STAFF_ORGANIZATION_ID` (default: the oldest super admin's organisation).
- **Provisioning endpoint** `POST /api/v1/auth/wsc/provision` for Cloud Admin's signed events (compact RS256 JWS,
  `application/jwt`): verified against the issuer's JWKS, `iss`, `aud` = `WSC_OIDC_CLIENT_ID`, `exp`, and a single-use
  `jti`. `upsert` links or creates the user and sets name and role (re-enabling only users WorkSuite Cloud
  disabled); `disable` suspends them in the staff organisation and ends their sessions, keeping their data.
  Users that are neither linked nor matched are never touched. Returns 204; 400/401/415 on bad input.
- **Auto sign-in.** With WorkSuite Cloud set up, the sign-in page tries the silent flow (`prompt=none`) on load,
  once per browser tab; never after an explicit sign-out (until the next sign-in) or with `?local=1`. The page
  the visitor was going to survives the round trip (same-origin paths only). `access_denied` returns to the
  sign-in page with a short message. Two-factor stays where it was.

### Changed

- Users & Teams shows a WorkSuite Cloud-managed member's role read-only ("Managed in WorkSuite Cloud"); the API
  refuses a local role change for them (409). A super admin can still suspend them locally.
- Migration `2026_11_23_090000_users_wsc_link` adds `users.wsc_sub` (unique), `managed_by_wsc` and `wsc_disabled_at`.

## [1.27.0] — 2026-11-20

### Added

- **Sign in with WorkSuite Cloud (staff SSO)** (#218). Platform staff (super admin, infra admin, DevOps) can sign in
  through OneAuth at account.worksuitecloud.com. The panel only matches an existing staff account by verified
  email (case-insensitive) and never creates one; anyone else sees "No CloudPanel admin account for <email>".
  State, nonce and PKCE are checked and the id_token is verified against the issuer's JWKS (signature, iss,
  aud, exp, nonce). Callback at `/auth/wsc/callback`. Configured with `WSC_OIDC_ISSUER`, `WSC_OIDC_CLIENT_ID`,
  `WSC_OIDC_CLIENT_SECRET` and `WSC_OIDC_REDIRECT_URI`; the button stays hidden until they are set. Password
  sign-in keeps working, and `/login?sso=1` tries a silent sign-in first.

### Changed

- **The 9-dot app launcher** (#218) now reads the shared WorkSuite Cloud app list (with a built-in fallback), highlights
  CloudPanel, opens apps in the same tab, returns focus on Esc, sits beside the user menu, and is shown to
  platform staff only.

## [1.26.0] — 2026-11-20

### Added

- **Customer team management.** Account → Team in the customer portal now lets an owner change a
  member's role (owner, developer, billing) and remove a member, through
  `PATCH /api/v1/app/account/team/{userId}` and `DELETE /api/v1/app/account/team/{userId}`
  (`app.team`). The organisation always keeps one active owner, owners cannot remove themselves,
  and removing someone also drops their project roles and API tokens in that organisation. Both
  actions are audited (`team.member_role_changed`, `team.member_removed`). Before, customers
  could only invite; changing or removing a member needed staff.

## [1.25.0] — 2026-11-19

### Added

- **Customer project workspace** (Project workspace slice H). The customer portal's project page
  (`/app/projects`) now uses the shared Tabs and the same workspace components as the admin side,
  against the `/app` endpoints: Deployments (progress, retry, rollback), Databases, Storage &
  volumes, Networks & ingress, Firewall & security and Limits & quotas, next to the existing
  Overview, Canvas, Apps, Environments, DNS & Domains and Backups.
- The page reads the caller's project role from the workspace endpoint: the role is shown, and
  Edit, Delete, Add/Remove app and every component's change controls follow its abilities. Without
  a project role (organisation members with no row) only the organisation-level views show. The
  server enforces all of it regardless (slices B–G).

## [1.24.0] — 2026-11-19

### Added

- **Deploy jobs in the project workspace** (Project workspace slice G). `GET projects/{id}/deploy-jobs`
  (admin and `/app`): the project's deployments with job progress, stages, the failed stage and
  its error, the log tail, and the releases available to roll back to.
  `POST .../deploy-jobs/{deployment}/retry` re-runs the newest failed deploy of an app (an older
  failure cannot be retried over newer work; a failed rollback retries the same release) and
  `POST .../deploy-jobs/rollback` deploys an earlier release, both through the existing
  `DeploymentService` pipeline. Developers may retry and roll back; viewers only watch. Audited.
- Catalogue installs opened from a project (`/admin/catalog?project=<id>`) go into that project:
  the wizard sends `project_id`, shows the project on the review step, and the template install
  accepts it (project role and quotas apply).
- Workspace Applications → Deployments uses the shared `ProjectDeployJobs` component.

## [1.23.0] — 2026-11-19

### Added

- **Project networks & ingress routing** (Project workspace slice F). `GET projects/{id}/networking`
  (admin and `/app`): the project's environment networks (the per-project Docker networks, with
  ingress attachment), each app's node and network with what is missing, and each domain's
  routing — through the central ingress (project DNS records, so moving an app between nodes
  needs no DNS change) or pinned to a node's IP (legacy A records). `POST .../networking/reconcile`
  (owner) runs the existing `networks:reconcile` logic for this project now (cross-organisation
  servers resolved unscoped), audited.
- Workspace Docker → Networks shows it (shared `ProjectNetworking` component).

### Decisions for the owner (not changed)

- Legacy domains still expect an A record at the **app's node IP** (`DomainService::ingressIp`).
  Switching them to the central ingress needs every customer's DNS changed and the ingress to
  route to other nodes, so it is reported, not changed.
- Containers are not taken off the shared `proxy` network (hand-written routers depend on it).

## [1.22.0] — 2026-11-19

### Added

- **Project firewall** (Project workspace slice E). `projects/{id}/firewall` (admin and `/app`):
  project allow/block lists (with expiry and a guard against blocking your own address), project
  rate limits (block / throttle / log), and lock/unlock of the project's apps. Stored as the
  existing project-scoped `firewall_ip_lists` / `firewall_rules` rows and rendered by the existing
  Traefik file-provider path, so they only add middlewares or `-blocked` / path routers to the
  panel's own `dmp-` routers for this project's domains. Hand-written routers and other tenants'
  routers are never touched (covered by a test). Every change is audited.
- Firewall scope now includes a domain's own `project_id` (project DNS domains), not only its app's.
- Workspace Firewall & security section (shared `ProjectFirewall` component).

### Not included (owner decision)

- CrowdSec "blocked IPs" (decisions) stay server-wide on the admin Firewall page: they are not
  attributable to one project, and showing them per project would expose other tenants' traffic.
- The block list renders only when `platform.traefik.forwarded_depth` is 0 (direct clients), as
  before; behind a CDN it is left to CrowdSec.

## [1.21.0] — 2026-11-19

### Added

- **Project quotas** (Project workspace slice D). `projects.quotas` (JSON; null = no limit, so
  existing projects are unchanged): project-wide `cpu`, `ram_mb`, `storage_gb`, `apps`,
  `containers`, `replicas`, and per-container `container_cpu`, `container_ram_mb`.
- `ProjectQuotaService` checks them when an app is created in or assigned to a project, on every
  deploy, on scale-up, and on project database / volume create; a refusal is `402 quota_exceeded`
  naming the limit, the requested value and the maximum. Only growth is refused, so lowering a
  quota below current usage never blocks a redeploy of what already runs.
- `GET/PUT projects/{id}/quotas` (admin and `/app`): usage vs limit for everyone with a project
  role; only platform administrators change limits (owners work within them); changes audited.
- Workspace dashboard and Settings show usage vs quota (shared `ProjectQuotas` component).

## [1.20.0] — 2026-11-19

### Added

- **Project databases and Storage & volumes** (Project workspace slice C). `databases.project_id`
  and `volumes.project_id`, backfilled where a link already exists (a database through its
  container's project or app; a volume when every container mounting it is in one project).
- `GET/POST projects/{id}/databases`, attach/detach, and `GET projects/{id}/databases/{db}/credentials`
  (owner only, audited as `project.database.credentials`); `GET/POST projects/{id}/volumes`,
  attach/detach. Same endpoints on admin and `/app`. Lists show connection details with the
  password masked; everything is looked up inside the project's own organisation.
- Provisioning is limited to nodes the project already runs on (staff may also use the
  organisation's servers); the database's container is tagged with the project.
- Workspace Databases and Storage & volumes sections use a shared `ProjectResources` component
  (the customer workspace reuses it).

### Note

- New databases still join the node's shared `internal` network; per-project networks are slice F.

## [1.19.0] — 2026-11-19

### Added

- **Project roles enforced on every existing endpoint** (Project workspace slice B). A new
  `project.role` middleware on the authenticated API group resolves the project behind any
  app, container, deployment, environment, project or backup route (admin and `/app`), and for
  creates the `project_id` / `application_id` in the body, then checks the caller's project role
  after the organisation RBAC: viewer is read only; developer may deploy, redeploy, restart,
  roll back, cancel, run container actions, read logs and change the permitted app settings
  (`health_path`, `auto_restart`, `restart`, non-secret env vars); owner may do everything inside
  the project. Deletes need `delete`, member/transfer/DNS-permission routes need `members`.
- A developer's env change can neither create a secret, change one's value, nor drop one (the env
  list is a full replace, so omitting a secret would delete it).
- Every refusal is audited as `project.access.denied` with the route, ability and role.
- New `settings` ability on owner, developer and platform admin.

### Decision recorded

- Organisation members **without** a `project_members` row keep the organisation RBAC they had
  before (nobody loses access on upgrade); an owner restricts someone by giving them a project role.
  The workspace page itself still requires a role, as in slice A. Changing that default is the owner's call.

## [1.18.0] — 2026-11-19

(Number may need renumbering: 1.17.0 is reserved for Project DNS slice 2.)

### Added

- **Projects list** (admin Deploy → Projects). One compact row per project on the shared
  DataTable (search, filters, sort, list/grid layouts, saved views): name, status
  (running/degraded/stopped with running/total), environments, apps, last deploy, owner, and row
  actions (Open, Show canvas, Settings, Hand over to customer). "New project" and the empty state kept.
- **Project workspace** at `/admin/projects/:id` (slice A). Breadcrumb Projects / name, health and
  role badges, Add application, Project settings, Show canvas and Hand over. Sections, each the
  existing capability scoped by project id: Dashboard (Applications / Containers / Active nodes /
  Domains tiles plus the existing project dashboard), Applications (Installed, Deployments,
  Catalog, GitHub integration), Environments (the old cards: Edit, Duplicate, Promote, Wake),
  Docker (Services & containers, Nodes & replicas, Networks), DNS & domains (domain list plus the
  existing ProjectDns UI, mounted unchanged), Backups & restore, Environment variables (keys only),
  Monitoring & logs (audit activity), Team & permissions, Canvas, Settings (webhook, PR previews,
  ownership, delete). Databases, Storage, Firewall and Quotas show "not yet available" states.
  Section and sub-page are in the URL (`?s=…&sub=…`); old `?tab=` links still resolve.
- **Project roles** (`project_members`): owner, developer, viewer, plus platform admin for
  super_admin / infra_admin / devops and owner for the owning organisation's owner. Enforced on the
  server for `GET projects/{id}/workspace` and `PUT|PATCH|DELETE projects/{id}/members/{user}`
  (admin and `/app` routes); member changes are audited.
- `organization` (id, name) on admin project responses.

### Changed

- Deleting a project is blocked while it has applications **or backups**, with the reason named;
  deletions are audited.
## [1.17.0] — 2026-11-19

### Added

- **Project DNS & Domains, slice 2 (PDNS-2).**
  - **Your own Cloudflare account** in the project's DNS provider page: a project owner, or a member
    granted the new *Connect a DNS provider* permission, pastes a Cloudflare API token. It is checked
    with Cloudflare's token-verify endpoint and the zone list before anything is stored, kept
    encrypted on the organisation's account (`dns_providers.source = customer`) and never returned.
    The customer picks the zone that holds the domain (only zones the token can see, and only one
    that contains the domain), sees the zone's records for that domain marked *Managed* or *Yours —
    kept*, and can disconnect: the panel forgets the token and its copy of the zones, and nothing is
    deleted at Cloudflare.
  - **Stricter "never overwrite"**: before writing, the zone is re-read from the provider, and a
    routing A/AAAA record is refused when the name already has an address record of its own (an
    existing website), alongside slice 1's CNAME and same-name refusals. MX, SPF, DKIM, DMARC and
    other records are only ever read.
  - **Apex vs subdomain from the Public Suffix List** (`jeremykendall/php-domain-parser`, ICANN
    section, list bundled in `api/resources/psl`, refreshed monthly by `dns:refresh-psl` into
    storage): `example.co.uk` is an apex (A/AAAA to the ingress addresses), `erp.example.co.uk` a
    subdomain (CNAME to the ingress host name). The API now says which (`subdomain`,
    `registrable_domain`); the SPA shows it and never guesses.
  - **State-change notifications**: `domains:check-dns` also re-checks live project domains every 30
    minutes, and e-mails (`domain_state_changed` template) the organisation owners and every member
    holding a DNS grant on the project when ownership is verified, DNS verifies or breaks again, or a
    certificate is issued or HTTPS breaks again. The last notified state is kept on the domain
    (`domains.notified_state`), so an unchanged state never notifies twice; each change is also in
    the project's change history.
  - **Staff view**: Hosting → *Project domains* lists every customer's project domains with
    customer, project, app, apex/subdomain, status, DNS, HTTPS and last check, filters, a link to the
    customer, and *Validate* (audited). New permission `project_domains.manage` (super admin, infra
    admin, DevOps, support); the migration re-runs the reference seeder so it takes effect.
  - **Revoke all** on the project's DNS permissions: one click, with confirmation, takes every DNS
    permission from a member (viewing stays) and writes `domain.permissions_revoked` to the audit log.

### Changed

- A project domain no longer sends the old *Domain connected* e-mail; the new notifications cover it.

## [1.16.0] — 2026-11-19

### Added

- **Project → DNS & Domains** (PDNS, first slice). A new project tab with sub-pages: Connected
  domains (counts, primary flag, verification and SSL status, Manage / Make primary / Remove),
  Add domain (wizard: own domain or Livezen Cloud subdomain, target app in the project, manual
  records or automatic through a connected DNS provider zone, then the exact records), DNS records,
  DNS validation, DNS provider, SSL certificates, Domain routing, Change history and Permissions.
- **Validate DNS** runs every check on the server, live, and reports each separately with expected
  and found values: ownership TXT, A/AAAA/CNAME resolution, resolved address vs the cluster ingress
  (and a clear message when it points at the node running the app), CNAME target, the ingress
  endpoint itself, propagation across Cloudflare, Google and Quad9 (DNS-over-HTTPS), certificate
  validity / names / expiry, HTTPS routing and the app's health. Each run is kept (`dns_checks.kind
  = validation`).
- **Ownership verification**: a custom domain added through a project carries a token proven by
  `_livezen-verify.<domain> TXT livezen-verify=<token>`; DNS is not verified and no certificate is
  issued until it is. The existing 2-minute `domains:check-dns` re-check detects when the customer
  has finished.
- **Ingress endpoint setting** `PLATFORM_INGRESS_HOSTNAME` / `PLATFORM_INGRESS_IPS` /
  `PLATFORM_INGRESS_IPV6`: project domains point at the cluster ingress (CNAME for subdomains,
  A/AAAA for apex), never the Docker node, so a Swarm move never changes customer DNS.
- **Per-project DNS permissions** the organisation owner grants: view, add + verify, update records,
  change primary, manage SSL, remove. Removing the active primary domain needs its name typed back.
  Every change is written to the audit log and shown in Change history.

### Changed

- Zone publishing (DNS-013) now also refuses a CNAME where any other record exists at that name,
  and any record beside an existing CNAME, so it can never replace a customer's website record.
  Project domains set to manual DNS are never written to a zone.
- Domains created before PDNS keep their records and behaviour unchanged.

## [1.15.0] — 2026-11-04

### Added

- **Partner provisioning API for WorkSuite Cloud** (`/partner/v1`,
  [docs/PARTNER_API.md](docs/PARTNER_API.md), #179) — worksuitecloud.com deploys
  WorkSuite Business and WorkSuite CMS here for its customers and manages them
  (start, stop, restart, redeploy, upgrade, backup, restore, resize, domains,
  logs, suspend, resume, terminate) without anybody signing in to the panel.
  - Scoped partner credentials (`php artisan partner:client`), HMAC-signed
    requests with timestamp and single-use nonce, mandatory `Idempotency-Key`
    on every POST, per-scope route checks, optional IP pinning.
  - Each partner customer gets its own organisation owned by a service user
    with the plain customer `owner` role — no panel login, no staff
    permissions. The hidden `partner` plan carries the limits; Cloud's
    subscription entitlements are the real ones.
  - `worksuite-business` and `worksuite-cms` app templates (partner only:
    hidden from the customer template picker and refused by `/app/apps`).
  - Signed status webhooks back to the partner from an outbox
    (`partner:sync`, `partner:webhooks`, both every minute), retried with
    backoff and parked after 12 attempts.
  - **Hosting → Partner provisioning** (`/admin/partners`, platform staff):
    deployments by state, the partner keys (enable/disable, webhook URL — never
    their secrets), recent and failed deployments, and webhook delivery
    failures. Backed by `GET /api/v1/partner-overview` and
    `PATCH /api/v1/partner-clients/{id}`.

### Fixed

- **A deployment on a shared-pool server in another organisation crashed at
  the health check.** `AgentCommand::server()` was tenant-scoped, so when the
  agent reported `container.create` for an app whose organisation does not own
  the server, the server resolved to null and dispatching
  `container.healthcheck` threw a TypeError (500 to the agent); the job stayed
  at "health check" forever. It is now unscoped like `Container::server()`.
  Any customer app placed on a shared-pool server was affected. (#179)
- **A customer projects test failed at random.** It checked that `8080` never
  appears in the canvas JSON, which a random UUID can contain; it now checks a
  marker that cannot occur in a UUID (#179).

## [1.14.0] — 2026-11-04

### Added

- `scripts/setup-relay.sh` sets up the terminal relay on the panel server in
  one command (`sudo scripts/setup-relay.sh`, plus `--ssh-port 2222` for SSH
  access). Running it again is safe: it keeps an existing secret and changes
  only what is missing. `--check` reports what is set up without changing
  anything. (#178)
  - It puts one shared `RELAY_SECRET` in the API's `.env` and in
    `/etc/dockermgr/relay.env` (mode 0600), and never shows it.
  - It builds and installs the `dockermgr-relay` binary (amd64 or arm64).
  - It installs and starts the systemd service.
  - It writes the nginx upstream and an include snippet for
    `/relay/terminal/`, then tells you the one `include` line to add to the
    panel's server block.
  - It rebuilds the API's config cache and checks that the relay answers.
- The agent build now also produces an arm64 relay binary. (#178)

### Changed

- The terminal's "relay not set up" and "relay not reachable" messages now
  point to `scripts/setup-relay.sh`. (#178)

## [1.13.2] — 2026-11-04

### Changed

- Containers list tidied up. (#177)
  - Names show their app, or their Compose stack and service, underneath.
  - Images given as a digest are shortened to `sha256:39d0d31dde66` or
    `repo@4c9b34c113e6`; the full image shows on hover.
  - State and health share one Status column: a "✓ healthy" mark, an
    unhealthy badge, and nothing when there is no health check. The separate
    Health column can still be turned on under Columns.
  - Ports show as one short tag, such as `18081→18081` or `local 8080→80`,
    with "+2" for more. IPv4/IPv6 duplicates are dropped and the full list
    shows on hover.
  - CPU and memory have small usage bars (memory against its limit when one
    is set). Stopped containers show "—" instead of "0% · 0 MB".

## [1.13.1] — 2026-11-04

### Changed

- Container side panel tidied up. (#176)
  - The actions fit on one row: Stop/Start, Restart, Pause and Terminal, with
    Duplicate and Remove under a "More" (⋯) menu.
  - The details show as a grid. Limits says "No limit" instead of
    "— vCPU · —", User says "Image default" when the image sets none, ports
    show as chips, and uptime appears next to the status.
- Live logs, in the container panel and everywhere else they appear: (#176)
  - Each line's timestamp is shown short and dimmed (the full time on hover),
    so messages get the width.
  - Long URLs wrap without splitting ordinary words.
  - Errors and warnings are highlighted.
  - The view stops following new lines while you scroll back to read, and
    "Jump to latest" brings it back.
  - The toolbar is compact: a Live/Paused indicator, a filter box, and pause
    and download icons.
  - In the container panel, the log fills the rest of the panel's height.

## [1.13.0] — 2026-11-04

### Added

- **SSH access with PuTTY or any SSH client.** Staff and customers can add or
  generate SSH keys under Account → SSH keys, then open a shell in their apps
  and containers. (#175)
  - Connect with `ssh -p 2222 <container-or-app>@<panel host>`. Use the user
    name `list` to see what you can open.
  - Each login is an ordinary terminal session: the same permissions and
    second-person approvals as the web terminal, a non-root user, the session
    time limit, an audit entry with the client's address, and a recording.
  - A generated key is downloaded once in OpenSSH format, and only the public
    half is kept. The card explains how to turn it into a PuTTY .ppk.
  - Only interactive shells are offered: no exec, scp, sftp or port
    forwarding.
- The terminal relay serves the SSH gateway when `RELAY_SSH_LISTEN` is set
  (for example `:2222`). Its host key is created on first start and kept in
  the state directory. Switch the feature on in the API with
  `SSH_GATEWAY_ENABLED=true`. `SSH_GATEWAY_HOST` and `SSH_GATEWAY_PORT` set
  what the panel shows. (#175)

### Changed

- Building the agent and relay now needs Go 1.26 or newer, because the SSH
  library (`golang.org/x/crypto` v0.58.0) requires it. That library version
  also has the fixes for all of its known SSH server vulnerabilities. (#175)

## [1.12.0] — 2026-11-04

### Added

- Applications → **Git & auto-deploy** tab: set an app up to deploy from Git
  on its own, in four steps. (#174)
  - Enter the repository and branch.
  - Generate a deploy key for the app, then copy the public key into the Git
    host. The tab says where, for GitHub, GitLab and Bitbucket.
  - Test the connection. It reads the branch with that key, as the build will.
  - Copy the webhook URL and secret into the repository. A new secret can be
    shown once.
  The tab lists recent webhook deliveries. A "Deploy on push" switch turns
  automatic deploys on or off. Saving a repository on an app that ran a fixed
  image makes it build from the repository.

### Changed

- Pushes still deploy staff apps by default, but the new "Deploy on push"
  switch can now turn that off per app. (#174)
- The repository check accepts `ssh://` addresses, and with a deploy key it
  reports when the repository refused the key. (#174)

## [1.11.2] — 2026-11-04

### Fixed

- Containers: search now also finds a container by its app, its Compose stack
  or service, its server, its container ID or a port. Before, it matched only
  the container's own name and image, so searching for an app or stack found
  nothing when Docker or Compose had named the container. (#173)
- Containers: the list loads up to 200 containers instead of 100, so search
  and filters see all of them on larger servers. (#173)
- Container terminal: opening one now first checks that the terminal relay
  is set up (`RELAY_SECRET`) and running (`RELAY_HEALTH_URL`, by default
  `http://127.0.0.1:8090/relay/healthz`). If not, it says which, and how to
  fix it. Before, the browser only reported that the connection failed.
  (#173)
- Container terminal: when the browser cannot open the connection, the
  message names the address it tried and explains that the web server must
  forward `/relay/` to the relay as a WebSocket. A connection that drops
  later points at the agent. (#173)
- Container terminal: images without the configured shell user (`app`), such
  as WordPress and most databases, now open a shell instead of failing. The
  agent tries the container's own non-root user, then `www-data`, `node` and
  `nobody`, and says which one it used. It never uses root. (#173)

## [1.11.1] — 2026-11-04

### Fixed

- Adding a passkey failed with "The given data was invalid" on panels
  served from their own domain. The server accepted passkeys only from the
  addresses in `WEBAUTHN_ORIGINS` or `CORS_ALLOWED_ORIGINS`, which default to
  the localhost development server. The panel's own address (`APP_URL`, or
  `PANEL_URL` when set) is now always allowed, for adding passkeys and for
  signing in with them. (#172)
- When a passkey is rejected, the message now says why instead of "The given
  data was invalid", and the reason is written to the log. (#172)

## [1.11.0] — 2026-11-04

### Added

- Admin → Projects: a Show canvas button on each project draws all of the
  project's apps, in every environment, with the connections found in their
  variables. There is an environment filter, and staff can drag apps to
  arrange them; the layout is saved. Open app goes to the admin app page.
  Connecting apps and redeploying stay on the customer's canvas. (#171)

### Changed

- The staff and customer canvases now share one way of finding connections
  and saving layouts. Connections are read with one query instead of one per
  app. (#171)

## [1.10.0] — 2026-11-04

### Added

- Kubernetes: a Pods button on each deployment lists its pods, with
  readiness, restarts, the waiting reason (such as CrashLoopBackOff) and the
  node. Logs opens the last 300 lines of a pod's container, including from
  before its last restart. (#170)
- Kubernetes: a domains (ingresses) section lists each host, the service it
  points to, its address and whether it has HTTPS. Staff can add or delete a
  domain for a service. (#170)
- Kubernetes: when cert-manager is installed, a domain can get an HTTPS
  certificate from one of the cluster's issuers (such as Let's Encrypt),
  which cert-manager then renews on its own. (#170)

### Changed

- Kubernetes: the cluster page still loads when the token is not allowed to
  read ingresses or cert-manager; those sections are then hidden. (#170)

## [1.9.0] — 2026-11-04

### Added

- Projects → Environments tab for customers. They can add Development, Staging
  or Production environments (up to 5 per project), either empty or as a copy
  of another one's apps and variables. Copies are not deployed until the
  customer deploys them. Each environment can follow a Git branch. (#169)
- Customers can promote one environment to another. This deploys the image
  running in the source to the matching apps in the target, which keep their
  own variables; nothing is rebuilt. (#169)
- Customers can delete an empty environment. A project always keeps at least
  one. (#169)

## [1.8.0] — 2026-11-04

### Added

- Project canvas: drag apps to arrange them; the layout is saved for the
  project, with a Reset layout button. (#168)
- Project canvas: connect two apps from the side panel. This gives the
  calling app a variable with the other app's private address (for example
  `API_URL=http://api:8080`). Connections can be removed, which deletes that
  variable. Redeploy the app to apply either change. (#168)
- Project canvas: filter by environment (Production, Staging, …) when a
  project has more than one. (#168)

## [1.7.1] — 2026-11-04

### Changed

- Website: the Changelog page now shows the real release notes from this
  changelog, and the made-up customer logos, stats, team and blog posts are
  gone (the Blog says posts are coming soon). Add real ones in
  `web/src/site/content.ts`. (#167)
- Website: Legal now has full draft texts for Privacy, Acceptable Use, Data
  Processing, SLA and Security, marked as drafts until a lawyer reviews them. (#167)

## [1.7.0] — 2026-11-04

### Added

- A public marketing website at the panel's address: Home, Pricing (monthly or
  yearly prices, usage rates, a bill estimate and FAQ), Templates (search and
  categories), Docs, Changelog, Blog, About, Contact sales and Legal, with a
  light and dark theme. Signed-in visitors see a Dashboard button. Some copy
  (customer logos, stats, team, blog and changelog samples) is placeholder
  text kept in `web/src/site/content.ts`. (#166)
- Contact sales form: messages are saved, staff get a "New sales lead" email,
  and staff can read and close them under Admin → Sales leads. The form is
  rate-limited and uses the captcha and a hidden spam trap. (#166)

### Changed

- Opening `/` now shows the website instead of jumping straight to sign in. (#166)

## [1.6.0] — 2026-11-04

### Added

- **Swarm secrets, volumes and deploying from an app** — on the Cluster page:
  - Create and remove Swarm secrets. The value goes into the cluster's own
    encrypted store, is wiped from the panel's command record once the agent
    has answered, and is never shown again. Attach secrets to a service; each
    is mounted read-only at `/run/secrets/<name>`.
  - Mount a named volume into a service (named volumes only, never a bind
    mount of the host).
  - "Deploy from an app": pick an app that builds from Git and pushes to a
    registry, and its latest built image is deployed as a Swarm service.

## [1.5.0] — 2026-11-04

### Added

- **Deploy apps to a Swarm cluster** — the Cluster page can deploy an image
  as a replicated service (replicas, environment, a published port, placement
  constraints, memory/CPU limits), roll a new image out, and remove a service.
  Updates replace one replica at a time, start the new one before stopping the
  old, and roll back automatically if it fails to come up. Services run with
  all capabilities dropped and no privilege escalation, like single containers.
  The page refreshes the cluster after each change.

## [1.4.0] — 2026-11-04

### Added

- **Kubernetes** — connect existing clusters under Servers → Kubernetes, by
  pasting a kubeconfig or an API address with a service-account token (and the
  cluster CA). The panel checks the connection, then shows nodes (ready, roles,
  capacity), namespaces and deployments (ready/desired replicas), and can
  scale, restart (the same pod-template annotation `kubectl rollout restart`
  uses) and delete a deployment, or deploy an image as a Deployment with an
  optional ClusterIP Service. Tokens are stored encrypted and never returned.
  API addresses must be https; private networks are allowed, loopback,
  link-local and metadata addresses are not. Client-certificate and exec-plugin
  kubeconfigs aren't supported yet.

### Changed

- `symfony/yaml` is now a direct API dependency (it parses kubeconfigs).

## [1.3.0] — 2026-11-03

### Added

- **Docker Swarm cluster** — a Cluster page under Servers: create a swarm on a
  manager server, join servers to it (over their private network address when
  they have one), see nodes with their tasks and labels and services with
  running/desired replicas, drain or reactivate a node, scale a service, and
  remove nodes or the cluster. Everything runs through the agent on the
  servers' own Docker Engine API (new `swarm.*` commands); join tokens are
  stored encrypted and never returned by the API.

## [1.2.0] — 2026-11-03

### Added

- **Customers**, an eighth admin section between Finance and Settings, holding
  the customer directory, companies, contacts and customer groups. Hosting's
  "Hosting Customers" item moves here, the way Packages moved to Finance.

  - **Account status is a column, not a key in a JSON blob.** `suspend` and
    `close` wrote `organizations.settings`, which no index can reach, so the
    directory could not filter by it and the dashboard could not count it. It
    is now `organizations.status`, backfilled from the existing JSON and from
    suspended subscriptions, with the JSON keeping the suspension reason.
    `organizations` also gains a customer type, account manager, onboarding
    status, registration, last-activity and archive stamps; `users` gain phone,
    country, locale, timezone and notification preferences.
  - **A company is the account's billing profile**, extended with industry,
    website and registration number -- not a second record that could disagree
    with the one Finance addresses invoices to. New `contacts` holds the
    billing, technical and abuse people who have no login, with one primary
    contact per account enforced on write.
  - **Customer groups** with the twelve defaults, seeded once and undeletable
    thereafter; a customer may be in many, and where two carry a discount the
    largest applies. Rule-driven membership arrives with the next phase, and a
    manual edit already leaves rule-sourced rows alone.
  - `customer_activities` is the customer's readable timeline, kept separate
    from the tamper-evident `audit_logs` chain so it can be pruned.
  - New permission `customers.manage`, granted to Support; reading is open to
    anyone who already manages users or billing, so Finance and support keep
    the visibility they have.
  - CSV export honours whatever the directory is filtered to, and the archive
    is a separate view rather than a filter to remember.

- **Finance & Billing**, a seventh admin section between Operations and
  Settings, gathering invoices, payments, refunds, subscriptions, packages,
  billing profiles, transactions, gateways, reports and finance settings behind
  `billing.manage` (the `billing` role reads everything and writes, `developer`
  sees none of it).

  - New tables: `payments` (one row per collection attempt, with a unique
    `(gateway, gateway_reference)` so a webhook replay cannot bank the same
    money twice), `refund_requests` (request, decision and gateway outcome kept
    apart, so a refund that the gateway rejects parks as `failed` with its
    reason instead of writing a credit note), and `billing_profiles` (who an
    invoice is addressed to, the tax identity and an account balance).
    `subscriptions` gains a billing cycle, discount, trial end, cancellation and
    expiry dates, auto-renew, and a booked next-renewal package change.
  - `FinanceService` holds the money rules in one place: what an invoice still
    owes, what is left to refund once open requests are counted, MRR and ARR
    (a yearly subscription counts as a twelfth, after its discount), churn over
    a window, and the proration for a mid-term package change.
  - **Change package** quotes before it charges: the drawer shows the unused
    credit on the current package, the new package's share of the remaining
    days and the net to charge now, and can book the change for the next
    renewal instead. Every change is written to the audit chain.
  - Overview with fourteen figures over Today / 7 / 30 days / this month / this
    year / a custom range, revenue and refund trends, and breakdowns by gateway
    and package; reports with a CSV export.
  - `php artisan finance:demo` seeds a panel worth judging the screens by:
    100 customers, 6 packages, 150 subscriptions, 350 invoices (50 of them
    overdue), 300 payments including part payments, failures and disputes, and
    25 refunds across every state, over twelve months. It refuses to run on an
    installation with more than one organisation unless forced.

- **The ingress can now reach a container over its environment network**, which
  is what has to be true before anything can stop sharing `proxy`. This ingress
  runs with no Docker provider: routers come from the file provider and name the
  container (`http://app-foo:80`), so Traefik can only reach a container over a
  Docker network it shares with it. Traefik is therefore attached to each
  environment network as soon as that network exists.

  - New agent commands `network.connect` and `network.disconnect` (agent
    **1.2.5**), wrapping Docker's network attach and detach. A connect that
    finds the container already attached is success, so re-running is free;
    disconnect refuses the built-in networks the way `network.remove` does.
  - The attach is dispatched when a network goes active and recorded on
    `networks.ingress_attached_at`, so the reconcile repairs a missing one
    without re-queueing a command every fifteen minutes for ever.
  - Servers whose agent predates 1.2.5 are skipped rather than sent a command
    that cannot succeed, so the panel is safe to deploy before the fleet is
    updated; each server attaches by itself on the first reconcile after its
    agent reports a new enough version.

  Nothing is removed from `proxy` by this change, so no routing is altered.

### Fixed

- The customer dashboard's breakdowns no longer build SQL from a column name:
  the column is whitelisted and selected through the query builder.
- Losing the race to create an environment network no longer fails on
  PostgreSQL: the insert runs in a savepoint, so the lookup that recovers the
  winner's row isn't refused by an aborted transaction.
- **A customer's package and owner were hidden from the admin panel by the
  reader's own tenant scope.** `Organization::subscription()` and
  `memberships()` carried the organisation scope, so every customer but the
  reader's own showed a blank package, subscription state and e-mail in any
  cross-tenant list. Both relations are keyed by `organization_id` already, so
  dropping the scope cannot widen what they return.
- A new permission added to `config/rbac.php` was invisible until the reference
  seeder ran again, because the matrix is read from `role_permissions`. The
  seeder now runs from a migration, so a deploy does not need the extra step.
- A tenant-scoped child row no longer disappears from an admin list: a
  payment's or refund's invoice is read without the reader's own organisation
  scope, so the panel showed `—` for every invoice belonging to another
  customer, and reconciling such a payment silently skipped settling it.
- The area rail now follows the same longest-match rule as the section panel,
  so a section whose first item is an exact-match route stays lit on its own
  sub-pages.

- **An environment network could be created twice and break the deploy that hit
  it.** The existence check in `forEnvironment` was tenant-scoped, but a deploy
  driven by an agent command result runs with no tenant set: the lookup found
  nothing, created the network a second time and failed the
  `(server_id, name)` unique index as a 500 from inside the deployment
  pipeline. One environment on one server is one network globally, so the pair
  is now looked up unscoped, and `organization_id` is set explicitly rather
  than left to a scope that may not be active.

- **Two environments could be given the same network name.** The name used the
  first twelve hex characters of the environment's UUIDv7, which are exactly
  its 48-bit millisecond timestamp -- so any two environments created in the
  same millisecond, as duplicating one does, produced an identical name and
  collided. The full id is used now.

- **Two processes could race to create the same environment network.** A deploy
  and `networks:reconcile` resolve the same (environment, server) pair from
  different processes, which `withoutOverlapping` cannot prevent; on the live
  panel the scheduled reconcile died on `networks_server_id_name_unique` at
  11:30:07 on 2026-11-02 while a manual run was creating the same row. Losing
  the race now returns the winner's row, recovered by the key that collided.

### Added

- **Every environment now has its own private network.** Services in one
  project's environment could reach services in every other customer's
  environment: all containers shared the `proxy` network and resolved each
  other by name. Each environment now gets a Docker bridge network of its own
  (`wscp-env-<id>`, labelled with the project and environment), created on the
  server the environment's first application is placed on, and containers join
  it alongside `proxy` with their service name as a network alias — so
  `${{service.HOST}}` resolves over a network only that environment is on.

  This step is deliberately additive: nothing is removed from `proxy`, so
  routing is unchanged and no existing deployment can lose traffic. A container
  joins its environment network only once the network is reported `active` by
  the agent, so a deploy never waits on, or fails because of, network creation.
  `networks:reconcile` (every fifteen minutes) creates any network that is
  missing and re-dispatches ones stuck in `creating`. It resolves the server
  outside the tenant scope, because a server can belong to one organisation
  and host another's apps, and it reports anything it could not resolve
  instead of skipping it in silence.

  Dropping `proxy` for service-to-service traffic — attaching Traefik to the
  environment networks and moving databases off the shared `internal`
  network — is the next step and is not part of this change.

### Fixed

- **Customer applications now belong to a project and an environment.** They
  were created with `environment` set to the bare string `production` and
  `environment_id` left null, while every environment-shaped feature keys on
  the foreign key. That single omission cut customer apps off from four things
  at once, all of which now work:
  - **Deploy on Git push.** `onPush` matches apps by `environment_id`, so a
    push could never reach a customer app. An environment that names a branch
    still tracks it; one that does not — which is every environment the portal
    creates, since it never asks for a branch — now falls back to each app's
    own source branch.
  - **The "Auto-deploy when I push" toggle**, which was stored and displayed
    but never read by any deploy path. It gates customer apps only: on an admin
    application the same column means "deploy on a new release", a different
    promise, so admin push behaviour is unchanged. Hosting from a repository
    turns it on, making it an opt-out.
  - **`${{service.HOST}}` discovery between a customer's own apps**, which
    resolves siblings within an environment.
  - **Promotion, duplication and PR previews**, which select by environment.

  Apps created before this are backfilled. An app with no project of its own
  goes to a default project — an existing project is adopted rather than adding
  a second one beside it — and that project cannot be deleted, since it is
  where apps land. Taking an app out of a project returns it to the default one
  rather than leaving it with no environment, and moving an app between
  projects moves its environment with it. Hosting an app accepts `project_id`
  and `environment`, and the portal is given each project's Git webhook URL and
  a way to roll its signing secret.

### Added

- **Customers create a project in two steps.** The form asked only for a name
  and a colour; it is now "Create new project" → "Assign resources", asking
  also for the environment type, what the project is for and a description,
  and then offering every app that is not in a project yet. The project's
  **first environment is created with it**, because a project without one
  cannot hold an app at all, and a project's environments are now reported
  from the project itself rather than inferred from the apps inside it — so a
  new, empty project shows the environment it was just given. `purpose` is a
  new nullable column; editing a project can now change its description too.
- **An account menu of its own for the customer portal.** The menu was shared
  with the admin panel, so a customer's "Account" pointed at `/admin/account`,
  a page they cannot open. In the portal it is now **My Account** (`/app/account`),
  a **Theme** list offering Light, Dark and System rather than the header's
  two-state toggle, an **Organization** list of every organisation they belong
  to, and **Create an Organization**. The admin panel's menu is unchanged.
- **Anyone can create an organisation for themselves** — `POST /organizations`
  creates it with the caller as owner, and `POST /me/organization` acts as
  another one they belong to. Both move the access token as well as the user's
  `current_organization_id`, because tenancy reads the token first; a support
  session is refused both.
- **Theme can follow the operating system.** The stored preference is now
  `light`, `dark` or `system`, and `system` keeps following the OS while the
  page is open instead of only at load.

### Fixed

- **An application you cannot see no longer loads for ever.** `AppManage` showed
  its loading skeleton whenever it had no row, which included "the request
  finished and failed", so a 404 looked like a page that never loaded. It now
  shows the skeleton only while the request is in flight, and names the cause.
  A 404 is reported as what it almost always is — the application belongs to an
  organisation other than the selected one, since tenancy follows the
  organisation picker and there is no cross-organisation route for a single
  application — and any other failure shows the server's own message.
- **Every branded page answered HTTP 200** (PUB-1, PUB-3). The generated nginx
  config wrote `error_page 403 = @suspended`; the `=` hands the status to the
  named location, and `try_files` serving a file there makes it a 200. So a
  suspended site, a parked domain, a site in maintenance, one that was expired
  and the not-found catch-all all reported OK — crawlers indexed suspended
  sites and uptime monitors called them healthy. Dropping the `=` keeps each
  page's own code (403, 404, 503, 402) while still serving the body and
  `Retry-After`.
- **Public pages were written unreadable, so every branded page answered 404**
  (PUB-4). The pages container runs nginx as its own unprivileged uid, but the
  agent's unit sets `UMask=0077`, which intersects the mode `fs.write` and
  `fs.mkdir` pass to `open(2)` and `mkdir(2)`: the `0644` and `0755` they ask
  for landed as `0600` and `0700`, owned by root. nginx could not read a single
  page, and because its `try_files` falls through to `=404` the symptom was an
  ordinary 404 on every page - served behind a valid certificate, and
  indistinguishable from a routing mistake. Install and publish now follow the
  writes with an explicit `fs.chmod` (`0755` for folders, `0644` for files and
  the nginx config).
  - This silently disabled suspend, park and branded error pages: a
    `dmp-<host>-page` router at priority 100000 would 404 instead of showing a
    page, taking the host down rather than parking it.

### Added

- **Panel assets are cached correctly** — nginx sent no `Cache-Control` for
  the SPA, so browsers cached `index.html` heuristically and a deploy looked
  like it had not landed until someone hard-reloaded. The shell is now
  `no-cache` and the content-hashed `/assets/` files are `immutable`.
  `docs/deploy/nginx-agent-mtls.conf` carries the same blocks, with a note
  that `add_header` in a location replaces the server block's headers.

- **Per-mount disk reporting** — `disk_gb` and `disk_pct` describe the root
  filesystem only, so a server whose data sits on a second array was reported
  as though that array did not exist: a node with two 1.8 TB RAID1 arrays
  showed 498 GB free instead of 2.2 TB.
  - The agent now sends every mounted local filesystem on each heartbeat
    (`stats.disks`: mount, device, fstype, size and used in MB, used %), read from
    `/proc/mounts` and `statfs(2)`. Pseudo, RAM-backed and read-only image
    filesystems are skipped, Docker's own mounts are left out, and a device is
    reported once however many places it is mounted, so a bind mount never
    counts an array twice. The list is sorted largest first and capped at 32.
  - Stored on `servers.disks`, shaped and bounded on the way in. `disk_pct`
    keeps its meaning as the root figure the status thresholds are written
    against, so no server changes status because of this.
  - Sizes are carried in megabytes and rendered in the largest sensible unit,
    so a 1.8 TB array does not read as `1874560 MB` and a 988 MB `/boot` does
    not read as `0 GB`.
  - The server page gains a **Filesystems** table under Storage, and the Disk
    tile names the total alongside the root figure once a host has more than
    one filesystem.

## [1.1.0] — 2026-11-01

### Added

- **Firewall** (FW-001, FW-002) — a new section at `/admin/firewall` with five
  tabs: rate limits, challenges, country block, reCAPTCHA and events.
  - `firewall_rules`, `firewall_countries`, `firewall_protected_paths` and
    `firewall_events`, each scoped by organisation and optionally by domain.
  - Rate-limit rules render into Traefik. A middleware cannot match a path, so
    a path-scoped rule gets its own router at a higher priority pointing at the
    same service; site-wide rules attach to the domain's router.
  - Challenge provider settings (Turnstile, hCaptcha, reCAPTCHA) with the
    secret encrypted on write and never read back, as SMTP already did.
  - Agent-side layer-3 enforcement through a dedicated `inet dockermgr`
    nftables table hooked at prerouting, with `firewall.apply` and
    `firewall.confirm` commands, a `never_block` safety set, refusal of an
    empty allow-only policy, and an armed rollback that removes the ruleset
    unless the panel confirms.
- **Monitoring completion** (MON-00x).
  - Notification cooldowns: an open incident re-notifies only after
    `notify_cooldown_minutes` (default 30). A resolution always notifies, and
    only if the opening was announced.
  - Maintenance windows now actually suppress. A window on a server covers its
    containers and the domains served from it; one with no server or group
    covers the whole tenant. Suppression stops escalation too.
  - Escalation: an incident still open after `escalate_after_minutes`
    (default 60) is raised to `emergency` once.
  - Auto-restart for containers that are running but **unhealthy** — the case
    Docker's own `unless-stopped` policy does not cover. Off by default and
    rate-limited.
  - `uptime_checks` records every probe, so `GET /uptime` reports measured
    uptime, check counts, average and p95 latency and incident history.
  - `GET /app/incidents` and `GET /app/uptime` for hosting customers.
  - WhatsApp (Cloud API, template-aware) and SMS (Twilio) channels.
  - Scheduler: `monitoring:follow-up` every five minutes, `monitoring:prune`
    daily.
- **Dashboard**: `Server::health_score` (0–100) reusing the thresholds
  `status` already applies, a fleet-health donut with a score distribution, and
  a "Needs attention" list ordered worst-first with reasons. `emergency` added
  as the top alert severity.
- **Hosting**: packages and customers, an application catalogue, per-site
  management tabs, and container limits defaulting to the customer's package.
- **Settings**: SMTP configurable from the panel; the panel URL is a setting.
- **Design system**: spacing, radius, elevation, z-index and motion tokens;
  `.btn-ghost` and `.btn-group`; `Card` gained a subtitle.

- **Billing** (#143, #144) — customers pay by card (Stripe) or PayPal; cancel
  a subscription; refunds and credit notes (`InvoiceService::refund`); dunning
  with retries (`billing:dunning`).
- **Servers** (#145) — drain a server (move its residents away), a delete
  guard while it still runs workloads, and revoking an agent by name.
- **Notifications** (#146) — signed webhooks (`X-DMP-Signature`, HMAC over
  timestamp and body), real delivery failures, and per-channel health.
- **Customer projects** (#147, #150) — group apps into coloured projects; a
  project canvas showing apps as connected cards (linked when one app's
  variables name another as a host), with monthly cost and environment badges.
- **AI & MCP** (#148, #152, #153) — an MCP server over the customer's apps with
  read and change tools; an AI level per account (read-only, ask before
  changes, autonomous) with approvals and an activity log; scoped MCP tokens;
  OAuth sign-in for MCP clients (discovery, dynamic registration, PKCE,
  rotating refresh tokens); a built-in assistant on the Claude API
  (`claude-opus-5-5`) that uses the same tools and approvals and streams its
  replies; an admin AI & MCP page.
- **Customer VPS** (#149) — container servers with root access under the
  Sysbox runtime on servers with the `vps` role; KVM plans listed as coming
  soon.
- **Git sources** (#151) — ed25519 deploy keys for SSH repositories; GitHub,
  GitLab, Gitea and Bitbucket connections (token, or OAuth sign-in for GitHub
  and GitLab); private repositories for customers; a webhook delivery log.
- **Monitoring, backups and audit** (#140, #142) — alerts, cleanup, audit
  export, audit filters and an integrity check.
- **Versioning** — a root `VERSION` file is the single source of the release
  number (API `auth/config`, `web/package.json`, the agent build), with
  `scripts/release.sh` to bump it and date this changelog, and a test that
  keeps them in step.

### Changed

- `Select` is now a Headless UI Listbox and `Icon` maps onto Heroicons, from
  the Tailwind Plus Application UI kit. Both keep their public API, so call
  sites are unchanged. Bundle grew from 179 kB to 215 kB gzipped.
- Action buttons have a hierarchy: a primary lifecycle action, a segmented
  group for related ones, and quiet row actions that only reveal danger
  colouring on hover or focus.
- UI rebuilt against the design canvas — header, icon rail and context-aware
  sidebar, full-width layouts, create and edit flows in overlays, and semantic
  colours taken from tokens rather than literals.

### Fixed

- Duplicate Stripe subscriptions on SQLite (a `LIKE` match) (#144).
- A connection's Git token is only ever sent to that provider's host, and
  repository paths with `.` or `..` segments are rejected (#151).
- Tests that depended on timing or row order (`DnsZoneTest`,
  `FileManagerTest`) now freeze the clock or order explicitly.
- **Public pages could take every managed domain down to a 404 on an ingress
  with no Traefik docker provider.** `PublicPagesService` referenced the pages
  container as `ws-pages@docker` and started it with no network, so it landed on
  the default bridge. Where Traefik routes purely through the file provider —
  as it does once the docker provider is removed, because Traefik's docker
  client negotiates API 1.24 and Docker 29 refuses it — that name resolves to
  nothing. Traefik drops any router whose middleware chain will not resolve, and
  since `dmp-pages-errors` is attached to *every* domain router, each one was
  dropped and its traffic fell through `dmp-pages-catchall` to the 404 page.
  The failure is silent: TLS still terminates with the right certificate, so a
  domain looks healthy and answers 404. Observed on a live ingress where all
  twelve adopted domains went to 404 the moment the panel took over routing.
  - `platform.traefik.docker_service_suffix` is now settable via
    `TRAEFIK_DOCKER_SERVICE_SUFFIX`. Set it to `@file` on such a server and the
    pages service is declared in the pushed file, where the reference resolves.
  - The container now joins `platform.traefik.network` (`TRAEFIK_NETWORK`,
    default `proxy`) instead of the bridge, so Traefik can reach it by name at
    all. Existing installs need the running container attached to that network
    once; the labels are kept so a docker-provider ingress is unaffected.
  - The default stays `@docker`, so nothing changes for an ingress that does run
    the docker provider.
- **The same unresolvable-service bug as the public pages one, for the apps
  themselves.** `TraefikConfigService::render()` points an application-backed
  domain at `app-<name><suffix>`, but the only services it declared in the
  pushed file were the adopted `*-upstream` ones, `ws-pages`, and a `-pool` or
  `-split` from `scalingServices()` — and those exist only when the app has
  copies on another server or a running canary. On an ingress with no docker
  provider there is nothing to turn the container's labels into
  `app-<name>@docker`, so a plain app-backed domain named a service that did
  not exist, Traefik dropped its router, and the domain fell through to the
  catch-all 404 with its certificate still terminating correctly. Attaching a
  site to an app in the panel is what performs that binding, so this was
  reachable from the UI on such a host, not theoretical.
  - `app-<name>` is now declared in the file whenever the suffix is not
    `@docker`, listing **every replica of the app on its own server** as the
    docker provider would have from their shared label. Copies on other servers
    keep going through `<app>-pool`, and a running canary now gets its
    `<app>-canary` declared too, so the weighted `-split` service resolves.
  - The port comes from the current release's config, falling back to the app's
    own port; with no container reported yet it falls back to the name the panel
    gives the container, so a freshly created app still routes.
  - The default stays `@docker`, so a docker-provider ingress is unchanged.
- An incident whose container was replaced stayed open for ever and kept
  re-notifying. `UptimeService::checkInfrastructure` iterates the container and
  server rows that exist now, opening or closing an incident keyed by each row's
  id. A container recreated under a new id leaves its old incident unvisited, so
  nothing ever resolves it while `followUpOpenIncidents` re-notifies it on every
  cycle. One alert on the ingress host had been open since 2026-10-29 and had
  notified **81 times**, long after the container recovered. `checkInfrastructure`
  now closes open container and server incidents whose resource row has gone.
  This matters more since the security e-mails landed: a dangling incident now
  sends mail rather than only writing an Ops-log line.

- `TestRunLoop` failed on any machine that actually runs the agent. The test
  never set `PolicyPath`, so `ApplyDefaults` pointed the policy store at the
  real `/etc/dockermgr/policy.json`. On an agent host that directory is
  `0700 root`, so `os.Stat` returns `EACCES` rather than `ENOENT`; the store
  fails closed (correctly) and rejected every command with
  `rejected: stat /etc/dockermgr/policy.json: permission denied`, three times
  over as the fake panel redelivered. The test now keeps its policy file in
  its own temp directory. No production code was involved: command
  de-duplication was working, and the repeated attempts were a consequence of
  the rejection, not a failure to de-duplicate.

- `wordpress:detect` failed every night, and `wp.inventory` was never queued.
  Four `Container` queries filtered on a `status` column that does not exist —
  `containers` has `state` (created in `create_core_tables`, and
  `UptimeService` already queried it correctly). PostgreSQL rejected the query
  outright, so the scheduled command exited 1 before dispatching anything:

      SQLSTATE[42703]: column "status" does not exist
      HINT: Perhaps you meant to reference the column "containers.state".

  Fixed in `WordPressService::dispatchStep` and `::containerFor`,
  `MigrationService` and `ScheduledJobService`, so WordPress inventory, site
  migrations and container-scoped scheduled jobs can resolve a running
  container again. Each call site has an `?? $app->containerName()` fallback,
  which is why the failure surfaced as a hard error rather than a wrong
  container name.

- The agent segfaulted on the first command that shells out. `Executor.Run` is
  a `Runner` func field, and `newAgent` never set it, so it was a nil func
  value. `handlers.go` has an `e.run` wrapper that falls back to `ExecRunner`
  when the field is nil, but 34 call sites across 12 files call the exported
  `e.Run(...)` directly and bypass that fallback — `crowdsec`, `firewall` and
  `egress` (nft), `cron`, `antivirus`, `realtime`, `wordpress`, `mailimport`
  and `sysservices`. Enabling CrowdSec made the panel poll `crowdsec.alerts`
  on a timer, which turned the panic into a restart loop: the agent on the
  ingress host crashed 15 times in roughly 80 minutes, every few minutes,
  taking the heartbeat and every queued command with it. `newAgent` now sets
  `Run: executor.ExecRunner`, which fixes all 34 sites at once and leaves the
  `e.run` fallback in place as a backstop. Customer traffic was unaffected
  throughout, since Traefik and CrowdSec run as containers independent of the
  agent.

- `crowdsec.apply` refused its own payload on an installation with no firewall
  rules, so a fresh CrowdSec install never received its `profiles.yaml`. The
  panel dispatches `'scenarios' => (object) $cs['scenarios']` to force a JSON
  object, but `AgentCommand` casts `payload` to `encrypted:array`: Laravel
  decodes it with `assoc=true` and re-encodes an empty PHP array as `[]`,
  undoing the cast. The agent's `map[string]string` then failed with
  `cannot unmarshal array into Go struct field crowdsecApply.scenarios`.
  The agent now accepts an empty array as "no scenarios" while still rejecting
  a populated one, so the fix needs no panel-side change and works with the
  panel as it stands.

- `Lists::paginate` treated any filter column as a callable, and
  `is_callable()` is true for every string naming a global function — a filter
  called `action` invoked Laravel's `action()` helper and returned a 500.
  `GET /scheduled-jobs?action=…` had been failing on the deployed panel. Only a
  `Closure` is a custom filter now.
- Traefik: never emit an empty `routers` map. Traefik discards the entire
  file-provider configuration when it sees one, which took every site on the
  ingress down.
- Traefik's Docker provider removed: it requested API 1.24 against Docker 29,
  which requires 1.40.
- Malformed id filters return 422 rather than 500, across 13 endpoints.
- Staff can see domains across tenants; subscriptions resolve without the
  organisation scope when staff act for another tenant.
- The ingress is protected from one-click removal.
- Option labels that are not a single string are read correctly, so a select
  no longer shows a UUID in place of its label.
- Container limits and volume size/usage are reported by the agent.

### Security

- The assistant's stored history is encrypted JSON, not `serialize()`; MCP
  tokens cannot approve OAuth clients for themselves; a reused OAuth code or
  rotated refresh token revokes its whole family (#152, #153).
- Challenge and SMTP secrets are encrypted at rest and never returned by the
  API; only a `*_set` boolean is exposed.
- Firewall rules whose action the proxy cannot enforce are reported as such in
  the API and badged "not enforced" in the UI, rather than appearing active.

### Known limitations

- Only rate limiting reaches live traffic. Country blocking and challenges are
  configurable but unenforced until the agent carrying the nftables commands is
  published to each server.
- The seven production sites are served by hand-written Traefik files, so the
  firewall renderer is covered by tests rather than by live traffic.
- The terminal relay is not configured on the current host; in-browser terminal
  sessions fail to connect.
- Five of 115 tests fail on the production host from environment mismatches
  (`CERT_DRIVER`, relay URL, export driver). Running the suite requires
  `php artisan config:clear` first — a cached config makes `DNS_DRIVER=fake`
  inert and produces roughly 34 false failures.

## [1.0.0] — 2026-10-28

Initial Docker Manager Portal release: Laravel 12 API, Go agent, React admin
portal and customer panel.

### Added

- Multi-tenancy: every model scoped by organisation, with RBAC, roles and
  permissions, and cross-tenant isolation covered by tests.
- Agent fleet control over mTLS with enrolment tokens, signed commands and an
  at-most-once command journal.
- Containers, images, networks, volumes, databases and Compose stacks.
- Deployment pipeline with releases, rollback, blue-green and health gates.
- Domains and TLS through Traefik with ACME HTTP-01 and DNS-01.
- Backups with restic, scheduled policies, restore and export; invoice PDFs;
  a Stripe driver; Prometheus metrics.
- Approvals for destructive and production actions, a verifiable audit log,
  recorded terminal sessions, passkeys and TOTP.

[Unreleased]: https://github.com/Livezen-Technologies/Worksuite-cloudpanel/compare/1.75.0...HEAD
[1.75.0]: https://github.com/Livezen-Technologies/Worksuite-cloudpanel/compare/fb6dab8...1.75.0
[1.0.0]: https://github.com/Livezen-Technologies/Worksuite-cloudpanel/releases/tag/v1.0.0
