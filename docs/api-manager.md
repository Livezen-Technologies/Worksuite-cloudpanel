# CloudPanel in WorkSuite API Manager and OneAuth

Registration data for the central catalogue (api_maanger) and for OneAuth (worksuite_auth). The api_maanger owner and
the worksuite_auth owner register what is listed here; nothing in this repository registers itself.

## Status (audit, release 1.62.0)

| Area | State |
| --- | --- |
| Gateway assertion (WIRING §0) | **Done** in PR #256 (1.51.0, merged to `main`): `APIM_GATEWAY_*`, `GatewayAssertion` (16 vectors in `api/tests/Fixtures/gateway/assertion-vectors.json`), `GatewayAuthenticator`, `GatewayScopes`, replay store in the shared cache (`Cache::add`, 120 s), audit of the gateway fields. Verified again in this release (`ApiGatewayTest`, `GatewayAssertionTest`). |
| OpenAPI 3.1 | **Added** in 1.62.0: `openapi/cloudpanel-v1.yaml`, generated from the route table by `openapi/generate.py` (the gateway-routable surface: `app.*`, `me.*`, `jobs.*`, `enterprise.*`, `auth.*`). Request and response bodies are described in `docs/API.md`, `docs/ENTERPRISE_API.md` and `docs/PARTNER_API.md`. |
| OneAuth, staff | **Existed**: "Sign in with WorkSuite Cloud" for platform staff (`WscStaffSso`, OIDC + PKCE + nonce, staff audience, provisioning and back-channel logout), `WSC_OIDC_*`, `WSC_SSO_POLICY` (docs/sso-phase-b.md). Kept as is. |
| OneAuth, everyone else | **Added** in 1.62.0, off by default: `ONEAUTH_SIGNIN_ENABLED` (below). |
| Shell / launcher | **Done** in 1.62.0: the shared WorkSuite shell; the launcher reads the registry, CloudPanel's registry id is `cloudpanel` (the launcher feed's legacy id `panel` maps to the same icon). |

## API

| Field | Value |
| --- | --- |
| API key | `panel` (the key already in `FirstParty/Catalogue.php`; kept) |
| Name | CloudPanel API |
| Audience | `cloudpanel` (already registered; `APIM_GATEWAY_AUDIENCE`) |
| Gateway path | `/v1/panel/*` → `https://panel.livezentech.com/api/v1/*` (upstream prefix `/api/v1`) |
| Partner API | `/partner/v1/*` on the same host (scopes `panel.partner.*`) |
| Public routes | none through the gateway (sign-in, `/status` and the marketing site are served directly) |
| Health | `GET /up` |
| OpenAPI | `openapi/cloudpanel-v1.yaml` (OpenAPI 3.1) |
| Routes served through the gateway | route names `app.*`, `me.*`, `auth.*`, `jobs.*`, `enterprise.*` (`GatewayAuthenticator::ROUTE_PREFIXES`); the IP-restricted admin root refuses the scheme |

### Flags and settings (`api/.env`)

| Setting | Default | Meaning |
| --- | --- | --- |
| `APIM_GATEWAY_ENABLED` | `false` | Off: the `WS-API-Gateway` scheme gets 401 `GATEWAY_DISABLED`; nothing else changes. |
| `APIM_GATEWAY_JWKS_URL` | `https://api.worksuitecloud.com/.well-known/apim-gateway-jwks.json` | |
| `APIM_GATEWAY_ISSUER` | `https://api.worksuitecloud.com` | |
| `APIM_GATEWAY_AUDIENCE` | `cloudpanel` | |
| `APIM_GATEWAY_TRUSTED_CIDRS` | empty (trusts nothing) | The gateway node's egress addresses. |
| organisations | table `gateway_organizations` | Console organisation id → panel organisation and its service user (instead of a `_GATEWAY_ORGANIZATIONS` env list; one row for Livezen Technologies). |

### Scopes

Deny by default; each scope grants at most these abilities, intersected with the user's own role for `user` callers.

| Scope | Grants |
| --- | --- |
| `panel.apps.read` | read: `resources.view`, `logs.view`, `app.manage` (safe methods only) |
| `panel.apps.write` | `app.manage` |
| `panel.backups.write` | `app.manage` on backup routes |
| `panel.domains.write` | `project_domains.manage`; `app.manage` on domain routes |
| `panel.vps.write` | `app.manage`, `app.billing` |
| `panel.enterprise.read` | `enterprise.deploy` (safe methods) |
| `panel.enterprise.deploy` | `enterprise.deploy` |
| `panel.partner.read` / `.write` / `.operate` / `.lifecycle` | partner scopes `deployments:read` / `write` / `operate` / `lifecycle` |

### Callers

- `user`: the panel account linked to the OneAuth subject: `users.wsc_sub` (staff sign-in) or an `oneauth` sign-in link
  (`sso_identities.subject`, see below; ignored while the person has turned that sign-in off). Never created or linked
  by the gateway; no link → 401 `GATEWAY_UNMAPPED`.
- `credential`: the service user of the `gateway_organizations` row for the assertion's `org`.
- `anonymous`: refused.

