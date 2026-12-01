# WorkSuite integration

CloudPanel (registry app id `cloudpanel`) follows the WorkSuite integration standard: the shared WorkSuite UI shell,
sign-in through WorkSuite OneAuth, and an API that accepts OneAuth access tokens and WorkSuite API Manager identity
assertions.

## Shared UI (WorkSuite UI)

WorkSuite UI is not on a package registry yet, so the web app vendors its standalone bundle:

| File | Purpose |
| --- | --- |
| `web/public/worksuite-ui/worksuite-ui.iife.js`, `worksuite-ui.css` | Custom elements `<ws-app-header>`, `<ws-app-sidebar>`, `<ws-app-launcher>` and the OneAuth client (`window.WorkSuiteUI.client`) |
| `web/public/worksuite-ui/WORKSUITE_UI_VERSION` | The Worksuite-UI commit the files were built from |
| `web/scripts/sync-worksuite-ui.sh` | Update in one command, from a Worksuite-UI checkout next to this repository (`WORKSUITE_UI_DIR`, `WORKSUITE_UI_REF`) |

`web/index.html` configures it:

```html
<meta name="worksuite-config" content='{"appId":"cloudpanel","issuer":"https://auth.worksuitecloud.com","clientId":"cloudpanel-web"}'>
<link rel="stylesheet" href="/worksuite-ui/worksuite-ui.css">
<script src="/worksuite-ui/worksuite-ui.iife.js" data-no-auth defer></script>
```

`web/src/components/Shell.tsx` (the root layout of `/admin` and `/app`) renders `<ws-app-header app-name="CloudPanel">` and
`<ws-app-sidebar nav='[…]'>`: the app launcher, global search, organisation switcher, notifications, help, theme and user
menu are WorkSuite's, the same in every app. Sidebar icons are `navIcons` names from `@worksuite/icons`
(`wsIcon` in `AdminLayout.tsx` / `PanelLayout.tsx`); the panel's own icons are Lucide too. Panel colours (`--bg`, `--card`,
`--text`, `--muted`, `--line`, `--accent`…) resolve to WorkSuite UI tokens when the bundle is loaded. The panel keeps its
own Ctrl/⌘K command palette (panel search), the mobile drawer and the sidebar footer (plan usage, agent status, sign-out).

`data-no-auth` keeps the bundle from redirecting by itself: the panel decides, because it still has a break-glass local
sign-in (below).

## Sign-in (OneAuth)

- Register an OAuth client `cloudpanel-web` (public, PKCE) in OneAuth with redirect URI `https://<panel>/auth/callback`
  and post-logout URI `https://<panel>/login`, allowed to request the `cloudpanel` API audience.
- "Sign in with WorkSuite" runs authorization code + PKCE (S256) through WorkSuite UI's client; `/auth/callback` completes
  it. Tokens stay in the tab's session storage and are refreshed by the client. Sign-out of a OneAuth session is global
  (OneAuth RP-initiated logout).
- "Create an account" opens OneAuth registration (`prompt=create`).

### Break-glass / local accounts

Email + password (+ TOTP or passkey), passwordless passkeys and self-registration remain, as the break-glass path and for
the demo/e2e data in `api/README.md`. Set `LOCAL_LOGIN_ENABLED=false` once OneAuth is live: the endpoints answer 403 and
the sign-in page goes straight to OneAuth. Existing panel API tokens (Sanctum) keep working either way.

## API: OneAuth access tokens

With `ONEAUTH_ENABLED=true`, `Authorization: Bearer <jwt>` is verified per OneAuth's contract (`worksuite_auth`
`docs/api-contract.md` §1): header `typ: at+jwt`, RS256/ES256 signature from `<iss>/oauth/jwks` (cached 1 h, refetched once
on an unknown `kid`), `iss` one of `ONEAUTH_ISSUERS` (default `https://auth.worksuitecloud.com/t/*`, every per-tenant
issuer), `aud` containing `ONEAUTH_AUDIENCE` (default `cloudpanel`), `exp`/`nbf` (30 s leeway), `sub` and `tenant_id`.
Anything else that is not a JWT falls through to Sanctum.

Mapping (`api/app/Support/WorkSuite/WorkSuiteAuthenticator.php`):

