<?php

namespace App\Drivers;

use App\Contracts\PaymentGateway;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Support\FinanceBilling;

/**
 * C9 "Stripe off": the payment driver while FINANCE_BILLING=on. CloudPanel takes no money and keeps no card; every
 * collection, card, subscription and refund belongs to WorkSuite Finance, so each call answers 409 billing_moved and
 * the provider portal is Finance's own pages. The Stripe and PayPal drivers stay in the code (and their tables stay
 * read-only) so switching back is a configuration change.
 */
class FinanceManagedPaymentGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'finance';
    }

    public function ensureCustomer(Organization $organization): string
    {
        throw FinanceBilling::moved();
    }

    public function attachPaymentMethod(Organization $organization, string $token): array
    {
        throw FinanceBilling::moved();
    }

    public function subscribe(Organization $organization, Plan $plan): string
    {
        throw FinanceBilling::moved();
    }

    public function portalUrl(Organization $organization, string $returnUrl): string
    {
        return FinanceBilling::webUrl();
    }

    public function collect(Organization $organization, Invoice $invoice): array
    {
        throw FinanceBilling::moved();
    }

    public function refund(Organization $organization, Invoice $invoice, int $amountCents, string $reason): ?string
    {
        throw FinanceBilling::moved();
    }

    public function cancel(Organization $organization, string $subscriptionId): void
    {
        throw FinanceBilling::moved();
    }
}