## OneAuth client

Issuer: `https://auth.worksuitecloud.com/t/worksuite` (staff: `WSC_OIDC_ISSUER`, see docs/sso-phase-b.md).

| Client id | Type | Redirect URIs | Post-logout URIs | Scopes | Used by |
| --- | --- | --- | --- | --- | --- |
| `cloudpanel-web` (new) | public, PKCE S256 (a secret in `ONEAUTH_CLIENT_SECRET` makes it confidential) | `https://panel.livezentech.com/auth/sso/callback`, `http://localhost:5173/auth/sso/callback` | `https://panel.livezentech.com/login`, `http://localhost:5173/login` | `openid email profile` | "WorkSuite account" sign-in for every panel account (`ONEAUTH_SIGNIN_ENABLED`) |
| `staff-panel` (exists) | confidential | `https://panel.livezentech.com/auth/wsc/callback`; initiate-login `https://panel.livezentech.com/api/v1/auth/wsc/start`; back-channel logout `https://panel.livezentech.com/api/v1/auth/wsc/backchannel-logout` | `https://panel.livezentech.com/login` | `openid email profile` + staff claims | platform staff (`WSC_OIDC_*`) |

API audience for OneAuth access tokens: `panel-api` (requested; the panel validates its own session tokens today and the
gateway's assertion, so nothing reads OneAuth access tokens yet). No desktop, mobile or service client is needed: the
panel has no desktop or mobile app, and its outbound calls below use no OneAuth credential.

### "Sign in with your WorkSuite account" (`ONEAUTH_SIGNIN_ENABLED`)

| Setting | Default |
| --- | --- |
| `ONEAUTH_SIGNIN_ENABLED` | `false` (hidden; `GET /api/v1/auth/sso/oneauth` answers 404) |
| `ONEAUTH_ISSUER` | `https://auth.worksuitecloud.com/t/worksuite` |
| `ONEAUTH_CLIENT_ID` | `cloudpanel-web` |
| `ONEAUTH_CLIENT_SECRET` | empty (public client) |
| `ONEAUTH_SCOPES` | `openid email profile` |

`App\Services\Auth\OneAuthSignIn`: authorization code + PKCE S256, one-time state (10 minutes) and nonce; the id_token
is checked against the issuer's JWKS (RS256) for `iss`, `aud` = the client id, `exp`/`nbf` and the nonce. Linking:

1. a OneAuth subject already linked to a panel account signs in to that account;
2. otherwise the account whose e-mail equals the id_token's, **only when `email_verified` is true**, is linked to the
   subject (audited as `auth.oneauth_linked`); an account already linked to another subject is refused (403);
3. otherwise the sign-in is refused. No account is ever created.

**Directory look-up (1.71.0, `ONEAUTH_DIRECTORY_LOOKUP`, off by default; docs/iam/PLAN.md §11).** When this client is
confidential (`ONEAUTH_CLIENT_SECRET`) and `ONEAUTH_SCOPES` includes `wsc_orgs`, the sign-in keeps the person's OneAuth
access token, encrypted, on the panel session it made, and the invite wizard calls
`POST https://auth.worksuitecloud.com/api/v1/directory/lookup` (`ONEAUTH_DIRECTORY_URL`) with it and the organisation's
`oneauth_org_id` as `tenant_id`. Otherwise no OneAuth token is kept. Owner decision D39 covers registering the client.

The person can turn it off for their account (Sign-in apps). Password, passkey and the other sign-in apps keep working;
the panel's two-factor step and organisation `security.require_sso` apply as for every sign-in app.

## Calls and events

| Direction | What | How |
| --- | --- | --- |
| Calls | WorkSuite launcher feed (`account.worksuitecloud.com/launcher/v1/apps`) | browser, with the WorkSuite cookies (shared launcher) |
| Calls | OneAuth discovery, JWKS, token endpoint | server, OIDC |
| Consumes | OneAuth staff provisioning (`POST /api/v1/auth/wsc/provision`) and back-channel logout | signed by OneAuth (docs/sso-phase-b.md) |
| Calls | OneAuth directory look-up (`/api/v1/directory/lookup`) | server, with the signed-in admin's own OneAuth access token (invite wizard, off by default) |
| Calls | other WorkSuite apps | none |

**People and WorkSuite HR:** CloudPanel keeps no employee records. Its accounts are hosting customers and Livezen
platform staff; staff accounts come from WorkSuite Cloud Admin through OneAuth provisioning, so there is nothing to
link to an `hr_employee_id` and no HR event consumer.

## Follow-ups

- Retire the panel's own sign-in (password, register) once `ONEAUTH_SIGNIN_ENABLED` has run in production; then
  `WSC_SSO_POLICY=oneauth_required`-style enforcement for customer accounts.
- Request and response schemas in `openapi/cloudpanel-v1.yaml` (today the envelopes only; bodies in docs/API.md).
- Validate OneAuth access tokens (`panel-api`) once OneAuth issues JWT access tokens for the gateway (DEPLOY-GATEWAY §9.1).
