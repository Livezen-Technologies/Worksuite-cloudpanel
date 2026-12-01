# Sign in with WorkSuite (OneAuth) for staff and customers

CloudPanel offers **Sign in with WorkSuite** on its one sign-in page (`/login`, used by staff for `/admin` and by
customers for the portal `/app`). It signs a person in with their **WorkSuite account** at OneAuth
(`https://account.worksuitecloud.com/oauth`, also served as `https://auth.worksuitecloud.com`; both are one
identity), through an **identity link** the person made themselves. Passwords, passkeys and two-step verification
keep working as before.

**Deploying this changes nothing**: the policy defaults to `local` (no button, every OneAuth route answers 404).

The design mirrors WorkSuite core (`Modules/Auth/Libraries/CloudTrust.php`, `CloudOidc.php`, `CloudFlow.php`,
migration `2026-10-19-090000_WscloudSignIn.php`) and WorkSuite Auth's port (`docs/oneauth.md` there).

## Relation to the staff SSO already on main

CloudPanel already had **staff SSO** with OneAuth's *staff audience* (client `staff-panel`, `WSC_*` settings,
`App\Services\Auth\WscStaffSso`, [`sso-phase-b.md`](sso-phase-b.md)): WorkSuite Cloud admins (`staff:<id>` subjects)
whose panel role is granted in Cloud Admin, with signed provisioning events, launcher sign-in and back-channel
logout. That flow is unchanged: it still links by email and creates staff from Cloud Admin's grants, because Cloud
Admin is the authority for those accounts.

Sign in with WorkSuite is a **second OneAuth client** for everyone's own WorkSuite account. It shares the token
primitives with the staff flow (`App\Services\Auth\OidcTokens`: discovery, JWKS cache, RS256), the policy values,
and the local sign-in guard (`WscStaffSso::guardLocalSignIn` now also applies `ONEAUTH_POLICY`). When both are set
up, the staff button reads "WorkSuite Cloud staff sign-in" and the new one "Sign in with WorkSuite".

## How it works

```
/login "Sign in with WorkSuite"
  └─ GET /api/v1/auth/oneauth/start  → { url }  + cookie cp_oneauth (HttpOnly, SameSite=Lax, path /api/v1/auth/oneauth)
       └─ OneAuth /authorize (code, PKCE S256, state, nonce)
            └─ SPA /auth/oneauth/callback?code&state&iss
                 └─ POST /api/v1/auth/oneauth/callback  (code exchange with client_secret_basic, id_token checks)
                      ├─ linked, access ok, no panel two-step      → { token }  (session marked as OneAuth's)
                      ├─ linked, the account has two-step          → 401 mfa_required + ticket → POST …/second-factor
                      ├─ not linked, verified email of one account → 409 oneauth_link_required + pending
                      │                                               → POST …/confirm-link (password [+ code] or passkey)
                      ├─ no access (see Customers)                 → 403 oneauth_no_access → /login?oneauth=no_access
                      └─ anything else                             → 403 oneauth_refused / oneauth_expired (reason)
```

- **State, nonce, PKCE.** The state is 256 random bits; only its SHA-256 is stored (`oneauth_flows`). The nonce and
  the PKCE verifier are HMAC-SHA256 of the state under the app key, so the table holds nothing that could be
  presented. A flow lives 10 minutes, is used once (atomic `used_at`) and is bound to the browser: the `cp_oneauth`
  cookie's hash must match. The pending link (10 minutes, single use) and the second-step ticket (5 minutes) are
  bound to the same cookie.
- **The id_token** must be RS256, signed by a key of the flow issuer's JWKS (discovery and JWKS cached an hour per
  issuer; an unknown `kid` refetches once), `iss` = the issuer the flow started under, `aud` containing the client id
  (`azp` = client id when there are several audiences), not expired (60 s leeway), `iat` within 10 minutes, the
  flow's `nonce`, and a `sub`. When the authorization response carries `iss` (RFC 9207) it must be the flow's.
  Userinfo is never used. `org_id` and `amr` are read from the id_token.
