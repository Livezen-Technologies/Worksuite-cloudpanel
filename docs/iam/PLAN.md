# Users, roles and permissions: audit and plan

Owner spec of 2026-12-02: "Centralized User, Role & Permission Management". This document has two parts:

- an audit of what three codebases already have, read on 2026-12-02;
- a phased plan to standardise on one model without building a second identity or authorization service.

The codebases audited:

| Codebase | Version read |
|---|---|
| CloudPanel (this repo) | `main` at `ea7d00b`, 1.63.2 |
| WorkSuite Cloud / OneAuth (`worksuite-cloud`) | `origin/main` at `806a000` |
| WorkSuite Enterprise Server (`LHCP`) | `origin/main`, read only |

The audit used the code only. Nothing was run against production.

Phase 1 of this plan (Panel only) ships in the same pull request. See §8.

---

## 1. What exists today

### 1.1 CloudPanel

**Roles and permissions**

- Tables: `roles`, `permissions` and `role_permissions`.
  - Each grant on `role_permissions` carries a `constraint`: `all`, `own_org`, `assigned` or `read`.
  - A grant can also need a second approver (`requires_approval`).
- `config/rbac.php` defines 37 permissions and 9 roles. `ReferenceDataSeeder` syncs them into the tables.
- Super Admin's `'*'` is expanded at seed time into every permission that exists then.
- Enforcement:
  - `perm:` route middleware: `RequirePermission` → `Authorizer` (346 route uses).
  - `Authorizer::authorize` also applies the token-ability check, the `read` constraint (no writes) and the `assigned` constraint (application members only).
  - `Rbac` memoises the matrix for one request.

**Membership**

- `memberships` holds `(organization_id, user_id, role, status, invite_token_hash)`: one role per person per organisation.
- Platform staff are members of a staff organisation and hold a `platform`-scoped role.
- `Controller::seesAllTenants()` treats a platform-scoped role as cross-tenant.

**Custom roles (USR-002)**

- `RoleController` can create, edit, copy and delete custom roles.
- Built-in roles are fixed.
- There was already a "grant only what you hold" check, but it compared permission names only.

**Users & Teams page**

- The table (`Admin.tsx` `Users`) has inline role change, invite, resend invite, password reset, two-factor reset, suspend, reactivate and remove.
- The narrow "Roles" card listed roles with a per-role capability list.

**Invitations**

- An invitation is a membership row with a hashed token. The link lasts 14 days from `updated_at`.
- `InviteController` accepts it: an existing account just joins, and a new one sets a password.

**OneAuth staff SSO** (`WscStaffSso`)

- Sign-in uses OIDC plus a signed provisioning JWT (`POST /auth/wsc/provision`) carrying `sub=staff:<id>` and a role.
- Linking: by `wsc_sub`, else by email. The user is flagged `managed_by_wsc`, and the panel then refuses local role changes for them.
- Back-channel logout is supported.

**Approvals**

- `ApprovalService::gate` holds an action for a second approver when the role grant is `+approval` and the organisation setting is on.
- Panel 1.64.0 (`feat/attention-approvals`, merged while this was written) added the Approval Center, `approvals.view`, `approvals.configure`, `attention.*` and `ssh.super_access`.

**SSH access** (`docs/ssh-access/PLAN.md`)

- 15 `ssh.*` permissions: request, assign, approve, extend, revoke, policies, emergency, and connect web/ssh/sftp.
- Time-boxed grants with an event log.

**Service account**

- `php artisan enterprise:service-account` creates a *user* (`cloud-admin-enterprise@service.invalid`) with role `enterprise_service` in the staff organisation, plus an API token.
- It shows in Users & Teams next to the people.

**Project access**

- `project_members` (owner, developer, viewer) and `application_members` (the `assigned` constraint).

### 1.2 WorkSuite Cloud / OneAuth (`worksuite-cloud`, Hono API)

**Identities: two populations**

- Customers:
  - `wscloud_customer_users`, with a BIGINT id that becomes the OIDC `sub` (a bare number).
  - Statuses: INVITED, ACTIVE, SUSPENDED.
  - MFA: TOTP, recovery codes and passkeys (013), plus federated Google, Microsoft, Apple and Facebook (040/041).
- Staff:
  - `wscloud_admins`, with `sub = staff:<id>`.
  - The admin MFA and passkey tables (086).
- `wscloud_identity_links` joins a staff row and a customer row.

**Organisations**

- `wscloud_accounts` (PERSONAL or BUSINESS) and `wscloud_account_members` (role OWNER, ADMIN or MEMBER; status ACTIVE or SUSPENDED).
- Organisation rules live in `routes/portal/members.ts`: only an owner manages owners, and the last owner is kept.
- Partners: `wscloud_partner_users` with 7 roles, and `wscloud_partner_access`.
- There are no teams or groups.

**Invitations**

- Table `wscloud_invitations` (026).
- Statuses: PENDING, ACCEPTED, REVOKED and EXPIRED.
- Tokens are stored as an HMAC and last 7 days.
- Endpoints exist for invite, resend (with a 60 s throttle), revoke, accept, decline, lookup-by-token and accept-new.
- Duplicate invitations and duplicate members are refused.
- Sign-in and sign-up give the same answer whether or not an account exists, so they don't reveal which emails have accounts.

**OIDC**

- Client table: `wscloud_oauth_clients`, extended over migrations 009 → 092.
- Scopes include `wsc_orgs`, `wsc_staff` and `wsc_tenants`.
- Claims:
  - Customers get `wsc_orgs` (id, name, type, role, url).
  - Staff get `wsc_roles`, `wsc_app` and `wsc_app_role`.
  - Some at+jwt resources get `tenant_id`.
  - **No token carries a customer's per-app role or permissions.**

**Staff app access**