| Claim | CloudPanel |
| --- | --- |
| `tenant_id` | `organizations.oneauth_tenant_id` (`php artisan worksuite:link-organization <org id or slug> <tenant_id>`) |
| `sub` | `users.oneauth_subject`; on first sign-in an unlinked member of that organisation with the same **verified** e-mail (OneAuth userinfo) is linked (`ONEAUTH_LINK_BY_EMAIL`, default on). `ONEAUTH_PROVISION=true` creates unknown users with `ONEAUTH_PROVISION_ROLE` (default `viewer`). |
| `client_id` in `ONEAUTH_FIRST_PARTY_CLIENTS` (default `cloudpanel-web`) | the user's role decides, as with a panel session |
| `scope` | other clients get abilities from `cloudpanel` / `cloudpanel.*` (everything the role allows), `cloudpanel.read` (read-only) or `cloudpanel.<permission>` (e.g. `cloudpanel.servers.manage`); the role still applies |
| `acr = urn:worksuite:acr:mfa` (or `amr` with `mfa`/`otp`/`hwk`) | satisfies the organisation setting `security.require_mfa` |

Client-credentials tokens (`sub` = client id) are accepted only for a user linked to that subject.

## API: WorkSuite API Manager

Public route: `https://api.worksuitecloud.com/cloudpanel/v1/*` → upstream `https://<panel>/api/v1/*`.

Upstream configuration in API Manager:

```json
{
  "name": "cloudpanel",
  "base_path": "/cloudpanel/v1",
  "upstream": { "url": "https://<panel>", "path_rewrite": "/api/v1" },
  "identity": { "mode": "assertion", "audience": "cloudpanel" }
}
```

With `APIM_GATEWAY_ASSERTIONS=true`, `Authorization: WS-API-Gateway <jwt>` is accepted exactly per `api_maanger`
`docs/contracts/data-plane.md` §8 (`api/app/Support/WorkSuite/GatewayAssertionVerifier.php`): ES256 under a key from
`APIM_GATEWAY_JWKS_URL` (default `<APIM_GATEWAY_ISSUER>/.well-known/apim-gateway-jwks.json`, cached 5 minutes), `typ:
wsapi-gateway+jwt`, `iss` = `APIM_GATEWAY_ISSUER` (default `https://api.worksuitecloud.com`), `aud` exactly
`APIM_GATEWAY_AUDIENCE` (default `cloudpanel`), `exp - iat <= 60`, not expired and `iat` not in the future (30 s leeway),
`htm`/`htp` equal to this request's method and path (the upstream path, e.g. `/api/v1/servers`), and `jti` single use
(kept for 2 minutes in the cache: use a shared cache store such as Redis or the database when there is more than one API
node).

Then: `org` → the linked organisation; `sub` → `users.oneauth_subject` (a OneAuth user, or `cred:<id>` for API keys,
service accounts and certificates: link a service user with `php artisan worksuite:link-user <email> cred:<id>`);
`scopes` → abilities as above; CloudPanel's role checks still apply. Anonymous assertions are refused.

Only expose the upstream to the gateway over its trusted path (private network or mTLS): the contract requires it, and the
panel does not check the network itself.

## Environment

| Variable | Default | Purpose |
| --- | --- | --- |
| `ONEAUTH_ENABLED` | `false` | Accept OneAuth access tokens |
| `ONEAUTH_ISSUERS` | `https://auth.worksuitecloud.com/t/*` | Accepted issuers (comma separated; `/t/*` = every tenant) |
| `ONEAUTH_AUDIENCE` | `cloudpanel` | Required `aud` |
| `ONEAUTH_JWKS_URL` | `<iss>/oauth/jwks` | Fixed JWKS URL |
| `ONEAUTH_FIRST_PARTY_CLIENTS` | `cloudpanel-web` | Clients whose user tokens get the full role |
| `ONEAUTH_LINK_BY_EMAIL`, `ONEAUTH_PROVISION`, `ONEAUTH_PROVISION_ROLE` | `true`, `false`, `viewer` | First sign-in linking / provisioning |
| `APIM_GATEWAY_ASSERTIONS` | `false` | Accept API Manager assertions |
| `APIM_GATEWAY_ISSUER`, `APIM_GATEWAY_AUDIENCE`, `APIM_GATEWAY_JWKS_URL` | `https://api.worksuitecloud.com`, `cloudpanel`, issuer JWKS | Assertion checks |
| `LOCAL_LOGIN_ENABLED` | `true` | Password / passkey / self-registration (break-glass) |

## Known gaps

- The vendored WorkSuite UI bundle is a build artifact (commit in `WORKSUITE_UI_VERSION`) until WorkSuite UI is published.
- The shared header's search covers WorkSuite's global search; panel-specific search is the Ctrl/⌘K palette.
- Panel alerts are not yet published to WorkSuite notifications (no notification-publish API in the contracts).
- The agent (`agent/`) is a headless Go daemon with its own mTLS/HMAC protocol; it has no UI and is unaffected.
