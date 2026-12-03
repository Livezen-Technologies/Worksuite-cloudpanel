# Docker Manager Portal — web

React 19 + TypeScript + Vite + Tailwind CSS v4 (`@tailwindcss/vite`), react-router 7, TanStack Query 5.
Admin portal at `/admin` (six-section sidebar), customer panel at `/app` (6-item sidebar). Contract: `../docs/API.md`.

## Scripts
```
npm install
npm run dev      # http://localhost:5173, proxies /api -> http://localhost:8000
npm run build    # type-check + production bundle in dist/
npm run lint     # tsc --noEmit
npm test         # vitest + Testing Library
```
`VITE_API_URL` (optional) sets an absolute API origin; requests go to `${VITE_API_URL}/api/v1`.

## Layout
- `src/api/client.ts` — fetch wrapper: bearer token, `Idempotency-Key` on every POST (reused on network retry), `ApiError` from the `{error:{code,message,fields,request_id}}` envelope, 401 → sign-out.
- `src/api/hooks.ts` — `useList`, `useOne`, `useJob` (polls `GET /jobs/{id}`), `useAction` (mutation + toast + job tracking).
- `src/api/jobs.tsx` — Activity dock: every 202 `job_id` shows a live stages timeline.
- `src/components/` — StatTile, Badge (always a word), Card, DataTable, Drawer/Modal/ConfirmDialog (typed confirmation), Toasts, Tabs, StepWizard, CommandPalette (Ctrl/⌘K → `/search`), SVG charts, LogView, Terminal, CodeEditor.
- `src/pages/admin/*`, `src/pages/app/*`, `src/pages/auth/*`.

## Layout
The root layouts of `/admin` and `/app` are the WorkSuite admin layout, `@worksuite/admin-shell` 0.1.11 (`ShellFrame`, from
the tarball in `vendor/`): dark top bar with the launcher, "Go to a screen…", theme and user menu; labelled icon rail,
section menu and phone drawer. See `../docs/worksuite-integration.md`.
Sign-in goes through WorkSuite OneAuth (code + PKCE, `/auth/callback`, `src/lib/worksuite.ts`); local sign-in is the
break-glass path.

Two-factor setup (customer Account → Turn on) is WorkSuite UI's `TwoFactorSetup` wizard, from the tarballs in
`vendor/worksuite-ui/` (see its README), wrapped in `src/components/TwoFactorSetupDialog.tsx` and loaded on demand.

Themes: CSS variables on `:root` / `.dark` mapped to Tailwind tokens; the shell's theme button toggles `.dark`
(stored in localStorage `dmp.theme`).
Role routing: `owner|developer|billing` land on `/app`, others on `/admin`.
