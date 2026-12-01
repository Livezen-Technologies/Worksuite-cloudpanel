<?php

/*
 * DEVOPS (docs/devops-agent/PLAN.md). Phase 1a: deterministic, read-only checks that open incidents in the staff
 * organisation. Owner decisions 2026-12-01: recommendation mode by default (nothing here changes anything).
 */
return [
    // Run the checks from the scheduler (`devops:check fast|slow`).
    'enabled' => (bool) env('DEVOPS_CHECKS_ENABLED', true),

    // Send a notification to the staff organisation's channels when an incident opens or gets worse. Off until
    // the owner has looked at the first results: incidents are always visible under Admin → AI DevOps.
    'notify' => (bool) env('DEVOPS_NOTIFY', false),

    // Where incidents live. Empty = the staff organisation (WSC_STAFF_ORGANIZATION_ID, else the oldest super admin's).
    'organization_id' => env('DEVOPS_ORGANIZATION_ID'),

    // Phase 1b (owner decisions D4, D8): incident analysis with the panel's model at low effort, inside a monthly budget.
    'ai_budget_usd' => (float) env('DEVOPS_AI_BUDGET_USD', 150),
    'ai_budget_notice_pct' => 80,
    'ai_effort_summary' => env('DEVOPS_AI_EFFORT_SUMMARY', 'low'),
    'ai_effort_chat' => env('DEVOPS_AI_EFFORT_CHAT', 'medium'),
    // Analyse an incident by itself when it opens at critical (costs one call each; off = only on request).
    'auto_analyze' => (bool) env('DEVOPS_AUTO_ANALYZE', false),

    'checks' => [
        \App\Devops\Checks\NodeHeartbeat::class,
        \App\Devops\Checks\NodeDisk::class,
        \App\Devops\Checks\ContainerState::class,
        \App\Devops\Checks\ContainerDbMemory::class,
        \App\Devops\Checks\DeploymentRecent::class,
        \App\Devops\Checks\EnterpriseUpdates::class,
        \App\Devops\Checks\AppMigrations::class,
        \App\Devops\Checks\DomainDnsGrace::class,
        \App\Devops\Checks\DomainRedirects::class,
        \App\Devops\Checks\TlsExpiry::class,
        \App\Devops\Checks\BackupHealth::class,
    ],

    'thresholds' => [
        'heartbeat_offline_seconds' => (int) env('DEVOPS_HEARTBEAT_OFFLINE_SECONDS', 180),
        'disk_warn_pct' => 85,
        'disk_fail_pct' => 95,
        // Time-to-full from the last 24 h of the root disk's samples.
        'disk_ttf_warn_hours' => 72,
        'disk_ttf_fail_hours' => 24,
        'disk_ttf_window_hours' => 24,
        'db_memory_warn_pct' => 90,
        'db_memory_fail_pct' => 97,
        'deployment_stuck_minutes' => 60,
        'enterprise_update_stuck_minutes' => 120,
        'tls_warn_days' => 14,
        'tls_fail_days' => 3,
        'restore_test_max_age_days' => 35,
        'redirect_max_hops' => 10,
    ],

    // Servers CloudPanel does not provision whose migrations it should watch through the signed
    // `GET /api/health?detail=migrations` (worksuite Core 1.97.0, WS-MONITOR-HMAC). "name=https://host,…".
    // Each server's .env needs `monitor.secret` = DEVOPS_MONITOR_SECRET.
    'monitor_targets' => env('DEVOPS_MONITOR_TARGETS', ''),
    'monitor_secret' => env('DEVOPS_MONITOR_SECRET'),
];
