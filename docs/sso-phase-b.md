# SSO Phase B: CloudPanel moves to the auth issuer

CloudPanel (`staff-panel`) is the 7th and last staff app to move, because it carries the panel itself. It follows
the shared Phase B contract (`sso-phase-b-staff-apps.md` in the WorkSuite Cloud repo). **Deploying this release
changes nothing**: every new setting defaults to the behaviour before Phase B, and nothing moves until an env line
is changed on the server.

## Settings

All of them live in `/opt/worksuite-cloudpanel/api/.env`, are read through `config/services.php`
(`services.wsc_oidc.*`), and need `php artisan config:cache` after a change.

| Setting | Values | Default | Meaning |
|---|---|---|---|
| `WSC_OIDC_ISSUER` | an issuer URL | unchanged | The move switch. `https://account.worksuitecloud.com/oauth` today, `https://auth.worksuitecloud.com` after the move. Every endpoint comes from `<issuer>/.well-known/openid-configuration`; discovery and JWKS are cached per issuer. |
| `WSC_OIDC_ACCEPTED_ISSUERS` | comma list | both WorkSuite issuers | Issuers accepted on provisioning events and back-channel logout tokens. Unset: both WorkSuite issuers when `WSC_OIDC_ISSUER` is one of them, otherwise only `WSC_OIDC_ISSUER`. The configured issuer is always accepted. |
| `WSC_SSO_POLICY` | `local`, `oneauth_optional`, `oneauth_preferred`, `oneauth_required` | `oneauth_optional` | See below. An unknown value means `oneauth_optional` and logs a warning. |
| `WSC_SSO_BREAKGLASS` | comma list of emails | empty | Accounts that keep password sign-in under `oneauth_required`. |
| `APP_LOCAL_2FA` | `always`, `when_idp_lacks_mfa` | `always` | Whether the panel's own two-factor step is skipped after a WorkSuite Cloud sign-in that already had a second factor. |

### What each value does

- **Issuer**: a sign-in flow remembers the issuer it started under. Its code is exchanged at that issuer's token
  endpoint, and the id_token's `iss` must equal it. A flow whose issuer is no longer configured or accepted fails
  with "Start again".
- **Provisioning** (`POST /api/v1/auth/wsc/provision`) is signed by OneAuth's primary issuer
  (`https://account.worksuitecloud.com/oauth`) even after the move, so that issuer stays accepted.
- **`WSC_SSO_POLICY`**:
  - `local`: no WorkSuite Cloud button and no silent sign-in. `GET /auth/sso/wsc` and the callback answer 404.
    Provisioning and back-channel logout keep working. This is also how the panel behaves while OneAuth is not set up.
  - `oneauth_optional` (default): the behaviour before Phase B.
  - `oneauth_preferred`: the sign-in page leads with "Sign in with WorkSuite Cloud" and the password form sits behind
    "Use a password instead". `/login?local=1` shows it straight away. Password sign-in still works for everyone.
  - `oneauth_required`: the API refuses password sign-in with 403 "Sign in with WorkSuite Cloud. Password sign-in is
    turned off for this account." for users linked to OneAuth (`wsc_sub` set). The same applies to passwordless
    passkey sign-in, to other sign-in apps (Google, GitHub and so on), and to password reset: forgot-password gives the
    usual answer but sends no link, and a reset link is refused. Break-glass accounts are exempt: the emails in
    `WSC_SSO_BREAKGLASS`, and local accounts that were never linked. The sign-in page looks like `oneauth_preferred`.
    Decision 3: this value needs the owner's written OK, at the earliest 30 days after Phase B.
- **`APP_LOCAL_2FA=when_idp_lacks_mfa`**: after a WorkSuite Cloud sign-in whose verified id_token has
  `acr = urn:worksuite:acr:mfa`, or an `amr` with `otp`, `mfa`, `hwk` or `swk`, a user with panel two-factor is not
  asked for their code. Otherwise they are asked, as before. Password sign-ins always ask. The `auth.login` audit
  entry records `local_2fa: skipped_idp_mfa` or `local_2fa: asked`.

## Back-channel logout

`POST https://panel.livezentech.com/api/v1/auth/wsc/backchannel-logout`, form field `logout_token` (OIDC
Back-Channel Logout 1.0). No cookies, no CSRF.