- Table `wscloud_admin_app_access(admin_id, app_id, role)`, using each app's own role codes (from `wscloud_launcher_apps.roles`).
- Delivered through a signed provisioning outbox (`staffApps.ts`).
- `IMPLIED_ROLES` gives **every Cloud Admin SUPER_ADMIN the Panel role `super_admin`** without a grant row. The same applies to aistudio, updates and licenses.

**Cloud Admin's own RBAC**

- Tables: `wscloud_admin_roles` and `wscloud_admin_role_permissions`.
- Built-in roles: SUPER_ADMIN (locked), ADMIN, SUPPORT and VIEWER, plus custom roles.
- About 70 permission keys, checked with `need()` in 158 places.
- About 15 hard-coded `SUPER_ADMIN` decision points.

**Launcher and entitlements**

- Launcher endpoints:
  - `GET /launcher/v1/apps` is public and not filtered per person.
  - `GET /api/v1/me/apps` is per person.
- Customer entitlements are organisation-level:
  - `wscloud_account_apps` turns an app on or off.
  - A signed entitlements document comes from `GET /api/v1/entitlements`.
  - Customers have no per-app role.

**Audit**

- `wscloud_audit_log` records admin and role changes, app access, invitations and members.
- It is not tamper-evident.

**Missing**

- An authorization or decision endpoint.
- A permission catalogue per app.
- Groups and resource scopes.
- A service-account principal, other than `client_credentials` clients.

### 1.3 Enterprise Server (`LHCP`, CodeIgniter 4)

This app has the most mature IAM of the three.

**Data model**

- Core tables: `roles` (with `parent_id` inheritance and `is_system`), `permissions` (`module.feature.action`), `role_permissions` and `user_roles`.
  - `user_roles` carries an `org_id`, so roles can be granted per company.
- Per-user overrides: `user_permissions`, with allow/deny, `expires_at` and `scope`.
- Catalogue: `permission_features` and `permission_aliases`, with risk, implies and deprecation.
- Governance: `permission_approvals`, `permission_reviews` and `permission_changes`. The last is an append-only change log with revert.

**Size and registration**

- About 1,270 permission slugs across about 99 modules.
- Each module registers through its own migrations, plus `Config/PermissionManifest.php` (5 modules).
- 26 module `RoleManifest.php` templates are managed by `php spark roles:templates`, which runs as a dry run unless `--apply`:
  - `--sync` never grants.
  - `--import` grants only the non-sensitive permissions unless `--authorize` is given.

**Evaluation** (`Core/Libraries/Rbac.php`)

- Effective permissions combine roles, their ancestors, directory groups and personal allows, then apply group denies and personal denies.
- The `super-admin` role becomes `*`.
- Data scopes: own, branch, company and all.

**Guards**

- `GrantCeiling`: nobody hands out more than they hold.
- `AccountGuards`: no suspending the last administrator, no acting on someone who outranks you, and at least two `permissions.manage` holders per company.
- `auth:break-glass` gives console-only recovery.

**UI**

- Permission Manager: matrix, roles, users, simulator, audit, approvals, reviews, compare and bulk (`web/src/pages/permissions/`).
- `UserIamTabs` and `OverrideEditor`.

**Pickable** (`Core/Libraries/Pickable.php`)

- Hides suspended users and leavers in every picker.

**OneAuth**

- OIDC sign-in (`CloudOidc`) with `wsc_orgs`. Linking is never automatic.
- Seat sync maps the Cloud role owner/admin → `admin` and member → `user`.
- `auth_wscloud_policy` is one of local, optional, preferred or required.
- **No roles or permissions come from the token.**

---

## 2. Gap table (spec section → state today)

P = Panel, C = worksuite-cloud (OneAuth / Cloud Admin), E = Enterprise Server.

| Spec | State | Where |
|---|---|---|
| §1 Navigation | Partial | P: Users & Teams only. **Phase 1 adds Role Manager.** Permission Manager, Access Management and Security are spread over Settings, SSH and Approvals. |
| §2 Users & Teams dashboard | **Done (phase 1 + 2)** | P: stat cards, tabs (incl. Expired), search, role filter and CSV export (`UserController::stats/export`, `iam/UsersTeams.tsx`). Saved views come from the shared DataTable. Bulk suspend, reactivate, role change, resend/revoke invitations and export of the selected rows, with per-row results (1.69.0). The application filter is not built. |
| §3 SSO invite wizard (look up a OneAuth account) | Built behind a flag (1.71.0, §11) | P: Identity → Access → Review wizard, invites by e-mail; the Identity step looks the exact address up in the organisation's OneAuth directory (D17, D25), off until D39 is done. C: has invitation lookup and accept-new, but only for organisation membership. |
| §4 Invitation statuses | **Mostly done (1.69.0)** | P: pending, expired (`invite_expires_at`, 7 days), failed delivery, accepted; resend, edit role, revoke. Awaiting approval is not built. C: PENDING, ACCEPTED, REVOKED and EXPIRED (026). Nobody has Sent, Failed or Awaiting approval. |
| §5 Role Manager | **Done (phase 1)**, partial vs. spec | P: `iam/RoleManager.tsx` has the System/Template/Custom badges and create, duplicate, edit, archive and delete. Import, export, compare and revision history shipped in 1.69.0; several roles per person is missing. E has all of these but import/export. |
| §6 Permission matrix | **Done (phase 1)** for P; extended actions recognised in phase 2 (1.67.0) | P: `PermissionCatalog` + `config/iam.php` give modules × actions, "N of M enabled", Select all / Clear, and reach and approval per cell. E has its own matrix. C has none for apps. |
| §7 Resource-level scopes | Partial | P: `own_org` and `assigned` constraints plus `project_members`. E: company scope plus own/branch/company/all data scopes. C: none. |
| §8 SSH + approval matrix | Mostly there (P) | P: `ssh.*`, `+approval` grants and SSH policies. 1.64.0 added `ssh.super_access` (Super Admin without approval, task or time limit). |
| §9 User details page | **Done (phase 1)**, partial | P: Overview, Roles, Permissions, Apps, Security and Activity. Resources, invitation history and approval history are not shown yet. |
| §10 Architecture split | Partial | C: OneAuth = identity, Cloud Admin = staff and organisations. No authorization service. |
| §11 Permission registration | Missing centrally | E: manifests + `permissions:sync` (local). P: `config/rbac.php` (local). C: only role-code lists per launcher app. |
| §12 Overrides (Inherit/Allow/Deny) | **Done for P (phase 2, 1.67.0)** | P: `user_permission_overrides`, `Rbac::evaluate`, Effective Permissions tab (§9). E: `user_permissions` + `OverrideEditor`. |
| §13 Attention/approval automation | In progress | P: Attention Center and Approval Center shipped in 1.64.0. The IAM-specific rules (invite reminders, privileged user without MFA, inactive 30 days) are not built. |
| §14 API | Partial | P now has `GET /users`, `/users/stats`, `/users/export`, `/users/{id}`, `/roles*`, `POST /roles/{n}/archive` and `GET /permissions`. Phase 2 added `GET /users/{id}/effective-permissions` and `PUT /users/{id}/overrides/{permission}`. `authorization/check` and `permissions/sync` are missing. |
| §15 Tables | Partial | Each app has its own roles and permissions tables. There is no `applications`/`application_modules` registry and no teams, `access_requests` or `authorization_audit_logs` tables. |
| §16 Shared components | Missing | Each app has its own. Phase 1 builds the Panel set (PermissionMatrix, UsersTeams, UserDetails) so it can be lifted into `@worksuite/react` later. |
| §17 Migration + security audit | Started | See §7 (Security findings). |

