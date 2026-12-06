# SSO-ONEAUTH: CloudPanel sign-in through OneAuth

Builds on SSO Phase B ([`sso-phase-b.md`](sso-phase-b.md)); it reuses Phase B's switches and adds one for the browser
session. **Deploying this changes nothing**: every setting defaults to the behaviour before. All settings live in
`/opt/worksuite-cloudpanel/api/.env`, are read through `config/services.php`, and need
`cd /opt/worksuite-cloudpanel/api && php artisan config:cache` (and an API restart as for a deploy) after a change.

## Settings

| Setting | Values | Production default | DEV target |
|---|---|---|---|
| `WSC_SSO_POLICY` (Phase B) | `local`, `oneauth_optional`, `oneauth_preferred`, `oneauth_required` | `oneauth_optional` | `oneauth_required` |
| `WSC_SSO_BREAKGLASS` (Phase B) | comma list of emails | empty (off) | one super admin's email, only while testing the emergency path |
| `APP_LOCAL_2FA` (Phase B) | `always`, `when_idp_lacks_mfa` | `always` | `when_idp_lacks_mfa` |
| `WSC_OIDC_ISSUER` (Phase B) | issuer URL | unchanged | `https://auth.worksuitecloud.cc` |
| `PANEL_SESSION_COOKIE` (new) | `off`, `on` | `off` | `on` |
| `PANEL_SESSION_COOKIE_SECURE` (new) | `true`, `false` | `true` | `true` (only a plain-http local stack uses `false`) |

An unknown `PANEL_SESSION_COOKIE` value means `off` and logs a warning.

## Session in the browser (BFF)

- `off` (today): sign-in answers carry the panel session token; the SPA keeps it in `localStorage` (`dmp.token`) and,
  while staff act as a customer, the staff token in `sessionStorage` (`dmp.staff-token`).
- `on`: sign-in answers (password, passkey, WorkSuite Cloud callback, sign-in apps, register) carry
  `session: "cookie"` and no token. The token is set in `panel_session`: httpOnly, Secure, SameSite=Lax, path `/api`,
  30 days (the token's own lifetime). The API turns the cookie into the bearer header (`SessionCookieAuth`); a request
  with its own `Authorization` header (API tokens, MCP clients) is untouched. CSRF: POST/PATCH/PUT/DELETE riding on the
  cookie need `X-Requested-With: XMLHttpRequest` and, when the browser sends one, a same-origin `Origin`; otherwise 403.
  `panel_signed_in=1` (not httpOnly, no secret) tells the SPA to ask `/me` on load. Sign-out clears all three.
- Support sessions (CUS-3) under `on`: the staff member's own token waits in the httpOnly `panel_staff_session`
  cookie (60 minutes, like the support session) and is put back by sign-out of the support session, only when it is
  still that staff member's valid token. The page remembers only the return path.
- The OneAuth access token was already server-side (encrypted on the session row) and still never reaches the page.

Browser-storage scan findings: `web/src/api/client.ts` = the panel API bearer token in `localStorage` (gone under
`on`); `web/src/lib/impersonation.ts` = the staff bearer token in `sessionStorage` during a support session (gone under
`on`); `web/src/lib/wscAuto.ts` = no token: flags only (`wsc_silent_tried`, `wsc_signed_out`) and the same-origin
return path `wsc_next`.

## Staff sign-in policy and the one emergency path

`WSC_SSO_POLICY` works as in Phase B. Under `oneauth_required` there is now exactly **one** emergency path:

- **Break-glass** = password (plus the panel's own 2FA or passkey) for the emails in `WSC_SSO_BREAKGLASS`. Empty =
  off (the default). Every such sign-in is audited as `auth.breakglass_used` and `auth.login` with `breakglass: true`
  (Admin → Audit log). Who: at least one super admin, named by the owner. Enable: add the email, `config:cache`;
  disable: empty it, `config:cache`.
- Removed under `oneauth_required`: the second path where platform staff who were never linked to OneAuth
  (`wsc_sub` empty) kept password sign-in. They now sign in with WorkSuite Cloud (that links them) or are on the list.
- Organisation-level "require a sign-in app" (SSO-POL) keeps its owner/super-admin exemption; it is a customer
  organisation setting, not a staff path.

## Hosting customers (remaining, owner decision)

Customer accounts (no platform role) keep their own sign-in under every `WSC_SSO_POLICY` value: password, MFA,
passkeys, password reset, sign-up, and "Sign in with your WorkSuite account" through the customer client
`cloudpanel-web` (`ONEAUTH_*`, D17), which has no policy switch of its own. Making customers OneAuth-only (link step,
then hiding sign-up and passwords) waits for the owner's decision.

## Launcher

Customers: `GET /api/v1/app/worksuite/apps` already forwards the session's server-held OneAuth token to
`me/apps`; on any error the launcher shows only "Applications could not be loaded". Staff sessions keep no OneAuth
access token (the staff flow keeps only the verified id_token claims), so the staff launcher stays on the public
staff feed. Forwarding for staff is remaining work.

## DEV (`staff-panel` on DEV OneAuth)

```
WSC_OIDC_ISSUER=https://auth.worksuitecloud.cc
WSC_OIDC_CLIENT_ID=staff-panel
WSC_OIDC_CLIENT_SECRET=<from the 0600 file on the dev box>
WSC_OIDC_REDIRECT_URI=https://cloudpanel.worksuitecloud.cc/auth/wsc/callback
WSC_SSO_POLICY=oneauth_required
APP_LOCAL_2FA=when_idp_lacks_mfa
PANEL_SESSION_COOKIE=on
```

then `php artisan config:cache`. Client registration: redirect URI as above, initiate-login
`https://cloudpanel.worksuitecloud.cc/api/v1/auth/wsc/start`, back-channel logout
`https://cloudpanel.worksuitecloud.cc/api/v1/auth/wsc/backchannel-logout`, post-logout
`https://cloudpanel.worksuitecloud.cc/login`, scopes `openid email profile` (staff claims `wsc_staff`,
`wsc_app_role`), confidential, PKCE S256 required, first-party. The dev host is the one INTRODUCTION.md lists; confirm
it before registering.

## Rollback

Put the changed env line back and run `php artisan config:cache`. With `PANEL_SESSION_COOKIE=off` the cookie is
ignored and everyone signs in again once (the SPA has no token in storage).