- Checks: RS256 against the JWKS of the token's `iss`; `iss` accepted; `aud` contains `staff-panel`; `iat` within
  5 minutes; `exp`, when present, not passed; the back-channel logout event present; no `nonce`; `sub` or `sid`
  present; `jti` not used before (remembered for 10 minutes, or until `exp` if that is later).
- Effect: a session made by a WorkSuite Cloud sign-in keeps its `sid` (`access_tokens.wsc_sid`, `wsc_session`).
  A token with `sid` ends the sessions with that sid (only those of the user linked to `sub`, when `sub` is sent too).
  A token with only `sub` ends every WorkSuite Cloud session of the user linked to it. Sessions made with a password
  or passkey are never touched. Each call is audited as `auth.wsc_backchannel_logout`.
- Answers `200 {}` with `Cache-Control: no-store` for a good token even when nothing matched, and
  `400 {"error":"invalid_request"}` for a bad one.
- The endpoint does nothing until OneAuth has the URI registered for `staff-panel`.

## Rollout (last of the 7 apps)

1. Deploy this release. It runs one migration (two nullable or defaulted columns on `access_tokens`). Nothing changes.
2. OneAuth: `npm run sso:phase-b -- register --client staff-panel --uri https://panel.livezentech.com/api/v1/auth/wsc/backchannel-logout`
   (or Cloud Admin → OAuth clients). Signing out of Cloud Admin now signs the admin out of the panel too. Sessions
   made before this release are not marked as WorkSuite Cloud sessions, so a logout token leaves them alone; they
   expire as usual.
3. On the panel server: `cp /opt/worksuite-cloudpanel/api/.env /opt/worksuite-cloudpanel/api/.env.bak-pre-auth-<yyyymmdd>`,
   set `WSC_OIDC_ISSUER=https://auth.worksuitecloud.com`, then
   `cd /opt/worksuite-cloudpanel/api && php artisan config:cache`, restart the API as for a deploy, and sign in
   once with WorkSuite Cloud. `npm run sso:phase-b -- status` shows `staff-panel`'s new grants under the auth issuer.
   Keep a password session (or a break-glass account) open in another browser while doing this.
4. Gate, once all 7 apps have moved: every client's last back-channel delivery is 200. Then, with the owner's OK and
   admin MFA in place, set `APP_LOCAL_2FA=when_idp_lacks_mfa` and run `php artisan config:cache`.
5. Later, with the owner's written OK only: `WSC_SSO_POLICY=oneauth_preferred`, then `oneauth_required` with
   `WSC_SSO_BREAKGLASS` naming at least one super admin.

## Launcher sign-in (OIDC third-party-initiated login)

`GET https://panel.livezentech.com/api/v1/auth/wsc/start` is `staff-panel`'s `initiate_login_uri` (worksuite-cloud
`docs/sso-launcher-login.md`). The WorkSuite launcher links each tile there once OneAuth's
`LAUNCHER_LOGIN_INITIATION` is on, as `…/start?iss=<issuer>&target_link_uri=<panel URL>`.

| Parameter | Rule |
|---|---|
| `iss` | Must be `WSC_OIDC_ISSUER` or one of `WSC_OIDC_ACCEPTED_ISSUERS` (both WorkSuite issuers when unset). Otherwise → `/login?wsc=bad_issuer`, nothing starts. With `iss` the sign-in is never `prompt=none`. |
| `target_link_uri` | Same origin as the redirect URI (scheme, host, port), or a path starting with one `/`. It reaches the SPA in the 10-minute `wsc_next` cookie, which the callback page reads once and checks again. Anything else is dropped (the sign-in lands on the home page). |
| `login_hint` | Trimmed, at most 254 characters, passed to `/authorize`. |

The route 302s into the same flow as the button (state in the server cache, callback at `/auth/wsc/callback`). It
refuses as the button does under `WSC_SSO_POLICY=local` or without OneAuth settings. Without `iss` it is the
button's flow (`?prompt=none` silent). No panel setting: rollback is OneAuth's switch.

## Rollback

Restore the env file from `.env.bak-pre-auth-<yyyymmdd>` (or put the changed line back), run
`php artisan config:cache` and restart. Grants made under the auth issuer simply expire. To stop logout deliveries:
`npm run sso:phase-b -- unregister --client staff-panel`. The release itself can stay: with the defaults it behaves
as before. The migration's `down()` drops the two columns if the release has to be reverted.