---

## 3. Where authorization should live

**Recommendation:** worksuite-cloud owns the *catalogue* and the *assignments*. Each app keeps the *decision* locally.

### worksuite-cloud

worksuite-cloud already holds:

- the identities;
- the organisations;
- staff app access (`wscloud_admin_app_access`);
- the provisioning outbox;
- the only cross-app RBAC with a UI (Cloud Admin roles).

Extend it with:

1. A **Permission Registry**. Apps push `{application, version, modules[], permissions[], role_templates[]}` (§4).
2. **App role assignments for customers as well as staff.** Generalise `wscloud_admin_app_access(admin_id, app_id, role)` into `app_role_assignments(principal, org, app, role, scope)`.
3. A **change feed**. Use the existing provisioning outbox with new events (`role.upsert`, `assignment.upsert`, `assignment.revoke`), signed like the staff provisioning JWT. Each app applies changes through its own writers, so local guards and audit still run.

### Each app

Each app keeps evaluating permissions in-process:

- Panel: `Authorizer`
- Enterprise Server: `Rbac` + `GrantCeiling`

**Why not a central `POST /authorization/check` on every request:**

- it adds latency and becomes a single point of failure for every app;
- Enterprise Server runs on customer premises and must work offline.

A central check endpoint can still exist for low-volume callers, such as the API gateway and the launcher.

### Identity

- Keep one WorkSuite principal id.
- OneAuth already emits distinct `sub` formats: `staff:<id>` for staff, `<id>` for customers, and `client_id` for services.
- The registry should key everything by `(issuer, sub)`, which is what apps already store as `wsc_sub` or `wscloud_identity_links`.
- Unifying staff and customer tables is not required for this plan.

---

## 4. Permission-registration contract (proposal)

An app pushes its catalogue on deploy or install. A CI step can do it, or the app calls `POST /api/v1/applications/{app_id}/permissions/sync` with a client-credentials token whose scope is `oneauth.registry.write`.

```json
{
  "application": "worksuite-cloudpanel",
  "version": "1.65.0",
  "modules": [{ "key": "servers", "label": "Servers", "order": 20 }],
  "permissions": [
    { "name": "servers.view", "module": "servers", "action": "view", "label": "View servers & agents",
      "risk": "low", "constraints": ["all", "own_org", "assigned", "read"] },
    { "name": "ssh.connect.ssh", "module": "ssh", "action": "connect_ssh", "label": "External SSH", "risk": "high" }
  ],
  "role_templates": [
    { "key": "devops", "label": "DevOps Engineer", "kind": "template", "scope": "platform",
      "grants": { "servers.view": "all", "terminal": "all+approval" } }
  ],
  "deprecated": [{ "name": "old.perm", "alias_of": "new.perm" }]
}
```

**Rules**

- Names are stable `module.action` or `module.feature.action` strings. They are never reused after deprecation, and an alias keeps an old name working.
- New permissions are **denied by default** to every role except the app's system admin role.
- The registry records the version and diff. Template changes are queued for review, like Enterprise Server's `module_role_reviews`, and are never auto-granted.
- Each app's source of truth stays in its repo:
  - Panel: `config/rbac.php` + `config/iam.php`.
  - Enterprise Server: the PermissionManifests and RoleManifests.
  - The sync is generated from them, so nobody edits permissions in two places.
- The Panel's `config/iam.php` `placement` (module, action, label) is already this shape. Enterprise Server's `permissions:registry` command already generates a catalogue.

---

## 5. Phases and rollout order

