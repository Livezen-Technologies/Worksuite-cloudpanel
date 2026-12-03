<?php

return [
    // Free customer subdomains are <app>.<domain> (UHOST-005).
    'domain' => env('PLATFORM_DOMAIN', 'livezen.app'),
    // PUB-6: the company named in "Hosted on …" at the foot of public pages (maintenance, blocked, 404…).
    'hosted_by' => env('PLATFORM_HOSTED_BY', 'Livezen Cloud'),
    'ingress_ip' => env('PLATFORM_INGRESS_IP', '203.0.113.10'),
    // PDNS: the cluster ingress customers point their DNS at — never the node a container runs on,
    // so a Swarm reschedule never changes customer DNS. `hostname` is the CNAME target for
    // subdomains and must resolve to `ips` (A targets for apex domains). Empty `ips` falls back to
    // ingress_ip. `resolvers` are the public DNS-over-HTTPS resolvers the propagation check asks.
    'ingress' => [
        'hostname' => env('PLATFORM_INGRESS_HOSTNAME'),
        'ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLATFORM_INGRESS_IPS', ''))))),
        'ipv6' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLATFORM_INGRESS_IPV6', ''))))),
        'ownership_label' => env('PLATFORM_DOMAIN_VERIFY_LABEL', '_livezen-verify'),
        'resolvers' => [
            'Cloudflare' => 'https://cloudflare-dns.com/dns-query',
            'Google' => 'https://dns.google/resolve',
            'Quad9' => 'https://dns.quad9.net:5053/dns-query',
        ],
    ],
    // ACME-DLG: customer-owned Enterprise domains on the edges get DNS-01 through a CNAME
    // _acme-challenge.<name> → <label>.<subdomain>.<zone>. The zone must be a DnsZone the panel
    // manages (its token goes to the edges' Traefik); empty turns delegation off.
    'acme_delegation_zone' => env('ACME_DELEGATION_ZONE', env('ENTERPRISE_DOMAIN', 'worksuite.lk')),
    'acme_delegation_subdomain' => env('ACME_DELEGATION_SUBDOMAIN', 'acme'),
    // CF-PROXY: Cloudflare's published edge ranges (https://www.cloudflare.com/ips/, as of
    // 2026-12-01). A custom domain whose A/AAAA records resolve only into these is proxied by the
    // customer's Cloudflare; it verifies when its ownership TXT (or ACME delegation CNAME) proves
    // control. `php artisan dns:refresh-cloudflare-ips` (weekly) stores a newer copy in storage.
    'cloudflare' => [
        'ipv4' => [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
            '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
            '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        ],
        'ipv6' => [
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
            '2a06:98c0::/29', '2c0f:f248::/32',
        ],
    ],
    // CF-PROXY / DNS-GRACE: how custom domains are re-checked once live.
    'domains' => [
        // A verified domain with an active certificate keeps its router through DNS failures until
        // both hold: this many hours since the first failed check, and this many failed checks in a
        // row. 0 hours turns the grace off (the old behaviour: one failed check drops the router).
        'dns_grace_hours' => (float) env('DOMAIN_DNS_GRACE_HOURS', 24),
        'dns_grace_min_failures' => (int) env('DOMAIN_DNS_GRACE_MIN_FAILURES', 3),
        // A proxied domain is confirmed by fetching https://<domain>/.well-known/livezen-check/<nonce>
        // through Cloudflare (the edges route that path to the panel). It reports, never gates:
        // it is how a Flexible SSL redirect loop is detected.
        'proxy_probe' => (bool) env('DOMAIN_PROXY_PROBE', true),
        'proxy_probe_minutes' => (int) env('DOMAIN_PROXY_PROBE_MINUTES', 30),
    ],
    'panel_url' => env('PANEL_URL', env('APP_URL', 'http://localhost')),
    // The release, from the repository's VERSION file (one source of truth; see CHANGELOG.md).
    'version' => trim((string) @file_get_contents(base_path('../VERSION'))) ?: env('APP_VERSION', 'dev'),
    'terminal_ws_url' => env('TERMINAL_WS_URL', 'wss://localhost/ws/terminal'),

    'offline_after_seconds' => 90,
    'heartbeat_interval' => 15,
    'enrollment_ttl_minutes' => 15,
    'terminal_ttl_minutes' => 15,
    'approval_ttl_hours' => 24,
    'idempotency_ttl_hours' => 24,
    'deleted_app_retention_days' => 7,
    'release_history' => 20,
    'agent_binary_dir' => storage_path('app/agent'),
    'agent_install_script' => env('AGENT_INSTALL_SCRIPT', base_path('../agent/packaging/install.sh')),
    // DEVOPS 1c: the release key's public half (base64). agent:publish refuses a release.json it does not verify.
    'agent_update_public_key' => env('AGENT_UPDATE_PUBLIC_KEY'),
    'agent_latest_version' => env('AGENT_LATEST_VERSION', '1.0.0'),

    // Driver selection; real drivers need credentials (see README).
    'drivers' => [
        'dns' => env('DNS_DRIVER', 'native'),            // native|fake
        'certificates' => env('CERT_DRIVER', 'fake'),   // fake|traefik
        'scanner' => env('SCANNER_DRIVER', 'fake'),     // fake (in-process, deterministic) | trivy (agent `image.scan`)
        'payments' => env('PAYMENT_DRIVER', 'fake'),    // fake|stripe|paypal
        'metrics' => env('METRICS_DRIVER', 'database'), // database|prometheus
        'source' => env('SOURCE_VALIDATOR', 'http'),    // http|fake
    ],

    // UAI: the built-in assistant on the Claude API (fake in tests).
    'ai' => [
        'driver' => env('AI_DRIVER', 'anthropic'), // anthropic|fake
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('AI_MODEL', 'claude-opus-5-5'),
        'effort' => env('AI_EFFORT', 'medium'),
        'max_turns_per_day' => (int) env('AI_MAX_TURNS_PER_DAY', 200), // per organisation
        // DEVOPS 1b: list prices in USD per million tokens, for ai_usage.cost_usd and the DevOps budget.
        'prices' => [
            'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20],
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01],
            'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_read' => 0.50],
            'claude-opus-4-8' => ['input' => 5.00, 'output' => 25.00, 'cache_read' => 0.50],
            'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.20],
        ],
    ],

    // GIT: "Sign in with GitHub / GitLab". Create an OAuth app whose callback is
    // {APP_URL}/api/v1/git/oauth/{provider}/callback and set its id and secret here.
    'git_oauth' => [
        'github' => ['client_id' => env('GITHUB_OAUTH_CLIENT_ID'), 'client_secret' => env('GITHUB_OAUTH_CLIENT_SECRET'),
            'authorize' => 'https://github.com/login/oauth/authorize', 'token' => 'https://github.com/login/oauth/access_token', 'scope' => 'repo read:user'],
        'gitlab' => ['client_id' => env('GITLAB_OAUTH_CLIENT_ID'), 'client_secret' => env('GITLAB_OAUTH_CLIENT_SECRET'),
            'authorize' => rtrim(env('GITLAB_OAUTH_URL', 'https://gitlab.com'), '/').'/oauth/authorize', 'token' => rtrim(env('GITLAB_OAUTH_URL', 'https://gitlab.com'), '/').'/oauth/token', 'scope' => 'read_api read_repository read_user'],
    ],

    // UVPS: customer virtual servers. Container VPS run under Sysbox on servers with the "vps" role.
    'vps' => [
        'limit' => (int) env('VPS_LIMIT', 5), // per organisation
        'ssh_ports' => [22000, 22999],
        'plans' => [
            'ct-1' => ['label' => 'CT-1', 'type' => 'container', 'cpus' => 1, 'memory_mb' => 1024, 'price_cents' => 300, 'available' => true],
            'ct-2' => ['label' => 'CT-2', 'type' => 'container', 'cpus' => 2, 'memory_mb' => 2048, 'price_cents' => 400, 'available' => true],
            'ct-4' => ['label' => 'CT-4', 'type' => 'container', 'cpus' => 4, 'memory_mb' => 4096, 'price_cents' => 800, 'available' => true],
            'vps-4' => ['label' => 'VPS-4 (KVM)', 'type' => 'kvm', 'cpus' => 2, 'memory_mb' => 4096, 'price_cents' => 1200, 'available' => false],
            'vps-8' => ['label' => 'VPS-8 (KVM)', 'type' => 'kvm', 'cpus' => 4, 'memory_mb' => 8192, 'price_cents' => 2400, 'available' => false],
        ],
        'images' => [
            'ubuntu-2404' => ['label' => 'Ubuntu 24.04 LTS', 'image' => env('VPS_IMAGE_UBUNTU', 'nestybox/ubuntu-noble-systemd-docker:latest')],
            'debian-12' => ['label' => 'Debian 12', 'image' => env('VPS_IMAGE_DEBIAN', 'nestybox/debian-bookworm-systemd-docker:latest')],
        ],
    ],

    // Image builds (APP-001/002) and post-start health checks (UHOST-006).
    'builds' => [
        'local_repository' => env('BUILD_LOCAL_REPOSITORY', 'dmp-build'), // tag prefix when the image is not pushed
        'health_timeout' => (int) env('HEALTH_CHECK_TIMEOUT', 60),
        'health_path' => '/',
        'timeout_minutes' => (int) env('BUILD_TIMEOUT_MINUTES', 60),
        'buildkit_cache' => (bool) env('BUILD_BUILDKIT_CACHE', true), // BLD-3: buildx with a <repo>:buildcache registry cache when pushing
        'registry_keep' => (int) env('BUILD_REGISTRY_KEEP', 5), // releases whose images registry:gc keeps per app
        'push_registry' => ['url' => env('BUILD_PUSH_REGISTRY'), 'username' => env('BUILD_PUSH_REGISTRY_USERNAME'), 'password' => env('BUILD_PUSH_REGISTRY_PASSWORD')],
    ],

    // CERT_DRIVER=traefik (DOM-002): the API renders Traefik file-provider YAML and pushes it with
    // proxy.config to the ingress server(s); status comes from acme.json via proxy.certs.
    'traefik' => [
        'ingress_server_ids' => array_filter(explode(',', (string) env('TRAEFIK_INGRESS_SERVERS', ''))), // empty: servers tagged "ingress", else each app's server
        'http_resolver' => env('TRAEFIK_HTTP_RESOLVER', 'le'),
        'dns_resolver_prefix' => env('TRAEFIK_DNS_RESOLVER_PREFIX', 'le-dns-'), // + provider, e.g. le-dns-cloudflare
        'entrypoint' => env('TRAEFIK_ENTRYPOINT', 'websecure'),
        // Where Traefik finds the ws-pages service. "@docker" needs Traefik's
        // docker provider; an ingress that routes purely through the file
        // provider has to set this to "@file", and the pages service is then
        // written into the pushed file instead of discovered from labels.
        // Getting this wrong fails quietly and completely: Traefik drops any
        // router whose middleware chain will not resolve, so every domain
        // carrying the errors middleware falls through to the catch-all 404.
        'docker_service_suffix' => env('TRAEFIK_DOCKER_SERVICE_SUFFIX', '@docker'),
        // XNODE-2: ingress servers carrying this tag (beside `ingress`) are enterprise edges.
        // Once one exists, enterprise domains render only on the edges and every other
        // domain only on the remaining ingress servers. No edge: everything as before.
        'edge_tag' => env('TRAEFIK_EDGE_TAG', 'enterprise-edge'),
        // Used when the suffix is not "@docker": how Traefik reaches the pages
        // container, and the network the two must share for that name to
        // resolve at all.
        'pages_url' => env('TRAEFIK_PAGES_URL', 'http://ws-pages:8080'),
        'network' => env('TRAEFIK_NETWORK', 'proxy'),
        // PRJ-NET: Traefik reaches a container by Docker DNS over a shared
        // network (this ingress has no docker provider), so it has to join
        // every environment network before any container can stop sharing
        // `proxy`. Empty disables the attach entirely.
        'container' => env('TRAEFIK_CONTAINER', 'host-traefik-1'),
        'file_name' => 'dmp-domains.yml',
        // How Traefik finds the client address for IP rules and rate limits. 0 = the TCP peer
        // (right when clients connect directly); N = the Nth address from the right of
        // X-Forwarded-For (only when every request comes through N trusted proxies, e.g. a CDN).
        // Anything above 0 without such a proxy lets clients spoof their address.
        'forwarded_depth' => (int) env('TRAEFIK_FORWARDED_DEPTH', 0),
        // EDGE-SCAN: on the enterprise edges, requests for these paths are answered 403 by
        // Traefik itself (a router above every other one per enterprise domain) and never reach
        // the app node. Each entry is a Go (RE2) regular expression matched case-insensitively
        // against the request path; entries are OR-ed together. Keep them to things no app
        // serves: an entry that matches anything under /.well-known/ (ACME challenges, OIDC,
        // security.txt...) or an ordinary app path is dropped at render time. Panel-01 and other
        // non-edge ingress servers are never affected. TRAEFIK_EDGE_BLOCK_SCANNERS=false turns it off.
        'edge_block_scanners' => (bool) env('TRAEFIK_EDGE_BLOCK_SCANNERS', true),
        'edge_blocked_paths' => [
            '/\.(?:env|git|svn|hg|bzr|ds_store|htaccess|htpasswd|aws|ssh|docker|vscode|idea)', // dot-files at any depth (never .well-known)
            '/(?:wp-login|xmlrpc|wp-config)\.php',
            '^/(?:wp-admin|wp-includes)(?:/|$)',
            '^/(?:phpmyadmin|pma|myadmin|mysqladmin|adminer)(?:[/._-]|$)',
            '/vendor/phpunit/',
            '/phpinfo\.php',
            '^/cgi-bin/',
        ],
        // Certificate sync: an ingress not heard from for this long no longer counts towards a
        // domain's certificate (its expiry would otherwise hold the earliest-expiry figure for ever).
        'cert_observation_stale_hours' => (int) env('TRAEFIK_CERT_OBSERVATION_STALE_HOURS', 72),
    ],

    // A locked app's public maintenance page (hooks/maintenance/{app}).
    'maintenance_page' => [
        // Off by default: the link tells every visitor where the panel lives. Turn on only where the panel URL is public anyway.
        'admin_link' => (bool) env('MAINTENANCE_PAGE_ADMIN_LINK', false),
        // Retry-After when no expected end is set, in seconds.
        'retry_after' => (int) env('MAINTENANCE_PAGE_RETRY_AFTER', 300),
        // Optional, off by default: a "Contact support" mailto button and a "System status" link (https only).
        'support_email' => env('MAINTENANCE_PAGE_SUPPORT_EMAIL'),
        'status_url' => env('MAINTENANCE_PAGE_STATUS_URL'),
    ],

    'firewall' => [
        // Ranges that an allow-list-only domain always admits, so administrators cannot lock
        // themselves out (comma separated CIDRs, e.g. the office and the panel host).
        // The panel's own public address, never blocked by a host firewall.
        'panel_ip' => env('PANEL_PUBLIC_IP'),
        'always_allow' => array_values(array_filter(array_map('trim', explode(',', (string) env('FIREWALL_ALWAYS_ALLOW', ''))))),
    ],

    // SRS 4.25 antivirus: ClamAV on each server (docs/deploy/clamav).
    'antivirus' => [
        'auto_quarantine' => (bool) env('ANTIVIRUS_AUTO_QUARANTINE', true),
        // AV-12: addresses of known mining pools to drop, comma separated (IPs or CIDRs).
        'pool_addresses' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANTIVIRUS_POOL_ADDRESSES', ''))))),
    ],

    // FW-001 enforcement through CrowdSec (docs/deploy/crowdsec). Off until the
    // ingress runs the CrowdSec container and the Traefik bouncer plugin.
    // WordPress toolkit: the Redis server sites use for the object cache (WP-003), as host[:port].
    'wordpress' => [
        'redis_host' => env('WORDPRESS_REDIS_HOST'),
    ],

    // AV-9: OWASP Core Rule Set through the Coraza Traefik plugin (docs/deploy/traefik). Off until
    // the ingress Traefik loads the plugin; then each domain chooses Off, Detect only or Block.
    'waf' => [
        'enabled' => (bool) env('WAF_ENABLED', false),
        'plugin' => env('WAF_TRAEFIK_PLUGIN', 'coraza'),   // name under experimental.plugins in traefik.yml
    ],

    'crowdsec' => [
        'enabled' => (bool) env('CROWDSEC_ENABLED', false),
        // EML: blocked or challenged requests in one poll that trigger the staff "bot alert" email.
        'alert_threshold' => (int) env('CROWDSEC_ALERT_THRESHOLD', 50),
        'lapi_host' => env('CROWDSEC_LAPI_HOST', 'crowdsec:8080'),
        'lapi_scheme' => env('CROWDSEC_LAPI_SCHEME', 'http'),
        'bouncer_key' => env('CROWDSEC_BOUNCER_KEY'),
        'plugin' => env('CROWDSEC_TRAEFIK_PLUGIN', 'bouncer'),   // name under experimental.plugins in traefik.yml
        'ban_minutes' => (int) env('CROWDSEC_BAN_MINUTES', 240),
        'update_seconds' => (int) env('CROWDSEC_UPDATE_SECONDS', 15),
        'trusted_proxies' => array_filter(explode(',', (string) env('CROWDSEC_TRUSTED_PROXIES', ''))),
        // CF-PROXY: trust Cloudflare's ranges (config cloudflare above) and read the visitor from
        // CF-Connecting-IP. It replaces the X-Forwarded-For header name for every trusted proxy,
        // so do not combine it with CROWDSEC_TRUSTED_PROXIES entries that only send X-Forwarded-For.
        'trust_cloudflare' => (bool) env('CROWDSEC_TRUST_CLOUDFLARE', false),
        // Where the agent writes the branded captcha and ban pages, as Traefik sees the path.
        'pages_dir' => env('CROWDSEC_PAGES_DIR', '/etc/dockermgr/traefik/pages'),
    ],

    // METRICS_DRIVER=prometheus (MON-001): /metrics reads query_range from Prometheus.
    'prometheus' => [
        'url' => env('PROMETHEUS_URL', 'http://127.0.0.1:9090'),
        'token' => env('PROMETHEUS_TOKEN'),
        'timeout' => 5,
        // Series match the node-exporter / cAdvisor / Traefik exporters in docs/deploy/observability.
        'instance_label' => env('PROMETHEUS_INSTANCE_LABEL', 'server_id'),
    ],

    'default_settings' => [
        'general' => [
            // Public base URL of this panel; used in agent install commands and callbacks.
            'panel_url' => env('PANEL_URL', env('APP_URL', 'http://localhost')),
            'default_region' => 'eu-central',
            'audit_retention_days' => 365,
            'heartbeat_interval' => 15,
            'refresh_interval' => 10,
        ],
        'smtp' => [
            'host' => env('MAIL_HOST', ''),
            'port' => (int) env('MAIL_PORT', 587),
            'username' => env('MAIL_USERNAME', ''),
            'encryption' => env('MAIL_SCHEME', 'tls'),
            'from_address' => env('MAIL_FROM_ADDRESS', ''),
            'from_name' => env('MAIL_FROM_NAME', 'WorkSuite'),
        ],
        // FW-001. Challenge provider and the conditions that trigger a challenge.
        // The secret key is written but never read back; it is stored encrypted
        // under 'secret_key_encrypted', the way the SMTP password is.
        'firewall' => [
            'challenge_type' => 'managed',      // managed|javascript|recaptcha
            'country_mode' => 'block',          // block (block listed) | allow (allow only listed)
            'provider' => 'turnstile',          // turnstile|hcaptcha|recaptcha
            'site_key' => '',
            'min_score' => 0.5,
            'clearance_minutes' => 30,
            'trigger_threat_score' => true,
            'trigger_bad_bots' => true,
            'trigger_rate_limit' => false,
            'trigger_anonymiser' => false,
            'trigger_country' => true,
            // Requests to these paths are never rate-limited (MCP servers and other machine clients). Exempt IPs are an IP list.
            'ratelimit_exempt_paths' => ['/mcp'],
            'under_attack' => false,            // FW-010
            'under_attack_domain_id' => null,
        ],
        // FIN-9. How invoices are numbered, what tax is charged, and which
        // parts of billing run without anyone pressing anything. Gateway
        // credentials are not here: they stay in the service settings, where
        // a secret is written but never read back.
        'finance' => [
            'currency' => 'EUR',
            'invoice_prefix' => 'INV-',
            'invoice_number_padding' => 5,
            'invoice_due_days' => 14,
            'invoice_footer' => '',
            'tax_enabled' => false,
            'tax_name' => 'VAT',
            'tax_percent' => 0.0,
            'tax_inclusive' => false,
            'auto_generate_invoices' => true,
            'auto_collect' => true,
            'reminder_days_before_due' => [3],
            'reminder_days_after_due' => [1, 7, 14],
            // Dunning: how many times a failed collection is retried, and how far apart.
            'retry_attempts' => 3,
            'retry_interval_days' => 3,
            // At or under this, an approved refund needs no second pair of eyes. 0 = always ask.
            'refund_auto_approve_under_cents' => 0,
            'refund_require_reason' => true,
        ],
        // MON-00x. How often an open incident may notify, when it escalates,
        // and whether an unhealthy container is restarted automatically.
        'monitoring' => [
            'notify_cooldown_minutes' => 30,
            'escalate_after_minutes' => 60,
            'auto_restart_unhealthy' => false,
            'auto_restart_max_per_hour' => 2,
            'uptime_retention_days' => 90,
        ],
        // AV-3 / AV-14: when full scans run, and whether new detections notify the channels.
        'antivirus' => [
            'schedule' => 'weekly',   // daily | weekly | off
            'day' => 0,               // weekly: 0 = Sunday … 6 = Saturday
            'time' => '02:00',        // server time
            'notify' => true,
        ],
        'security' => [
            'require_mfa' => false,
            // SSO-POL: members sign in with a sign-in app, not a password (owners keep a password for emergencies).
            'require_sso' => false,
            'require_approval_destructive' => true,
            'require_production_deploy_approval' => false,
            'secure_container_defaults' => true,
            'mandatory_backup_encryption' => true,
            'allow_host_network' => false,
            'block_critical_cves' => false,
            // SRS 2.4: builds run on builder nodes; a deploy target may build only if it is a builder and this is on.
            'allow_builds_on_deploy_targets' => false,
        ],
    ],

    // SRS MON-004 default alert rules, seeded per organisation.
    'default_alert_rules' => [
        ['name' => 'CPU above 90% for 10 min', 'metric' => 'cpu', 'operator' => '>', 'threshold' => 90, 'duration_minutes' => 10, 'severity' => 'critical'],
        ['name' => 'RAM above 90% for 5 min', 'metric' => 'ram', 'operator' => '>', 'threshold' => 90, 'duration_minutes' => 5, 'severity' => 'critical'],
        ['name' => 'Disk above 85%', 'metric' => 'disk', 'operator' => '>', 'threshold' => 85, 'duration_minutes' => 0, 'severity' => 'warning'],
        ['name' => 'Agent heartbeat timeout', 'metric' => 'heartbeat', 'operator' => '>', 'threshold' => 90, 'duration_minutes' => 0, 'severity' => 'critical'],
        ['name' => 'Unhealthy container', 'metric' => 'container_unhealthy', 'operator' => '>', 'threshold' => 0, 'duration_minutes' => 0, 'severity' => 'warning'],
        ['name' => 'Backup failed', 'metric' => 'backup_failed', 'operator' => '>', 'threshold' => 0, 'duration_minutes' => 0, 'severity' => 'critical'],
        ['name' => 'Backups overdue (two scheduled runs missed)', 'metric' => 'backup_overdue', 'operator' => '>=', 'threshold' => 0, 'duration_minutes' => 0, 'severity' => 'critical'],
        ['name' => 'SSL certificate expires in under 14 days', 'metric' => 'ssl_expiry', 'operator' => '<', 'threshold' => 14, 'duration_minutes' => 0, 'severity' => 'warning'],
    ],

    'plans' => [
        ['code' => 'small', 'name' => 'Small', 'vcpu' => 0.5, 'ram_mb' => 512, 'storage_gb' => 5, 'price_cents' => 500, 'sort' => 1,
            'limits' => ['apps' => 3, 'ram_mb' => 1536, 'storage_gb' => 15, 'bandwidth_gb' => 100, 'backups_per_day' => 2, 'backup_retention_days' => 7]],
        ['code' => 'standard', 'name' => 'Standard', 'vcpu' => 1, 'ram_mb' => 1024, 'storage_gb' => 10, 'price_cents' => 1200, 'sort' => 2,
            'limits' => ['apps' => 10, 'ram_mb' => 10240, 'storage_gb' => 100, 'bandwidth_gb' => 500, 'backups_per_day' => 5, 'backup_retention_days' => 14]],
        ['code' => 'pro', 'name' => 'Pro', 'vcpu' => 2, 'ram_mb' => 4096, 'storage_gb' => 40, 'price_cents' => 3500, 'sort' => 3,
            'limits' => ['apps' => 30, 'ram_mb' => 65536, 'storage_gb' => 1000, 'bandwidth_gb' => 2000, 'backups_per_day' => 24, 'backup_retention_days' => 30, 'traffic_splitting' => 1]],
    ],

    'database_templates' => [
        'postgres' => ['image' => 'postgres', 'versions' => ['16', '15'], 'port' => 5432, 'data' => '/var/lib/postgresql/data', 'password_env' => 'POSTGRES_PASSWORD', 'user' => '999:999'],
        'mysql' => ['image' => 'mysql', 'versions' => ['8.4', '8.0'], 'port' => 3306, 'data' => '/var/lib/mysql', 'password_env' => 'MYSQL_ROOT_PASSWORD', 'user' => '999:999'],
        'mariadb' => ['image' => 'mariadb', 'versions' => ['11', '10.11'], 'port' => 3306, 'data' => '/var/lib/mysql', 'password_env' => 'MARIADB_ROOT_PASSWORD', 'user' => '999:999'],
        'redis' => ['image' => 'redis', 'versions' => ['7'], 'port' => 6379, 'data' => '/data', 'password_env' => 'REDIS_PASSWORD', 'user' => '999:999'],
        'mongodb' => ['image' => 'mongo', 'versions' => ['7'], 'port' => 27017, 'data' => '/data/db', 'password_env' => 'MONGO_INITDB_ROOT_PASSWORD', 'user' => '999:999'],
    ],

    // One-click customer templates (UHOST source "template").
    // Catalogue apps built from first-party repositories (WorkSuite Server, WorkSuite CMS) clone with this
    // read-only token, sent only to repositories under these owners.
    'templates' => ['remote_url' => env('TEMPLATES_REMOTE_URL'), 'git_token' => env('TEMPLATES_GIT_TOKEN'),
        'git_owners' => array_values(array_filter(explode(',', (string) env('TEMPLATES_GIT_OWNERS', 'https://github.com/Livezen-Technologies')))),
    ],

    // PNET: the WireGuard private network between an organisation's servers and its admins' devices.
    'mesh' => ['subnet' => env('MESH_SUBNET', '10.88.0.0/16'), 'subnet6' => env('MESH_SUBNET6', 'fd88::/64'), 'port' => (int) env('MESH_PORT', 51820), 'zone' => 'internal', 'container_supernet' => env('MESH_CONTAINER_SUPERNET', '10.89.0.0/16'), 'dns_image' => env('MESH_DNS_IMAGE', 'coredns/coredns:1.11.3')],

    // SCL-8: keep domains' A records on the online ingress servers.
    'edge' => [
        'failover' => (bool) env('EDGE_FAILOVER', false),
        // XNODE-3: how an ingress/edge reaches an app homed on another node: the node's public IP
        // at a published host port that only the ingress servers' IPs may reach (agent
        // edge.ports, nftables). No WireGuard mesh involved.
        // XNODE-3b: HTTPS on that hop. Each app node runs one ws-edge-tls terminator (Caddy) with
        // a certificate from the panel's internal CA; edges verify it (serverName + rootCAs).
        // Off: the hop stays plain HTTP behind the source-IP filter, exactly as before.
        'backend_tls' => (bool) env('EDGE_BACKEND_TLS', false),
        'tls_image' => env('EDGE_BACKEND_TLS_IMAGE', 'caddy:2.8.4-alpine'),
        'tls_port_base' => (int) env('EDGE_BACKEND_TLS_PORT_BASE', 41000),
        'tls_port_span' => (int) env('EDGE_BACKEND_TLS_PORT_SPAN', 10000),
        'tls_cert_days' => (int) env('EDGE_BACKEND_TLS_CERT_DAYS', 365),
        'tls_renew_days' => (int) env('EDGE_BACKEND_TLS_RENEW_DAYS', 30),
        'health_path' => env('EDGE_BACKEND_HEALTH_PATH', '/'),
        'health_interval' => env('EDGE_BACKEND_HEALTH_INTERVAL', '10s'),
        'health_timeout' => env('EDGE_BACKEND_HEALTH_TIMEOUT', '3s'),
        // Host ports for those apps: port_base + crc32(app id) % port_span, then the next free one.
        'port_base' => (int) env('EDGE_BACKEND_PORT_BASE', 51000),
        'port_span' => (int) env('EDGE_BACKEND_PORT_SPAN', 10000),
        // XNODE-4: Cloudflare DNS watchdog for enterprise domains with one A record per edge.
        'watchdog' => [
            'enabled' => (bool) env('EDGE_WATCHDOG_ENABLED', false),
            'fail_after' => (int) env('EDGE_WATCHDOG_FAIL_AFTER', 2),
            'restore_after' => (int) env('EDGE_WATCHDOG_RESTORE_AFTER', 2),
            'path' => env('EDGE_WATCHDOG_PATH', '/'),
            // SNI/Host for the probe; empty = the first verified enterprise domain.
            'host' => env('EDGE_WATCHDOG_HOST'),
            'timeout' => (int) env('EDGE_WATCHDOG_TIMEOUT', 5),
            // Any response below this status counts as the edge being up (a 404 is still Traefik answering).
            'max_ok_status' => (int) env('EDGE_WATCHDOG_MAX_OK_STATUS', 500),
        ],
    ],

    // CFT: cloudflared connector image and the Traefik entry point it forwards to on the proxy network.
    'tunnels' => ['image' => env('CLOUDFLARED_IMAGE', 'cloudflare/cloudflared:2024.10.1'), 'origin' => env('TUNNEL_ORIGIN', 'http://traefik:80')],

    'app_templates' => [
        'wordpress' => ['name' => 'WordPress', 'description' => 'Blog and website CMS', 'image' => 'wordpress:6', 'port' => 80, 'volume_path' => '/var/www/html', 'size' => 'standard', 'env' => [['key' => 'WORDPRESS_DB_HOST', 'value' => '', 'secret' => false]]],
        'n8n' => ['name' => 'n8n', 'description' => 'Workflow automation', 'image' => 'n8nio/n8n:1', 'port' => 5678, 'volume_path' => '/home/node/.n8n', 'size' => 'standard', 'env' => []],
        'ghost' => ['name' => 'Ghost', 'description' => 'Publishing platform', 'image' => 'ghost:5', 'port' => 2368, 'volume_path' => '/var/lib/ghost/content', 'size' => 'small', 'env' => []],
        'postgresql' => ['name' => 'PostgreSQL', 'description' => 'Relational database', 'image' => 'postgres:16', 'port' => 5432, 'volume_path' => '/var/lib/postgresql/data', 'size' => 'small', 'env' => [['key' => 'POSTGRES_PASSWORD', 'value' => '', 'secret' => true]]],
        'redis' => ['name' => 'Redis', 'description' => 'In-memory key-value store', 'image' => 'redis:7', 'port' => 6379, 'volume_path' => '/data', 'size' => 'small', 'env' => []],
        // Partner provisioning (config/partner.php): deployed on behalf of WorkSuite Cloud, never offered in the customer picker.
        'worksuite-business' => ['name' => 'WorkSuite Business', 'description' => 'WorkSuite business workspace', 'image' => env('WORKSUITE_BUSINESS_IMAGE', 'registry.livezentech.com/worksuite/business:stable'), 'port' => 8080, 'volume_path' => '/var/www/storage', 'size' => 'standard', 'env' => [], 'partner_only' => true],
        'worksuite-cms' => ['name' => 'WorkSuite CMS', 'description' => 'WorkSuite website and content management', 'image' => env('WORKSUITE_CMS_IMAGE', 'registry.livezentech.com/worksuite/cms:stable'), 'port' => 8080, 'volume_path' => '/var/www/storage', 'size' => 'standard', 'env' => [], 'partner_only' => true],
        'uptime-kuma' => ['name' => 'Uptime Kuma', 'description' => 'Uptime monitoring', 'image' => 'louislam/uptime-kuma:1', 'port' => 3001, 'volume_path' => '/app/data', 'size' => 'small', 'env' => []],
    ],
];
