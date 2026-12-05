# WorkSuite Finance cut-over (centralization C9) — runbook

CloudPanel 1.74.0. Plan: ws_finance `docs/CENTRALIZATION-PLAN.md` §4.2 (CloudPanel), §5 (C9), decisions O9 and
D1–D17 (D6 freeze, D8 metering stays here and money moves). Usage contract: ws_finance `docs/MIGRATION-INTEGRATION.md`
"CloudPanel usage feed" (C8). Freeze notice: `docs/billing-freeze.md` (PR #290).

This release only **builds** the cut-over. It ships with `FINANCE_BILLING=off`, which is today's behaviour exactly.
The shadow cycle and the switch are later, owner-approved steps.

## 1. The switch

`FINANCE_BILLING` in `api/.env`. The panel caches its config, so run `php artisan config:cache` and
`systemctl restart wscp-queue wscp-schedule` after changing it.

| | `off` (default) | `shadow` | `on` |
|---|---|---|---|
| Who bills | CloudPanel | CloudPanel | **WorkSuite Finance** |
| `billing:invoice` (1st, 02:15), `billing:dunning` (09:10) | run | run | skipped ("WorkSuite Finance bills this panel") |
| Payment driver, Stripe/PayPal | as configured (`PAYMENT_DRIVER=fake` today) | as configured | `finance` driver: no card, no collection; `POST /api/v1/webhooks/stripe` and `/paypal` answer **410 `finance_owns_payments`** |
| Customer Billing page | as today | as today (+ `finance` block in `GET /app/billing`) | notice "handled in WorkSuite Finance", link flow, Open Finance |
| Customer plan change (`POST /app/billing/plan`) | local | local | a Finance **service order** (quote → place, bank transfer); 202 with the invoice to pay; the plan switches on `order.paid` / `subscription.*` |
| Customer cancel | local | local | Finance cancel at period end (`POST /v1/service/subscriptions/{id}/cancel`) |
| Admin Finance writes (manual invoices, payments, refunds, subscriptions, billing profiles, settings), payment method, provider, staff refund and set-plan | allowed | allowed | **409 `billing_moved`** (with `finance_url`) |
| Usage feed (`finance:usage-push`, hourly :20) | off | posts to a **test-mode** Finance under `cp-shadow-usage-<id>` | posts under `cp-usage-<id>` |
| Finance events (`POST /api/v1/webhooks/finance`, pull every 5 min) | 404 / off | stored, mapped, **recorded only** (`shadowed`) | stored, mapped, **applied** (live-mode events only) |
| Profile links (`finance:links-sync`, 02:50) | off | read | read |

**Freeze** (independent of the switch, no restart): `php artisan finance:cutover freeze --note="C9 window"` or
Finance → Cut-over → Freeze billing. Every CloudPanel billing write answers 409 `billing_frozen`; the invoice and
dunning runs pause. Reads, metering, quotas, provisioning and suspensions stay open. `finance:cutover unfreeze` lifts it.

With `off` and no freeze, nothing new runs: the three scheduled commands are gated, the receiver is 404, the customer
API has no new key, and every guard passes.

## 2. Settings (`api/.env`)

| Variable | Value | Note |
|---|---|---|
| `FINANCE_BILLING` | `off` → `shadow` → `on` | |
| `FINANCE_API_BASE` | `https://api.worksuitecloud.com/v1/finance` (API Manager) or `https://finance.worksuitecloud.com/v1` (direct) | the URL that stands for Finance's `/v1` |
| `FINANCE_WEB_URL` | `https://finance.worksuitecloud.com` | deep links |
| `FINANCE_LINK_URL` | default `…/finance/profiles?linkProduct=cloudpanel&targetRef={ref}` | **owner/Finance to confirm** the page that starts a product link |
| `FINANCE_AUTH` | `oneauth` (client_credentials) or `api_key` (a `wsk_…` console credential, gateway only) | |
| `FINANCE_CLIENT_ID` / `FINANCE_CLIENT_SECRET` | `worksuite-cloudpanel` / the OneAuth secret | scopes `wsc_billing.service .service_read .usage .events` |
| `FINANCE_TOKEN_URL` | default `<ONEAUTH_ISSUER>/oauth/token` | |
| `FINANCE_RESOURCE` | `ws-finance` (gateway) or `https://finance.worksuitecloud.com` (direct) | RFC 8707 `resource`; empty = not sent |
| `FINANCE_EVENTS_SECRET` | the subscriber secret Finance shows once | comma list during a rotation |
| `FINANCE_EVENTS_PULL` / `_MAX_ATTEMPTS` | `true` / `8` | then an event is a dead letter |
| `FINANCE_EVENTS_APPLY_TEST` | `false` | `true` only for a rehearsal against a test-mode Finance with `on` |
| `FINANCE_PLAN_PRICES` | `small=price_…,standard=…,pro=…,ultimate=…` | else looked up in Finance's catalogue by package code |
| `FINANCE_DEFAULT_COUNTRY` | `LK` | catalogue look-up |
| `FINANCE_USAGE_EMPTY_SIZE` | empty (send `app_hours.` as is) or a size | see §4 |
| `FINANCE_USAGE_START` | empty (from the moment the feed first runs in that mode) | ISO date to start earlier (Finance refuses > 72 h old) |
| `FINANCE_SHADOW_TOLERANCE_MINOR` | `0` | match tolerance in the shadow report |

nginx: nothing new — the receiver is under `/api/v1/` like the Stripe webhook.

## 3. Finance side (ws_finance; deploy and owner steps)

Releases needed on Finance before `shadow`:

- **C8 usage billing** (0.15.0, PR from `feat/c8-usage-billing`): `POST /v1/usage/records`, meters, rating, `usage.rated`.
- **C6 companion** (ws_finance #29): `GET /v1/service/profiles?accountRef=` (link look-up), `POST /v1/service/subscriptions/{id}/cancel`.
- **whoami livemode** (ws_finance PR from `feat/c9-whoami-livemode`): `GET /v1/service/whoami` tells a producer whether
  Finance is in test or live mode. Without it the shadow feed refuses to post (it cannot prove Finance is in test mode).

Finance `.env`:

```
finance.serviceClientsCsv      = …, worksuite-cloudpanel=cloudpanel
finance.serviceReadClientsCsv  = …, worksuite-cloudpanel=cloudpanel
finance.usageClientsCsv        = …, worksuite-cloudpanel=cloudpanel
finance.eventsClientsCsv       = …, worksuite-cloudpanel=cloudpanel
finance.usageBilling = on        finance.events = on        finance.eventDelivery = on
```

OneAuth: a confidential service client `worksuite-cloudpanel` (client_credentials, `sub = client_id`) with scopes
`wsc_billing.service`, `wsc_billing.service_read`, `wsc_billing.usage`, `wsc_billing.events` (through the gateway:
also a console credential mapped in `oneAuth.gatewayCredentialsCsv`).

Finance Admin:

1. **Catalogue**: product `cloudpanel` with packages `small`, `standard`, `pro`, `ultimate` — monthly recurring prices
   in **LKR** (C0: CloudPanel's plans are LKR; issuer PVT, to be confirmed against D8 which said LLC/USD) and USD if
   LLC customers are expected. Package codes must equal CloudPanel plan codes (events map back by `packageCode`).
2. **Meters** (Admin → Meters, product `cloudpanel`), see §4, with LKR price tiers.
3. **Events → Subscribers**: client `worksuite-cloudpanel`, URL `https://panel.livezentech.com/api/v1/webhooks/finance`,
   types `order.*`, `subscription.*`, `usage.rated`, `usage.invoiced` (others are recorded and ignored). Copy the secret
   once into the panel's `FINANCE_EVENTS_SECRET`.
4. **Usage → Links**: verify each customer's `cloudpanel` link (`finance.usageLinkVerification = verified`).

## 4. Usage meters

CloudPanel meters today (`InvoiceService::meter`, hourly, one `usage_records` row per running customer app):

| CloudPanel metric | Finance meter (alias = the metric) | Aggregation | Unit | Note |
|---|---|---|---|---|
| `app_hours.small` / `.standard` / `.pro` / `.ultimate` | `cloudpanel.app_hours.<size>` | sum | hour | price per hour = plan price ÷ 730 (CloudPanel's own rating) |
| `replica_hours.<size>` | `cloudpanel.replica_hours.<size>` | sum | copy-hour | copies beyond the first (SCL-10); **not in the C8 doc's table — add these meters** |
| `app_hours.` (empty size: C0 counted 23,243 rows for 4 orgs) | an alias on the meter the owner picks | sum | hour | or set `FINANCE_USAGE_EMPTY_SIZE=<size>` and the panel sends `app_hours.<size>`. CloudPanel's own invoice **skips** these rows today (no plan matches) |
| `ram_gb`, `storage_gb`, `bandwidth_gb` | — | — | — | **not metered by CloudPanel** (no writer of `bandwidth_gb` exists; RAM/storage are plan limits). Nothing is sent |

Each row is sent once: `{eventId: cp-usage-<usage_records.id>, accountRef: <organisation UUID>, metric, quantity
(decimal string), occurredAt: the metered hour (UTC, :00), dimension: app=<application id>}`, batches of ≤ 500, oldest
first. Outcomes (Finance → Cut-over, `finance:cutover usage`): `sent`/`replayed` done; `waiting` (no or unverified link,
retried daily); `late` (missed the 72 h window — report to WorkSuite billing for a manual charge); `rejected` (e.g.
`METER_UNKNOWN`: add the alias, then `finance:cutover usage --requeue=rejected`); `conflict` (never expected).

## 5. Profile links (each customer)

An organisation *is* the CloudPanel customer. Its owner (or billing manager) opens WorkSuite Finance and bills
CloudPanel to a billing profile: Billing profiles → Products → `cloudpanel`, target = the organisation's UUID (the
panel's Billing page shows the link button once `shadow`/`on`). WorkSuite billing verifies it in Finance. The panel
reads it nightly (`finance:links-sync`) and from every event's `productAccounts`; staff see per customer
`verified` / `unverified` / `none` / `ambiguous` on Finance → Cut-over (or `finance:cutover links`).

C0: 7 orgs, 0 linked. The 7 subscriptions (small 4, pro 1, ultimate 2) all need a verified link before `on`.

## 6. Shadow cycle (one full month)

1. Finance in **test** mode (or a separate test-mode Finance via `FINANCE_API_BASE`), §3 done, meters priced.
2. `FINANCE_BILLING=shadow`, `config:cache`, restart queue/schedule. `finance:cutover verify` → OK.
3. During the month: usage posts hourly; events arrive as `shadowed`. Watch Finance → Cut-over.
4. After the 1st (CloudPanel's own invoice) and 72 h later (Finance rates the closed month):
   `php artisan finance:cutover shadow-report --month=YYYY-MM --csv=/root/c9-shadow.csv` (exit 2 on a mismatch).
5. Owner reviews every `mismatch`. Known, explainable differences:
   - **Tax**: CloudPanel adds 19 % VAT; Finance applies its own tax rules (D8/D15). The report compares before tax.
   - **Monthly cap**: CloudPanel caps each app at one plan price per month (730 h); Finance sums a meter's hours per
     profile, so a 31-day month (744 h) bills ~14 h more per app unless the tiers include a cap. Owner decision.
   - **Group discounts** (CUST-5) exist only in CloudPanel; Finance needs a price agreement or promo per customer.
   - **`app_hours.` rows**: CloudPanel bills them as nothing today; Finance will bill them if a meter takes the alias.

If Finance ever answers a shadow record in **live** mode, the feed halts itself (`shadow_halt`) and verify fails.

## 7. Archive the old invoices (O9)

`php artisan finance:cutover archive --out=/var/backups/wscp/c9-archive-<date>` — read-only. Writes `pdf/<org>/<number>.pdf`,
`manifest.json` (format `cloudpanel-imported-invoices/1`, with a summary per kind × status × currency) and
`imported-totals.csv`. Check the summary against C0: **12 LKR invoices, 10 open = 22,377.95 (3,572.95 tax at 19 %),
2 paid = 16,290.53 (Livezen's own org, paid without a payment record)**. The files hold customer names and addresses:
keep them on the hosts, never in git or chat. Staff drafts (`INV-00001…`, status `draft`) and credit notes (`CN-…`) are listed
with their kind and status; the importer skips drafts.

### What Finance's importer needs (not built in C9)

C4's importer (`finance:import-wscloud`) reads wscloud only. CloudPanel's history needs a small
`finance:import-cloudpanel --manifest=<dir>/manifest.json [--dry-run|--apply]` in ws_finance, sharing C4's
`import_source_keys` (source `cloudpanel`, family `invoices`, ref = `sourceRef`):

| Manifest field | Finance `invoices` column |
|---|---|
| `number` (`INV-YYYYMM-XXXXXXXX`, `CN-…`) | `number` and `legacy_number` verbatim; **no Finance series** (O9: not renumbered) — needs `series` nullable for imported rows, or a retired `INV` legacy series |
| — | `kind = imported`, `livemode = 1`, `billing_profile_version = NULL` |
| `accountRef` | `profile_id` via the verified `cloudpanel` link of that organisation (unlinked → reported, not imported) |
| `issuer` (`LiveZen Hosting`, `BILLING_SELLER_*`) | `issuer_json` snapshot; `issuer_code` = the issuer the owner names (PVT for LKR) |
| `billTo` | `bill_to_json` (+ sha256) |
| `subtotalMinor`, `discountMinor`, `taxMinor`, `taxRateBp`, `totalMinor` | copied, never recomputed; tax as one `tax_json` line (label VAT, 1900 bp) |
| `amountPaidMinor`, `amountRefundedMinor`, `amountDueMinor`, `status` | copied; paid/refunded → `paid`, void → `void`; **open → open but not payable and no opening balance** (O9), unless the owner decides otherwise |
| `lines[]` | `invoice_items` (negative discount lines → invoice discount, as C4 does), `product_code = cloudpanel` |
| `issuedAt`, `dueAt`, `paidAt`, `periodStart/End` | dates |
| `pdf.path`, `pdf.sha256` | stored as the document's archived PDF (Finance renders its own PDFs otherwise) |

Open invoices (10, 22,377.95 incl. 19 % VAT): before `on`, either re-issue each in Finance (manual invoice, Finance
tax rules) and void it in CloudPanel, or write it off — the accountant's answer on the 19 % VAT decides (D15).

## 8. The window (owner-approved, after the shadow cycle)

1. Backups as in every panel deploy (`pg_dump dockermgr`, live tree, `web/dist`).
2. `finance:cutover freeze --note="C9 window"`.
3. `finance:cutover archive --out=…`; check the summary; open invoices handled per §7.
4. Finance: each paying customer's subscription created in Finance (staff subscription or service order, verified
   link), matching package; meters priced; subscriber URL live; Finance **live**.
5. Panel: `FINANCE_BILLING=on`, `config:cache`, restart queue/schedule.
6. `finance:cutover verify` → every line OK (`subscriptions_match`, `payments_off`, `links_verified`, no dead letters).
7. Replay one Finance event to the panel (Admin → Events → replay) → `applied` on Finance → Cut-over.
8. `finance:cutover unfreeze`. Stripe/PayPal dashboards: remove the panel's webhook endpoints (they answer 410).

## 9. Rollback

Before unfreeze: `FINANCE_BILLING=shadow` (or `off`), `config:cache`, restart, unfreeze. CloudPanel's money tables
(invoices, payments, refunds) are not written while `on` — only entitlements (plan, subscription status, suspension)
follow Finance's events — and Finance has charged nothing yet. After unfreeze: per
customer — Finance stops the subscription (staff), the panel goes back to `off`, CloudPanel invoices from the next
month. The migration is additive; `migrate:rollback` drops only the new tables and the three `subscriptions` columns.

## 10. Commands

| Command | What |
|---|---|
| `finance:cutover status` | switch, freeze, driver, credentials, link/event/usage counts, cursor, open CloudPanel invoices |
| `finance:cutover freeze --note=…` / `unfreeze` | the freeze |
| `finance:cutover verify [--json]` | every check above; exit 0 OK, 2 a failure |
| `finance:cutover links [--json]` | per organisation: plan, Finance profile, link state |
| `finance:cutover pull` / `retry` | events pull now / re-process failed events |
| `finance:cutover usage [--requeue=rejected\|waiting]` | usage feed counts |
| `finance:cutover shadow-report --month=YYYY-MM [--csv=…] [--json] [--offline]` | the comparison; exit 2 on a mismatch |
| `finance:cutover archive [--out=…] [--from=] [--to=] [--no-pdf]` | O9 archive |
| `finance:usage-push [--collect-only]`, `finance:events-pull`, `finance:links-sync [--org=]` | the scheduled jobs |

Staff screen: Admin → Finance → **Finance cut-over** (`/admin/finance/cutover`, platform staff with billing access).

## 11. Owner inputs

1. Issuer for CloudPanel invoices in Finance: PVT/LKR (C0 found LKR plans) or LLC/USD (D8's wording).
2. LKR (and USD?) catalogue prices for small/standard/pro/ultimate, and per-hour meter prices (or confirm plan ÷ 730).
3. The 730 h cap: keep (meter tiers) or accept Finance's plain hourly sum.
4. What `app_hours.` (empty size) rows bill as — a size, a default meter, or nothing (today: nothing).
5. The 10 open LKR invoices with 19 % VAT: re-issue in Finance or write off (accountant, D15).
6. Customer-group discounts: carry over as Finance price agreements or drop.
7. Confirm `FINANCE_LINK_URL` (the Finance page that starts a product link).
8. OneAuth service client `worksuite-cloudpanel` + its secret; Finance subscriber secret.
9. The shadow-cycle month and the cut-over window.