| Phase | Scope | App(s) |
|---|---|---|
| **1 (this PR)** | Users & Teams overview, Role Manager, permission matrix, user details, and server-side guards: no escalation, last Super Admin, protected system roles. | Panel |
| 2 (slice 1 shipped in 1.67.0, see §9) | Panel: invite wizard (look up a OneAuth account first; §3), invitation statuses including expiry, revoke and failed delivery (§4), bulk actions, per-user Allow/Deny overrides (Enterprise Server's evaluation order), effective-permissions explainer, role revision history, export/import of a role as JSON. | Panel |
| 3 | worksuite-cloud: Permission Registry tables and the sync endpoint, customer app-role assignments, registry UI in Cloud Admin, change feed via the provisioning outbox. Panel and Enterprise Server push their catalogues read-only, with no enforcement change. | C, P, E |
| 4 | Assignments flow from OneAuth to apps. Panel first: staff are already provisioned, so this generalises `managed_by_wsc` from a role code to a role plus scopes. Then Enterprise Server: generalise SeatSync's owner/admin/member mapping, applied through `RoleAssignments` so `GrantCeiling` and `ChangeLog` still run. | P, E |
| 5 | Shared components move into `@worksuite/react`: UserManagementTable, PermissionMatrix, RoleManager, UserDetailsLayout, EffectivePermissionViewer, AuditTimeline. Then the rollout to the other apps, in this order: AI Studio, Downloads/Update Center, Developer Portal (staff-only apps already on the outbox), Mail, Desk, IoT, Finance admin, then the business apps that live inside Enterprise Server (CRM, HR, Payroll, POS, Inventory, …), which inherit from Enterprise Server. | all |
| 6 | Attention rules for IAM (§13): invite reminders, privileged user without MFA, inactive staff for 30 days, excessive permissions, temporary grants expiring. These build on the 1.64.0 Attention Center. | P, then C |

---

## 6. Owner decisions (D-list, with recommendations)

**Owner, 2026-12-02: "accept all" — D1–D10 accepted as recommended below.**

1. **D1: where the central registry lives.**
   - Recommend: worksuite-cloud (OneAuth / Cloud Admin) owns the catalogue and assignments, and apps keep deciding locally (§3).
   - Rejected: a new standalone authz service, which would mean another deploy and another single point of failure.
2. **D2: Cloud Admin SUPER_ADMIN implies Panel `super_admin`** (`IMPLIED_ROLES.panel`).
   - Recommend: stop the implication.
   - Give Panel Super Admin through an explicit app-access row instead, and keep implied access at most as `viewer`.
   - This is the likely source of the "Super Admin (7 people)" in the screenshot.
3. **D3: service accounts.**
   - Recommend: mark them as a separate principal type. Phase 1 already flags the `enterprise_service` role and `*.invalid` emails as "Service" in the UI and counts them separately.
   - Phase 2 should move them out of `memberships` into a `service_accounts` table that has an owner, a rotation date and no sign-in.
4. **D4: several roles per person.**
   - Recommend: yes, in phase 2/3, using union semantics (most permissive grant; approval kept if any role needs it).
   - Enterprise Server already does this. The Panel stores one role per membership today.
5. **D5: archived custom roles.**
   - Phase 1 behaviour: people who hold an archived role keep it, but it can't be given again or edited.
   - Alternative: block archiving while anyone holds the role, as delete does. Recommend keeping the phase 1 behaviour.
6. **D6: reach ranking for the escalation guard.**
   - Phase 1 treats `all` and `own_org` as the same reach, because cross-tenant power comes from a *platform* role's scope, and that is checked separately. `assigned` and `read` rank lower.
   - Recommend keeping this.
7. **D7: who may manage staff.**
   - Today only `super_admin`, plus `owner` within its own organisation, hold `users.manage`; Infrastructure Admin and DevOps can't manage people.
   - Recommend adding a "People admin" template (users.manage plus read-only operations) so day-to-day user admin doesn't need a Super Admin.
8. **D8: OneAuth-provisioned role changes and the last Super Admin.**
   - Today a OneAuth disable or role push can demote or suspend the Panel's last local Super Admin, because the provisioning path bypasses the new guard.
   - Recommend allowing it (revocation must win), but raising an attention case and keeping `php artisan` break-glass, mirroring Enterprise Server's `auth:break-glass`.
9. **D9: invitation lifetime.**
   - Panel: 14 days from `updated_at`, so any update restarts the clock.
   - OneAuth: 7 days.
   - Recommend 7 days everywhere, with an explicit `invite_expires_at` (phase 2).
10. **D10: Classic and Pro themes.**
    - The Panel has light/dark (the WorkSuite theme) but no Classic/Pro variant today.
    - Recommend that the shared components get the variant when they move to `@worksuite/react` (phase 5), rather than the Panel inventing one.

---

## 7. Security findings (§17), from the code only

Severity is a judgement. Findings marked **fixed** are fixed in this PR, with tests in `api/tests/Feature/IamUsersRolesTest.php`.

1. **High (fixed): a customer organisation owner could give a member a staff role.**
   - `PATCH /users/{id}` and `POST /users/invite` accepted any existing role. With `infra_admin`, `devops` or `viewer` (platform scope), the member would count as staff in `seesAllTenants()` and see every customer.
   - Now a platform role needs a platform actor. In addition, the actor's own role must cover the role's permissions, reach and approval.
2. **High (fixed): an owner could remove a Super Admin.**
   - `DELETE /users/{id}` skipped the "only a Super Admin can change a Super Admin" check that the other member actions had.
   - Now every member action refuses a target whose role reaches further than the actor's.
3. **Low (fixed): custom roles could drop an approval or widen a read grant.**
   - The "grant only what you hold" check compared names only. A staff custom role holding `users.manage` and an approval-gated terminal could create a role with terminal and no approval. Read-only logs could become full logs.
   - Only Super Admins and custom platform roles with `users.manage` can define roles, so the exposure was small.
   - Now reach and approval are compared too (`Rbac::uncovered`).
4. **Medium (fixed): no last-Super-Admin protection.**
   - Only the last *owner* was protected.
   - Now demoting, suspending or removing the last active Super Admin returns 409, and that includes removing yourself.
5. **Medium (open, D2): Super Admin sprawl.**
   - Every Cloud Admin SUPER_ADMIN is implicitly a Panel `super_admin` (`worksuite-cloud` `api/src/auth/staffApps.ts` `IMPLIED_ROLES`). The same applies to aistudio, updates and licenses.
   - The count therefore follows Cloud Admin's Super Admin count, and the Panel can't lower it locally: `managed_by_wsc` blocks local changes.
   - The code doesn't say how many there are. The production count was **not** queried.
6. **Medium (open, D3): a service account sits among humans.**
   - `enterprise_service` is a user with a membership in the staff organisation, and its API token lasts 365 days by default.
   - It shows and counts as a member. Its email is `cloud-admin-enterprise@service.invalid`.
   - Phase 1 labels it, but it should become its own principal type.
7. **Medium (fixed in 1.69.0): `seesAllTenants()` reads the *first* membership row.**
   - Now uses `User::roleName()`, the membership of the organisation the request acts in; `McpOAuthService::isPlatformStaff` too.
   - It takes the first row of any organisation (`Controller.php`), not the current one.
   - A person with both a staff membership and a customer membership could be treated as staff, or not, depending on row order.
   - Fix: use the current organisation's membership (phase 2; it touches every cross-tenant check, so it needs its own PR).
8. **Low (fixed in 1.69.1): an invited existing user is a member before accepting.**
   - Now `User::membership()` skips rows that still carry an invite hash, so a pending invitation gives no access, role or permissions (an Allow override alone grants nothing); the last-owner and last-Super-Admin guards count accepted members only (D21).
   - The membership is created `active` with an invite hash, and `User::membership()` ignores the hash.
   - An existing account can switch into the organisation before accepting.
   - Fix in phase 2, with the invitation statuses.
9. **Low (fixed in 1.69.0): invitation expiry uses `updated_at`.**
   - Now an explicit `invite_expires_at` (7 days), reset only by Resend; old rows were backfilled from `updated_at` + 14 days.
   - Any change, such as a role change, extends the link (`InviteController::membership`). See D9.
10. **Low (open): a role change for a OneAuth-managed user is refused locally, but provisioning has no guard.**
    - The provisioning path bypasses the role guards. See D8.
11. **Info: enforcement is server-side throughout the Panel.**
    - Checks run through route middleware and `Authorizer`. The UI hides or greys out controls only for convenience.
    - The Rbac cache lives for one request, and role writes call `flush()`, so no stale authorization cache survives a change.
12. **Info: duplicate accounts.**
    - The Panel links OneAuth staff by `wsc_sub`, else by email (case-insensitive). A pre-existing local account with the same email is adopted.
    - That is acceptable only because OneAuth emails are verified. Enterprise Server deliberately never auto-links.
    - Recommend a one-off report of Panel users with `managed_by_wsc = false` whose email matches a Cloud admin. Run it in phase 3, against a copy, not production.

---

## 8. Phase 1: what this PR builds (Panel 1.65.0)

**API**

The existing role backend was extended; there is no parallel model.

- `config/iam.php`: system and service roles, matrix actions, and the module placement of every permission. A permission added later without a placement still shows: module = first part of its name, action = the rest. The attention and approvals permissions from 1.64.0 therefore appear without changes.
- `App\Support\PermissionCatalog`: modules × actions, and the System/Template/Custom kind.
- `GET /permissions` returns the catalogue.
- `GET /roles` and `GET /roles/{name}` now include `kind`, `archived`, `service`, `members` and each permission's module and action.
- `POST /roles/{name}/archive` archives or restores a custom role. The new `roles.archived_at` column comes from migration `2026_12_10_090000`.
- `GET /users` gains `status=active|invited|suspended` and `search`.
- New: `GET /users/stats`, `GET /users/export` (CSV, formula-safe, audited) and `GET /users/{id}` (details).
- Guards:
  - `Rbac::uncovered` / `roleCovers`;
  - `UserController::guardAssignable` / `guardOutranks` / `guardLastOwner` (Super Admin);
  - `RoleController::sync` (reach and approval).
- Role changes and removals are now written to the audit log.

**Web**

- `pages/admin/iam/UsersTeams.tsx`:
  - stat cards and tabs (All, Active, Invitations, Suspended);
  - search, role filter and CSV export;
  - inline role change and the manage dialog (row actions unchanged).
- `pages/admin/iam/RoleManager.tsx`:
  - role list with type tabs, stat cards and badges;
  - new, duplicate, archive and delete;
  - the role page with the matrix, a "Reach & approval" panel and a sticky save bar;
  - system and template roles are read-only.
- `pages/admin/iam/PermissionMatrix.tsx`:
  - only the actions each module supports;
  - "N of M enabled", per-module tri-state, Select all / Clear, and a search box;
  - permissions the signed-in person lacks are greyed out (the server enforces it anyway).
- `pages/admin/iam/UserDetails.tsx`: Overview, Roles, Permissions, Apps, Security and Activity, with honest empty states.
- Navigation: Settings › Role Manager (`/admin/roles`). The old narrow Roles card and the `RoleEditor` modal are gone.

**Deferred to phase 2 or later**

- Invite wizard with OneAuth lookup.
- Invitation statuses.
- Overrides.
- Resource scopes.
- Several roles per person.
- Teams.
- Role revision history, import/export and compare.
- Bulk actions.
- The central registry (phase 3).

---

## 9. Phase 2, slice 1: overrides and Effective Permissions (Panel 1.67.0)

Phase 2 is too large for one pull request. This slice ships the authorization half (overrides, evaluation order,
Effective Permissions, the guards). The invitation half is listed under "Still to do in phase 2" below.

**Evaluation order** (`App\Support\Rbac::evaluate`, spec §12), per permission, for one person in one organisation:

1. **Platform restriction.** No active membership → nothing. Service accounts take their role only (an override row
   is ignored). A *role-only* permission (`config('iam.role_only')`: `ssh.super_access`, `enterprise.deploy`) is never
   added by an Allow.
2. **Organisation / app entitlement.** A person whose role is not a staff (`platform`) role can't be allowed a
   permission outside the *customer ceiling*: the union of what the customer roles (`rbac.customer_roles`: owner,
   developer, billing) hold. Role grants themselves are not cut (they were checked when the role was assigned), so
   existing custom roles behave exactly as before.
3. **Explicit Deny** → nothing, whatever the role says.
4. **Personal Allow** → the override's reach and approval (it replaces the role's grant for that permission).
5. **Role** → the role's grant.