- **Sessions** opened this way are marked on `access_tokens` (`oneauth_session`, `oneauth_sid`, `oneauth_subject`).

## Linking

An identity link is (issuer, subject) → panel user, in `oneauth_identity_links`, **unique both ways** (one link per
user, one user per identity, backed by unique indexes). Links under either WorkSuite address are stored under the
account issuer, so a link made under one counts for the other. Links are made only by the person:

- **Signed in:** Account → Security (`/admin/account`, `/app/account`) → **Link WorkSuite account**.
  `POST /api/v1/me/oneauth/link` returns a OneAuth address (`prompt=login`); the account is linked when OneAuth comes
  back, in the same browser, with a **verified** email that is the account's own.
- **First Sign in with WorkSuite:** when the identity is not linked but its verified email is that of exactly one
  unlinked panel account, nothing is signed in. The page asks for that account's **current password** (plus its
  two-step code when it has one) or one of its **passkeys**, once; that makes the link and signs in.
- Refused: unverified email, no account with that email, an account linked to another identity, an identity linked
  to another account. **Nobody is created**, staff included. Links and unlinks are audited
  (`auth.oneauth_linked`, `auth.oneauth_unlinked`).
- **Unlink** (`DELETE /api/v1/me/oneauth`) ends the account's other OneAuth sessions. It is refused under
  `oneauth_required` for everyone but break-glass accounts (they would have no way back in). Neither linking nor
  unlinking works from a support (impersonation) session or through the API gateway.

## Who gets in

- **Staff** (an active membership with a platform-scope role): signed in to their staff organisation, whatever
  `org_id` says.
- **Customers**: the id_token's `org_id` must map to a panel organisation (`organizations.oneauth_org_id`) where the
  person is a member. An open invitation there is accepted by this sign-in. No `org_id`, an unmapped one, or no
  membership there: the normal "no access" page (`/login?oneauth=no_access`). Map an organisation with

  ```
  php artisan oneauth:org-link <panel organisation id or slug> <OneAuth org_id>   # "none" removes it
  ```

- **Two-step:** OneAuth replaces the password only. An account with an authenticator app is asked for its code, a
  recovery code or a passkey after OneAuth, as after a password. Only with `ONEAUTH_TRUST_IDP_MFA=true` **and** an
  id_token `amr` containing `mfa` is that step skipped. Organisations' "require two-step" rule is unchanged.
- Account lockouts (`SignInLock`) apply as for a password.

## Policy and break-glass

| `ONEAUTH_POLICY` | Sign-in page | Server |
|---|---|---|
| `local` (default) | No WorkSuite button | Sign-in routes 404; back-channel logout still works once the client is set |
| `oneauth_optional` | Password form, then **Sign in with WorkSuite** | Nothing else changes |
| `oneauth_preferred` | **Sign in with WorkSuite** first; "Use a password instead" (`/login?local=1`) | Nothing else changes |
| `oneauth_required` | As preferred; no Create account / Forgot password; "Administrator sign-in" | Password, passkey and other sign-in apps refused with `403 oneauth_required`; forgot-password sends no link; reset links refused. Exempt: `ONEAUTH_BREAKGLASS` emails, and confirming a first link |

When no `ONEAUTH_BREAKGLASS` email belongs to an account with an active membership, `oneauth_required` behaves as
`oneauth_preferred`, so nobody is locked out while OneAuth is unreachable. An unknown value means `local` (logged).
The staff flow's `WSC_SSO_POLICY` is separate and unchanged.

## Back-channel logout

`POST <PANEL_URL>/api/v1/auth/oneauth/backchannel-logout`, form field `logout_token` (OIDC Back-Channel Logout 1.0;
no cookies, no CSRF). Checked: RS256 against the JWKS of its `iss` (either WorkSuite address), `aud` = the client
id, `iat` within 5 minutes, `exp` when present, the logout event, no `nonce`, `sub` or `sid`, a `jti` not seen
before. It ends the panel sessions opened through OneAuth with that `sid` (and `sub` when sent), or every
OneAuth-opened session of that `sub`. Password and passkey sessions are never touched. `200 {}` for a good token
(even when nothing matched), `400 {"error":"invalid_request"}` otherwise; audited as `auth.oneauth_backchannel_logout`.

