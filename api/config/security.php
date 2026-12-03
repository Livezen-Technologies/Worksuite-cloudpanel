<?php

return [
    // PNET-7: CIDRs the admin API answers from (comma-separated); empty = anywhere.
    'admin_allowed_cidrs' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_ALLOWED_CIDRS', ''))))),

    // Terminal relay (agent/cmd/relay). The relay calls /internal/relay/* with X-Relay-Secret.
    'relay' => [
        'secret' => env('RELAY_SECRET'),
        // Base the agent dials back to (signed into terminal.open) and keeps its control connection on.
        // Browser-facing base for ws_url (relative URLs resolve against the panel origin).
        'ws_url' => env('TERMINAL_WS_URL', '/relay/terminal'),
        // Checked before a terminal opens, so a relay that is not running is named instead of the
        // browser's WebSocket simply failing. Empty turns the check off.
        'health_url' => env('RELAY_HEALTH_URL', 'http://127.0.0.1:'.env('RELAY_PORT', '8090').'/relay/healthz'),
        'preflight' => (bool) env('RELAY_PREFLIGHT', true),
        'agent_url' => env('RELAY_AGENT_URL', rtrim(env('PANEL_URL', env('APP_URL', 'http://localhost')), '/').'/relay'),
        'recording_disk' => env('TERMINAL_RECORDING_DISK', 'local'),
        'recording_max_bytes' => (int) env('TERMINAL_RECORDING_MAX_BYTES', 8 * 1024 * 1024),
    ],
    // SSH-GW: shells over SSH through the relay's SSH listener (RELAY_SSH_LISTEN on the relay).
    'ssh_gateway' => [
        'enabled' => (bool) env('SSH_GATEWAY_ENABLED', false),
        'host' => env('SSH_GATEWAY_HOST', parse_url((string) env('PANEL_URL', env('APP_URL', 'http://localhost')), PHP_URL_HOST) ?: 'localhost'),
        'port' => (int) env('SSH_GATEWAY_PORT', 2222),
    ],
    // SSH Access Management phase 2 (docs/ssh-access/PLAN.md §10): the OpenSSH user CA and node enforcement.
    // Off by default: with `enforce` off the panel behaves as in phase 1 (records only, no certificate, no agent
    // command). With it on, external SSH / SFTP grants need a node that confirmed `ssh.configure`, the agent creates
    // one Unix account per grant and kills it at the end, and certificates are issued after an MFA step-up.
    'ssh_access' => [
        'enforce' => (bool) env('SSH_ACCESS_ENFORCE', false),
        // Key-encryption key for the CA private key ("base64:" + 32 random bytes). Not APP_KEY. Missing = no CA, so
        // no certificate is ever issued (fail closed).
        'ca_kek' => env('SSH_CA_KEK'),
        // Seconds the agent has to confirm a revoke before the grant shows "revocation unconfirmed" and an alert fires.
        'revoke_confirm_seconds' => (int) env('SSH_REVOKE_CONFIRM_SECONDS', 120),
        // The forced command for "restricted monitoring" accounts; the agent installs it.
        'monitoring_command' => '/usr/local/sbin/ws-monitor',
    ],
    'terminal' => [
        // Fixed shell list (first entry is used); the agent enforces its own list too.
        'shells' => array_values(array_filter(explode(',', env('TERMINAL_SHELLS', '/bin/sh')))),
        'shell_user' => env('TERMINAL_SHELL_USER', 'app'),
        'record' => (bool) env('TERMINAL_RECORD', true),
    ],

    // SEC-003 mutual TLS between agents and the control plane. TLS is terminated by the reverse proxy,
    // which verifies the client certificate against storage/app/private/ca/ca.crt and forwards it.
    'agent_mtls' => [
        'mode' => env('AGENT_MTLS', 'header'), // off | header (verify when forwarded) | required
        'verify_header' => env('AGENT_MTLS_VERIFY_HEADER', 'X-SSL-Client-Verify'),
        'fingerprint_header' => env('AGENT_MTLS_FINGERPRINT_HEADER', 'X-Client-Cert-Fingerprint'),
        'cert_header' => env('AGENT_MTLS_CERT_HEADER', 'X-Client-Cert'),
        'cert_days' => (int) env('AGENT_CERT_DAYS', 90),
    ],

    // Passkeys (WebAuthn). rp_id must be the panel's registrable domain; origins are the web app origins.
    'webauthn' => [
        'rp_name' => env('WEBAUTHN_RP_NAME', env('APP_NAME', 'Docker Manager Portal')),
        'rp_id' => env('WEBAUTHN_RP_ID', parse_url(env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost'),
        'origins' => array_values(array_filter(explode(',', env('WEBAUTHN_ORIGINS', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173'))))),
        'challenge_ttl' => 300,
    ],
];
