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
- **Plans and payments:** Store module TBD (inventory), Finance product `cloudpanel` (C9 cut-over behind
  `FINANCE_BILLING`, default off), events: TBD (inventory); app-owned Stripe/PayPal providers still present (roadmap `COMMERCE-STORE-FINANCE`)
- **Version / changelog / roadmap:** `release.config.json`, `CHANGELOG.md`, `roadmap.yaml` → `docs/roadmap.md`
- **Test gate:** `node tools/wsrel/wsrel.mjs gate` (checks: unit, integration, e2e, build, lint, typecheck, standards,
  deps_audit, secret_scan)
- **Run locally:** `cd web && npm ci && npm run dev` (API on :8000, see `e2e/README.md` for the full stack)
- **Dev copy:** `https://cloudpanel.worksuitecloud.cc` (TBD (inventory): not confirmed)
- **Deploy:** from `main`, with `scripts/release.sh` and the existing deploy pipeline, after a passed gate
- **App-specific rules:** `web/scripts/check-shell.mjs` keeps the app on the shared AppShell. The full-stack suite in
  `e2e/` (real API, agent and Docker) is separate from the gate's mocked Playwright suite in `web/e2e-ui/`.
