# WorkSuite integration

CloudPanel (launcher id `panel`) follows the WorkSuite integration standard: the WorkSuite admin layout
(`@worksuite/admin-shell`), sign-in through WorkSuite OneAuth, and an API that accepts OneAuth access tokens and WorkSuite
API Manager identity assertions.

## Layout (@worksuite/admin-shell 0.1.11)

The web app depends on `"@worksuite/admin-shell": "file:vendor/worksuite-admin-shell-0.1.11.tgz"` (the package's
vendored-tarball install: no GitHub credentials needed where `npm ci` runs). To upgrade, replace the `.tgz` in
`web/vendor/` with the new release's, change the path in `web/package.json` and run `npm install`.

`web/src/components/Shell.tsx` (the root layout of `/admin` and `/app`) renders the package's `ShellFrame`, as WorkSuite
Domain and every WorkSuite admin do: the dark top bar (`#111827`) with the WorkSuite wordmark, the badge and the product
tag `CLOUDPANEL`, "Go to a screen…" (`JumpSearch`), the 9-dot `AppLauncher` (tiles from OneAuth's shared feed via
`fetchLauncherApps({ selfId: 'panel' })`, with the package's fallback list), `ThemeButton` and `UserProfileMenu` (the
signed-in user, role and organisation; sign-out ends the panel session and then the OneAuth session); the labelled icon
rail ("Show menu", then one entry per section), the section menu and the phone drawer.

| Area | Badge | Rail sections |
| --- | --- | --- |
| `/admin` (staff) | Admin | Home (Overview, Monitoring), Deploy, Resources, Hosting, Operations, Settings; the alert count is the Monitoring badge and the bell; the control-plane status sits above the section menu |
| `/app` (hosting customers) | Console | Apps (My apps, Host an app), Domains, Backups, Billing, Account; plan usage sits above the section menu |

Wiring: `web/src/index.css` imports `@worksuite/admin-shell/shell.css` and has `@source` on the package's `src` so the
app's Tailwind v4 build generates its classes; dark mode is the `.dark` class (`classThemeAdapter('dmp.theme')`, applied
before first paint in `index.html`). Links go through react-router (`ShellRouterProvider`). The favicon is the launcher
tile (`assets/app-icons/panel.svg`). The panel keeps its own Ctrl/⌘K command palette, which also searches servers,
containers and applications through the API.

## Sign-in (OneAuth)

- Register an OAuth client `cloudpanel-web` (public, PKCE) in OneAuth's `worksuite` tenant with redirect URI
  `https://<panel>/auth/callback` and post-logout URI `https://<panel>/login`, allowed to request the `cloudpanel` API
  audience (an API registered in the tenant with identifier `cloudpanel`).
- `GET /api/v1/auth/methods` tells the web app the client to use: `oneauth_client: {issuer, client_id, audience}` from
  `ONEAUTH_BROWSER_ISSUER` (default `https://auth.worksuitecloud.com/t/worksuite`, the per-tenant issuer of the central
  realm), `ONEAUTH_CLIENT_ID` (default `cloudpanel-web`) and `ONEAUTH_AUDIENCE`.
- "Sign in with WorkSuite" (`web/src/lib/worksuite.ts`) runs authorization code + PKCE (S256): discovery at
  `<issuer>/.well-known/openid-configuration`, `audience=cloudpanel` on the authorize request (OneAuth puts it in the access
  token's `aud`; without it the API would refuse the token), `state`, `nonce`, the RFC 9207 `iss` check on the way back, and
  the code exchange at `/auth/callback`. Tokens are kept in local storage and refreshed with the refresh token (OneAuth
  rotates it). Signing out of a OneAuth session goes through OneAuth's RP-initiated logout (`/oauth/logout`).
- "Create an account" opens OneAuth registration (`prompt=create`).

### Break-glass / local accounts

Email + password (+ TOTP or passkey), passwordless passkeys and self-registration remain, as the break-glass path and for
the demo/e2e data in `api/README.md`. Set `LOCAL_LOGIN_ENABLED=false` once OneAuth is live: the endpoints answer 403 and
the sign-in page goes straight to OneAuth. Existing panel API tokens (Sanctum) keep working either way.

## API: OneAuth access tokens

With `ONEAUTH_ENABLED=true`, `Authorization: Bearer <jwt>` is verified per OneAuth's contract (`worksuite_auth`
`docs/api-contract.md` §1): header `typ: at+jwt`, RS256/ES256 signature from `<iss>/oauth/jwks` (cached 1 h, refetched once
on an unknown `kid`, at most once a minute per key set), `iss` one of `ONEAUTH_ISSUERS` (default `https://auth.worksuitecloud.com/t/*`, every per-tenant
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

The contract also requires that the assertion came over the trusted path (private network or mTLS). Expose the upstream
to the gateway only that way, and set `APIM_GATEWAY_TRUSTED_NETWORKS` (CIDRs) so the API itself refuses assertions from any
other address (the client address as Laravel sees it: configure trusted proxies when a load balancer sits in front).

## Environment

| Variable | Default | Purpose |
| --- | --- | --- |
| `ONEAUTH_ENABLED` | `false` | Accept OneAuth access tokens |
| `ONEAUTH_ISSUERS` | `https://auth.worksuitecloud.com/t/*` | Accepted issuers (comma separated; `/t/*` = every tenant) |
| `ONEAUTH_AUDIENCE` | `cloudpanel` | Required `aud` |
| `ONEAUTH_JWKS_URL` | `<iss>/oauth/jwks` | Fixed JWKS URL |
| `ONEAUTH_FIRST_PARTY_CLIENTS` | `cloudpanel-web` | Clients whose user tokens get the full role |
| `ONEAUTH_BROWSER_ISSUER`, `ONEAUTH_CLIENT_ID` | `https://auth.worksuitecloud.com/t/worksuite`, `cloudpanel-web` | The web app's sign-in (reported by `GET /auth/methods`) |
| `ONEAUTH_LINK_BY_EMAIL`, `ONEAUTH_PROVISION`, `ONEAUTH_PROVISION_ROLE` | `true`, `false`, `viewer` | First sign-in linking / provisioning |
| `APIM_GATEWAY_ASSERTIONS` | `false` | Accept API Manager assertions |
| `APIM_GATEWAY_ISSUER`, `APIM_GATEWAY_AUDIENCE`, `APIM_GATEWAY_JWKS_URL` | `https://api.worksuitecloud.com`, `cloudpanel`, issuer JWKS | Assertion checks |
| `APIM_GATEWAY_TRUSTED_NETWORKS` | empty | CIDRs the gateway connects from; assertions from elsewhere are refused |
| `LOCAL_LOGIN_ENABLED` | `true` | Password / passkey / self-registration (break-glass) |

## Known gaps

- The launcher tiles come from OneAuth's public feed (`https://account.worksuitecloud.com`): a CSP on the panel needs
  `connect-src` and `img-src` for it. CloudPanel's tile (`panel`) is in the feed and in the package's fallback list.
- Panel alerts show in the shell's bell but are not yet published to WorkSuite notifications (no notification-publish API
  in the contracts).
- `@worksuite/admin-shell` 0.1.12 exists (it only adds the Accounting tile); the panel pins 0.1.11.
- The agent (`agent/`) is a headless Go daemon with its own mTLS/HMAC protocol; it has no UI and is unaffected.