Expired overrides (`expires_at` in the past) are ignored on read; there is no job.

**Where it's enforced.** `User::grant()` now returns the effective grant, so the `perm:` middleware, `Authorizer`,
`/me` (`permissions`), API-token ability validation, `SshAccessService::holderCan` (the grantee check) and the SSH and
Attention assignee pickers all see overrides. `Rbac` is bound `scoped` (one memo per request) and every override or
role write calls `flush()`. A Deny wins over a token's abilities, because the grant check runs first.

**Guards** (`UserController::override`, tests in `api/tests/Feature/IamOverridesTest.php`):

- never on yourself; never on someone whose *effective* access exceeds yours (`outranks`, which replaced the
  role-only `roleCovers` in every member action);
- an Allow must be covered by the actor's effective grants (same reach or narrower; approval kept where theirs needs
  it), and role creation and role assignment now measure the actor's effective permissions too;
- never on a service account; never an Allow for a role-only permission; never an Allow beyond the customer ceiling;
- an Allow for someone managed in WorkSuite Cloud is refused (a Deny is allowed: restricting is always safe);
- the last active, accepted Super Admin without a Deny of `users.manage` is protected from that Deny and from demotion,
  suspension and removal (409);
- reason required (3–300 characters) for Allow and Deny; every change goes to the hash-chained audit log as
  `users.permission_override` with from/to, reach, approval, expiry and reason.

