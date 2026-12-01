# Docker Manager Portal — web

React 19 + TypeScript + Vite + Tailwind CSS v4 (`@tailwindcss/vite`), react-router 7, TanStack Query 5.
Admin portal at `/admin`, customer panel at `/app`, both in the shared WorkSuite frame (`@worksuite/admin-shell`, vendored in `vendor/`). Contract: `../docs/API.md`.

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
- `src/shell/AppShell.tsx` — the `ShellFrame` both layouts use (launcher, bell, theme, user menu, search); `src/shell/nav.ts` — their rail sections.
- `src/pages/admin/*`, `src/pages/app/*`, `src/pages/auth/*`.

Themes: CSS variables on `:root` / `.dark` mapped to Tailwind tokens; the shell's `ThemeButton` flips `.dark` (`classThemeAdapter('dmp.theme')`).
To upgrade the shell: replace the `.tgz` in `vendor/`, change the `file:` path in package.json and run `npm install`.
Role routing: `owner|developer|billing` land on `/app`, others on `/admin`.
