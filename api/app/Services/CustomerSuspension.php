<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Organization;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

/**
 * CUS-2 suspension switch, shared by staff (Customers → Suspend / Reactivate) and, from C9, WorkSuite Finance events
 * (subscription.suspended / .reactivated). Suspending shows the "suspended" page on every app of the organisation and
 * remembers each app's status so reactivating puts it back.
 */
class CustomerSuspension
{
    public function suspend(Organization $org, string $reason, ?string $by, string $source = 'staff'): void
    {
        DB::transaction(function () use ($org, $reason, $by, $source) {
            $apps = Application::allTenants()->where('organization_id', $org->id)->where('status', '!=', 'suspended')->get(['id', 'status']);
            $settings = $org->settings ?? [];
            $settings['suspension'] = ['reason' => $reason, 'at' => now()->toIso8601ZuluString(), 'by' => $by]
                + ($source === 'staff' ? [] : ['source' => $source])
                + ['previous' => array_merge($settings['suspension']['previous'] ?? [], $apps->pluck('status', 'id')->all())];
            $org->forceFill(['settings' => $settings])->save();
            Application::allTenants()->whereIn('id', $apps->pluck('id'))->update(['status' => 'suspended']);
            Subscription::withoutGlobalScopes()->where('organization_id', $org->id)->update(['status' => 'suspended']);
        });
        app(AuditLogger::class)->log('customer.suspend', 'organizations', $org->id, array_filter(['reason' => $reason, 'source' => $source === 'staff' ? null : $source]), $org->id);
        rescue(fn () => app(TraefikConfigService::class)->push(), report: true);
    }

    public function reactivate(Organization $org, string $source = 'staff', string $subscriptionStatus = 'active'): void
    {
        DB::transaction(function () use ($org, $subscriptionStatus) {
            $settings = $org->settings ?? [];
            foreach ($settings['suspension']['previous'] ?? [] as $appId => $status) {
                Application::allTenants()->where('id', $appId)->where('status', 'suspended')->update(['status' => $status ?: 'running']);
            }
            unset($settings['suspension']);
            $org->forceFill(['settings' => $settings])->save();
            Subscription::withoutGlobalScopes()->where('organization_id', $org->id)->where('status', 'suspended')->update(['status' => $subscriptionStatus]);
        });
        app(AuditLogger::class)->log('customer.reactivate', 'organizations', $org->id, $source === 'staff' ? [] : ['source' => $source], $org->id);
        rescue(fn () => app(TraefikConfigService::class)->push(), report: true);
    }

    public function suspended(Organization $org): bool
    {
        return isset(($org->settings ?? [])['suspension']);
    }
}