**Web.** `pages/admin/iam/EffectivePermissions.tsx` replaces the read-only list on the member's Permissions tab:
counts, the evaluation order, search and a filter, per module rows with the role's grant, an Inherit / Allow / Deny
segmented control and the result with its reason. Allow and Deny open a drawer (reach, approval, expiry, reason).
The matrix's column list gained the spec's extended actions (they appear only when a module uses them).

### Still to do in phase 2

| Item | Notes |
|---|---|
| Invite wizard with OneAuth look-up (§3) | Needs a OneAuth admin look-up endpoint that doesn't allow enumeration (worksuite-cloud change). |
| Invitation statuses, `invite_expires_at` (D9: 7 days), revoke, failed delivery (§4) | Also fixes security findings 8 and 9 (§7). |
| Bulk actions on Users & Teams | Suspend, change role, remove, resend: each through the same guards. |
| Role revision history, export/import as JSON, compare (§5) | A `role_revisions` table written by `RoleController::sync`. |
| Overrides in the Users & Teams list and an "expiring overrides" attention rule | The rule belongs with phase 6. |
| `seesAllTenants()` reads the first membership (finding 7) | Own PR: it touches every cross-tenant check. |

### New owner decisions (phase 2)

| # | Question | Recommendation |
|---|---|---|
| D11 | Can the panel grant extra permissions to someone managed in WorkSuite Cloud? | **No; Deny only** (built). Grants come from OneAuth once phase 4 ships assignments; a local Deny is always safe and lets an admin react at once. |
| D12 | Which permissions are role-only? | `ssh.super_access` and `enterprise.deploy` (built, `config/iam.php` `role_only`). Add any future "break-glass" permission here. |
| D13 | Customer entitlement boundary | The union of the customer roles' permissions, applied to overrides only (built). Cutting existing role grants could silently remove access from custom roles in production, so it is left to the registry (phase 3). |
| D14 | Does a personal Allow with a narrower reach than the role narrow it? | **Yes** (built): the override replaces the role's grant for that permission, so "Allow, read only" is a way to narrow. A Deny removes it. |
| D15 | Should overrides need a second approver (like `+approval` role grants)? | Not now: the reason, the audit entry and the escalation guard cover it. Revisit with the Approval Center's approval types if the owner wants four-eyes on privileged Allows. |


## 10. Phase 2, the rest: invitations, bulk actions, role history (Panel 1.69.0)

**Shipped.**

- **Invitations (§4, D9).** `memberships` gains `invite_expires_at`, `invite_sent_at`, `invite_delivery` (sent/failed) and
  `invited_by`. A new invitation is valid 7 days; Resend issues a new link with a new 7 days; nothing else extends it.
  `present()` adds `invite_status` (pending, expired, failed), `invite_expires_at` and `invite_sent_at`. The list's
  `status=invited` no longer includes expired invitations; `status=expired` lists them; stats add `expired_invitations`.
  `InviteController` checks `invite_expires_at` (falling back to `updated_at` + 14 days for any row the backfill missed).
- **No duplicates.** Inviting someone already in the organisation, or with an open invitation, is a 409 that says which
  and what to do instead (resend or revoke). Only one membership per person per organisation, as before.
- **Revoke.** `POST /users/{id}/revoke-invite` deletes the unaccepted membership; the link stops working; audited as
  `users.invite_revoked`; the person can be invited again. Edit = the role select, which already worked on invitations.
