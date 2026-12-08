# WorkSuite CloudPanel: introduction

This app follows the **WorkSuite global introduction**:
https://github.com/Livezen-Technologies/Worksuite-UI/blob/main/INTRODUCTION.md
(UI kit, theme, layout, billing card, components, one OneAuth login, launcher from Cloud Admin, Store + Finance
payments, language, accessibility, versioning, test gate, dev server).
Read it first. This file only adds what is specific to this app.

- **What it is:** hosting control panel. Customers use the portal (`/app`, "My Cloud") to host apps, domains, email,
  files and backups; Livezen staff run the fleet from the admin area (`/admin`).
- **Stack:** Laravel API (`api/`), Go agent (`agent/`), React + Vite web app (`web/`) on `@worksuite/react` 0.3.0
- **WorkSuite UI version:** 0.3.0 (vendored in `web/vendor/worksuite-ui/`)
- **Area badge:** Console (`/app`) and Admin (`/admin`)   **Settings page:** `/app/account` (portal), `/admin/settings` (admin)   **Billing card source:** `GET /app/billing` (portal); none (staff)
- **Sign-in:** not yet OneAuth only (roadmap `SSO-ONEAUTH`): app-owned `/login`, `/register`, password reset, MFA and
  passkeys, plus OneAuth sign-in. Customer client `cloudpanel-web` (`ONEAUTH_CLIENT_ID` default), staff/admin client
  TBD (inventory) (`WSC_OIDC_CLIENT_ID`), panel bearer session (server-side token table); emergency admin path: TBD (inventory)
- **Launcher:** managed in Cloud Admin; this app only displays it. Customers: per-person feed via
  `GET /api/v1/app/worksuite/apps` (WorkSuite Account me/apps with the stored OneAuth token, server-side); staff: the staff feed
- **Plans and payments (commerce rule):** plans small/standard/pro are Store products in Cloud Admin (module
  `worksuite_app`, app code `cloudpanel`); checkout and every payment in WorkSuite Finance (product `cloudpanel`,
  `FINANCE_BILLING` default `on`). Cloud Admin calls `POST /api/v1/service/plans` (Bearer `CLOUDPANEL_STORE_API_TOKEN`)
  to activate/renew/suspend/unsuspend/cancel the plan entitlement (`store_entitlements`). Billing tab: "Manage plan" →
  Account › Store, invoices → Finance. Metering = usage counters only (usage billing: owner decision). Old in-panel
  invoicing + Stripe/PayPal only with `CLOUDPANEL_LEGACY_BILLING=true` (default off, deprecated)
- **Version / changelog / roadmap:** `release.config.json`, `CHANGELOG.md`, `roadmap.yaml` → `docs/roadmap.md`
- **Test gate:** `node tools/wsrel/wsrel.mjs gate` (checks: unit, integration, e2e, build, lint, typecheck, standards,
  deps_audit, secret_scan, security)
- **Security tests** (`security` check, required; `node tools/wsrel/wsrel.mjs gate --only security`):
  `api/tests/Security/` (PHPUnit, in-process, OneAuth faked): every route is authenticated (Sanctum, agent, partner,
  relay secret, signed URL) or on the test's named PUBLIC allow-list, every user API route answers 401 without a
  token, agent/partner/relay credentials, signed URLs, cross-tenant GET/PATCH/DELETE on servers, viewer role and
  limited token abilities, logout revokes the token, forged tokens, password login rate limit and MFA, no account
  enumeration, OneAuth state + nonce + PKCE S256, forged state, alg none / HS256 id_tokens, launcher start open
  redirect, SQLi on search/filter/sort/paging/ids, XSS as JSON, CRLF, CORS, security headers, no stack traces, no
  secrets in /me. `web/src/security/` (Vitest): `safeNext` open-redirect cases, token storage (expected-fail
  SECURITY until the SSO branch lands). Public routes: see `PUBLIC` in `api/tests/Security/SecurityGateTest.php`
  (auth endpoints under throttle:auth, signed webhooks/URLs, share and invite tokens, hooks, agent bootstrap, MCP OAuth).
- **Run locally:** `cd web && npm ci && npm run dev` (API on :8000, see `e2e/README.md` for the full stack)
- **Dev copy:** `https://cloudpanel.worksuitecloud.cc` (TBD (inventory): not confirmed)
- **Deploy:** from `main`, with `scripts/release.sh` and the existing deploy pipeline, after a passed gate
- **App-specific rules:** `web/scripts/check-shell.mjs` keeps the app on the shared AppShell. The full-stack suite in
  `e2e/` (real API, agent and Docker) is separate from the gate's mocked Playwright suite in `web/e2e-ui/`.
