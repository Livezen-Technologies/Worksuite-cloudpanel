# Billing freeze (owner D6, 2026-12-05)

From **2026-12-05**, CloudPanel takes **no new billing features**. Only fixes go in: bugs, security, and what keeps
today's hosting customers invoiced correctly until they move.

Covered: plans' prices, subscriptions, invoices (`InvoiceService`, `config/billing.php`), payments
(`StripePaymentGateway`, `PAYMENT_DRIVER`), refunds, billing profiles, the customer Billing tab, the Finance & Billing
admin and the Stripe webhook (`POST /api/v1/webhooks/stripe`).

Billing moves to **WorkSuite Finance** (finance.worksuitecloud.com, repo ws_finance). The plan, phases and owner
decisions D1–D17 are in ws_finance PR #21, `docs/CENTRALIZATION-PLAN.md`. CloudPanel keeps metering, quotas,
provisioning and the suspension switch; later it posts usage to Finance and acts on Finance's subscription events
(phases C8–C9).

Not frozen: metering, quotas and everything that is not money.