- **Bulk.** `POST /users/bulk {action, ids[≤100], role?}`, actions `suspend`, `reactivate`, `role`, `resend_invite`,
  `revoke_invite`. Every row goes through the single action's own method (same outranks, last-owner, escalation and
  not-yourself guards) and comes back as `{id, ok, code?, message?}`; one `users.bulk` audit entry plus the per-row
  ones. `GET /users/export?ids=a,b` exports the selected rows. Bulk remove is deliberately not offered (D19).
- **Role revisions, export/import, compare (§5).** New `role_revisions` table: a full snapshot (label, scope,
  description, grants) after every create, import, update, archive, restore and delete of a custom role.
  `GET /roles/{name}/revisions` lists them newest first with added/removed/changed permissions.
  `GET /roles/{name}/export` returns `{format: "worksuite-cloudpanel-role", version: 1, role: {label, scope,
  description, permissions[]}}` (no ids or members). `POST /roles/import` creates a **new** custom role through
  `store()` (platform staff only, nobody grants more than they hold); unknown permissions are a 422, never dropped.
  Compare is in the browser (two `GET /roles/{name}`), listing only the permissions that differ.
- **Finding 7 fixed**, finding 9 fixed (see §7).
- **Web.** `iam/InviteWizard.tsx` (WizardShell: Identity → Access → Review, shows the link once, and says when the
  e-mail failed); Users & Teams gains the Expired tab, row selection with a bulk bar, a bulk role dialog and a per-row
  results dialog; Manage member shows the invitation state and Revoke; `iam/RoleTools.tsx` adds revision history (custom
  roles), Export, Import (Role Manager) and Compare (any role page).

### Still to do in phase 2

| Item | Notes |
|---|---|
| ~~OneAuth look-up in the invite wizard (§3)~~ | **Built in 1.71.0** behind `ONEAUTH_DIRECTORY_LOOKUP` (§11); real look-ups wait on D39. |
| ~~Finding 8: an invited existing user is a member before accepting~~ | **Fixed in 1.69.1** (D21): guards count accepted members only, then `User::membership()` skips unaccepted rows. Originally not fixed here on purpose. Making unaccepted memberships inert (`User::membership()` skipping rows with an invite hash) changes who counts for the last-Super-Admin and last-owner guards and breaks flows where an invited admin already acts. Needs its own PR with the guards counting accepted members only (D21). |
| "Awaiting approval" invitation state | Belongs with the Approval Center's approval types (D15). |
| Overrides in the Users & Teams list; "expiring overrides" and "invite reminder" attention rules | Phase 6. |
| Application filter on Users & Teams | Needs the app-access model from phase 4. |

### Owner decisions (phase 2, the rest): accepted 2026-12-03

The owner accepted D16–D22 as recommended on 2026-12-03 (D16 is in docs/ssh-access/PLAN.md).

| # | Question | Recommendation |
|---|---|---|
| D17 | OneAuth look-up for the invite wizard (built: worksuite-cloud 0.62.0 `POST /api/v1/directory/lookup`; Panel 1.71.0, §11) | worksuite-cloud adds `POST /admin/directory/lookup {email}` for authorised tenant admins only: exact e-mail match, only accounts already in that tenant's directory, returns name + avatar or "no match" (same response shape and timing either way), rate-limited and audited. No prefix search, so no enumeration. Until then the Panel invites by e-mail (built). |
| D18 | Does revoking an invitation keep a row? | **No**: the membership is deleted and the audit log keeps who, when and whom (built). A separate invitations table is only worth it if the owner wants a "revoked" list in the UI. |
| D19 | Bulk remove? | **Not offered** (built that way): removal stays one by one with the typed e-mail confirmation. Bulk suspend covers "cut access now". |
| D20 | Can an import overwrite an existing role? | **No** (built): import always creates a new custom role; to change one, compare and edit it by hand, which leaves a revision. |
| D21 | How to fix finding 8 | Count only accepted members in the last-owner / last-Super-Admin guards, then have `User::membership()` skip unaccepted rows. Own PR. |
| D22 | How long do role revisions live? | For ever, like the audit log (owner rule 2026-11-30); they are small. |

---

## 11. Invite wizard: OneAuth directory look-up (1.71.0)

Owner decisions D17 (look-up) and D25 (accepted: the Panel stores each organisation's OneAuth organisation id and
sends it as `tenant_id`). OneAuth side: worksuite-cloud 0.62.0, `api/src/routes/cloud/directory.ts`, live and switched
on.

### How Panel people sign in today (read 2026-12-03)

| Sign-in | Client | Token kept? | Can call the look-up? |
|---|---|---|---|
| Password, passkey, Google/GitHub/Microsoft/OIDC | none at OneAuth | no | no |
| Staff "WorkSuite Cloud" (`WscStaffSso`, `WSC_OIDC_*`) | `staff-panel`, confidential, staff audience | no (id_token only) | **no**: OneAuth answers 403 `STAFF_TOKEN` to any staff token |
| "WorkSuite account" (`OneAuthSignIn`, `ONEAUTH_*`, off by default) | `cloudpanel-web`, **public** PKCE, issuer `https://auth.worksuitecloud.com/t/worksuite`, scopes `openid email profile` | it was thrown away after the id_token check | **no** as configured: OneAuth wants a first-party **confidential** client with `wsc_orgs` |

