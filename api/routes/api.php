<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Admin\Finance;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Customer;
use App\Http\Controllers\HookController;
use App\Http\Controllers\JobController;
use Illuminate\Support\Facades\Route;

/*
| Business API, base /api/v1 (docs/API.md). Every authenticated route is
| organisation-scoped (tenant), permission-checked (perm), idempotent on POST
| and audited on mutation.
*/

$uuid = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
Route::pattern('id', $uuid);

// Staff SSO part 2: WorkSuite Cloud's signed provisioning events (server to server, verified by JWKS).
Route::post('auth/wsc/provision', [AuthController::class, 'wscProvision'])->middleware('throttle:120,1')->name('auth.wsc.provision');
// SSO Phase B: OneAuth's back-channel logout (OIDC Back-Channel Logout 1.0, server to server, verified by JWKS).
Route::post('auth/wsc/backchannel-logout', [AuthController::class, 'wscBackchannelLogout'])->middleware('throttle:120,1')->name('auth.wsc.backchannel-logout');

Route::middleware('throttle:auth')->group(function () {
    Route::post('auth/register', [AuthController::class, 'register'])->name('auth.register');
    Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
    Route::get('auth/config', [AuthController::class, 'config'])->name('auth.config');
    // Launcher sign-in (OIDC third-party-initiated login): the browser route that is staff-panel's initiate_login_uri.
    Route::get('auth/wsc/start', [AuthController::class, 'wscStart'])->name('auth.wsc.start');
    Route::get('auth/sso/{provider}', [AuthController::class, 'ssoStart'])->where('provider', '[a-z_]+')->name('auth.sso.start');
    Route::post('auth/sso/callback', [AuthController::class, 'ssoFinish'])->name('auth.sso.finish');
    Route::post('auth/passkey/options', [\App\Http\Controllers\PasskeyController::class, 'loginOptions'])->name('auth.passkey-options');
    Route::post('auth/passkey/login', [\App\Http\Controllers\PasskeyController::class, 'login'])->name('auth.passkey-login');
    Route::post('auth/forgot-password', [\App\Http\Controllers\AccountRecoveryController::class, 'forgot'])->name('auth.forgot-password');
    Route::get('auth/invite/{token}', [\App\Http\Controllers\InviteController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->name('auth.invite.show');
    Route::post('auth/invite/{token}', [\App\Http\Controllers\InviteController::class, 'accept'])->where('token', '[A-Za-z0-9]{40}')->name('auth.invite.accept');
    Route::post('auth/reset-password', [\App\Http\Controllers\AccountRecoveryController::class, 'reset'])->name('auth.reset-password');
    Route::post('auth/verify-email', [\App\Http\Controllers\AccountRecoveryController::class, 'verify'])->name('auth.verify-email');
});
// MCL: the webmail container redeems a one-click sign-in token (bearer-checked, single use).
Route::get('webmail-sso/{token}', function (\Illuminate\Http\Request $request, string $token) {
    $login = app(\App\Services\MailService::class)->redeemWebmailToken($token, $request->bearerToken());

    return $login ? response()->json(['data' => $login]) : response()->json(['error' => ['code' => 'not_found', 'message' => 'Expired or unknown token.']], 404);
})->where('token', '[A-Za-z0-9]{40,80}')->middleware('throttle:api')->name('webmail.sso');
Route::get('git/oauth/{provider}/callback', [\App\Http\Controllers\GitSourceController::class, 'oauthCallback'])->whereIn('provider', ['github', 'gitlab'])->middleware('throttle:20,1')->name('git.oauth.callback');
Route::post('site/contact', [\App\Http\Controllers\SiteController::class, 'contact'])->middleware('throttle:5,1')->name('site.contact');
Route::post('hooks/git/{project}', [HookController::class, 'git'])->middleware('throttle:api')->name('hooks.git');
Route::match(['get', 'post'], 'hooks/wake', [HookController::class, 'wake'])->middleware('throttle:20,1')->name('hooks.wake');
// A locked app's maintenance page, fetched by Traefik (never by the visitor directly); cached, so no per-IP throttle.
Route::get('hooks/maintenance/{app}', [\App\Http\Controllers\MaintenancePageController::class, 'show'])->whereUuid('app')->name('hooks.maintenance');
// The app's own in-app notice of a scheduled window (CORS for the app's verified domains); cached 60 s.
Route::get('hooks/maintenance-notice/{app}', [\App\Http\Controllers\MaintenanceNoticeController::class, 'show'])->whereUuid('app')->name('hooks.maintenance-notice');
// CF-PROXY: the edges route https://<proxied domain>/.well-known/livezen-check/<nonce> here; the HMAC
// of the nonce proves the request went through the customer's Cloudflare to us. Stateless, no data.
Route::get('hooks/livezen-check/{nonce}', fn (string $nonce) => response(\App\Services\CloudflareProxyCheck::answer($nonce), 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']))
    ->where('nonce', '[A-Za-z0-9]{16,64}')->middleware('throttle:120,1')->name('hooks.livezen-check');
Route::post('hooks/scheduled-jobs/{id}/{token}', [HookController::class, 'scheduledJob'])->middleware('throttle:api')->name('hooks.scheduled-job');
Route::get('backup-download/{id}', [\App\Http\Controllers\SignedFileController::class, 'backupDownload'])->middleware('signed')->name('backup.download');
Route::match(['get', 'post'], 'shares/{token}', [\App\Http\Controllers\ShareController::class, 'show'])->middleware('throttle:api')->where('token', '[A-Za-z0-9]{40}')->name('files.share-public');
Route::get('file-downloads/{id}', [\App\Http\Controllers\SignedFileController::class, 'fileDownload'])->middleware('signed')->name('files.transfer');
Route::get('invoices/{id}/pdf', [\App\Http\Controllers\SignedFileController::class, 'invoicePdf'])->middleware('signed')->name('invoice.pdf');
Route::get('status', [Admin\StatusPageController::class, 'public'])->middleware('throttle:api')->name('status.public');
// Legacy (CLOUDPANEL_LEGACY_BILLING, default off): 404 unless the panel's own Stripe/PayPal billing is switched on.
Route::post('webhooks/stripe', [\App\Http\Controllers\StripeWebhookController::class, 'handle'])->middleware(['throttle:api', 'legacy.billing'])->name('webhooks.stripe');
Route::post('webhooks/paypal', [\App\Http\Controllers\PayPalWebhookController::class, 'handle'])->middleware(['throttle:api', 'legacy.billing'])->name('webhooks.paypal');
// Commerce rule: Cloud Admin's Store provisioning hook (Bearer CLOUDPANEL_STORE_API_TOKEN) sets the plan entitlement.
Route::post('service/plans', [\App\Http\Controllers\StoreServicePlanController::class, 'handle'])->middleware('throttle:api')->name('store.service-plans');
// C9: WorkSuite Finance's signed events (X-WS-Signature). 404 while FINANCE_BILLING=off.
Route::post('webhooks/finance', [\App\Http\Controllers\FinanceEventController::class, 'handle'])->middleware('throttle:api')->name('webhooks.finance');

// `gateway`: API Management callers (WS-API-Gateway assertion, off by default; app./me./auth./jobs./enterprise. only).
Route::middleware(['auth:sanctum,gateway', 'tenant', 'admin.network', 'throttle:api', 'idempotent', 'audit', 'project.role'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    // Enterprise provisioning (docs/ENTERPRISE_API.md): Cloud Admin's service API, token ability enterprise.deploy.
    Route::prefix('enterprise')->middleware('perm:enterprise.deploy')->name('enterprise.')->group(function () {
        $ctl = \App\Http\Controllers\Enterprise\DeploymentController::class;
        Route::get('options', [$ctl, 'options'])->name('options');
        Route::get('slug-availability', [$ctl, 'slug'])->name('slug');
        Route::get('deployments', [$ctl, 'index'])->name('deployments.index');
        Route::post('deployments', [$ctl, 'store'])->name('deployments.store');
        Route::get('deployments/{ref}', [$ctl, 'show'])->where('ref', '[A-Za-z0-9_-]{1,64}')->name('deployments.show');
        Route::get('deployments/{ref}/logs', [$ctl, 'logs'])->where('ref', '[A-Za-z0-9_-]{1,64}')->name('deployments.logs');
        Route::post('deployments/{ref}/configure', [$ctl, 'configure'])->where('ref', '[A-Za-z0-9_-]{1,64}')->name('deployments.configure');
        Route::post('deployments/{ref}/actions/{action}', [$ctl, 'action'])->where(['ref' => '[A-Za-z0-9_-]{1,64}', 'action' => 'restart|stop|start|redeploy'])->name('deployments.action');
        Route::post('deployments/{ref}/purge', [$ctl, 'purge'])->where('ref', '[A-Za-z0-9_-]{1,64}')->name('deployments.purge');
        Route::get('versions', [$ctl, 'versions'])->name('versions');
        Route::get('nodes', [$ctl, 'nodes'])->name('nodes');
        $r = ['ref' => '[A-Za-z0-9_-]{1,64}', 'domain' => '[A-Za-z0-9.-]{1,253}', 'step' => '[a-z_]{1,40}'];
        Route::post('deployments/{ref}/resize', [$ctl, 'resize'])->where($r)->name('deployments.resize');
        Route::post('deployments/{ref}/plan', [$ctl, 'plan'])->where($r)->name('deployments.plan');
        Route::get('deployments/{ref}/metrics', [$ctl, 'metrics'])->where($r)->name('deployments.metrics');
        Route::post('deployments/{ref}/domains', [$ctl, 'addDomain'])->where($r)->name('deployments.domains.store');
        Route::post('deployments/{ref}/domains/{domain}/verify', [$ctl, 'verifyDomain'])->where($r)->name('deployments.domains.verify');
        Route::post('deployments/{ref}/domains/{domain}/primary', [$ctl, 'primaryDomain'])->where($r)->name('deployments.domains.primary');
        Route::delete('deployments/{ref}/domains/{domain}', [$ctl, 'removeDomain'])->where($r)->name('deployments.domains.destroy');
        Route::post('deployments/{ref}/licence-refresh', [$ctl, 'licenceRefresh'])->where($r)->name('deployments.licence-refresh');
        Route::post('deployments/{ref}/licence-activate', [$ctl, 'licenceActivate'])->where($r)->name('deployments.licence-activate');
        Route::post('deployments/{ref}/steps/{step}/retry', [$ctl, 'retry'])->where($r)->name('deployments.steps.retry');
        // Updates tab: backup first, redeploy on a newer tag, roll back on failure (EnterpriseUpdateService).
        $uc = \App\Http\Controllers\Enterprise\DeploymentUpdateController::class;
        $u = ['ref' => '[A-Za-z0-9_-]{1,64}', 'updateId' => '[0-9a-fA-F-]{36}'];
        Route::get('deployments/{ref}/updates', [$uc, 'show'])->where($u)->name('deployments.updates');
        Route::post('deployments/{ref}/updates/refresh', [$uc, 'refresh'])->where($u)->middleware('throttle:6,1')->name('deployments.updates.refresh');
        Route::match(['put', 'patch'], 'deployments/{ref}/updates/settings', [$uc, 'settings'])->where($u)->name('deployments.updates.settings');
        Route::post('deployments/{ref}/updates', [$uc, 'store'])->where($u)->middleware('throttle:10,1')->name('deployments.updates.store');
        Route::post('deployments/{ref}/updates/{updateId}/cancel', [$uc, 'cancel'])->where($u)->name('deployments.updates.cancel');
        Route::post('deployments/{ref}/updates/{updateId}/restore', [$uc, 'restore'])->where($u)->middleware('throttle:5,1')->name('deployments.updates.restore');
        // Part F: the deployment page's CloudPanel tabs, delegated to the project features of the deployment's project.
        $pc = \App\Http\Controllers\Enterprise\DeploymentProjectController::class;
        $f = ['ref' => '[A-Za-z0-9_-]{1,64}', 'domainId' => '[0-9a-fA-F-]{36}', 'entryId' => '[0-9a-fA-F-]{36}', 'ruleId' => '[0-9a-fA-F-]{36}',
            'backupId' => '[0-9a-fA-F-]{36}', 'artifactId' => '[0-9a-fA-F-]{36}', 'userId' => '[0-9a-fA-F-]{36}', 'lock' => 'lock|unlock'];
        Route::prefix('deployments/{ref}')->name('deployments.')->group(function () use ($pc, $f) {
            Route::get('dns', [$pc, 'dns'])->where($f)->name('dns');
            Route::post('dns/domains', [$pc, 'dnsStore'])->where($f)->middleware('throttle:30,1')->name('dns.store');
            Route::get('dns/domains/{domainId}', [$pc, 'dnsShow'])->where($f)->name('dns.show');
            Route::patch('dns/domains/{domainId}', [$pc, 'dnsUpdate'])->where($f)->name('dns.update');
            Route::delete('dns/domains/{domainId}', [$pc, 'dnsDestroy'])->where($f)->name('dns.destroy');
            Route::post('dns/domains/{domainId}/validate', [$pc, 'dnsValidate'])->where($f)->middleware('throttle:20,1')->name('dns.validate');
            Route::post('dns/domains/{domainId}/publish', [$pc, 'dnsPublish'])->where($f)->middleware('throttle:20,1')->name('dns.publish');
            Route::post('dns/domains/{domainId}/certificate', [$pc, 'dnsCertificate'])->where($f)->middleware('throttle:10,1')->name('dns.certificate');
            Route::get('dns/domains/{domainId}/zone-records', [$pc, 'dnsZoneRecords'])->where($f)->name('dns.zone-records');
            Route::get('dns/history', [$pc, 'dnsHistory'])->where($f)->name('dns.history');
            Route::get('firewall', [$pc, 'firewall'])->where($f)->name('firewall');
            Route::post('firewall/ips', [$pc, 'firewallIpStore'])->where($f)->middleware('throttle:30,1')->name('firewall.ips.store');
            Route::delete('firewall/ips/{entryId}', [$pc, 'firewallIpDestroy'])->where($f)->name('firewall.ips.destroy');
            Route::post('firewall/rate-limits', [$pc, 'firewallRuleStore'])->where($f)->middleware('throttle:30,1')->name('firewall.rules.store');
            Route::delete('firewall/rate-limits/{ruleId}', [$pc, 'firewallRuleDestroy'])->where($f)->name('firewall.rules.destroy');
            Route::post('firewall/{lock}', [$pc, 'firewallLock'])->where($f)->name('firewall.lock');
            Route::get('security', [$pc, 'security'])->where($f)->name('security');
            Route::match(['put', 'patch'], 'security/members/{userId}', [$pc, 'memberSet'])->where($f)->name('security.members.set');
            Route::delete('security/members/{userId}', [$pc, 'memberRemove'])->where($f)->name('security.members.remove');
            // Security → Blocked IPs: unblock (bulk), unblock and allow-list, block, the allow list (DeploymentSecurityController).
            $sc = \App\Http\Controllers\Enterprise\DeploymentSecurityController::class;
            Route::post('security/blocked/unblock', [$sc, 'unblock'])->where($f)->middleware('throttle:30,1')->name('security.blocked.unblock');
            Route::post('security/blocked/allow', [$sc, 'allow'])->where($f)->middleware('throttle:30,1')->name('security.blocked.allow');
            Route::post('security/blocked', [$sc, 'block'])->where($f)->middleware('throttle:30,1')->name('security.blocked.store');
            Route::get('security/allowlist', [$sc, 'allowlist'])->where($f)->name('security.allowlist');
            Route::delete('security/allowlist/{entryId}', [$sc, 'allowRemove'])->where($f)->name('security.allowlist.destroy');
            Route::get('settings', [$pc, 'settings'])->where($f)->name('settings');
            Route::patch('settings', [$pc, 'updateSettings'])->where($f)->name('settings.update');
            Route::get('backups', [$pc, 'backups'])->where($f)->name('backups');
            Route::post('backups', [$pc, 'backupRun'])->where($f)->middleware('throttle:10,1')->name('backups.run');
            Route::match(['put', 'patch'], 'backups/schedule', [$pc, 'backupSchedule'])->where($f)->name('backups.schedule');
            Route::get('backups/{backupId}', [$pc, 'backupShow'])->where($f)->name('backups.show');
            Route::post('backups/{backupId}/restore', [$pc, 'backupRestore'])->where($f)->middleware('throttle:5,1')->name('backups.restore');
            Route::post('backups/{backupId}/artifacts/{artifactId}/download', [$pc, 'backupDownload'])->where($f)->middleware('throttle:20,1')->name('backups.download');
            Route::get('monitor', [$pc, 'monitor'])->where($f)->name('monitor');
            Route::get('resources', [$pc, 'resources'])->where($f)->name('resources');
            Route::get('scale', [$pc, 'scale'])->where($f)->name('scale');
            Route::post('scale', [$pc, 'updateScale'])->where($f)->name('scale.update');
            Route::match(['put', 'patch'], 'scale/quotas', [$pc, 'scaleQuotas'])->where($f)->name('scale.quotas');
        });
        Route::delete('deployments/{ref}', [$ctl, 'destroy'])->where('ref', '[A-Za-z0-9_-]{1,64}')->name('deployments.destroy');
    });
    Route::get('me', [AuthController::class, 'me'])->name('me.show');
    Route::patch('me/profile', [\App\Http\Controllers\MeController::class, 'profile'])->name('me.profile');
    Route::post('me/password', [\App\Http\Controllers\MeController::class, 'password'])->middleware('throttle:5,10')->name('me.password');
    Route::get('me/sessions', [\App\Http\Controllers\MeController::class, 'sessions'])->name('me.sessions');
    Route::delete('me/sessions', [\App\Http\Controllers\MeController::class, 'endSession'])->name('me.sessions.end-others');
    Route::delete('me/sessions/{id}', [\App\Http\Controllers\MeController::class, 'endSession'])->name('me.sessions.end');
    // Self-service organisations, from the customer portal's account menu.
    Route::post('organizations', [\App\Http\Controllers\OrganizationController::class, 'store'])->middleware('throttle:5,10')->name('organizations.store');
    Route::post('me/organization', [\App\Http\Controllers\OrganizationController::class, 'switch'])->name('me.organization');
    Route::post('me/verify-email', [\App\Http\Controllers\AccountRecoveryController::class, 'resend'])->middleware('throttle:3,10')->name('me.verify-email');
    Route::match(['get', 'patch'], 'me/email-preferences', [Admin\EmailTemplateController::class, 'preferences'])->name('me.email-preferences');
    Route::post('me/mfa/enable', [AuthController::class, 'mfaEnable'])->name('me.mfa-enable');
    Route::post('me/mfa/confirm', [AuthController::class, 'mfaConfirm'])->name('me.mfa-confirm');
    Route::post('me/mfa/disable', [AuthController::class, 'mfaDisable'])->name('me.mfa-disable');
    Route::post('me/mfa/recovery-codes', [AuthController::class, 'mfaRecoveryCodes'])->name('me.mfa-recovery-codes');
    Route::get('me/sign-in-apps', [AuthController::class, 'signInApps'])->name('me.sign-in-apps');
    Route::patch('me/sign-in-apps/{provider}', [AuthController::class, 'updateSignInApp'])->where('provider', '[a-z_]+')->name('me.sign-in-apps.update');
    Route::get('me/ssh-keys', [\App\Http\Controllers\SshKeyController::class, 'index'])->name('me.ssh-keys.index');
    Route::post('me/ssh-keys', [\App\Http\Controllers\SshKeyController::class, 'store'])->middleware('throttle:20,1')->name('me.ssh-keys.store');
    Route::post('me/ssh-keys/generate', [\App\Http\Controllers\SshKeyController::class, 'generate'])->middleware('throttle:10,1')->name('me.ssh-keys.generate');
    Route::delete('me/ssh-keys/{id}', [\App\Http\Controllers\SshKeyController::class, 'destroy'])->name('me.ssh-keys.destroy');
    Route::get('me/passkeys', [\App\Http\Controllers\PasskeyController::class, 'index'])->name('me.passkeys.index');
    Route::post('me/passkeys/options', [\App\Http\Controllers\PasskeyController::class, 'registrationOptions'])->name('me.passkeys.options');
    Route::post('me/passkeys', [\App\Http\Controllers\PasskeyController::class, 'store'])->name('me.passkeys.store');
    Route::patch('me/passkeys/{id}', [\App\Http\Controllers\PasskeyController::class, 'update'])->name('me.passkeys.update');
    Route::delete('me/passkeys/{id}', [\App\Http\Controllers\PasskeyController::class, 'destroy'])->name('me.passkeys.destroy');

    // TBL-4: saved table views (personal, or shared with the organisation).
    Route::get('table-views', [\App\Http\Controllers\TableViewController::class, 'index'])->name('table-views.index');
    Route::post('table-views', [\App\Http\Controllers\TableViewController::class, 'store'])->name('table-views.store');
    Route::patch('table-views/{id}', [\App\Http\Controllers\TableViewController::class, 'update'])->name('table-views.update');
    Route::delete('table-views/{id}', [\App\Http\Controllers\TableViewController::class, 'destroy'])->name('table-views.destroy');

    Route::get('jobs', [JobController::class, 'index'])->name('jobs.index');
    Route::get('jobs/{id}', [JobController::class, 'show'])->name('jobs.show');
    Route::get('search', [Admin\DashboardController::class, 'search'])->name('search');

    // API tokens (own) and approvals (decisions are checked in the service).
    Route::get('api-tokens', [Admin\ApiTokenController::class, 'index'])->name('api-tokens.index');
    Route::post('api-tokens', [Admin\ApiTokenController::class, 'store'])->name('api-tokens.store');
    Route::delete('api-tokens/{id}', [Admin\ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');
    // Approval Center (docs/attention-approvals/PLAN.md). Everyone sees their own requests; approvals.view sees all.
    Route::get('approvals/overview', [Admin\ApprovalController::class, 'overview'])->name('approvals.overview');
    Route::get('approvals/types', [Admin\ApprovalController::class, 'types'])->middleware('perm:approvals.view|approvals.configure')->name('approvals.types.index');
    Route::patch('approvals/types/{id}', [Admin\ApprovalController::class, 'updateType'])->whereUuid('id')->middleware('perm:approvals.configure')->name('approvals.types.update');
    Route::get('approvals', [Admin\ApprovalController::class, 'index'])->name('approvals.index');
    Route::get('approvals/{id}', [Admin\ApprovalController::class, 'show'])->whereUuid('id')->name('approvals.show');
    Route::post('approvals/{id}/approve', [Admin\ApprovalController::class, 'approve'])->whereUuid('id')->middleware('perm:approvals.decide|ssh.approve')->name('approvals.approve');
    Route::post('approvals/{id}/reject', [Admin\ApprovalController::class, 'reject'])->whereUuid('id')->middleware('perm:approvals.decide|ssh.approve')->name('approvals.reject');
    Route::post('approvals/{id}/cancel', [Admin\ApprovalController::class, 'cancel'])->whereUuid('id')->name('approvals.cancel');
    Route::post('approvals/{id}/comment', [Admin\ApprovalController::class, 'comment'])->whereUuid('id')->name('approvals.comment');

    // Attention Center (docs/attention-approvals/PLAN.md).
    Route::get('attention/counters', [Admin\AttentionController::class, 'counters'])->name('attention.counters');
    Route::middleware('perm:attention.view')->group(function () {
        Route::get('attention/overview', [Admin\AttentionController::class, 'overview'])->name('attention.overview');
        Route::get('attention/cases', [Admin\AttentionController::class, 'index'])->name('attention.cases.index');
        Route::get('attention/cases/{id}', [Admin\AttentionController::class, 'show'])->whereUuid('id')->name('attention.cases.show');
        Route::get('attention/activity', [Admin\AttentionController::class, 'activity'])->name('attention.activity');
        Route::get('attention/rules', [Admin\AttentionController::class, 'rules'])->name('attention.rules.index');
        Route::get('attention/settings', [Admin\AttentionController::class, 'settings'])->name('attention.settings');
        Route::get('attention/people', [Admin\AttentionController::class, 'people'])->name('attention.people');
    });
    Route::middleware('perm:attention.manage')->group(function () {
        Route::post('attention/cases/{id}/acknowledge', [Admin\AttentionController::class, 'acknowledge'])->whereUuid('id')->name('attention.cases.acknowledge');
        Route::post('attention/cases/{id}/assign', [Admin\AttentionController::class, 'assign'])->whereUuid('id')->name('attention.cases.assign');
        Route::post('attention/cases/{id}/priority', [Admin\AttentionController::class, 'priority'])->whereUuid('id')->name('attention.cases.priority');
        Route::post('attention/cases/{id}/comment', [Admin\AttentionController::class, 'comment'])->whereUuid('id')->name('attention.cases.comment');
        Route::post('attention/cases/{id}/resolve', [Admin\AttentionController::class, 'resolve'])->whereUuid('id')->name('attention.cases.resolve');
    });
    Route::middleware('perm:attention.rules')->group(function () {
        Route::patch('attention/rules/{id}', [Admin\AttentionController::class, 'updateRule'])->whereUuid('id')->name('attention.rules.update');
        Route::patch('attention/settings', [Admin\AttentionController::class, 'updateSettings'])->name('attention.settings.update');
    });

    $view = 'perm:resources.view|servers.view';

    Route::get('dashboard', [Admin\DashboardController::class, 'dashboard'])->middleware($view)->name('dashboard');
    Route::get('metrics', [Admin\DashboardController::class, 'metrics'])->middleware($view)->name('metrics');

    // Partner provisioning (WorkSuite Cloud) — platform staff only, checked in the controller.
    Route::get('partner-overview', [Admin\PartnerController::class, 'overview'])->middleware('perm:servers.view')->name('partner.overview');
    Route::patch('partner-clients/{id}', [Admin\PartnerController::class, 'update'])->middleware('perm:settings.manage')->name('partner.clients.update');

    // Servers & agents
    Route::middleware('perm:servers.view')->group(function () {
        Route::get('servers', [Admin\ServerController::class, 'index'])->name('servers.index');
        Route::get('servers/{id}', [Admin\ServerController::class, 'show'])->name('servers.show');
        Route::get('servers/{id}/residents', [Admin\ServerController::class, 'residents'])->name('servers.residents');
        Route::get('servers/{id}/verification', [Admin\ServerController::class, 'verification'])->name('servers.verification');
        Route::get('servers/{id}/containers', [Admin\ServerController::class, 'containers'])->name('servers.containers');
        Route::get('servers/{id}/cleanup', [Admin\CleanupController::class, 'show'])->name('servers.cleanup');
        Route::get('servers/{id}/system-services', [Admin\SystemServiceController::class, 'show'])->name('servers.services');
        Route::get('servers/{id}/tunnel', [Admin\TunnelController::class, 'show'])->name('servers.tunnel');
        Route::get('servers/{id}/proxy/adoptable', [Admin\ProxyAdoptionController::class, 'show'])->name('servers.proxy.adoptable');
        Route::get('mesh', [Admin\MeshController::class, 'show'])->name('mesh.show');
        Route::get('vpn/networks', [Admin\VpnNetworkController::class, 'index'])->name('vpn.networks.index');
        Route::get('vpn/networks/suggest', [Admin\VpnNetworkController::class, 'suggest'])->name('vpn.networks.suggest');
    });
    Route::middleware('perm:servers.manage')->group(function () {
        Route::post('servers', [Admin\ServerController::class, 'store'])->name('servers.store');
        Route::patch('servers/{id}', [Admin\ServerController::class, 'update'])->name('servers.update');
        Route::post('servers/enrollment', [Admin\ServerController::class, 'enrollment'])->name('servers.enrollment');
        Route::patch('servers/{id}/cleanup', [Admin\CleanupController::class, 'update'])->name('servers.cleanup.update');
        Route::post('servers/{id}/cleanup', [Admin\CleanupController::class, 'run'])->name('servers.cleanup.run');
        Route::post('servers/{id}/system-services/refresh', [Admin\SystemServiceController::class, 'refresh'])->name('servers.services.refresh');
        Route::post('servers/{id}/system-services/action', [Admin\SystemServiceController::class, 'action'])->name('servers.services.action');
        Route::post('servers/{id}/system-services/install', [Admin\SystemServiceController::class, 'install'])->name('servers.services.install');
        Route::post('servers/{id}/system-services', [Admin\SystemServiceController::class, 'store'])->name('servers.services.store');
        Route::delete('servers/{id}/system-services', [Admin\SystemServiceController::class, 'destroy'])->name('servers.services.destroy');
        Route::post('servers/{id}/system-services/logs', [Admin\SystemServiceController::class, 'logs'])->name('servers.services.logs');
        Route::patch('servers/{id}/system-services/watch', [Admin\SystemServiceController::class, 'watch'])->name('servers.services.watch');
        Route::post('servers/{id}/tunnel', [Admin\TunnelController::class, 'enable'])->name('servers.tunnel.enable');
        Route::post('mesh/servers/{id}', [Admin\MeshController::class, 'join'])->name('mesh.join');
        Route::delete('mesh/servers/{id}', [Admin\MeshController::class, 'leave'])->name('mesh.leave');
        Route::post('mesh/apply', [Admin\MeshController::class, 'apply'])->name('mesh.apply');
        Route::post('vpn/networks', [Admin\VpnNetworkController::class, 'store'])->name('vpn.networks.store');
        Route::patch('vpn/networks/{id}', [Admin\VpnNetworkController::class, 'update'])->name('vpn.networks.update');
        Route::delete('vpn/networks/{id}', [Admin\VpnNetworkController::class, 'destroy'])->name('vpn.networks.destroy');
        Route::post('vpn/networks/{id}/deploy', [Admin\VpnNetworkController::class, 'deploy'])->name('vpn.networks.deploy');
        Route::post('vpn/networks/{id}/stop', [Admin\VpnNetworkController::class, 'stop'])->name('vpn.networks.stop');
        Route::post('vpn/networks/{id}/status', [Admin\VpnNetworkController::class, 'status'])->name('vpn.networks.status');
        Route::post('mesh/servers/{id}/ssh-lock', [Admin\MeshController::class, 'lockSsh'])->name('mesh.ssh-lock');
        Route::post('mesh/servers/{id}/ssh-lock/confirm', [Admin\MeshController::class, 'confirmSsh'])->name('mesh.ssh-lock.confirm');
        Route::delete('mesh/servers/{id}/ssh-lock', [Admin\MeshController::class, 'unlockSsh'])->name('mesh.ssh-lock.destroy');
        Route::post('mesh/vpn-peers', [Admin\MeshController::class, 'addPeer'])->name('mesh.vpn-peers.store');
        Route::delete('mesh/vpn-peers/{id}', [Admin\MeshController::class, 'revokePeer'])->name('mesh.vpn-peers.destroy');
        Route::post('servers/{id}/proxy/scan', [Admin\ProxyAdoptionController::class, 'scan'])->name('servers.proxy.scan');
        Route::post('servers/{id}/proxy/adopt', [Admin\ProxyAdoptionController::class, 'adopt'])->name('servers.proxy.adopt');
        Route::post('servers/{id}/tunnel/sync', [Admin\TunnelController::class, 'sync'])->name('servers.tunnel.sync');
        Route::post('servers/{id}/tunnel/restart', [Admin\TunnelController::class, 'restart'])->name('servers.tunnel.restart');
        Route::patch('servers/{id}/tunnel', [Admin\TunnelController::class, 'update'])->name('servers.tunnel.update');
        Route::delete('servers/{id}/tunnel', [Admin\TunnelController::class, 'disable'])->name('servers.tunnel.disable');
        Route::post('servers/agents/update', [Admin\ServerController::class, 'updateAllAgents'])->name('servers.agents.update');
        Route::post('servers/{id}/agent/revoke', [Admin\ServerController::class, 'revokeAgent'])->name('servers.agent.revoke');
        Route::post('servers/{id}/drain', [Admin\ServerController::class, 'drain'])->name('servers.drain');
        Route::post('servers/{id}/maintenance', [Admin\ServerController::class, 'maintenance'])->name('servers.maintenance');
        Route::post('servers/{id}/agent/{action}', [Admin\ServerController::class, 'agent'])->whereIn('action', ['restart', 'update'])->name('servers.agent');
    });
    Route::delete('servers/{id}', [Admin\ServerController::class, 'destroy'])->middleware('perm:servers.manage|production.delete')->name('servers.destroy');

    // Containers
    Route::middleware('perm:resources.view')->group(function () {
        Route::get('containers', [Admin\ContainerController::class, 'index'])->name('containers.index');
        Route::get('containers/{id}', [Admin\ContainerController::class, 'show'])->name('containers.show');
        Route::post('containers/prune-preview', [Admin\ContainerController::class, 'prunePreview'])->name('containers.prune-preview');
    });
    Route::get('containers/{id}/logs', [Admin\ContainerController::class, 'logs'])->middleware('perm:logs.view')->name('containers.logs');
    Route::post('containers', [Admin\ContainerController::class, 'store'])->middleware('perm:deploy|containers.operate')->name('containers.store');
    Route::middleware('perm:containers.operate|production.delete')->group(function () {
        Route::post('containers/{id}/actions', [Admin\ContainerController::class, 'action'])->name('containers.action');
        Route::post('containers/bulk-actions', [Admin\ContainerController::class, 'bulk'])->name('containers.bulk');
        Route::post('containers/prune', [Admin\ContainerController::class, 'prune'])->name('containers.prune');
    });
    Route::post('containers/{id}/terminal-sessions', [Admin\ContainerController::class, 'terminal'])->middleware('perm:terminal')->name('containers.terminal');
    Route::delete('terminal-sessions/{id}', [Admin\ContainerController::class, 'endTerminal'])->middleware('perm:terminal')->name('terminal-sessions.end');
    Route::get('terminal-sessions', [Admin\TerminalSessionController::class, 'index'])->middleware('perm:logs.view|terminal')->name('terminal-sessions.index');
    Route::get('terminal-sessions/{id}/recording', [Admin\TerminalSessionController::class, 'recording'])->middleware('perm:logs.view')->name('terminal-sessions.recording');

    // Applications & deployments
    Route::middleware('perm:resources.view')->group(function () {
        Route::get('applications', [Admin\ApplicationController::class, 'index'])->name('applications.index');
        Route::get('applications/{id}', [Admin\ApplicationController::class, 'show'])->name('applications.show');
        Route::get('applications/{id}/releases', [Admin\ApplicationController::class, 'releases'])->name('applications.releases');
        Route::get('applications/{id}/git', [Admin\AppGitController::class, 'show'])->name('applications.git');
        Route::get('applications/{id}/scaling', [Admin\ScalingController::class, 'show'])->name('applications.scaling');
        Route::get('builds/usage', Admin\BuildUsageController::class)->name('builds.usage');
        Route::get('templates', [Admin\TemplateController::class, 'index'])->name('templates.index');
        Route::get('templates/{template}', [Admin\TemplateController::class, 'show'])->name('templates.show');
        Route::get('template-installs', [Admin\TemplateController::class, 'installs'])->name('template-installs.index');
        Route::get('projects', [Admin\ProjectController::class, 'index'])->name('projects.index');
        Route::get('projects/{id}', [Admin\ProjectController::class, 'show'])->name('projects.show');
        Route::get('projects/{id}/canvas', [Admin\ProjectController::class, 'canvas'])->name('projects.canvas');
        Route::get('projects/{id}/backups', [\App\Http\Controllers\ProjectBackupController::class, 'index'])->name('projects.backups');
        Route::get('projects/{id}/dashboard', \App\Http\Controllers\ProjectDashboardController::class)->name('projects.dashboard');
        // PWS: the project workspace and its members; the project role is checked in the controller.
        Route::get('projects/{id}/workspace', [\App\Http\Controllers\ProjectWorkspaceController::class, 'show'])->name('projects.workspace');
        // PWS-C: project databases and volumes; the project role is checked in the controller.
        Route::get('projects/{id}/databases', [\App\Http\Controllers\ProjectResourceController::class, 'databases'])->name('projects.databases');
        Route::post('projects/{id}/databases', [\App\Http\Controllers\ProjectResourceController::class, 'storeDatabase'])->name('projects.databases.store');
        Route::post('projects/{id}/databases/{dbId}/attach', [\App\Http\Controllers\ProjectResourceController::class, 'attachDatabase'])->whereUuid(['dbId'])->name('projects.databases.attach');
        Route::delete('projects/{id}/databases/{dbId}', [\App\Http\Controllers\ProjectResourceController::class, 'detachDatabase'])->whereUuid(['dbId'])->name('projects.databases.detach');
        Route::get('projects/{id}/databases/{dbId}/credentials', [\App\Http\Controllers\ProjectResourceController::class, 'credentials'])->whereUuid(['dbId'])->name('projects.databases.credentials');
        Route::get('projects/{id}/volumes', [\App\Http\Controllers\ProjectResourceController::class, 'volumes'])->name('projects.volumes');
        Route::get('projects/{id}/quotas', [\App\Http\Controllers\ProjectResourceController::class, 'quotas'])->name('projects.quotas');
        Route::get('projects/{id}/deploy-jobs', [\App\Http\Controllers\ProjectDeployController::class, 'index'])->name('projects.deploy-jobs');
        Route::post('projects/{id}/deploy-jobs/rollback', [\App\Http\Controllers\ProjectDeployController::class, 'rollback'])->middleware('throttle:20,1')->name('projects.deploy-jobs.rollback');
        Route::post('projects/{id}/deploy-jobs/{deploymentId}/retry', [\App\Http\Controllers\ProjectDeployController::class, 'retry'])->whereUuid('deploymentId')->middleware('throttle:20,1')->name('projects.deploy-jobs.retry');
        Route::get('projects/{id}/networking', [\App\Http\Controllers\ProjectNetworkController::class, 'show'])->name('projects.networking');
        Route::post('projects/{id}/networking/reconcile', [\App\Http\Controllers\ProjectNetworkController::class, 'reconcile'])->middleware('throttle:10,1')->name('projects.networking.reconcile');
        // PWS-E: the project firewall; the project role is checked in the controller.
        Route::get('projects/{id}/firewall', [\App\Http\Controllers\ProjectFirewallController::class, 'show'])->name('projects.firewall');
        Route::post('projects/{id}/firewall/ips', [\App\Http\Controllers\ProjectFirewallController::class, 'storeIp'])->middleware('throttle:30,1')->name('projects.firewall.ips.store');
        Route::delete('projects/{id}/firewall/ips/{entryId}', [\App\Http\Controllers\ProjectFirewallController::class, 'destroyIp'])->whereUuid('entryId')->name('projects.firewall.ips.destroy');
        Route::post('projects/{id}/firewall/rate-limits', [\App\Http\Controllers\ProjectFirewallController::class, 'storeRule'])->middleware('throttle:30,1')->name('projects.firewall.rules.store');
        Route::delete('projects/{id}/firewall/rate-limits/{ruleId}', [\App\Http\Controllers\ProjectFirewallController::class, 'destroyRule'])->whereUuid('ruleId')->name('projects.firewall.rules.destroy');
        Route::post('projects/{id}/firewall/apps/{appId}/{action}', [\App\Http\Controllers\ProjectFirewallController::class, 'lock'])->whereUuid('appId')->whereIn('action', ['lock', 'unlock'])->name('projects.firewall.lock');
        Route::match(['put', 'patch'], 'projects/{id}/quotas', [\App\Http\Controllers\ProjectResourceController::class, 'setQuotas'])->name('projects.quotas.set');
        Route::post('projects/{id}/volumes', [\App\Http\Controllers\ProjectResourceController::class, 'storeVolume'])->name('projects.volumes.store');
        Route::post('projects/{id}/volumes/{volumeId}/attach', [\App\Http\Controllers\ProjectResourceController::class, 'attachVolume'])->whereUuid(['volumeId'])->name('projects.volumes.attach');
        Route::delete('projects/{id}/volumes/{volumeId}', [\App\Http\Controllers\ProjectResourceController::class, 'detachVolume'])->whereUuid(['volumeId'])->name('projects.volumes.detach');
        Route::match(['put', 'patch'], 'projects/{id}/members/{userId}', [\App\Http\Controllers\ProjectWorkspaceController::class, 'setMember'])->name('projects.members.set');
        Route::delete('projects/{id}/members/{userId}', [\App\Http\Controllers\ProjectWorkspaceController::class, 'removeMember'])->name('projects.members.remove');
        Route::get('project-backups/{id}', [\App\Http\Controllers\ProjectBackupController::class, 'show'])->name('project-backups.show');
        Route::get('environments/{id}', [Admin\ProjectController::class, 'showEnvironment'])->name('environments.show');
        Route::get('deployments', [Admin\DeploymentController::class, 'index'])->name('deployments.index');
        Route::get('deployments/{id}', [Admin\DeploymentController::class, 'show'])->name('deployments.show');
    });
    Route::middleware('perm:deploy')->group(function () {
        Route::post('applications/preflight', [Admin\ApplicationController::class, 'preflight'])->name('applications.preflight');
        Route::post('applications', [Admin\ApplicationController::class, 'store'])->name('applications.store');
        Route::patch('applications/{id}', [Admin\ApplicationController::class, 'update'])->name('applications.update');
        Route::patch('applications/{id}/git', [Admin\AppGitController::class, 'update'])->name('applications.git.update');
        Route::post('applications/{id}/git/key', [Admin\AppGitController::class, 'generateKey'])->middleware('throttle:10,1')->name('applications.git.key');
        Route::post('applications/{id}/git/test', [Admin\AppGitController::class, 'test'])->middleware('throttle:20,1')->name('applications.git.test');
        Route::post('applications/{id}/git/webhook-secret', [Admin\AppGitController::class, 'rotateSecret'])->name('applications.git.secret');
        Route::post('applications/{id}/git/check-update', [Admin\AppGitController::class, 'checkUpdate'])->middleware('throttle:20,1')->name('applications.git.check-update');
        Route::patch('applications/{id}/git/auto-update', [Admin\AppGitController::class, 'autoUpdate'])->name('applications.git.auto-update');
        Route::post('applications/{id}/rollback', [Admin\ApplicationController::class, 'rollback'])->name('applications.rollback');
        Route::patch('applications/{id}/scaling', [Admin\ScalingController::class, 'update'])->name('applications.scaling.update');
        Route::post('applications/{id}/canary', [Admin\ScalingController::class, 'canary'])->name('applications.canary');
        Route::patch('applications/{id}/canary', [Admin\ScalingController::class, 'canaryWeight'])->name('applications.canary.weight');
        Route::post('applications/{id}/canary/promote', [Admin\ScalingController::class, 'promoteCanary'])->name('applications.canary.promote');
        Route::delete('applications/{id}/canary', [Admin\ScalingController::class, 'abortCanary'])->name('applications.canary.abort');
        Route::post('deployments/{id}/cancel', [Admin\DeploymentController::class, 'cancel'])->name('deployments.cancel');
        Route::post('deployments', [Admin\DeploymentController::class, 'store'])->name('deployments.store');
        Route::post('templates/{template}/install', [Admin\TemplateController::class, 'install'])->name('templates.install');
        Route::post('templates/{template}/preflight', [Admin\TemplateController::class, 'preflight'])->name('templates.preflight');
        Route::post('template-installs/{id}/update', [Admin\TemplateController::class, 'update'])->name('template-installs.update');
        Route::post('templates-sync', [Admin\TemplateController::class, 'sync'])->name('templates.sync');
        Route::post('projects', [Admin\ProjectController::class, 'store'])->name('projects.store');
        Route::post('projects/{id}/apps', [Admin\ProjectController::class, 'assign'])->name('projects.apps.assign');
        Route::post('projects/{id}/backups', [\App\Http\Controllers\ProjectBackupController::class, 'store'])->name('projects.backups.store');
        Route::match(['put', 'patch'], 'projects/{id}/backup-schedule', [\App\Http\Controllers\ProjectBackupController::class, 'schedule'])->name('projects.backup-schedule');
        Route::post('project-backups/{id}/restore', [\App\Http\Controllers\ProjectBackupController::class, 'restore'])->name('project-backups.restore');
        Route::delete('projects/{id}', [Admin\ProjectController::class, 'destroy'])->name('projects.destroy');
        Route::patch('projects/{id}', [Admin\ProjectController::class, 'update'])->name('projects.update');
        Route::put('projects/{id}/canvas/layout', [Admin\ProjectController::class, 'saveLayout'])->name('projects.canvas.layout');
        Route::get('projects/{id}/transfer', [Admin\ProjectController::class, 'transferPreview'])->name('projects.transfer.preview');
        Route::post('projects/{id}/transfer', [Admin\ProjectController::class, 'transfer'])->name('projects.transfer');
        Route::post('projects/{id}/webhook-secret', [Admin\ProjectController::class, 'rotateSecret'])->name('projects.webhook-secret');
        Route::post('projects/{id}/environments', [Admin\ProjectController::class, 'storeEnvironment'])->name('environments.store');
        Route::patch('environments/{id}', [Admin\ProjectController::class, 'updateEnvironment'])->name('environments.update');
        Route::delete('environments/{id}', [Admin\ProjectController::class, 'destroyEnvironment'])->name('environments.destroy');
        Route::post('environments/{id}/duplicate', [Admin\ProjectController::class, 'duplicate'])->name('environments.duplicate');
        Route::post('environments/{id}/promote', [Admin\ProjectController::class, 'promote'])->name('environments.promote');
        Route::post('environments/{id}/wake', [Admin\ProjectController::class, 'wake'])->name('environments.wake');
    });
    Route::delete('applications/{id}', [Admin\ApplicationController::class, 'destroy'])->middleware('perm:deploy|production.delete')->name('applications.destroy');
    Route::post('deployments/{id}/approve', [Admin\DeploymentController::class, 'approve'])->middleware('perm:approvals.decide')->name('deployments.approve');

    // Compose
    Route::middleware('perm:resources.view')->group(function () {
        Route::get('compose-projects', [Admin\ComposeProjectController::class, 'index'])->name('compose-projects.index');
        Route::get('compose-projects/{id}', [Admin\ComposeProjectController::class, 'show'])->name('compose-projects.show');
        Route::get('compose-projects/{id}/revisions', [Admin\ComposeProjectController::class, 'revisions'])->name('compose-projects.revisions');
        Route::post('compose-projects/{id}/validate', [Admin\ComposeProjectController::class, 'validateYaml'])->name('compose-projects.validate');
        Route::post('compose-projects/{id}/diff', [Admin\ComposeProjectController::class, 'diff'])->name('compose-projects.diff');
    });
    Route::middleware('perm:deploy')->group(function () {
        Route::post('compose-projects', [Admin\ComposeProjectController::class, 'store'])->name('compose-projects.store');
        Route::patch('compose-projects/{id}', [Admin\ComposeProjectController::class, 'update'])->name('compose-projects.update');
        Route::put('compose-projects/{id}', [Admin\ComposeProjectController::class, 'update']);
        Route::delete('compose-projects/{id}', [Admin\ComposeProjectController::class, 'destroy'])->name('compose-projects.destroy');
        Route::post('compose-projects/{id}/deploy', [Admin\ComposeProjectController::class, 'deploy'])->name('compose-projects.deploy');
        Route::post('compose-projects/{id}/actions', [Admin\ComposeProjectController::class, 'action'])->name('compose-projects.action');
        Route::post('compose-projects/{id}/rollback', [Admin\ComposeProjectController::class, 'rollback'])->name('compose-projects.rollback');
    });

    // GIT: deploy keys, provider connections and webhook deliveries.
    Route::get('git', [\App\Http\Controllers\GitSourceController::class, 'index'])->middleware('perm:deploy')->name('git.index');
    Route::post('git/oauth/{provider}/start', [\App\Http\Controllers\GitSourceController::class, 'oauthStart'])->whereIn('provider', ['github', 'gitlab'])->middleware('perm:deploy')->name('git.oauth.start');
    Route::post('git/keys', [\App\Http\Controllers\GitSourceController::class, 'storeKey'])->middleware('perm:deploy')->name('git.keys.store');
    Route::delete('git/keys/{id}', [\App\Http\Controllers\GitSourceController::class, 'destroyKey'])->middleware('perm:deploy')->name('git.keys.destroy');
    Route::post('git/connections', [\App\Http\Controllers\GitSourceController::class, 'storeConnection'])->middleware('perm:deploy')->middleware('throttle:10,1')->name('git.connections.store');
    Route::post('git/connections/{id}/check', [\App\Http\Controllers\GitSourceController::class, 'check'])->middleware('perm:deploy')->middleware('throttle:20,1')->name('git.connections.check');
    Route::get('git/connections/{id}/repositories', [\App\Http\Controllers\GitSourceController::class, 'repositories'])->middleware('perm:deploy')->middleware('throttle:30,1')->name('git.connections.repositories');
    Route::delete('git/connections/{id}', [\App\Http\Controllers\GitSourceController::class, 'destroyConnection'])->middleware('perm:deploy')->name('git.connections.destroy');
    // UAI: the platform's AI set-up and activity across accounts (staff).
    Route::get('ai', [Admin\AiController::class, 'index'])->middleware('perm:settings.manage')->name('ai.admin');
    // DEVOPS phase 1a: read-only checks and incidents (platform staff only, checked in the controller).
    Route::get('devops/overview', [Admin\DevopsController::class, 'overview'])->middleware('perm:servers.view')->name('devops.overview');
    Route::get('devops/incidents', [Admin\DevopsController::class, 'incidents'])->middleware('perm:servers.view')->name('devops.incidents');
    Route::get('devops/incidents/{id}', [Admin\DevopsController::class, 'incident'])->middleware('perm:servers.view')->name('devops.incident');
    Route::get('devops/checks', [Admin\DevopsController::class, 'checks'])->middleware('perm:servers.view')->name('devops.checks');
    Route::post('devops/checks/run', [Admin\DevopsController::class, 'run'])->middleware(['perm:servers.manage', 'throttle:12,1'])->name('devops.checks.run');
    // DEVOPS phase 1b: AI analysis of one incident (read only, uses the DevOps AI budget) and the staff MCP server.
    Route::post('devops/incidents/{id}/analyze', [Admin\DevopsController::class, 'analyze'])->middleware(['perm:servers.view', 'throttle:20,1'])->name('devops.incidents.analyze');
    Route::post('admin/devops/mcp', [Admin\DevopsMcpController::class, 'handle'])->middleware('throttle:120,1')->name('devops.mcp');
    // SWARM: Docker Swarm clusters across servers.
    Route::get('swarm', [Admin\SwarmController::class, 'index'])->middleware('perm:servers.view|servers.manage')->name('swarm.index');
    Route::post('swarm', [Admin\SwarmController::class, 'store'])->middleware('perm:servers.manage')->name('swarm.store');
    Route::delete('swarm/{id}', [Admin\SwarmController::class, 'destroy'])->middleware('perm:servers.manage')->name('swarm.destroy');
    Route::post('swarm/{id}/join', [Admin\SwarmController::class, 'join'])->middleware('perm:servers.manage')->name('swarm.join');
    Route::post('swarm/{id}/leave', [Admin\SwarmController::class, 'leave'])->middleware('perm:servers.manage')->name('swarm.leave');
    Route::post('swarm/{id}/refresh', [Admin\SwarmController::class, 'refresh'])->middleware('perm:servers.view|servers.manage')->name('swarm.refresh');
    Route::post('swarm/{id}/nodes/{nodeId}', [Admin\SwarmController::class, 'node'])->where('nodeId', '[a-z0-9]{10,64}')->middleware('perm:servers.manage')->name('swarm.node');
    Route::post('swarm/{id}/secrets', [Admin\SwarmController::class, 'storeSecret'])->middleware('perm:servers.manage')->name('swarm.secrets.store');
    Route::delete('swarm/{id}/secrets/{secretId}', [Admin\SwarmController::class, 'destroySecret'])->where('secretId', '[a-z0-9]{10,64}')->middleware('perm:servers.manage')->name('swarm.secrets.destroy');
    Route::post('swarm/{id}/services', [Admin\SwarmController::class, 'storeService'])->middleware('perm:servers.manage')->name('swarm.services.store');
    Route::post('swarm/{id}/services/{serviceId}/image', [Admin\SwarmController::class, 'serviceImage'])->where('serviceId', '[a-z0-9]{10,64}')->middleware('perm:servers.manage')->name('swarm.services.image');
    Route::delete('swarm/{id}/services/{serviceId}', [Admin\SwarmController::class, 'destroyService'])->where('serviceId', '[a-z0-9]{10,64}')->middleware('perm:servers.manage')->name('swarm.services.destroy');
    Route::post('swarm/{id}/services/{serviceId}/scale', [Admin\SwarmController::class, 'scale'])->where('serviceId', '[a-z0-9]{10,64}')->middleware('perm:servers.manage')->name('swarm.scale');
    // K8S: connected Kubernetes clusters (read: servers.view, write: servers.manage).
    Route::get('kubernetes', [Admin\KubeController::class, 'index'])->middleware('perm:servers.view|servers.manage')->name('kube.index');
    Route::post('kubernetes', [Admin\KubeController::class, 'store'])->middleware(['perm:servers.manage', 'throttle:10,1'])->name('kube.store');
    Route::get('kubernetes/{id}', [Admin\KubeController::class, 'show'])->middleware('perm:servers.view|servers.manage')->name('kube.show');
    Route::delete('kubernetes/{id}', [Admin\KubeController::class, 'destroy'])->middleware('perm:servers.manage')->name('kube.destroy');
    Route::post('kubernetes/{id}/check', [Admin\KubeController::class, 'check'])->middleware(['perm:servers.view|servers.manage', 'throttle:20,1'])->name('kube.check');
    Route::post('kubernetes/{id}/deployments', [Admin\KubeController::class, 'deploy'])->middleware('perm:servers.manage')->name('kube.deploy');
    Route::post('kubernetes/{id}/namespaces/{ns}/deployments/{name}/{action}', [Admin\KubeController::class, 'action'])->where(['ns' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?', 'name' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?'])->whereIn('action', ['scale', 'restart'])->middleware('perm:servers.manage')->name('kube.action');
    Route::delete('kubernetes/{id}/namespaces/{ns}/deployments/{name}', [Admin\KubeController::class, 'destroyDeployment'])->where(['ns' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?', 'name' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?'])->middleware('perm:servers.manage')->name('kube.deployments.destroy');
    Route::get('kubernetes/{id}/namespaces/{ns}/deployments/{name}/pods', [Admin\KubeController::class, 'pods'])->where(['ns' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?', 'name' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?'])->middleware('perm:servers.view|servers.manage')->name('kube.pods');
    Route::get('kubernetes/{id}/namespaces/{ns}/pods/{pod}/logs', [Admin\KubeController::class, 'logs'])->where(['ns' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?', 'pod' => '[a-z0-9]([-a-z0-9.]{0,251}[a-z0-9])?'])->middleware(['perm:servers.view|servers.manage', 'throttle:60,1'])->name('kube.logs');
    Route::post('kubernetes/{id}/ingresses', [Admin\KubeController::class, 'storeIngress'])->middleware('perm:servers.manage')->name('kube.ingresses.store');
    Route::delete('kubernetes/{id}/namespaces/{ns}/ingresses/{name}', [Admin\KubeController::class, 'destroyIngress'])->where(['ns' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?', 'name' => '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?'])->middleware('perm:servers.manage')->name('kube.ingresses.destroy');
    // SITE: "Contact sales" requests from the marketing website (staff only).
    Route::get('sales-leads', [Admin\SalesLeadController::class, 'index'])->middleware('perm:settings.manage')->name('sales-leads.index');
    Route::post('sales-leads/{id}/handled', [Admin\SalesLeadController::class, 'handled'])->middleware('perm:settings.manage')->name('sales-leads.handled');
    // Images & registries
    Route::get('images', [Admin\ImageController::class, 'index'])->middleware('perm:resources.view')->name('images.index');
    Route::post('images/prune-preview', [Admin\ImageController::class, 'prunePreview'])->middleware('perm:resources.view')->name('images.prune-preview');
    Route::middleware('perm:deploy|containers.operate')->group(function () {
        Route::post('images/{id}/scan', [Admin\ImageController::class, 'scan'])->name('images.scan');
        Route::post('images/prune', [Admin\ImageController::class, 'prune'])->name('images.prune');
        Route::post('images/pull', [Admin\ImageController::class, 'pull'])->name('images.pull');
    });
    $crud = function (string $uri, string $controller, string $viewPerm, string $managePerm) {
        Route::get($uri, [$controller, 'index'])->middleware("perm:{$viewPerm}")->name("{$uri}.index");
        Route::get("{$uri}/{id}", [$controller, 'show'])->middleware("perm:{$viewPerm}")->name("{$uri}.show");
        Route::post($uri, [$controller, 'store'])->middleware("perm:{$managePerm}")->name("{$uri}.store");
        Route::match(['put', 'patch'], "{$uri}/{id}", [$controller, 'update'])->middleware("perm:{$managePerm}")->name("{$uri}.update");
        Route::delete("{$uri}/{id}", [$controller, 'destroy'])->middleware("perm:{$managePerm}")->name("{$uri}.destroy");
    };
    $crud('registries', Admin\RegistryController::class, 'resources.view', 'deploy');
    Route::post('registries/{id}/gc', [Admin\RegistryController::class, 'gc'])->middleware('perm:deploy')->name('registries.gc');

    // Networks, volumes, storage
    Route::post('networks/check', [Admin\NetworkController::class, 'check'])->middleware('perm:resources.view')->name('networks.check');
    $crud('networks', Admin\NetworkController::class, 'resources.view', 'network_storage.manage');
    Route::get('volumes', [Admin\VolumeController::class, 'index'])->middleware('perm:resources.view')->name('volumes.index');
    Route::get('volumes/{id}', [Admin\VolumeController::class, 'show'])->middleware('perm:resources.view')->name('volumes.show');
    Route::post('volumes', [Admin\VolumeController::class, 'store'])->middleware('perm:network_storage.manage')->name('volumes.store');
    Route::match(['put', 'patch'], 'volumes/{id}', [Admin\VolumeController::class, 'update'])->middleware('perm:network_storage.manage')->name('volumes.update');
    Route::delete('volumes/{id}', [Admin\VolumeController::class, 'destroy'])->middleware('perm:network_storage.manage|production.delete')->name('volumes.destroy');
    // File manager (FM): every call returns a job whose result holds the listing or file
    Route::get('volumes/{id}/files', [Admin\FileController::class, 'index'])->middleware('perm:resources.view')->name('files.index');
    Route::get('volumes/{id}/files/content', [Admin\FileController::class, 'show'])->middleware('perm:deploy|network_storage.manage')->name('files.show');
    Route::put('volumes/{id}/files/content', [Admin\FileController::class, 'write'])->middleware('perm:deploy|network_storage.manage')->name('files.write');
    Route::post('volumes/{id}/files/folders', [Admin\FileController::class, 'mkdir'])->middleware('perm:deploy|network_storage.manage')->name('files.mkdir');
    Route::post('volumes/{id}/files/rename', [Admin\FileController::class, 'rename'])->middleware('perm:deploy|network_storage.manage')->name('files.rename');
    Route::post('volumes/{id}/files/upload', [Admin\FileController::class, 'upload'])->middleware('perm:deploy|network_storage.manage')->name('files.upload');
    Route::post('volumes/{id}/files/download', [Admin\FileController::class, 'download'])->middleware('perm:deploy|network_storage.manage')->name('files.download');
    Route::post('volumes/{id}/files/copy', [Admin\FileController::class, 'copy'])->middleware('perm:deploy|network_storage.manage')->name('files.copy');
    Route::post('volumes/{id}/files/move', [Admin\FileController::class, 'move'])->middleware('perm:deploy|network_storage.manage')->name('files.move');
    Route::post('volumes/{id}/files/compress', [Admin\FileController::class, 'compress'])->middleware('perm:deploy|network_storage.manage')->name('files.compress');
    Route::post('volumes/{id}/files/extract', [Admin\FileController::class, 'extract'])->middleware('perm:deploy|network_storage.manage')->name('files.extract');
    Route::post('volumes/{id}/files/trash', [Admin\FileController::class, 'trash'])->middleware('perm:deploy|network_storage.manage')->name('files.trash');
    Route::get('volumes/{id}/files/trash', [Admin\FileController::class, 'trashIndex'])->middleware('perm:deploy|network_storage.manage')->name('files.trash-index');
    Route::post('volumes/{id}/files/trash/restore', [Admin\FileController::class, 'restore'])->middleware('perm:deploy|network_storage.manage')->name('files.restore');
    Route::delete('volumes/{id}/files/trash', [Admin\FileController::class, 'purge'])->middleware('perm:deploy|network_storage.manage')->name('files.purge');
    Route::post('volumes/{id}/files/chmod', [Admin\FileController::class, 'chmod'])->middleware('perm:deploy|network_storage.manage')->name('files.chmod');
    Route::post('volumes/{id}/files/chown', [Admin\FileController::class, 'chown'])->middleware('perm:network_storage.manage')->name('files.chown');
    Route::get('volumes/{id}/files/search', [Admin\FileController::class, 'search'])->middleware('perm:resources.view')->name('files.search');
    Route::post('volumes/{id}/files/preview', [Admin\FileController::class, 'preview'])->middleware('perm:deploy|network_storage.manage')->name('files.preview');
    Route::post('volumes/{id}/files/scan', [Admin\FileController::class, 'scan'])->middleware('perm:deploy|network_storage.manage')->name('files.scan');
    Route::get('volumes/{id}/files/history', [Admin\FileController::class, 'history'])->middleware('perm:deploy|network_storage.manage')->name('files.history');
    Route::get('volumes/{id}/files/history/version', [Admin\FileController::class, 'historyShow'])->middleware('perm:deploy|network_storage.manage')->name('files.history-show');
    Route::post('volumes/{id}/files/history/restore', [Admin\FileController::class, 'historyRestore'])->middleware('perm:deploy|network_storage.manage')->name('files.history-restore');
    Route::get('volumes/{id}/files/shares', [Admin\FileController::class, 'shares'])->middleware('perm:deploy|network_storage.manage')->name('files.shares');
    Route::post('volumes/{id}/files/shares', [Admin\FileController::class, 'share'])->middleware('perm:deploy|network_storage.manage')->name('files.share');
    Route::delete('volumes/{id}/files/shares/{shareId}', [Admin\FileController::class, 'revokeShare'])->middleware('perm:deploy|network_storage.manage')->name('files.share-revoke');
    Route::get('volumes/{id}/files/transfers', [Admin\FileController::class, 'transfers'])->middleware('perm:deploy|network_storage.manage')->name('files.transfers');
    Route::post('volumes/{id}/files/transfers/{jobId}/retry', [Admin\FileController::class, 'retryTransfer'])->middleware('perm:deploy|network_storage.manage')->name('files.transfer-retry');
    Route::post('volumes/{id}/files/transfers/{jobId}/cancel', [Admin\FileController::class, 'cancelTransfer'])->middleware('perm:deploy|network_storage.manage')->name('files.transfer-cancel');
    Route::delete('volumes/{id}/files', [Admin\FileController::class, 'destroy'])->middleware('perm:deploy|network_storage.manage')->name('files.destroy');
    Route::get('storage-pools', [Admin\VolumeController::class, 'pools'])->middleware('perm:resources.view')->name('storage-pools.index');

    // Domains & databases
    Route::post('domains/certificates/renew', [Admin\DomainController::class, 'renewExpiring'])->middleware('perm:deploy')->name('domains.certificates.renew');
    $crud('domains', Admin\DomainController::class, 'resources.view', 'deploy');
    Route::match(['put', 'patch'], 'domains/{id}/waf', [Admin\DomainController::class, 'waf'])->middleware('perm:deploy|settings.manage')->name('domains.waf');
    Route::post('domains/{id}/verify', [Admin\DomainController::class, 'verify'])->middleware('perm:deploy')->name('domains.verify');
    Route::post('domains/{id}/certificate', [Admin\DomainController::class, 'certificate'])->middleware('perm:deploy')->name('domains.certificate');
    $crud('databases', Admin\DatabaseController::class, 'resources.view', 'deploy');
    Route::post('databases/{id}/backup', [Admin\DatabaseController::class, 'backup'])->middleware('perm:deploy')->name('databases.backup');
    Route::post('databases/{id}/restore', [Admin\DatabaseController::class, 'restore'])->middleware('perm:deploy')->name('databases.restore');

    // Backups
    $crud('backup-policies', Admin\BackupPolicyController::class, 'resources.view', 'deploy|network_storage.manage');
    Route::get('backup-jobs', [Admin\BackupJobController::class, 'index'])->middleware('perm:resources.view')->name('backup-jobs.index');
    Route::get('backup-jobs/{id}/log', [Admin\BackupJobController::class, 'log'])->middleware('perm:resources.view')->name('backup-jobs.log');
    Route::get('backup-artifacts', [Admin\BackupJobController::class, 'artifacts'])->middleware('perm:resources.view')->name('backup-artifacts.index');
    Route::get('backups/summary', [Admin\BackupJobController::class, 'summary'])->middleware('perm:resources.view')->name('backups.summary');
    Route::post('backups/run-all', [Admin\BackupJobController::class, 'runAll'])->middleware('perm:deploy|network_storage.manage')->name('backups.run-all');
    $crud('backup-storage-servers', Admin\BackupStorageServerController::class, 'resources.view', 'deploy|network_storage.manage');
    Route::post('backup-storage-servers/{id}/check', [Admin\BackupStorageServerController::class, 'check'])->middleware('perm:deploy|network_storage.manage')->name('backup-storage-servers.check');
    Route::post('backup-policies/{id}/probe', [Admin\BackupJobController::class, 'probe'])->middleware('perm:deploy|network_storage.manage')->name('backup-policies.probe');
    Route::get('backup-artifacts/{id}/download', [Admin\BackupJobController::class, 'download'])->middleware('perm:deploy|network_storage.manage')->name('backup-artifacts.download');
    Route::post('backup-artifacts/{id}/restore-test', [Admin\BackupJobController::class, 'restoreTest'])->middleware('perm:deploy|network_storage.manage')->name('backup-artifacts.restore-test');
    Route::post('backup-jobs', [Admin\BackupJobController::class, 'store'])->middleware('perm:deploy|network_storage.manage')->name('backup-jobs.store');
    Route::post('restore-jobs', [Admin\BackupJobController::class, 'restore'])->middleware('perm:deploy|network_storage.manage')->name('restore-jobs.store');

    // Monitoring & automation
    $crud('alert-rules', Admin\AlertRuleController::class, 'resources.view|servers.view', 'settings.manage|servers.manage');
    Route::get('alerts', [Admin\AlertController::class, 'index'])->middleware($view)->name('alerts.index');
    Route::post('alerts/{id}/ack', [Admin\AlertController::class, 'ack'])->middleware('perm:servers.manage|deploy|containers.operate')->name('alerts.ack');
    Route::post('alerts/{id}/resolve', [Admin\AlertController::class, 'resolve'])->middleware('perm:servers.manage|deploy|containers.operate')->name('alerts.resolve');
    Route::post('alerts/{id}/snooze', [Admin\AlertController::class, 'snooze'])->middleware('perm:servers.manage|deploy|containers.operate')->name('alerts.snooze');
    $crud('scheduled-jobs', Admin\ScheduledJobController::class, 'resources.view|servers.view', 'servers.manage');
    Route::post('scheduled-jobs/{id}/run', [Admin\ScheduledJobController::class, 'run'])->middleware('perm:servers.manage')->name('scheduled-jobs.run');
    // CRON-1..9: the cron engine, across every customer for platform admins.
    Route::get('cron', [Admin\CronController::class, 'index'])->middleware('perm:resources.view|servers.view')->name('cron.index');
    Route::post('cron/preview', [Admin\CronController::class, 'preview'])->middleware('perm:resources.view|servers.view')->name('cron.preview');
    Route::post('cron', [Admin\CronController::class, 'store'])->middleware('perm:servers.manage')->name('cron.store');
    Route::patch('cron/{id}', [Admin\CronController::class, 'update'])->middleware('perm:servers.manage')->name('cron.update');
    Route::delete('cron/{id}', [Admin\CronController::class, 'destroy'])->middleware('perm:servers.manage')->name('cron.destroy');
    Route::post('cron/{id}/run', [Admin\CronController::class, 'run'])->middleware(['perm:servers.manage', 'throttle:20,1'])->name('cron.run');
    Route::post('cron/{id}/duplicate', [Admin\CronController::class, 'duplicate'])->middleware('perm:servers.manage')->name('cron.duplicate');
    Route::get('cron/{id}/runs', [Admin\CronController::class, 'runs'])->middleware('perm:resources.view|servers.view')->name('cron.runs');
    Route::get('cron/{id}/runs/{runId}/download', [Admin\CronController::class, 'download'])->middleware('perm:resources.view|servers.view')->name('cron.download');
    $crud('maintenance-windows', Admin\MaintenanceWindowController::class, 'resources.view|servers.view', 'servers.manage');

    // Uptime reports and downtime history (MON-00x).
    Route::get('uptime', [Admin\UptimeController::class, 'index'])->middleware($view)->name('uptime.index');
    Route::get('uptime/{id}', [Admin\UptimeController::class, 'show'])->middleware($view)->name('uptime.show');

    // Store catalogue (STORE-001): categories, brands, products, POS lookup.
    Route::get('store/summary', [Admin\StoreProductController::class, 'summary'])->middleware('perm:resources.view')->name('store.summary');
    Route::get('store/pos/lookup', [Admin\StoreProductController::class, 'posLookup'])->middleware('perm:resources.view')->name('store.pos.lookup');
    Route::post('store/products/{id}/stock', [Admin\StoreProductController::class, 'adjustStock'])->middleware('perm:deploy|settings.manage')->name('store.products.stock');
    $crud('store/categories', Admin\StoreCategoryController::class, 'resources.view', 'deploy|settings.manage');
    $crud('store/brands', Admin\StoreBrandController::class, 'resources.view', 'deploy|settings.manage');
    $crud('store/products', Admin\StoreProductController::class, 'resources.view', 'deploy|settings.manage');

    // Firewall (FW-001). Domain management governs it, as it changes the proxy.
    $crud('firewall-rules', Admin\FirewallRuleController::class, 'firewall.view', 'firewall.manage');
    // DNS zones (SRS 4.18)
    Route::get('project-domains', [Admin\ProjectDomainAdminController::class, 'index'])->middleware('perm:project_domains.manage|resources.view')->name('project-domains.index');
    Route::post('project-domains/{id}/validate', [Admin\ProjectDomainAdminController::class, 'validateDns'])->middleware(['perm:project_domains.manage', 'throttle:30,1'])->name('project-domains.validate');
    Route::get('dns/providers', [Admin\DnsController::class, 'providers'])->middleware('perm:resources.view|servers.view')->name('dns.providers');
    Route::post('dns/providers', [Admin\DnsController::class, 'connect'])->middleware('perm:deploy|settings.manage')->name('dns.providers.store');
    Route::delete('dns/providers/{id}', [Admin\DnsController::class, 'disconnect'])->middleware('perm:deploy|settings.manage')->name('dns.providers.destroy');
    Route::get('dns/zones', [Admin\DnsController::class, 'index'])->middleware('perm:resources.view|servers.view')->name('dns.zones.index');
    Route::post('dns/zones', [Admin\DnsController::class, 'store'])->middleware('perm:deploy|settings.manage')->name('dns.zones.store');
    Route::get('dns/zones/{id}', [Admin\DnsController::class, 'show'])->middleware('perm:resources.view|servers.view')->name('dns.zones.show');
    Route::delete('dns/zones/{id}', [Admin\DnsController::class, 'destroy'])->middleware('perm:deploy|settings.manage')->name('dns.zones.destroy');
    Route::post('dns/zones/{id}/check-nameservers', [Admin\DnsController::class, 'checkNameservers'])->middleware('perm:resources.view|servers.view')->name('dns.zones.check-ns');
    Route::post('dns/zones/{id}/sync', [Admin\DnsController::class, 'sync'])->middleware('perm:deploy|settings.manage')->name('dns.zones.sync');
    Route::get('dns/zones/{id}/dnssec', [Admin\DnsController::class, 'dnssec'])->middleware('perm:resources.view|servers.view')->name('dns.zones.dnssec');
    Route::match(['put', 'patch'], 'dns/zones/{id}/dnssec', [Admin\DnsController::class, 'setDnssec'])->middleware('perm:deploy|settings.manage')->name('dns.zones.dnssec.update');
    Route::get('dns/zones/{id}/settings', [Admin\DnsController::class, 'settings'])->middleware('perm:resources.view|servers.view')->name('dns.zones.settings');
    Route::match(['put', 'patch'], 'dns/zones/{id}/settings', [Admin\DnsController::class, 'updateSettings'])->middleware('perm:deploy|settings.manage')->name('dns.zones.settings.update');
    Route::get('dns/zones/{id}/export', [Admin\DnsController::class, 'export'])->middleware('perm:resources.view|servers.view')->name('dns.zones.export');
    Route::post('dns/zones/{id}/import', [Admin\DnsController::class, 'import'])->middleware('perm:deploy|settings.manage')->name('dns.zones.import');
    Route::post('dns/zones/{id}/records', [Admin\DnsController::class, 'storeRecord'])->middleware('perm:deploy|settings.manage')->name('dns.records.store');
    Route::match(['put', 'patch'], 'dns/zones/{id}/records/{recordId}', [Admin\DnsController::class, 'updateRecord'])->middleware('perm:deploy|settings.manage')->name('dns.records.update');
    Route::delete('dns/zones/{id}/records/{recordId}', [Admin\DnsController::class, 'destroyRecord'])->middleware('perm:deploy|settings.manage')->name('dns.records.destroy');
    // Antivirus (SRS 4.25)
    Route::get('antivirus', [Admin\AntivirusController::class, 'summary'])->middleware('perm:resources.view|servers.view')->name('antivirus.summary');
    Route::get('antivirus/integrity', [Admin\AntivirusController::class, 'integrity'])->middleware('perm:resources.view|servers.view')->name('antivirus.integrity');
    Route::post('antivirus/integrity/{id}/{action}', [Admin\AntivirusController::class, 'integrityAction'])->middleware('perm:deploy|network_storage.manage')->whereIn('action', ['baseline', 'check', 'accept'])->name('antivirus.integrity-action');
    Route::match(['get', 'patch'], 'antivirus/servers/{id}', [Admin\AntivirusController::class, 'serverSecurity'])->middleware('perm:settings.manage')->name('antivirus.server');
    // WordPress toolkit (SRS WP)
    // Mail hosting (MAIL-001..005).
    Route::get('mail', [Admin\MailController::class, 'index'])->middleware('perm:resources.view|servers.view')->name('mail.index');
    Route::post('mail/servers', [Admin\MailController::class, 'install'])->middleware('perm:servers.manage')->name('mail.install');
    Route::patch('mail/servers/{id}', [Admin\MailController::class, 'updateServer'])->middleware('perm:servers.manage')->name('mail.servers.update');
    Route::post('mail/servers/{id}/health', [Admin\MailController::class, 'health'])->middleware('perm:resources.view|servers.view')->name('mail.servers.health');
    Route::post('mail/servers/{id}/certs', [Admin\MailController::class, 'certs'])->middleware('perm:servers.manage')->name('mail.servers.certs');
    Route::post('mail/servers/{id}/backups', [Admin\MailController::class, 'backups'])->middleware('perm:servers.manage')->name('mail.servers.backups');
    Route::get('mail/servers/{id}/logs', [Admin\MailController::class, 'logs'])->middleware('perm:logs.view|servers.view')->name('mail.servers.logs');
    Route::post('mail/domains/{id}/dkim/{step}', [Admin\MailController::class, 'dkim'])->middleware('perm:deploy')->whereIn('step', ['rotate', 'complete'])->name('mail.dkim');
    Route::patch('mail/domains/{id}/mailboxes/{box}/autoresponder', [Admin\MailController::class, 'autoresponder'])->middleware('perm:deploy')->name('mail.autoresponder');
    Route::post('mail/domains/{id}/mailboxes/{box}/webmail', [Admin\MailController::class, 'webmailLink'])->middleware('perm:deploy')->name('mail.webmail-link');
    Route::post('mail/domains/{id}/mailboxes/{box}/import', [Admin\MailController::class, 'startImport'])->middleware(['perm:deploy', 'throttle:10,1'])->name('mail.import');
    Route::get('mail/domains/{id}/imports', [Admin\MailController::class, 'imports'])->middleware('perm:resources.view|servers.view')->name('mail.imports');
    Route::post('mail/servers/{id}/backup', [Admin\MailController::class, 'backup'])->middleware('perm:servers.manage')->name('mail.backup');
    Route::post('mail/servers/{id}/webmail', [Admin\MailController::class, 'webmail'])->middleware('perm:servers.manage')->name('mail.webmail');
    Route::get('mail/holds', [Admin\MailGuardController::class, 'holds'])->middleware('perm:resources.view|servers.view')->name('mail.holds');
    Route::get('mail/log', [Admin\MailGuardController::class, 'search'])->middleware('perm:logs.view|servers.view')->name('mail.log');
    Route::delete('mail/domains/{id}/hold', [Admin\MailGuardController::class, 'releaseDomain'])->middleware('perm:deploy')->name('mail.domains.release');
    Route::delete('mail/domains/{id}/mailboxes/{box}/hold', [Admin\MailGuardController::class, 'releaseMailbox'])->middleware('perm:deploy')->name('mail.mailboxes.release');
    Route::patch('mail/domains/{id}/limits', [Admin\MailGuardController::class, 'limits'])->middleware('perm:deploy')->name('mail.domains.limits');
    Route::patch('mail/domains/{id}/mailboxes/{box}/spam', [Admin\MailGuardController::class, 'spam'])->middleware('perm:deploy')->name('mail.mailboxes.spam');
    Route::post('mail/domains', [Admin\MailController::class, 'storeDomain'])->middleware('perm:deploy')->name('mail.domains.store');
    Route::get('mail/domains/{id}', [Admin\MailController::class, 'showDomain'])->middleware('perm:resources.view|servers.view')->name('mail.domains.show');
    Route::patch('mail/domains/{id}', [Admin\MailController::class, 'updateDomain'])->middleware('perm:deploy')->name('mail.domains.update');
    Route::delete('mail/domains/{id}', [Admin\MailController::class, 'destroyDomain'])->middleware('perm:deploy')->name('mail.domains.destroy');
    Route::post('mail/domains/{id}/dns/check', [Admin\MailController::class, 'checkDns'])->middleware('perm:resources.view|servers.view')->name('mail.dns.check');
    Route::post('mail/domains/{id}/dns/publish', [Admin\MailController::class, 'publishDns'])->middleware('perm:deploy')->name('mail.dns.publish');
    Route::post('mail/domains/{id}/mailboxes', [Admin\MailController::class, 'storeMailbox'])->middleware('perm:deploy')->name('mail.mailboxes.store');
    Route::patch('mail/domains/{id}/mailboxes/{box}', [Admin\MailController::class, 'updateMailbox'])->middleware('perm:deploy')->name('mail.mailboxes.update');
    Route::delete('mail/domains/{id}/mailboxes/{box}', [Admin\MailController::class, 'destroyMailbox'])->middleware('perm:deploy')->name('mail.mailboxes.destroy');
    Route::post('mail/domains/{id}/aliases', [Admin\MailController::class, 'storeAlias'])->middleware('perm:deploy')->name('mail.aliases.store');
    Route::delete('mail/domains/{id}/aliases/{alias}', [Admin\MailController::class, 'destroyAlias'])->middleware('perm:deploy')->name('mail.aliases.destroy');
    // Monitoring: the public status page.
    Route::get('status-page', [Admin\StatusPageController::class, 'show'])->middleware('perm:resources.view|servers.view')->name('status-page.show');
    Route::patch('status-page', [Admin\StatusPageController::class, 'update'])->middleware('perm:settings.manage')->name('status-page.update');
    // Public pages (PUB-1..4).
    Route::get('public-pages', [Admin\PublicPagesController::class, 'show'])->middleware('perm:resources.view|servers.view')->name('public-pages.show');
    Route::patch('public-pages', [Admin\PublicPagesController::class, 'update'])->middleware('perm:settings.manage')->name('public-pages.update');
    Route::post('public-pages/install', [Admin\PublicPagesController::class, 'install'])->middleware('perm:servers.manage')->name('public-pages.install');
    Route::get('public-pages/preview/{key}', [Admin\PublicPagesController::class, 'preview'])->middleware('perm:resources.view|servers.view')->name('public-pages.preview');
    Route::patch('public-pages/sites/{id}', [Admin\PublicPagesController::class, 'site'])->middleware('perm:deploy')->name('public-pages.site');
    Route::get('migrations', [Admin\MigrationController::class, 'index'])->middleware('perm:resources.view|servers.view')->name('migrations.index');
    Route::post('migrations', [Admin\MigrationController::class, 'store'])->middleware('perm:deploy')->name('migrations.store');
    Route::post('migrations/bulk', [Admin\MigrationController::class, 'bulk'])->middleware('perm:deploy')->name('migrations.bulk');
    Route::post('migrations/{id}/{decision}', [Admin\MigrationController::class, 'decide'])->middleware('perm:deploy')->whereIn('decision', ['approve', 'reject'])->name('migrations.decide');
    Route::post('migrations/{id}/resync', [Admin\MigrationController::class, 'resync'])->middleware('perm:deploy')->name('migrations.resync');
    Route::post('migrations/{id}/sites/{site}/{action}', [Admin\MigrationController::class, 'dns'])->middleware('perm:deploy')->whereNumber('site')->whereIn('action', ['cutover', 'rollback'])->name('migrations.dns');
    Route::get('migrations/{id}', [Admin\MigrationController::class, 'show'])->middleware('perm:resources.view|servers.view')->name('migrations.show');
    Route::patch('migrations/{id}/sites', [Admin\MigrationController::class, 'map'])->middleware('perm:deploy')->name('migrations.map');
    Route::post('migrations/{id}/start', [Admin\MigrationController::class, 'start'])->middleware('perm:deploy')->name('migrations.start');
    Route::post('migrations/{id}/sites/{site}/retry', [Admin\MigrationController::class, 'retry'])->middleware('perm:deploy')->whereNumber('site')->name('migrations.retry');
    Route::get('wordpress', [Admin\WordPressController::class, 'index'])->middleware('perm:resources.view|servers.view')->name('wordpress.index');
    Route::post('wordpress/detect', [Admin\WordPressController::class, 'detect'])->middleware('perm:deploy')->name('wordpress.detect');
    Route::post('wordpress/update-all', [Admin\WordPressController::class, 'updateAll'])->middleware('perm:deploy')->name('wordpress.update-all');
    Route::get('wordpress/{id}', [Admin\WordPressController::class, 'show'])->middleware('perm:resources.view|servers.view')->name('wordpress.show');
    Route::post('wordpress/{id}/refresh', [Admin\WordPressController::class, 'refresh'])->middleware('perm:deploy')->name('wordpress.refresh');
    Route::patch('wordpress/{id}/settings', [Admin\WordPressController::class, 'setting'])->middleware('perm:deploy')->name('wordpress.setting');
    Route::post('wordpress/{id}/tools/{tool}', [Admin\WordPressController::class, 'tool'])->middleware('perm:deploy')->whereIn('tool', ['flush_cache', 'verify_checksums', 'search_replace', 'plugin_activate', 'plugin_deactivate', 'theme_activate', 'rotate_salts'])->name('wordpress.tool');
    Route::post('wordpress/{id}/reset-password', [Admin\WordPressController::class, 'resetPassword'])->middleware('perm:deploy')->name('wordpress.reset-password');
    Route::post('wordpress/{id}/update', [Admin\WordPressController::class, 'update'])->middleware('perm:deploy')->name('wordpress.update');
    Route::patch('wordpress/{id}/hardening', [Admin\WordPressController::class, 'hardening'])->middleware('perm:deploy')->name('wordpress.hardening');
    Route::get('wordpress/{id}/restore-points', [Admin\WordPressController::class, 'restorePoints'])->middleware('perm:resources.view|servers.view')->name('wordpress.restore-points');
    Route::post('wordpress/{id}/restore-points', [Admin\WordPressController::class, 'createRestorePoint'])->middleware('perm:deploy')->name('wordpress.restore-points.create');
    Route::post('wordpress/{id}/restore-points/{point}/restore', [Admin\WordPressController::class, 'restore'])->middleware('perm:deploy')->name('wordpress.restore');
    Route::post('wordpress/{id}/staging', [Admin\WordPressController::class, 'createStaging'])->middleware('perm:deploy')->name('wordpress.staging');
    Route::post('wordpress/{id}/staging/{action}', [Admin\WordPressController::class, 'stagingAction'])->middleware('perm:deploy')->whereIn('action', ['refresh', 'push', 'delete'])->name('wordpress.staging.action');
    Route::post('wordpress/{id}/login-link', [Admin\WordPressController::class, 'loginLink'])->middleware('perm:deploy')->name('wordpress.login-link');
    Route::get('antivirus/score', [Admin\AntivirusController::class, 'score'])->middleware('perm:resources.view|servers.view')->name('antivirus.score');
    Route::get('antivirus/threats', [Admin\AntivirusController::class, 'index'])->middleware('perm:resources.view|servers.view')->name('antivirus.threats');
    Route::post('antivirus/scan', [Admin\AntivirusController::class, 'scan'])->middleware('perm:deploy|network_storage.manage')->name('antivirus.scan');
    Route::post('antivirus/threats/{id}/{action}', [Admin\AntivirusController::class, 'action'])->middleware('perm:deploy|network_storage.manage')->name('antivirus.action');
    Route::get('firewall', [Admin\FirewallController::class, 'show'])->middleware('perm:firewall.view')->name('firewall.show');
    Route::get('firewall/events', [Admin\FirewallController::class, 'events'])->middleware('perm:firewall.view')->name('firewall.events');
    Route::match(['put', 'patch'], 'firewall/countries', [Admin\FirewallController::class, 'countries'])->middleware('perm:firewall.manage')->name('firewall.countries');
    Route::match(['put', 'patch'], 'firewall/isps', [Admin\FirewallController::class, 'isps'])->middleware('perm:firewall.manage')->name('firewall.isps');
    Route::post('firewall/paths', [Admin\FirewallController::class, 'storePath'])->middleware('perm:firewall.manage')->name('firewall.paths.store');
    Route::match(['put', 'patch'], 'firewall/paths/{id}', [Admin\FirewallController::class, 'updatePath'])->middleware('perm:firewall.manage')->name('firewall.paths.update');
    Route::delete('firewall/paths/{id}', [Admin\FirewallController::class, 'destroyPath'])->middleware('perm:firewall.manage')->name('firewall.paths.destroy');
    Route::patch('firewall/under-attack', [Admin\FirewallController::class, 'underAttack'])->middleware('perm:firewall.manage')->name('firewall.under-attack');
    Route::get('firewall/events/export', [Admin\FirewallController::class, 'exportEvents'])->middleware('perm:firewall.view')->name('firewall.events.export');
    Route::post('firewall/ips', [Admin\FirewallController::class, 'storeIp'])->middleware('perm:firewall.ips|firewall.manage')->name('firewall.ips.store');
    Route::patch('firewall/ips/{id}', [Admin\FirewallController::class, 'updateIp'])->middleware('perm:firewall.ips|firewall.manage')->name('firewall.ips.update');
    Route::delete('firewall/ips/{id}', [Admin\FirewallController::class, 'destroyIp'])->middleware('perm:firewall.ips|firewall.unblock|firewall.manage')->name('firewall.ips.destroy');
    Route::get('servers/{id}/firewall', [Admin\ServerFirewallController::class, 'show'])->middleware('perm:firewall.view')->name('servers.firewall.show');
    Route::match(['put', 'patch'], 'servers/{id}/firewall', [Admin\ServerFirewallController::class, 'update'])->middleware('perm:firewall.manage')->name('servers.firewall.update');
    Route::post('servers/{id}/firewall/preview', [Admin\ServerFirewallController::class, 'preview'])->middleware('perm:firewall.manage')->name('servers.firewall.preview');
    Route::post('servers/{id}/firewall/apply', [Admin\ServerFirewallController::class, 'apply'])->middleware('perm:firewall.manage')->name('servers.firewall.apply');
    Route::post('servers/{id}/firewall/disable', [Admin\ServerFirewallController::class, 'disable'])->middleware('perm:firewall.manage')->name('servers.firewall.disable');
    // SSH Access Management, phase 1 (docs/ssh-access/PLAN.md §8): records, approvals and expiry; nothing reaches a node yet.
    Route::get('servers/{id}/ssh/access', [Admin\SshAccessController::class, 'serverIndex'])->middleware('perm:ssh.view')->name('servers.ssh.access.index');
    Route::post('servers/{id}/ssh/access', [Admin\SshAccessController::class, 'store'])->middleware('perm:ssh.request|ssh.assign')->name('servers.ssh.access.store');
    Route::get('servers/{id}/ssh/super-access', [Admin\SshAccessController::class, 'superAccessShow'])->middleware('perm:ssh.view')->name('servers.ssh.super-access.show');
    Route::post('servers/{id}/ssh/super-access', [Admin\SshAccessController::class, 'superAccess'])->middleware('perm:ssh.super_access')->name('servers.ssh.super-access.store');
    Route::get('servers/{id}/ssh/activity', [Admin\SshAccessController::class, 'activity'])->middleware('perm:ssh.view')->name('servers.ssh.activity');
    // Phase 2 (docs/ssh-access/PLAN.md §10): node enforcement and certificates.
    Route::get('servers/{id}/ssh/enforcement', [Admin\SshAccessController::class, 'enforcement'])->middleware('perm:ssh.view')->name('servers.ssh.enforcement.show');
    Route::post('servers/{id}/ssh/enforcement', [Admin\SshAccessController::class, 'configureEnforcement'])->middleware(['perm:ssh.policies', 'throttle:6,1'])->name('servers.ssh.enforcement.configure');
    Route::post('ssh/access/{id}/certificate', [Admin\SshAccessController::class, 'certificate'])->whereUuid('id')->middleware(['perm:ssh.view', 'throttle:10,1'])->name('ssh.access.certificate');
    // Spec v2 (docs/ssh-access/PLAN.md §11): emergency root, Server Manager assignments, the viewer's SSH servers.
    Route::post('servers/{id}/ssh/emergency', [Admin\SshAccessController::class, 'emergency'])->middleware(['perm:ssh.emergency', 'throttle:6,1'])->name('servers.ssh.emergency');
    Route::get('servers/{id}/ssh/managers', [Admin\SshAccessController::class, 'managers'])->middleware('perm:ssh.view')->name('servers.ssh.managers.index');
    Route::post('servers/{id}/ssh/managers', [Admin\SshAccessController::class, 'addManager'])->middleware('perm:ssh.policies')->name('servers.ssh.managers.store');
    Route::delete('servers/{id}/ssh/managers/{userId}', [Admin\SshAccessController::class, 'removeManager'])->whereUuid('userId')->middleware('perm:ssh.policies')->name('servers.ssh.managers.destroy');
    Route::get('ssh/servers', [Admin\SshAccessController::class, 'servers'])->middleware('perm:ssh.view')->name('ssh.servers');
    Route::get('ssh/overview', [Admin\SshAccessController::class, 'overview'])->middleware('perm:ssh.view')->name('ssh.overview');
    Route::get('ssh/options', [Admin\SshAccessController::class, 'options'])->middleware('perm:ssh.view')->name('ssh.options');
    Route::get('ssh/activity', [Admin\SshAccessController::class, 'activity'])->middleware('perm:ssh.view')->name('ssh.activity');
    Route::get('ssh/access', [Admin\SshAccessController::class, 'index'])->middleware('perm:ssh.view')->name('ssh.access.index');
    Route::post('ssh/access/revoke-all', [Admin\SshAccessController::class, 'revokeAll'])->middleware('perm:ssh.emergency')->name('ssh.access.revoke-all');
    Route::get('ssh/access/{id}', [Admin\SshAccessController::class, 'show'])->whereUuid('id')->middleware('perm:ssh.view')->name('ssh.access.show');
    Route::post('ssh/access/{id}/approve', [Admin\SshAccessController::class, 'approve'])->whereUuid('id')->middleware('perm:ssh.approve')->name('ssh.access.approve');
    Route::post('ssh/access/{id}/reject', [Admin\SshAccessController::class, 'reject'])->whereUuid('id')->middleware('perm:ssh.approve')->name('ssh.access.reject');
    Route::post('ssh/access/{id}/extend', [Admin\SshAccessController::class, 'extend'])->whereUuid('id')->middleware('perm:ssh.view')->name('ssh.access.extend');
    Route::post('ssh/access/{id}/revoke', [Admin\SshAccessController::class, 'revoke'])->whereUuid('id')->middleware('perm:ssh.view')->name('ssh.access.revoke');
    Route::get('ssh/policies', [Admin\SshAccessController::class, 'policies'])->middleware('perm:ssh.view')->name('ssh.policies.index');
    Route::post('ssh/policies', [Admin\SshAccessController::class, 'storePolicy'])->middleware('perm:ssh.policies')->name('ssh.policies.store');
    Route::patch('ssh/policies/{id}', [Admin\SshAccessController::class, 'updatePolicy'])->whereUuid('id')->middleware('perm:ssh.policies')->name('ssh.policies.update');
    Route::get('firewall/blocked', [Admin\FirewallController::class, 'blocked'])->middleware('perm:firewall.view')->name('firewall.blocked');
    Route::post('firewall/blocked/refresh', [Admin\FirewallController::class, 'refreshBlocked'])->middleware('perm:firewall.view')->name('firewall.blocked.refresh');
    Route::post('firewall/blocked/unblock', [Admin\FirewallController::class, 'unblock'])->middleware('perm:firewall.unblock|firewall.ips|firewall.manage')->name('firewall.blocked.unblock');
    Route::post('firewall/blocked/{action}', [Admin\FirewallController::class, 'blockedAction'])->whereIn('action', ['extend', 'permanent', 'allow'])->middleware('perm:firewall.ips|firewall.manage')->name('firewall.blocked.action');
    Route::post('applications/{id}/lock', [Admin\FirewallController::class, 'lockApp'])->middleware('perm:app.lock')->name('applications.lock');
    Route::post('applications/{id}/unlock', [Admin\FirewallController::class, 'unlockApp'])->middleware('perm:app.lock')->name('applications.unlock');
    Route::put('applications/{id}/maintenance-schedule', [Admin\FirewallController::class, 'scheduleMaintenance'])->middleware('perm:app.lock')->name('applications.maintenance-schedule');
    Route::delete('applications/{id}/maintenance-schedule', [Admin\FirewallController::class, 'clearMaintenanceSchedule'])->middleware('perm:app.lock')->name('applications.maintenance-schedule.clear');
    Route::patch('firewall/domains/{id}/access', [Admin\FirewallController::class, 'access'])->middleware('perm:firewall.manage')->name('firewall.domains.access');

    // Users, roles, settings, integrations, audit
    Route::middleware('perm:users.manage')->group(function () {
        Route::get('users', [Admin\UserController::class, 'index'])->name('users.index');
        Route::get('users/stats', [Admin\UserController::class, 'stats'])->name('users.stats');
        Route::get('users/export', [Admin\UserController::class, 'export'])->middleware('throttle:10,1')->name('users.export');
        Route::get('users/{id}', [Admin\UserController::class, 'show'])->whereUuid('id')->name('users.show');
        Route::get('users/{id}/effective-permissions', [Admin\UserController::class, 'effective'])->whereUuid('id')->name('users.effective-permissions');
        Route::match(['put', 'patch'], 'users/{id}/overrides/{permission}', [Admin\UserController::class, 'override'])->whereUuid('id')->where('permission', '[a-z_]+(\.[a-z_]+)*')->name('users.overrides.update');
        Route::post('users/invite', [Admin\UserController::class, 'store'])->name('users.invite');
        // Invite wizard: OneAuth directory look-up (D17/D25); the service keeps its own per-person and per-organisation budget.
        Route::get('users/directory-lookup', [Admin\DirectoryLookupController::class, 'status'])->name('users.directory-lookup.status');
        Route::post('users/directory-lookup', [Admin\DirectoryLookupController::class, 'lookup'])->middleware('throttle:30,1')->name('users.directory-lookup');
        Route::patch('users/{id}', [Admin\UserController::class, 'update'])->name('users.update');
        Route::delete('users/{id}', [Admin\UserController::class, 'destroy'])->name('users.destroy');
        Route::post('users/{id}/password-reset', [Admin\UserController::class, 'sendPasswordReset'])->middleware('throttle:5,10')->name('users.password-reset');
        Route::post('users/{id}/mfa-reset', [Admin\UserController::class, 'resetMfa'])->name('users.mfa-reset');
        Route::post('users/{id}/status', [Admin\UserController::class, 'status'])->name('users.status');
        Route::post('users/{id}/resend-invite', [Admin\UserController::class, 'resendInvite'])->middleware('throttle:5,10')->name('users.resend-invite');
        Route::post('users/{id}/revoke-invite', [Admin\UserController::class, 'revokeInvite'])->name('users.revoke-invite');
        Route::post('users/bulk', [Admin\UserController::class, 'bulk'])->middleware('throttle:20,1')->name('users.bulk');
    });
    // Hosting packages (plans) and hosting customers (organisations).
    Route::get('plans', [Admin\PlanController::class, 'index'])->middleware('perm:billing.manage|billing')->name('plans.index');
    Route::get('plans/{id}', [Admin\PlanController::class, 'show'])->middleware('perm:billing.manage|billing')->name('plans.show');
    // WSCP-A2: packages are platform-wide, so only platform staff change them (customers hold billing.manage for their own organisation).
    Route::post('plans', [Admin\PlanController::class, 'store'])->middleware(['platform', 'perm:billing.manage'])->name('plans.store');
    Route::patch('plans/{id}', [Admin\PlanController::class, 'update'])->middleware(['platform', 'perm:billing.manage'])->name('plans.update');
    Route::delete('plans/{id}', [Admin\PlanController::class, 'destroy'])->middleware(['platform', 'perm:billing.manage'])->name('plans.destroy');

    Route::get('customers', [Admin\CustomerController::class, 'index'])->middleware('perm:users.manage|billing.manage')->name('customers.index');
    Route::post('customers', [Admin\CustomerController::class, 'store'])->middleware('perm:users.manage')->name('customers.store');
    Route::patch('customers/{id}', [Admin\CustomerController::class, 'update'])->middleware('perm:users.manage')->name('customers.update');
    Route::get('customers/{id}', [Admin\CustomerController::class, 'show'])->middleware('perm:users.manage|billing.manage')->name('customers.show');
    Route::post('customers/{id}/suspend', [Admin\CustomerController::class, 'suspend'])->middleware('perm:users.manage')->name('customers.suspend');
    Route::post('customers/{id}/members', [Admin\CustomerController::class, 'addMember'])->middleware('perm:users.manage')->name('customers.members.store');
    Route::patch('customers/{id}/members/{userId}', [Admin\CustomerController::class, 'updateMember'])->middleware('perm:users.manage')->name('customers.members.update');
    Route::delete('customers/{id}/members/{userId}', [Admin\CustomerController::class, 'removeMember'])->middleware('perm:users.manage')->name('customers.members.destroy');
    Route::post('customers/{id}/close', [Admin\CustomerController::class, 'close'])->middleware('perm:users.manage')->name('customers.close');
    Route::post('customers/{id}/members/{userId}/password-reset', [Admin\CustomerController::class, 'sendPasswordReset'])->middleware('perm:users.manage')->name('customers.password-reset');
    Route::post('customers/{id}/impersonate', [Admin\CustomerController::class, 'impersonate'])->middleware('perm:users.manage')->name('customers.impersonate');
    Route::post('customers/{id}/reactivate', [Admin\CustomerController::class, 'reactivate'])->middleware('perm:users.manage')->name('customers.reactivate');
    Route::post('customers/{id}/invoices/{invoiceId}/refund', [Admin\CustomerController::class, 'refund'])->middleware(['perm:billing.manage', 'finance.billing:local'])->name('customers.invoices.refund');
    Route::post('customers/{id}/plan', [Admin\CustomerController::class, 'setPlan'])->middleware(['perm:billing.manage', 'finance.billing:local'])->name('customers.plan');

    /*
     * Customers (CUST-1..5). Reading is open to staff who already manage
     * users or billing, so Finance and support keep the visibility they have;
     * writing needs customers.manage. WSCP-A2: every customer is in here, so
     * only platform staff (`platform`) get in at all.
     */
    Route::prefix('customer-accounts')->name('customer-accounts.')->middleware('platform')->group(function () {
        $read = 'perm:customers.manage|users.manage|billing.manage';
        $write = 'perm:customers.manage';

        Route::get('overview', [Admin\Customers\OverviewController::class, 'show'])->middleware($read)->name('overview');
        Route::get('filters', [Admin\Customers\DirectoryController::class, 'filters'])->middleware($read)->name('filters');
        Route::get('export', [Admin\Customers\DirectoryController::class, 'export'])->middleware($read)->name('export');

        Route::get('/', [Admin\Customers\DirectoryController::class, 'index'])->middleware($read)->name('index');
        Route::get('{id}', [Admin\Customers\DirectoryController::class, 'show'])->middleware($read)->name('show');
        Route::patch('{id}', [Admin\Customers\DirectoryController::class, 'update'])->middleware($write)->name('update');
        Route::post('{id}/status', [Admin\Customers\DirectoryController::class, 'status'])->middleware($write)->name('status');
        Route::post('{id}/archive', [Admin\Customers\DirectoryController::class, 'archive'])->middleware($write)->name('archive');
        Route::post('{id}/restore', [Admin\Customers\DirectoryController::class, 'restore'])->middleware($write)->name('restore');
        Route::post('{id}/groups', [Admin\Customers\DirectoryController::class, 'setGroups'])->middleware($write)->name('groups');
        Route::get('{id}/activities', [Admin\Customers\DirectoryController::class, 'activities'])->middleware($read)->name('activities');
        Route::get('{id}/services', [Admin\Customers\DirectoryController::class, 'services'])->middleware($read)->name('services');

        Route::get('{organizationId}/contacts', [Admin\Customers\ContactController::class, 'index'])->middleware($read)->name('contacts.index');
        Route::post('{organizationId}/contacts', [Admin\Customers\ContactController::class, 'store'])->middleware($write)->name('contacts.store');

        // CUST-4: the people under the account. The writes are the existing
        // member endpoints -- same guards, same audit trail, one implementation.
        Route::get('{organizationId}/users', [Admin\Customers\AccountUserController::class, 'index'])->middleware($read)->name('users.index');
        Route::post('{id}/users', [Admin\CustomerController::class, 'addMember'])->middleware('perm:customers.manage|users.manage')->name('users.store');
        Route::patch('{id}/users/{userId}', [Admin\CustomerController::class, 'updateMember'])->middleware('perm:customers.manage|users.manage')->name('users.update');
        Route::delete('{id}/users/{userId}', [Admin\CustomerController::class, 'removeMember'])->middleware('perm:customers.manage|users.manage')->name('users.destroy');
    });

    Route::patch('contacts/{id}', [Admin\Customers\ContactController::class, 'update'])->middleware(['platform', 'perm:customers.manage'])->name('contacts.update');
    Route::delete('contacts/{id}', [Admin\Customers\ContactController::class, 'destroy'])->middleware(['platform', 'perm:customers.manage'])->name('contacts.destroy');

    Route::prefix('companies')->name('companies.')->middleware('platform')->group(function () {
        $read = 'perm:customers.manage|users.manage|billing.manage';
        Route::get('/', [Admin\Customers\CompanyController::class, 'index'])->middleware($read)->name('index');
        Route::get('{organizationId}', [Admin\Customers\CompanyController::class, 'show'])->middleware($read)->name('show');
        Route::patch('{organizationId}', [Admin\Customers\CompanyController::class, 'update'])->middleware('perm:customers.manage')->name('update');
    });

    Route::prefix('customer-groups')->name('customer-groups.')->middleware('platform')->group(function () {
        Route::get('/', [Admin\Customers\GroupController::class, 'index'])->middleware('perm:customers.manage|users.manage|billing.manage')->name('index');
        Route::post('/', [Admin\Customers\GroupController::class, 'store'])->middleware('perm:customers.manage')->name('store');
        Route::patch('{id}', [Admin\Customers\GroupController::class, 'update'])->middleware('perm:customers.manage')->name('update');
        Route::delete('{id}', [Admin\Customers\GroupController::class, 'destroy'])->middleware('perm:customers.manage')->name('destroy');

        // A preview writes nothing, so it is readable; recompute changes
        // membership and is not.
        Route::post('{id}/preview-rules', [Admin\Customers\GroupController::class, 'preview'])->middleware('perm:customers.manage|users.manage|billing.manage')->name('preview');
        Route::post('{id}/recompute', [Admin\Customers\GroupController::class, 'recompute'])->middleware('perm:customers.manage')->name('recompute');
    });

    Route::get('customer-group-fields', [Admin\Customers\GroupController::class, 'fields'])
        ->middleware(['platform', 'perm:customers.manage|users.manage|billing.manage'])->name('customer-groups.fields');

    /*
     * Finance (FIN-1..10). Reading is open to anyone who may see billing;
     * anything that moves money, decides a refund or changes what a customer
     * is on needs billing.manage. WSCP-A2: these controllers read and write
     * every tenant's money, so only platform staff (`platform`) get in at all;
     * a customer's own billing is /app/billing.
     */
    Route::prefix('finance')->name('finance.')->middleware('platform')->group(function () {
        $read = 'perm:billing.manage|billing';
        // C9: CloudPanel's own money writes stop with FINANCE_BILLING=on and pause during the freeze.
        $write = ['perm:billing.manage', 'finance.billing:local'];

        Route::get('overview', [Finance\OverviewController::class, 'show'])->middleware($read)->name('overview');
        Route::get('reports', [Finance\ReportController::class, 'show'])->middleware($read)->name('reports');
        Route::get('reports/summary', [Finance\ReportController::class, 'summary'])->middleware($read)->name('reports.summary');
        Route::get('reports/export', [Finance\ReportController::class, 'export'])->middleware($read)->name('reports.export');
        Route::get('transactions', [Finance\TransactionController::class, 'index'])->middleware($read)->name('transactions');

        Route::get('invoices', [Finance\InvoiceController::class, 'index'])->middleware($read)->name('invoices.index');
        Route::get('invoices/{id}', [Finance\InvoiceController::class, 'show'])->middleware($read)->name('invoices.show');
        Route::get('invoices/{id}/pdf', [Finance\InvoiceController::class, 'pdf'])->middleware($read)->name('invoices.pdf');
        Route::post('invoices', [Finance\InvoiceController::class, 'store'])->middleware($write)->name('invoices.store');
        Route::patch('invoices/{id}', [Finance\InvoiceController::class, 'update'])->middleware($write)->name('invoices.update');
        Route::post('invoices/{id}/payments', [Finance\InvoiceController::class, 'recordPayment'])->middleware($write)->name('invoices.payments');
        Route::post('invoices/{id}/send', [Finance\InvoiceController::class, 'send'])->middleware($write)->name('invoices.send');
        Route::post('invoices/{id}/remind', [Finance\InvoiceController::class, 'remind'])->middleware($write)->name('invoices.remind');

        Route::get('payments', [Finance\PaymentController::class, 'index'])->middleware($read)->name('payments.index');
        Route::get('payments/{id}', [Finance\PaymentController::class, 'show'])->middleware($read)->name('payments.show');
        Route::get('payments/{id}/receipt', [Finance\PaymentController::class, 'receipt'])->middleware($read)->name('payments.receipt');
        Route::post('payments', [Finance\PaymentController::class, 'store'])->middleware($write)->name('payments.store');
        Route::post('payments/{id}/reconcile', [Finance\PaymentController::class, 'reconcile'])->middleware($write)->name('payments.reconcile');

        Route::get('refunds', [Finance\RefundController::class, 'index'])->middleware($read)->name('refunds.index');
        Route::get('refunds/{id}', [Finance\RefundController::class, 'show'])->middleware($read)->name('refunds.show');
        Route::post('refunds', [Finance\RefundController::class, 'store'])->middleware($write)->name('refunds.store');
        Route::post('refunds/{id}/approve', [Finance\RefundController::class, 'approve'])->middleware($write)->name('refunds.approve');
        Route::post('refunds/{id}/reject', [Finance\RefundController::class, 'reject'])->middleware($write)->name('refunds.reject');

        Route::get('subscriptions', [Finance\SubscriptionController::class, 'index'])->middleware($read)->name('subscriptions.index');
        Route::get('subscriptions/{id}', [Finance\SubscriptionController::class, 'show'])->middleware($read)->name('subscriptions.show');
        Route::post('subscriptions', [Finance\SubscriptionController::class, 'store'])->middleware($write)->name('subscriptions.store');
        Route::patch('subscriptions/{id}', [Finance\SubscriptionController::class, 'update'])->middleware($write)->name('subscriptions.update');
        Route::post('subscriptions/{id}/transition', [Finance\SubscriptionController::class, 'transition'])->middleware($write)->name('subscriptions.transition');
        Route::post('subscriptions/{id}/extend', [Finance\SubscriptionController::class, 'extend'])->middleware($write)->name('subscriptions.extend');
        Route::post('subscriptions/{id}/quote-change', [Finance\SubscriptionController::class, 'quoteChange'])->middleware($write)->name('subscriptions.quote-change');
        Route::post('subscriptions/{id}/change-plan', [Finance\SubscriptionController::class, 'changePlan'])->middleware($write)->name('subscriptions.change-plan');

        Route::get('billing-profiles', [Finance\BillingProfileController::class, 'index'])->middleware($read)->name('profiles.index');
        Route::get('billing-profiles/{organizationId}', [Finance\BillingProfileController::class, 'show'])->middleware($read)->name('profiles.show');
        Route::patch('billing-profiles/{organizationId}', [Finance\BillingProfileController::class, 'update'])->middleware($write)->name('profiles.update');
        Route::post('billing-profiles/{organizationId}/balance', [Finance\BillingProfileController::class, 'adjustBalance'])->middleware($write)->name('profiles.balance');

        Route::get('settings', [Finance\SettingsController::class, 'show'])->middleware($read)->name('settings.show');
        Route::patch('settings', [Finance\SettingsController::class, 'update'])->middleware($write)->name('settings.update');
        Route::post('settings/test-gateway', [Finance\SettingsController::class, 'testGateway'])->middleware($write)->name('settings.test-gateway');

        // C9: the WorkSuite Finance cut-over (docs/finance-cutover.md). Reads for billing staff; freeze, sync and retry
        // need billing.manage and are never blocked by the freeze they control.
        Route::get('cutover', [Finance\CutoverController::class, 'status'])->middleware($read)->name('cutover.status');
        Route::get('cutover/links', [Finance\CutoverController::class, 'links'])->middleware($read)->name('cutover.links');
        Route::get('cutover/events', [Finance\CutoverController::class, 'events'])->middleware($read)->name('cutover.events');
        Route::get('cutover/usage', [Finance\CutoverController::class, 'usage'])->middleware($read)->name('cutover.usage');
        Route::get('cutover/shadow-report', [Finance\CutoverController::class, 'shadowReport'])->middleware($read)->name('cutover.shadow-report');
        Route::post('cutover/freeze', [Finance\CutoverController::class, 'freeze'])->middleware('perm:billing.manage')->name('cutover.freeze');
        Route::post('cutover/links/sync', [Finance\CutoverController::class, 'syncLinks'])->middleware('perm:billing.manage')->name('cutover.links.sync');
        Route::post('cutover/events/{id}/retry', [Finance\CutoverController::class, 'retryEvent'])->middleware('perm:billing.manage')->whereNumber('id')->name('cutover.events.retry');
    });

    Route::get('permissions', [Admin\RoleController::class, 'catalog'])->middleware('perm:users.manage|audit.view')->name('permissions.catalog');
    Route::post('roles/{name}/archive', [Admin\RoleController::class, 'archive'])->middleware('perm:users.manage')->where('name', '[a-z_]+')->name('roles.archive');
    Route::get('roles/{name}/revisions', [Admin\RoleController::class, 'revisions'])->middleware('perm:users.manage|audit.view')->where('name', '[a-z_]+')->name('roles.revisions');
    Route::get('roles/{name}/export', [Admin\RoleController::class, 'export'])->middleware('perm:users.manage|audit.view')->where('name', '[a-z_]+')->name('roles.export');
    Route::post('roles/import', [Admin\RoleController::class, 'import'])->middleware('perm:users.manage')->name('roles.import');
    Route::get('roles', [Admin\RoleController::class, 'index'])->middleware('perm:users.manage|audit.view')->name('roles.index');
    Route::get('roles/{name}', [Admin\RoleController::class, 'show'])->middleware('perm:users.manage|audit.view')->where('name', '[a-z_]+')->name('roles.show');
    Route::post('roles', [Admin\RoleController::class, 'store'])->middleware('perm:users.manage')->name('roles.store');
    Route::patch('roles/{name}', [Admin\RoleController::class, 'update'])->middleware('perm:users.manage')->where('name', '[a-z_]+')->name('roles.update');
    Route::delete('roles/{name}', [Admin\RoleController::class, 'destroy'])->middleware('perm:users.manage')->where('name', '[a-z_]+')->name('roles.destroy');
    Route::get('settings', [Admin\SettingsController::class, 'show'])->middleware('perm:settings.manage')->name('settings.show');
    Route::patch('settings', [Admin\SettingsController::class, 'update'])->middleware('perm:settings.manage')->name('settings.update');
    // Email templates (EML-1..5).
    Route::get('email-templates', [Admin\EmailTemplateController::class, 'index'])->middleware('perm:settings.manage')->name('email-templates.index');
    Route::patch('email-templates/brand', [Admin\EmailTemplateController::class, 'brand'])->middleware('perm:settings.manage')->name('email-templates.brand');
    Route::get('email-templates/{key}', [Admin\EmailTemplateController::class, 'show'])->middleware('perm:settings.manage')->name('email-templates.show');
    Route::patch('email-templates/{key}', [Admin\EmailTemplateController::class, 'update'])->middleware('perm:settings.manage')->name('email-templates.update');
    Route::post('email-templates/{key}/reset', [Admin\EmailTemplateController::class, 'reset'])->middleware('perm:settings.manage')->name('email-templates.reset');
    Route::post('email-templates/{key}/preview', [Admin\EmailTemplateController::class, 'preview'])->middleware('perm:settings.manage')->name('email-templates.preview');
    Route::post('email-templates/{key}/test', [Admin\EmailTemplateController::class, 'test'])->middleware(['perm:settings.manage', 'throttle:6,1'])->name('email-templates.test');
    Route::post('settings/smtp/test', [Admin\SettingsController::class, 'testSmtp'])->middleware(['perm:settings.manage', 'throttle:6,1'])->name('settings.smtp-test');
    $crud('notification-channels', Admin\NotificationChannelController::class, 'settings.manage', 'settings.manage');
    Route::post('notification-channels/{id}/test', [Admin\NotificationChannelController::class, 'test'])->middleware('perm:settings.manage')->name('notification-channels.test');
    $crud('integrations', Admin\IntegrationController::class, 'settings.manage', 'settings.manage');
    // SVC-1..4: third-party services (payments, DNS, sign-in, captcha, email, git, cloud, storage, notifications).
    Route::middleware('perm:settings.manage')->group(function () {
        Route::get('services', [Admin\ServiceSettingsController::class, 'index'])->name('services.index');
        Route::patch('services/{key}', [Admin\ServiceSettingsController::class, 'update'])->where('key', '[a-z0-9_]+')->name('services.update');
        Route::delete('services/{key}', [Admin\ServiceSettingsController::class, 'destroy'])->where('key', '[a-z0-9_]+')->name('services.destroy');
        Route::post('services/{key}/test', [Admin\ServiceSettingsController::class, 'test'])->where('key', '[a-z0-9_]+')->middleware('throttle:20,1')->name('services.test');
    });
    Route::get('audit-logs', [Admin\AuditLogController::class, 'index'])->middleware('perm:audit.view')->name('audit-logs.index');
    Route::get('audit-logs/export', [Admin\AuditLogController::class, 'export'])->middleware(['perm:audit.view', 'throttle:10,1'])->name('audit-logs.export');
    Route::get('audit-logs/facets', [Admin\AuditLogController::class, 'facets'])->middleware('perm:audit.view')->name('audit-logs.facets');
    Route::get('audit-logs/verify', [Admin\AuditLogController::class, 'verify'])->middleware('perm:audit.view')->name('audit-logs.verify');

    // Customer panel
    Route::prefix('app')->name('app.')->group(function () {
        // UAI: the panel's consent page for MCP client sign-in.
        Route::get('oauth/consent', [\App\Http\Controllers\McpOAuthController::class, 'consentInfo'])->name('oauth.consent.show');
        Route::post('oauth/consent', [\App\Http\Controllers\McpOAuthController::class, 'consent'])->middleware('throttle:20,1')->name('oauth.consent');
        // UAI: the MCP server. Checks the token's mcp ability and the app.manage grant itself.
        Route::post('mcp', [\App\Http\Controllers\McpController::class, 'handle'])->middleware('throttle:120,1')->name('mcp');
        // The launcher's per-person feed (WorkSuite UI registry shape): WorkSuite Account me/apps with the session's
        // OneAuth token, server-side. Customers never read the anonymous staff feed.
        Route::get('worksuite/apps', [Customer\WorkSuiteAppsController::class, 'index'])->middleware('throttle:60,1')->name('worksuite.apps');
        Route::middleware('perm:app.manage')->group(function () {
            // The customer's own incidents and uptime, scoped by the tenant
            // global scope rather than by a filter.
            Route::get('incidents', [Customer\IncidentController::class, 'index'])->name('incidents.index');
            Route::get('uptime', [Customer\IncidentController::class, 'uptime'])->name('uptime.index');
            Route::get('apps', [Customer\AppController::class, 'index'])->name('apps.index');
            // GIT: the customer's own deploy keys and Git connections (private repositories).
            Route::get('git', [\App\Http\Controllers\GitSourceController::class, 'index'])->name('git.index');
            Route::post('git/keys', [\App\Http\Controllers\GitSourceController::class, 'storeKey'])->name('git.keys.store');
            Route::delete('git/keys/{id}', [\App\Http\Controllers\GitSourceController::class, 'destroyKey'])->name('git.keys.destroy');
            Route::post('git/connections', [\App\Http\Controllers\GitSourceController::class, 'storeConnection'])->middleware('throttle:10,1')->name('git.connections.store');
            Route::post('git/connections/{id}/check', [\App\Http\Controllers\GitSourceController::class, 'check'])->middleware('throttle:20,1')->name('git.connections.check');
            Route::get('git/connections/{id}/repositories', [\App\Http\Controllers\GitSourceController::class, 'repositories'])->middleware('throttle:30,1')->name('git.connections.repositories');
            Route::delete('git/connections/{id}', [\App\Http\Controllers\GitSourceController::class, 'destroyConnection'])->name('git.connections.destroy');
            Route::post('git/oauth/{provider}/start', [\App\Http\Controllers\GitSourceController::class, 'oauthStart'])->whereIn('provider', ['github', 'gitlab'])->name('git.oauth.start');
            // UVPS: the customer's own virtual servers.
            Route::get('vps', [Customer\VpsController::class, 'index'])->name('vps.index');
            Route::post('vps', [Customer\VpsController::class, 'store'])->middleware('throttle:10,1')->name('vps.store');
            Route::get('vps/{id}', [Customer\VpsController::class, 'show'])->name('vps.show');
            Route::post('vps/{id}/{action}', [Customer\VpsController::class, 'action'])->whereIn('action', ['start', 'stop', 'restart'])->name('vps.action');
            Route::delete('vps/{id}', [Customer\VpsController::class, 'destroy'])->name('vps.destroy');
            // UAI: AI permissions, MCP tokens, activity and approvals.
            Route::get('ai', [Customer\AiController::class, 'index'])->name('ai.index');
            Route::patch('ai/settings', [Customer\AiController::class, 'settings'])->name('ai.settings');
            Route::post('ai/tokens', [Customer\AiController::class, 'storeToken'])->name('ai.tokens.store');
            Route::delete('ai/tokens/{id}', [Customer\AiController::class, 'destroyToken'])->name('ai.tokens.destroy');
            Route::get('ai/assistant', [Customer\AiController::class, 'conversationShow'])->name('ai.assistant.show');
            Route::post('ai/assistant', [Customer\AiController::class, 'ask'])->middleware('throttle:20,1')->name('ai.assistant.ask');
            Route::post('ai/assistant/stream', [Customer\AiController::class, 'stream'])->middleware('throttle:20,1')->name('ai.assistant.stream');
            Route::delete('ai/assistant', [Customer\AiController::class, 'conversationReset'])->name('ai.assistant.reset');
            Route::post('ai/actions/{id}/{decision}', [Customer\AiController::class, 'decide'])->whereIn('decision', ['approve', 'reject'])->name('ai.actions.decide');
            // UPRJ: the customer's own projects.
            Route::get('projects', [Customer\ProjectController::class, 'index'])->name('projects.index');
            Route::get('projects/{id}/backups', [\App\Http\Controllers\ProjectBackupController::class, 'index'])->name('projects.backups');
            Route::get('projects/{id}/dashboard', \App\Http\Controllers\ProjectDashboardController::class)->name('projects.dashboard');
            // PWS: the project workspace and its members; the project role is checked in the controller.
            Route::get('projects/{id}/workspace', [\App\Http\Controllers\ProjectWorkspaceController::class, 'show'])->name('projects.workspace');
            // PWS-C: project databases and volumes; the project role is checked in the controller.
            Route::get('projects/{id}/databases', [\App\Http\Controllers\ProjectResourceController::class, 'databases'])->name('projects.databases');
            Route::post('projects/{id}/databases', [\App\Http\Controllers\ProjectResourceController::class, 'storeDatabase'])->name('projects.databases.store');
            Route::post('projects/{id}/databases/{dbId}/attach', [\App\Http\Controllers\ProjectResourceController::class, 'attachDatabase'])->whereUuid(['dbId'])->name('projects.databases.attach');
            Route::delete('projects/{id}/databases/{dbId}', [\App\Http\Controllers\ProjectResourceController::class, 'detachDatabase'])->whereUuid(['dbId'])->name('projects.databases.detach');
            Route::get('projects/{id}/databases/{dbId}/credentials', [\App\Http\Controllers\ProjectResourceController::class, 'credentials'])->whereUuid(['dbId'])->name('projects.databases.credentials');
            Route::get('projects/{id}/volumes', [\App\Http\Controllers\ProjectResourceController::class, 'volumes'])->name('projects.volumes');
            Route::get('projects/{id}/quotas', [\App\Http\Controllers\ProjectResourceController::class, 'quotas'])->name('projects.quotas');
            Route::get('projects/{id}/deploy-jobs', [\App\Http\Controllers\ProjectDeployController::class, 'index'])->name('projects.deploy-jobs');
            Route::post('projects/{id}/deploy-jobs/rollback', [\App\Http\Controllers\ProjectDeployController::class, 'rollback'])->middleware('throttle:20,1')->name('projects.deploy-jobs.rollback');
            Route::post('projects/{id}/deploy-jobs/{deploymentId}/retry', [\App\Http\Controllers\ProjectDeployController::class, 'retry'])->whereUuid('deploymentId')->middleware('throttle:20,1')->name('projects.deploy-jobs.retry');
            Route::get('projects/{id}/networking', [\App\Http\Controllers\ProjectNetworkController::class, 'show'])->name('projects.networking');
            Route::post('projects/{id}/networking/reconcile', [\App\Http\Controllers\ProjectNetworkController::class, 'reconcile'])->middleware('throttle:10,1')->name('projects.networking.reconcile');
            // PWS-E: the project firewall; the project role is checked in the controller.
            Route::get('projects/{id}/firewall', [\App\Http\Controllers\ProjectFirewallController::class, 'show'])->name('projects.firewall');
            Route::post('projects/{id}/firewall/ips', [\App\Http\Controllers\ProjectFirewallController::class, 'storeIp'])->middleware('throttle:30,1')->name('projects.firewall.ips.store');
            Route::delete('projects/{id}/firewall/ips/{entryId}', [\App\Http\Controllers\ProjectFirewallController::class, 'destroyIp'])->whereUuid('entryId')->name('projects.firewall.ips.destroy');
            Route::post('projects/{id}/firewall/rate-limits', [\App\Http\Controllers\ProjectFirewallController::class, 'storeRule'])->middleware('throttle:30,1')->name('projects.firewall.rules.store');
            Route::delete('projects/{id}/firewall/rate-limits/{ruleId}', [\App\Http\Controllers\ProjectFirewallController::class, 'destroyRule'])->whereUuid('ruleId')->name('projects.firewall.rules.destroy');
            Route::post('projects/{id}/firewall/apps/{appId}/{action}', [\App\Http\Controllers\ProjectFirewallController::class, 'lock'])->whereUuid('appId')->whereIn('action', ['lock', 'unlock'])->name('projects.firewall.lock');
            Route::match(['put', 'patch'], 'projects/{id}/quotas', [\App\Http\Controllers\ProjectResourceController::class, 'setQuotas'])->name('projects.quotas.set');
            Route::post('projects/{id}/volumes', [\App\Http\Controllers\ProjectResourceController::class, 'storeVolume'])->name('projects.volumes.store');
            Route::post('projects/{id}/volumes/{volumeId}/attach', [\App\Http\Controllers\ProjectResourceController::class, 'attachVolume'])->whereUuid(['volumeId'])->name('projects.volumes.attach');
            Route::delete('projects/{id}/volumes/{volumeId}', [\App\Http\Controllers\ProjectResourceController::class, 'detachVolume'])->whereUuid(['volumeId'])->name('projects.volumes.detach');
            Route::match(['put', 'patch'], 'projects/{id}/members/{userId}', [\App\Http\Controllers\ProjectWorkspaceController::class, 'setMember'])->name('projects.members.set');
            Route::delete('projects/{id}/members/{userId}', [\App\Http\Controllers\ProjectWorkspaceController::class, 'removeMember'])->name('projects.members.remove');
            Route::post('projects/{id}/backups', [\App\Http\Controllers\ProjectBackupController::class, 'store'])->name('projects.backups.store');
            Route::match(['put', 'patch'], 'projects/{id}/backup-schedule', [\App\Http\Controllers\ProjectBackupController::class, 'schedule'])->name('projects.backup-schedule');
            Route::get('project-backups/{id}', [\App\Http\Controllers\ProjectBackupController::class, 'show'])->name('project-backups.show');
            Route::post('project-backups/{id}/restore', [\App\Http\Controllers\ProjectBackupController::class, 'restore'])->name('project-backups.restore');
            Route::post('projects', [Customer\ProjectController::class, 'store'])->name('projects.store');
            Route::patch('projects/{id}', [Customer\ProjectController::class, 'update'])->name('projects.update');
            Route::get('projects/{id}/canvas', [Customer\ProjectController::class, 'canvas'])->name('projects.canvas');
            Route::put('projects/{id}/canvas/layout', [Customer\ProjectController::class, 'saveLayout'])->name('projects.canvas.layout');
            Route::post('projects/{id}/canvas/links', [Customer\ProjectController::class, 'link'])->name('projects.canvas.link');
            Route::delete('projects/{id}/canvas/links', [Customer\ProjectController::class, 'unlink'])->name('projects.canvas.unlink');
            // PDNS: Project → DNS & Domains.
            Route::get('projects/{id}/dns', [Customer\ProjectDomainController::class, 'index'])->name('projects.dns.index');
            Route::post('projects/{id}/dns/domains', [Customer\ProjectDomainController::class, 'store'])->middleware('throttle:30,1')->name('projects.dns.store');
            Route::get('projects/{id}/dns/domains/{domain}', [Customer\ProjectDomainController::class, 'show'])->name('projects.dns.show');
            Route::patch('projects/{id}/dns/domains/{domain}', [Customer\ProjectDomainController::class, 'update'])->name('projects.dns.update');
            Route::delete('projects/{id}/dns/domains/{domain}', [Customer\ProjectDomainController::class, 'destroy'])->name('projects.dns.destroy');
            Route::post('projects/{id}/dns/domains/{domain}/validate', [Customer\ProjectDomainController::class, 'validateDns'])->middleware('throttle:20,1')->name('projects.dns.validate');
            Route::post('projects/{id}/dns/domains/{domain}/publish', [Customer\ProjectDomainController::class, 'publish'])->middleware('throttle:20,1')->name('projects.dns.publish');
            Route::post('projects/{id}/dns/domains/{domain}/certificate', [Customer\ProjectDomainController::class, 'certificate'])->middleware('throttle:10,1')->name('projects.dns.certificate');
            Route::get('projects/{id}/dns/history', [Customer\ProjectDomainController::class, 'history'])->name('projects.dns.history');
            Route::get('projects/{id}/dns/permissions', [Customer\ProjectDomainController::class, 'grants'])->name('projects.dns.permissions');
            Route::match(['put', 'patch'], 'projects/{id}/dns/permissions/{userId}', [Customer\ProjectDomainController::class, 'grant'])->name('projects.dns.permissions.update');
            Route::delete('projects/{id}/dns/permissions/{userId}', [Customer\ProjectDomainController::class, 'revokeAll'])->name('projects.dns.permissions.revoke');
            Route::get('projects/{id}/dns/providers', [Customer\ProjectDomainController::class, 'providers'])->name('projects.dns.providers');
            Route::post('projects/{id}/dns/providers', [Customer\ProjectDomainController::class, 'connectProvider'])->middleware('throttle:10,1')->name('projects.dns.providers.store');
            Route::get('projects/{id}/dns/providers/{account}/zones', [Customer\ProjectDomainController::class, 'providerZones'])->middleware('throttle:30,1')->name('projects.dns.providers.zones');
            Route::delete('projects/{id}/dns/providers/{account}', [Customer\ProjectDomainController::class, 'disconnectProvider'])->name('projects.dns.providers.destroy');
            Route::post('projects/{id}/dns/domains/{domain}/zone', [Customer\ProjectDomainController::class, 'attachZone'])->middleware('throttle:20,1')->name('projects.dns.zone');
            Route::get('projects/{id}/dns/domains/{domain}/zone-records', [Customer\ProjectDomainController::class, 'zoneRecords'])->name('projects.dns.zone-records');
            Route::get('projects/{id}/environments', [Customer\EnvironmentController::class, 'index'])->name('environments.index');
            Route::post('projects/{id}/environments', [Customer\EnvironmentController::class, 'store'])->name('environments.store');
            Route::post('environments/{id}/promote', [Customer\EnvironmentController::class, 'promote'])->name('environments.promote');
            Route::delete('environments/{id}', [Customer\EnvironmentController::class, 'destroy'])->name('environments.destroy');
            Route::delete('projects/{id}', [Customer\ProjectController::class, 'destroy'])->name('projects.destroy');
            Route::post('projects/{id}/webhook-secret', [Customer\ProjectController::class, 'rotateSecret'])->name('projects.webhook-secret');
            Route::post('projects/{id}/apps', [Customer\ProjectController::class, 'assign'])->name('projects.apps.assign');
            Route::delete('projects/{id}/apps/{appId}', [Customer\ProjectController::class, 'unassign'])->name('projects.apps.unassign');
            // UCRON: scheduled jobs in the customer's apps or calling a URL.
            Route::get('cron', [Customer\CronController::class, 'index'])->name('cron.index');
            Route::post('cron', [Customer\CronController::class, 'store'])->name('cron.store');
            Route::patch('cron/{id}', [Customer\CronController::class, 'update'])->name('cron.update');
            Route::delete('cron/{id}', [Customer\CronController::class, 'destroy'])->name('cron.destroy');
            Route::post('cron/{id}/run', [Customer\CronController::class, 'run'])->middleware('throttle:20,1')->name('cron.run');
            Route::get('cron/{id}/runs', [Customer\CronController::class, 'runs'])->name('cron.runs');
            Route::post('cron/preview', [Customer\CronController::class, 'preview'])->name('cron.preview');
            Route::post('cron/{id}/duplicate', [Customer\CronController::class, 'duplicate'])->name('cron.duplicate');
            Route::get('cron/{id}/runs/{runId}/download', [Customer\CronController::class, 'download'])->name('cron.download');
            // USEC: the customer's own security page.
            Route::get('security', [Customer\SecurityController::class, 'index'])->name('security.index');
            Route::post('security/scan', [Customer\SecurityController::class, 'scan'])->middleware('throttle:6,1')->name('security.scan');
            Route::post('security/threats/{id}/{action}', [Customer\SecurityController::class, 'act'])->whereIn('action', ['quarantine', 'ignore'])->name('security.act');
            // FW-015: protected paths and country rules on the customer's own domains.
            Route::get('firewall', [Customer\FirewallController::class, 'index'])->name('firewall.index');
            Route::post('firewall/domains/{domain}/paths', [Customer\FirewallController::class, 'storePath'])->middleware('perm:firewall.manage')->name('firewall.paths.store');
            Route::patch('firewall/domains/{domain}/paths/{id}', [Customer\FirewallController::class, 'updatePath'])->middleware('perm:firewall.manage')->name('firewall.paths.update');
            Route::delete('firewall/domains/{domain}/paths/{id}', [Customer\FirewallController::class, 'destroyPath'])->middleware('perm:firewall.manage')->name('firewall.paths.destroy');
            Route::patch('firewall/domains/{domain}/countries', [Customer\FirewallController::class, 'countries'])->middleware('perm:firewall.manage')->name('firewall.countries');
            Route::post('apps/{id}/lock', [Admin\FirewallController::class, 'lockApp'])->middleware('perm:app.lock')->name('apps.lock');
            Route::post('apps/{id}/unlock', [Admin\FirewallController::class, 'unlockApp'])->middleware('perm:app.lock')->name('apps.unlock');
            Route::put('apps/{id}/maintenance-schedule', [Admin\FirewallController::class, 'scheduleMaintenance'])->middleware('perm:app.lock')->name('apps.maintenance-schedule');
            Route::delete('apps/{id}/maintenance-schedule', [Admin\FirewallController::class, 'clearMaintenanceSchedule'])->middleware('perm:app.lock')->name('apps.maintenance-schedule.clear');
            // UMAIL: email on the customer's domains.
            Route::get('mail', [Customer\MailController::class, 'index'])->name('mail.index');
            Route::post('mail/domains', [Customer\MailController::class, 'storeDomain'])->name('mail.domains.store');
            Route::post('mail/domains/{id}/dns/check', [Customer\MailController::class, 'checkDns'])->name('mail.dns.check');
            Route::post('mail/domains/{id}/mailboxes', [Customer\MailController::class, 'storeMailbox'])->name('mail.mailboxes.store');
            Route::patch('mail/domains/{id}/mailboxes/{box}', [Customer\MailController::class, 'updateMailbox'])->name('mail.mailboxes.update');
            Route::delete('mail/domains/{id}/mailboxes/{box}', [Customer\MailController::class, 'destroyMailbox'])->name('mail.mailboxes.destroy');
            Route::patch('mail/domains/{id}/mailboxes/{box}/autoresponder', [Customer\MailController::class, 'autoresponder'])->name('mail.autoresponder');
            Route::post('mail/domains/{id}/mailboxes/{box}/webmail', [Customer\MailController::class, 'webmailLink'])->middleware('throttle:30,1')->name('mail.webmail-link');
            Route::post('mail/domains/{id}/mailboxes/{box}/import', [Customer\MailController::class, 'startImport'])->middleware('throttle:10,1')->name('mail.import');
            Route::get('mail/domains/{id}/imports', [Customer\MailController::class, 'imports'])->name('mail.imports');
            Route::post('mail/domains/{id}/aliases', [Customer\MailController::class, 'storeAlias'])->name('mail.aliases.store');
            Route::get('mail/holds', [Customer\MailGuardController::class, 'holds'])->name('mail.holds');
            Route::get('mail/log', [Customer\MailGuardController::class, 'search'])->name('mail.log');
            Route::patch('mail/domains/{id}/mailboxes/{box}/spam', [Customer\MailGuardController::class, 'spam'])->name('mail.mailboxes.spam');
            Route::delete('mail/domains/{id}/aliases/{alias}', [Customer\MailController::class, 'destroyAlias'])->name('mail.aliases.destroy');
            // UMIG: migration requests; an administrator approves and runs them.
            Route::get('migrations', [Customer\MigrationController::class, 'index'])->name('migrations.index');
            Route::post('migrations', [Customer\MigrationController::class, 'store'])->name('migrations.store');
            Route::post('apps', [Customer\AppController::class, 'store'])->name('apps.store');
            Route::post('apps/validate-source', [Customer\AppController::class, 'validateSource'])->name('apps.validate-source');
            Route::get('apps/{id}', [Customer\AppController::class, 'show'])->name('apps.show');
            Route::get('apps/{id}/scaling', [Customer\ScalingController::class, 'show'])->name('apps.scaling');
            Route::get('builds/usage', Customer\BuildUsageController::class)->name('builds.usage');
            Route::patch('apps/{id}/scaling', [Customer\ScalingController::class, 'update'])->name('apps.scaling.update');
            Route::post('apps/{id}/canary', [Customer\ScalingController::class, 'canary'])->name('apps.canary');
            Route::patch('apps/{id}/canary', [Customer\ScalingController::class, 'canaryWeight'])->name('apps.canary.weight');
            Route::post('apps/{id}/canary/promote', [Customer\ScalingController::class, 'promoteCanary'])->name('apps.canary.promote');
            Route::delete('apps/{id}/canary', [Customer\ScalingController::class, 'abortCanary'])->name('apps.canary.abort');
            Route::patch('apps/{id}', [Customer\AppController::class, 'update'])->name('apps.update');
            Route::delete('apps/{id}', [Customer\AppController::class, 'destroy'])->name('apps.destroy');
            Route::post('apps/{id}/restart', [Customer\AppController::class, 'restart'])->name('apps.restart');
            Route::post('apps/{id}/redeploy', [Customer\AppController::class, 'redeploy'])->name('apps.redeploy');
            Route::post('apps/{id}/rollback', [Customer\AppController::class, 'rollback'])->name('apps.rollback');
            Route::get('apps/{id}/logs', [Customer\AppController::class, 'logs'])->name('apps.logs');
            Route::get('apps/{id}/releases', [Customer\AppController::class, 'releases'])->name('apps.releases');
            Route::get('apps/{id}/metrics', [Customer\AppController::class, 'metrics'])->name('apps.metrics');

            // File manager for the customer's own apps (FM, User · Files); no chown, no security scan yet (USEC).
            Route::get('files', [Customer\FileController::class, 'apps'])->name('files.apps');
            Route::get('apps/{id}/files', [Customer\FileController::class, 'index'])->name('files.index');
            Route::get('apps/{id}/files/content', [Customer\FileController::class, 'show'])->name('files.show');
            Route::put('apps/{id}/files/content', [Customer\FileController::class, 'write'])->name('files.write');
            Route::post('apps/{id}/files/folders', [Customer\FileController::class, 'mkdir'])->name('files.mkdir');
            Route::post('apps/{id}/files/rename', [Customer\FileController::class, 'rename'])->name('files.rename');
            Route::delete('apps/{id}/files', [Customer\FileController::class, 'destroy'])->name('files.destroy');
            Route::post('apps/{id}/files/upload', [Customer\FileController::class, 'upload'])->name('files.upload');
            Route::post('apps/{id}/files/download', [Customer\FileController::class, 'download'])->name('files.download');
            Route::post('apps/{id}/files/copy', [Customer\FileController::class, 'copy'])->name('files.copy');
            Route::post('apps/{id}/files/move', [Customer\FileController::class, 'move'])->name('files.move');
            Route::post('apps/{id}/files/compress', [Customer\FileController::class, 'compress'])->name('files.compress');
            Route::post('apps/{id}/files/extract', [Customer\FileController::class, 'extract'])->name('files.extract');
            Route::post('apps/{id}/files/trash', [Customer\FileController::class, 'trash'])->name('files.trash');
            Route::get('apps/{id}/files/trash', [Customer\FileController::class, 'trashIndex'])->name('files.trash-index');
            Route::post('apps/{id}/files/trash/restore', [Customer\FileController::class, 'restore'])->name('files.restore');
            Route::delete('apps/{id}/files/trash', [Customer\FileController::class, 'purge'])->name('files.purge');
            Route::post('apps/{id}/files/chmod', [Customer\FileController::class, 'chmod'])->name('files.chmod');
            Route::get('apps/{id}/files/search', [Customer\FileController::class, 'search'])->name('files.search');
            Route::post('apps/{id}/files/preview', [Customer\FileController::class, 'preview'])->name('files.preview');
            Route::get('apps/{id}/files/history', [Customer\FileController::class, 'history'])->name('files.history');
            Route::get('apps/{id}/files/history/version', [Customer\FileController::class, 'historyShow'])->name('files.history-show');
            Route::post('apps/{id}/files/history/restore', [Customer\FileController::class, 'historyRestore'])->name('files.history-restore');
            Route::get('apps/{id}/files/shares', [Customer\FileController::class, 'shares'])->name('files.shares');
            Route::post('apps/{id}/files/shares', [Customer\FileController::class, 'share'])->name('files.share');
            Route::delete('apps/{id}/files/shares/{shareId}', [Customer\FileController::class, 'revokeShare'])->name('files.share-revoke');
            Route::get('apps/{id}/files/transfers', [Customer\FileController::class, 'transfers'])->name('files.transfers');
            Route::post('apps/{id}/files/transfers/{jobId}/retry', [Customer\FileController::class, 'retryTransfer'])->name('files.transfer-retry');
            Route::post('apps/{id}/files/transfers/{jobId}/cancel', [Customer\FileController::class, 'cancelTransfer'])->name('files.transfer-cancel');

            Route::get('domains', [Customer\DomainController::class, 'index'])->name('domains.index');
            Route::post('domains', [Customer\DomainController::class, 'store'])->name('domains.store');
            Route::get('domains/{id}', [Customer\DomainController::class, 'show'])->name('domains.show');
            Route::delete('domains/{id}', [Customer\DomainController::class, 'destroy'])->name('domains.destroy');
            Route::post('domains/{id}/verify', [Customer\DomainController::class, 'verify'])->name('domains.verify');

            Route::get('backups', [Customer\BackupController::class, 'index'])->name('backups.index');
            Route::post('backups', [Customer\BackupController::class, 'store'])->name('backups.store');
            Route::post('backups/{id}/restore', [Customer\BackupController::class, 'restore'])->name('backups.restore');
            Route::get('backups/{id}/download', [Customer\BackupController::class, 'download'])->name('backups.download');

            Route::get('templates', [Customer\TemplateController::class, 'index'])->name('templates.index');
        });
        Route::middleware('perm:app.billing')->group(function () {
            Route::get('billing', [Customer\BillingController::class, 'show'])->name('billing.show');
            Route::get('billing/plans', [Customer\BillingController::class, 'plans'])->name('billing.plans');
            Route::get('billing/invoices', [Customer\BillingController::class, 'invoices'])->name('billing.invoices');
            Route::get('billing/invoices/{id}/pdf', [Customer\BillingController::class, 'invoicePdf'])->name('billing.invoice-pdf');
        });
        Route::middleware('perm:app.billing')->group(function () {
            Route::post('billing/plan', [Customer\BillingController::class, 'changePlan'])->middleware(['perm:app.team', 'finance.billing:frozen'])->name('billing.plan');
            Route::post('billing/payment-method', [Customer\BillingController::class, 'paymentMethod'])->middleware('finance.billing:local')->name('billing.payment-method');
            Route::post('billing/portal', [Customer\BillingController::class, 'portal'])->name('billing.portal');
            Route::post('billing/provider', [Customer\BillingController::class, 'provider'])->middleware(['perm:app.team', 'finance.billing:local'])->name('billing.provider');
            Route::post('billing/cancel', [Customer\BillingController::class, 'cancel'])->middleware(['perm:app.team', 'finance.billing:frozen'])->name('billing.cancel');
        });
        Route::get('account', [Customer\AccountController::class, 'show'])->name('account.show');
        Route::patch('account', [Customer\AccountController::class, 'update'])->name('account.update');
        Route::post('account/team', [Customer\AccountController::class, 'team'])->middleware('perm:app.team')->name('account.team');
        Route::patch('account/team/{userId}', [Customer\AccountController::class, 'updateMember'])->whereUuid('userId')->middleware('perm:app.team')->name('account.team.update');
        Route::delete('account/team/{userId}', [Customer\AccountController::class, 'removeMember'])->whereUuid('userId')->middleware('perm:app.team')->name('account.team.destroy');
        Route::middleware('perm:app.manage|app.team')->group(function () {
            Route::get('account/tokens', [Customer\AccountController::class, 'tokens'])->name('account.tokens');
            Route::post('account/tokens', [Customer\AccountController::class, 'createToken'])->name('account.tokens.store');
            Route::delete('account/tokens/{id}', [Customer\AccountController::class, 'deleteToken'])->name('account.tokens.destroy');
        });
    });
});
