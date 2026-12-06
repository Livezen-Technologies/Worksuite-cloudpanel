# WorkSuite CloudPanel: introduction

This app follows the **WorkSuite global introduction**:
https://github.com/Livezen-Technologies/Worksuite-UI/blob/main/INTRODUCTION.md
(UI kit, theme, layout, billing card, components, OneAuth, language, accessibility, versioning, test gate).
Read it first. This file only adds what is specific to this app.

- **What it is:** hosting control panel. Customers use the portal (`/app`, "My Cloud") to host apps, domains, email,
  files and backups; Livezen staff run the fleet from the admin area (`/admin`).
- **Stack:** Laravel API (`api/`), Go agent (`agent/`), React + Vite web app (`web/`) on `@worksuite/react` 0.3.0
- **WorkSuite UI version:** 0.3.0 (vendored in `web/vendor/worksuite-ui/`)
- **Area badge:** Console (`/app`) and Admin (`/admin`)   **Settings page:** `/app/account` (portal), `/admin/settings` (admin)
  **Billing card source:** `GET /app/billing` (portal); none in the staff console
- **Sign-in:** app-owned today (`/login`, `/register`, MFA, passkeys, plus WorkSuite SSO callbacks). Moving it to OneAuth
  is on the roadmap (`CP-ONEAUTH`); until then it is an exception to the global rule.
- **Version / changelog / roadmap:** `release.config.json` (`VERSION`, `web/package.json`), `CHANGELOG.md`,
  `roadmap.yaml` → `docs/roadmap.md`, `releases/`
- **Test gate:** `node tools/wsrel/wsrel.mjs gate` (checks: unit, integration, e2e, build, lint, typecheck, standards,
  deps_audit, secret_scan; visual optional)
- **Run locally:** `cd web && npm ci && npm run dev` (API on :8000, see `e2e/README.md` for the full stack)
- **Deploy:** from `main`, with `scripts/release.sh` and the existing deploy pipeline, after a passed gate
- **App-specific rules:** `web/scripts/check-shell.mjs` keeps the app on the shared AppShell (no admin-shell, no local
  header/launcher/theme). The full-stack suite in `e2e/` (real API, agent and Docker) is separate from the gate's
  mocked Playwright suite in `web/e2e-ui/`.
