# WorkSuite auth kit

The components OneAuth's sign-in pages are built from. They are exportable to any WorkSuite app that still has to draw a local page, usually the break-glass admin login.

Every app signs people in through WorkSuite OneAuth (`https://auth.worksuitecloud.com`). An app keeps a page of its own only while it is the break-glass path, and that page should look like OneAuth's. This folder makes that a matter of importing, not redrawing.

- **React 19 + Tailwind v4.** No Next.js, no data fetching, no `@/` imports, no product copy beyond defaults you can override.
- **The look is variables only.** `tokens.css` defines them under `.ws-auth`, so importing it changes nothing outside an auth page.
- **Light and dark.** The theme follows the system unless `<html data-theme>` says otherwise (localStorage key `ws-theme`, the contract the site, the portal and the apps already share).
- **Responsive and accessible.** Works down to 360 px. Motion stops under `prefers-reduced-motion`. Text pairs pass WCAG AA (the figures are in `tokens.css`).

| Component | What it is |
|---|---|
| `AuthLayout` | The frame: brand panel (≥ lg), header (logo, back link, `ThemeSwitch`), the `AuthCard`, legal `AuthFooter`. Props: `back`, `wide`, `aside`, `panel`, `legal`, `homeHref`, `notice`, `showPanel` |
| `AuthCard`, `AuthBrandPanel`, `AuthFooter` | The pieces, for a custom frame |
| `AppBrandHeader` | "to continue to <App>": icon or initial, name, organisation or host, accent edge. Takes OneAuth's own answer for the client (`/api/v1/flow/client`, G11); accents must be `#rrggbb`, icons https |
| `AuthTitle`, `Small`, `TextLink` / `linkCls` | Heading + subline, small print, links |
| `Field`, `PasswordField` (Show/Hide, `meter` for new passwords), `StrengthMeter`, `Checkbox` | Inputs. Names, types and autocomplete are yours: the kit never changes a form contract |
| `OtpInput` | Six boxes that act as one field: paste, autofill (`one-time-code`), arrows, Backspace; `onComplete` |
| `Button` (`primary`, `teal`, `outline`, `ghost`; `busy` → spinner + aria-busy), `Spinner`, `Divider` | Buttons |
| `SocialButtons`, `PasskeyButton` | Provider links (full navigation) and the WebAuthn button |
| `Alert` (`error` = role=alert, others role=status; `detail` for code · request id) | Messages |
| `StepProgress`, `Stepper`, `StepPanel`, `BackButton`, `AccountChip`, `AccountChooser` | Stepped flows |
| `ThemeSwitch` | Light/dark toggle (same storage key as the site) |
| `passwordStrength`, `safeAccent`, `safeIcon` | Pure helpers |

## Using it in another app

1. Copy this folder into the app, for example `src/vendor/worksuite-auth/`. Vendoring keeps every app's build independent. Copy again when OneAuth's changes; the files have no build step.
2. Import the tokens next to the app's Tailwind entry and let Tailwind see the classes:

   ```css
   @import "tailwindcss";
   @import "./vendor/worksuite-auth/tokens.css";
   @source "./vendor/worksuite-auth";
   ```

3. Draw the break-glass page with the kit. Keep the app's own endpoint, field names and CSRF token exactly as they are:

   ```tsx
   import { AuthLayout, AuthTitle, Field, PasswordField, Button, Alert, Divider } from './vendor/worksuite-auth';

   export function BreakGlassLogin({ error, csrf }: { error?: string; csrf: string }) {
     const [pw, setPw] = useState('');
     return (
       <main>
         <AuthLayout back={null} panel={{ eyebrow: 'WorkSuite ID', headline: 'Sign in to CloudPanel', body: 'Use your WorkSuite ID. The password form below is for the break-glass account only.' }}>
           <a className="…" href="/auth/oneauth/start">Continue with WorkSuite ID</a>
           <Divider>break-glass</Divider>
           <form method="post" action="/login">
             <input type="hidden" name="_csrf" value={csrf} />
             {error && <Alert tone="error">{error}</Alert>}
             <Field id="email" name="email" label="Email" type="email" autoComplete="username" />
             <PasswordField id="password" name="password" label="Password" value={pw} onChange={setPw} autoComplete="current-password" />
             <Button>Sign in</Button>
           </form>
         </AuthLayout>
       </main>
     );
   }
   ```

4. Use one button wording everywhere: **"Continue with WorkSuite ID"**.
5. Apps without Tailwind (worksuite-com) or without React (Office/SolidJS, Mobile/React Native) take `tokens.css`, or its values, only.

OneAuth's own server-rendered pages (consent, device, expired, signing out) wear the same tokens through `api/src/auth/pageTheme.ts`. Keep the two in step when a colour changes.

## Tests

- `npm run test:unit`: component tests (vitest + Testing Library).
- `npm run test:e2e:auth`: the flows against a real OneAuth on a scratch database. See `e2e/auth/README.md`.