The Panel's own session is a Sanctum token (`access_tokens`). It never held a customer OneAuth access token before
1.71.0, and there is no OneAuth service credential in the Panel (and there should not be: OneAuth requires the
person's own token on purpose).

### Design (least privilege)

- **Whose token.** The signed-in admin's own OneAuth access token, from their "WorkSuite account" sign-in. No service
  account, no staff override, nothing OneAuth would have to loosen. The Panel can never look up more than the person
  could look up in OneAuth themselves.
- **When it is kept.** Only when the sign-in can use it: `ONEAUTH_CLIENT_SECRET` set (confidential), `wsc_orgs` in
  `ONEAUTH_SCOPES`, the token response did not drop `wsc_orgs`, and the token has OneAuth's opaque shape.
  It is stored **encrypted** (`encrypted` cast) on the one `access_tokens` row that sign-in created
  (`oneauth_access_token`, `oneauth_token_expires_at` = `expires_in`, 60 s – 24 h), hidden from every serialisation.
  It is carried through the two-factor step inside the encrypted, 5-minute ticket. It goes with the session (sign-out,
  "sign out other sessions", suspension, removal); a 401 from OneAuth clears it. No refresh token is kept: when it
  expires the person signs in again.
- **Which organisation.** `organizations.oneauth_org_id` (D25; digits, unique). Set by staff on the customer page or
  with `php artisan iam:oneauth-org <org> <id>` (`--clear`; no arguments lists the unlinked organisations). Audited as
  `customer.oneauth_org_linked`.
- **Endpoints** (`users.manage`, the invite permission):
  - `GET /api/v1/users/directory-lookup` → `{available: true}` or `{available: false, reason, message}` with reason
    `off`, `not_configured`, `no_org_link` or `signin_required`.
  - `POST /api/v1/users/directory-lookup {email}` → `{available, match, user: {name} | null, existing: member |
    invited | null}`. A member or open invitation of this organisation is answered locally without calling OneAuth
    (the admin can already see both lists). OneAuth's `id` and `avatar_url` are not passed on.
  - OneAuth 401 → `signin_expired` (token dropped); 403 `NOT_TENANT_ADMIN` → `not_admin`; other 403s → `not_allowed`;
    404 → `off`; 5xx or unreachable → `unreachable`; 429 → HTTP 429 with OneAuth's `Retry-After` (also
    `error.retry_after`).
  - The Panel's own budget, checked first: 20 per person and 100 per organisation per 10 minutes
    (`ONEAUTH_DIRECTORY_PER_USER` / `_PER_ORG`), below OneAuth's 30 / 120, plus `throttle:30,1` on the route.
  - Audit: `users.directory_lookup` with `email_ref` (HMAC-SHA256 of the address with the app key, 32 hex), `result`
    and `tenant_id`. Never the address, never the token.
- **No enumeration added.** Exact address only (OneAuth), no caching of answers, the only extra signal is "already a
  member / invited here", which `users.manage` already lists.
- **No duplicates.** The look-up blocks Continue for a member or open invitation; `UserController::invite` still
  refuses both, and a race between two invites now hits the `(organization_id, user_id)` unique key and answers 409.
- **Web.** The Identity step has **Look up in WorkSuite** when `available`; the answer shows the name (and fills an
  empty Name) or "No WorkSuite account found; they'll register through the invitation". When unavailable it says why
  and the invite-by-e-mail path is unchanged.

Note: OneAuth matches only accounts that are already ACTIVE members of that OneAuth organisation, so "no account found"
also covers a person with a WorkSuite account outside the organisation. The invitation handles both the same way.

### The gap that blocks real look-ups

Nothing works in production until D39 is done: today's `cloudpanel-web` client is public, does not ask for
`wsc_orgs`, and the "WorkSuite account" sign-in is off by default. `ONEAUTH_DIRECTORY_LOOKUP` stays `false` until then,
and the wizard says "not set up" (reason `not_configured`) if someone turns it on early.

### New owner decisions

| # | Question | Recommendation |
|---|---|---|
| D39 (accepted 2026-12-03) | How does the Panel get a token OneAuth's look-up accepts? | Register `cloudpanel-web` in worksuite-cloud's `wscloud_oauth_clients` as **first-party, CONFIDENTIAL**, allowed scope `wsc_orgs`, on the issuer whose `/token` the `/api/v1` look-up reads (`https://auth.worksuitecloud.com`; the `/t/worksuite` issuer in the Panel's default is not served by worksuite-cloud main, so check it). Then on the Panel: `ONEAUTH_ISSUER=https://auth.worksuitecloud.com`, `ONEAUTH_CLIENT_SECRET=<secret>`, `ONEAUTH_SCOPES="openid email profile wsc_orgs"`, `ONEAUTH_SIGNIN_ENABLED=true`, then `ONEAUTH_DIRECTORY_LOOKUP=true`. Do not relax OneAuth's caller rules instead. |
| D40 (accepted 2026-12-03) | Should staff (staff SSO, or staff acting in a customer organisation) be able to look people up? | **No.** OneAuth refuses staff tokens on purpose; staff invite by e-mail. No service credential or staff bypass. |
| D41 (accepted 2026-12-03) | How to backfill `oneauth_org_id`? | By hand for now (`php artisan iam:oneauth-org` lists the unlinked ones; staff take the id from Cloud Admin). Follow-up once D39 is live: at a "WorkSuite account" sign-in, read the `wsc_orgs` claim and, when an owner of an unlinked Panel organisation is OWNER of exactly one OneAuth organisation, *offer* the link for staff to confirm. Never link automatically by name. |
| D42 (accepted 2026-12-03) | Who may set the link? | **Staff only** (customer page, artisan). A wrong id only gives 403s (OneAuth checks the caller administers it), but the link is account data. Revisit letting an owner pick from their own `wsc_orgs` list after D41. |
| D43 (accepted 2026-12-03) | Keep a refresh token so the look-up survives the OneAuth access token's expiry? | **No.** Access token only, on one session, encrypted; when it expires the person signs in again. A stored refresh token would be a long-lived credential for little gain. |
| D44 (accepted 2026-12-03) | Show avatars? | When OneAuth starts returning `avatar_url` (null today), show it from OneAuth's own host only, never proxied or stored. Until then name only. |