## API gateway (`sub_type: user`)

`App\Services\Auth\Gateway\GatewayAuthenticator` maps a gateway user caller's `sub` to the panel user whose OneAuth
identity link has that subject (under either WorkSuite issuer); when there is none it falls back to the staff
audience's `users.wsc_sub` as before. Nobody is created or linked by the gateway. `sub_type: credential` and
`php artisan apim:gateway-link` are unchanged.

## Settings

In `api/.env` (read through `config/services.php`, `services.oneauth.*`); run `php artisan config:cache` after a change.

| Setting | Default | Meaning |
|---|---|---|
| `ONEAUTH_ISSUER` | `https://account.worksuitecloud.com/oauth` | Issuer; every endpoint comes from its discovery document |
| `ONEAUTH_CLIENT_ID`, `ONEAUTH_CLIENT_SECRET` | empty | The confidential OneAuth client. Without them the policy is `local` |
| `ONEAUTH_REDIRECT_URI` | `<PANEL_URL>/auth/oneauth/callback` | Must match the registration |
| `ONEAUTH_ACCEPTED_ISSUERS` | both WorkSuite issuers when the issuer is one of them | Comma list of issuers that count as the same identity |
| `ONEAUTH_POLICY` | `local` | See above |
| `ONEAUTH_BREAKGLASS` | empty | Comma list of emails that keep password and passkey sign-in under `oneauth_required` |
| `ONEAUTH_TRUST_IDP_MFA` | `false` | Trust OneAuth's `amr: mfa` as the panel's two-step |

## Registering CloudPanel at OneAuth

A confidential client (authorization code, PKCE S256, `client_secret_basic`, scopes `openid email profile`, with
`org_id` in the id_token for customers), separate from `staff-panel`:

- redirect URI `https://panel.livezentech.com/auth/oneauth/callback`
- back-channel logout URI `https://panel.livezentech.com/api/v1/auth/oneauth/backchannel-logout`

The SPA and the API must be on the same origin (the default) so the browser sends the `cp_oneauth` cookie.

## Routes

| Method | Path | What |
|---|---|---|
| GET | `/api/v1/auth/oneauth/start[?prompt=login]` | `{ url }`, sets the browser cookie |
| POST | `/api/v1/auth/oneauth/callback` | `{ state, code, iss? }` → `{ token, user }`, or `{ linked, return_to }` for a link |
| POST | `/api/v1/auth/oneauth/second-factor` | `{ ticket, otp \| passkey }` → `{ token, user }` |
| POST | `/api/v1/auth/oneauth/confirm-link` | `{ pending, password [, otp] \| passkey }` → `{ token, user }` |
| POST | `/api/v1/auth/oneauth/backchannel-logout` | form `logout_token` |
| GET | `/api/v1/me/oneauth` | `{ offered, policy, label, link, can_unlink }` |
| POST | `/api/v1/me/oneauth/link` | `{ return_to? }` → `{ url, expires_in }`, sets the browser cookie |
| DELETE | `/api/v1/me/oneauth` | Unlink |
| GET | `/api/v1/auth/config` | now carries `oneauth: { enabled, policy, label }` |

## Tests

`api/tests/Feature/OneAuthSignInTest.php` (fake OneAuth with a test RSA key): start and stored hashes, linked sign-in
and session marking, single use, browser binding, expiry, both issuers, every id_token check, the password-confirmed
first link (with and without two-step), refusals that create nobody, unique links, linking and unlinking from the
account, customers and `org_id` mapping, invitations, the two-step rule and `ONEAUTH_TRUST_IDP_MFA`, every policy,
break-glass, back-channel logout by sid and by sub. `ApiGatewayTest` covers the gateway mapping through the link.
`web/src/test/oneauthSignIn.test.tsx` covers the button under each policy, the callback page and the account card.
