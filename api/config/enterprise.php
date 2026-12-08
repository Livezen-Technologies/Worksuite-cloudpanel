<?php

/*
| Enterprise provisioning (docs/ENTERPRISE_API.md): Cloud Admin
| (account.worksuitecloud.com/admin) deploys a dedicated WorkSuite Server for an
| enterprise customer through /api/v1/enterprise/deployments, authenticated with a
| panel API token that has the `enterprise.deploy` ability
| (`php artisan enterprise:service-account`).
|
| Everything about the WorkSuite Server image lives here as configuration, so a
| change in the image (part A of the enterprise contract) is a config change,
| not a code change.
*/
return [
    // The image, without a tag; the deployment's `version` is the tag: <VERSION>-<build> (dash) or `latest`
    // (LHCP docker/enterprise/build.sh). No registry: the image is a `build.sh --save` tar.gz that is
    // `docker load`ed on the node, so provisioning waits until the node reports the image.
    'image' => env('ENTERPRISE_IMAGE', 'worksuite-server'),
    'pull' => env('ENTERPRISE_IMAGE_PULL', 'never'),
    // Set false where a registry serves the image and the deploy may pull it itself.
    'require_loaded_image' => (bool) env('ENTERPRISE_REQUIRE_LOADED_IMAGE', true),

    // HTTP inside the web container, and its health path.
    'port' => (int) env('ENTERPRISE_PORT', 8080),
    'health_path' => env('ENTERPRISE_HEALTH_PATH', '/api/health'),

    // Container roles of the same image (worksuite-entrypoint <role>).
    'app_cmd' => ['web'],
    'worker_cmd' => ['cron'],

    // Headless bootstrap inside the web container: the JSON goes to stdin, the result is
    // the JSON on the LAST stdout line. Exit codes: 0 ok, 2 invalid input, 3 already
    // bootstrapped, 4 failed, 5 set up but the licence failed (retry `license:activate`).
    'bootstrap_command' => 'worksuite-entrypoint spark enterprise:bootstrap --json -',
    'status_command' => 'worksuite-entrypoint spark enterprise:status --json',
    // Re-reads the licence from the licensing server (Cloud Admin calls it after an issue/extend/suspend).
    'licence_refresh_command' => env('ENTERPRISE_LICENCE_REFRESH_COMMAND', 'worksuite-entrypoint spark license:refresh'),
    // Capabilities the image's root entrypoint needs back from the agent's cap_drop ALL: it creates and
    // chowns directories in the uid-33 writable volume, then drops to www-data (same set as DatabaseService).
    'cap_add' => ['CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'SETGID', 'SETUID'],
    // GET /enterprise/versions: when the node inventory is older than this (s), the node's images
    // are listed directly through the agent (`docker images`, host-mode cron.exec) and cached.
    'images_stale_after' => 300,
    'images_command' => "docker images --format '{{.Repository}}:{{.Tag}}'",
    // `enterprise:images` (every 2 minutes) scans each node an enterprise deployment runs on, at most once per
    // images_scan_every seconds, skipping nodes not heard from for images_offline_after seconds. A scan still
    // waiting for its agent is reused for images_pending_ttl seconds instead of queueing another.
    'images_scan_every' => (int) env('ENTERPRISE_IMAGES_SCAN_EVERY', 110),
    'images_offline_after' => 600,
    'images_pending_ttl' => 600,
    // The Updates tab's Refresh waits this long (s) for the agents to answer, polling every images_refresh_poll_ms.
    'images_refresh_timeout' => (int) env('ENTERPRISE_IMAGES_REFRESH_TIMEOUT', 20),
    'images_refresh_poll_ms' => 500,
    // POST updates for a tag not seen on the deployment's node: scan that node first (wait up to this, s)
    // unless it was scanned within images_request_rescan_after seconds.
    'images_request_timeout' => 10,
    'images_request_rescan_after' => 30,
    'bootstrap_exit_codes' => ['ok' => [0, 3], 'licence_failed' => [5]],
    // User the bootstrap, status and licence-refresh commands run as inside the web container.
    // Root (0:0): `worksuite-entrypoint` writes /var/www/html/.env and chowns the writable volume,
    // then drops to www-data itself (su) before running spark. Run as 33:33 it dies at once with
    // ".env: Permission denied" and shell exit 2 (computerage, 1.33.0). The agent's container mode
    // refuses root, so a root exec goes through host mode as `docker exec -u 0:0 <container>`;
    // any other numeric user keeps the container mode.
    'exec_user' => env('ENTERPRISE_EXEC_USER', '0:0'),
    'exec_timeout' => 600,
    'workdir' => env('ENTERPRISE_WORKDIR', '/var/www/html'),
    // How often an active deployment's `enterprise:status` is refreshed (minutes).
    'status_every_minutes' => 15,

    // Persistent named volumes shared by web and cron: suffix => mount path.
    // writable holds the encryption key: it must persist across redeploys.
    'volumes' => [
        'writable' => '/var/www/html/writable',
        'uploads' => '/var/www/html/public/uploads',
    ],

    // MariaDB and Redis run as managed databases (stock images, config/platform.php database_templates).
    'database' => ['engine' => 'mariadb', 'version' => '10.11', 'name' => 'worksuite', 'user' => 'root', 'port' => 3306],
    'redis' => ['engine' => 'redis', 'version' => '7-alpine', 'port' => 6379],

    // Environment variable names the image reads (left: what the panel provides).
    'env' => [
        'base_url' => 'APP_URL',
        'db_host' => 'DB_HOST',
        'db_port' => 'DB_PORT',
        'db_name' => 'DB_NAME',
        'db_user' => 'DB_USER',
        'db_password' => 'DB_PASSWORD',
        'redis_host' => 'REDIS_HOST',
        'redis_port' => 'REDIS_PORT',
        'redis_password' => 'REDIS_PASSWORD',
        'fpm_max_children' => 'FPM_MAX_CHILDREN',
        'deployment_id' => 'WORKSUITE_ENTERPRISE_ID',
        // The panel's public notice endpoint for this app (in-app scheduled-maintenance banner).
        'maintenance_notice_url' => 'WS_MAINTENANCE_NOTICE_URL',
    ],

    // Part F settings tab: the variable the image reads its timezone from (editable), and keys that
    // stay read-only on top of the ones above (the panel provides them).
    'timezone_env' => env('ENTERPRISE_TIMEZONE_ENV', 'TZ'),
    'reserved_env' => ['APP_KEY', 'ENCRYPTION_KEY', 'CI_ENVIRONMENT', 'LICENSE_KEY'],

    // Public address: <slug>.<domain>.
    'domain' => env('ENTERPRISE_DOMAIN', 'worksuite.lk'),

    // ENT-MAIL: the deployment link in run summary emails; {id} and {external_id} are filled in (URL-encoded).
    // Cloud Admin is a static export, so use the query form:
    //   https://account.worksuitecloud.com/admin/enterprise/deployments/?id={external_id}
    // (a path form …/deployments/{external_id} is rewritten to it). Empty: the deployment's project in this panel.
    'admin_url' => env('ENTERPRISE_ADMIN_URL', ''),
    // Slugs never handed out (they are our own hosts).
    'reserved_slugs' => ['www', 'account', 'admin', 'api', 'app', 'panel', 'mail', 'download', 'developer', 'docs', 'status', 'cms', 'desk', 'demo', 'staging'],

    // Nodes carrying this tag take enterprise deployments; when none does, any app node does.
    'node_tag' => env('ENTERPRISE_NODE_TAG', 'enterprise'),
    // XNODE-2: Lego provider for DNS-01 on enterprise edges when the hostname's zone is not a
    // managed DnsZone (its credentials then come from the domain's own token).
    'edge_dns_provider' => env('ENTERPRISE_EDGE_DNS_PROVIDER', 'cloudflare'),

    // Sizes: RAM (MB) / CPU per container, PHP-FPM children and the disk the deployment is expected to use.
    'sizes' => [
        'small' => ['label' => 'Small', 'app_ram_mb' => 1024, 'app_cpus' => 1.0, 'worker_ram_mb' => 512, 'worker_cpus' => 0.5, 'db_ram_mb' => 1024, 'redis_ram_mb' => 256, 'fpm_max_children' => 10, 'disk_gb' => 20],
        'medium' => ['label' => 'Medium', 'app_ram_mb' => 2048, 'app_cpus' => 2.0, 'worker_ram_mb' => 1024, 'worker_cpus' => 1.0, 'db_ram_mb' => 2048, 'redis_ram_mb' => 512, 'fpm_max_children' => 24, 'disk_gb' => 50],
        'large' => ['label' => 'Large', 'app_ram_mb' => 4096, 'app_cpus' => 4.0, 'worker_ram_mb' => 2048, 'worker_cpus' => 2.0, 'db_ram_mb' => 4096, 'redis_ram_mb' => 1024, 'fpm_max_children' => 48, 'disk_gb' => 100],
    ],

    // 1.40.0: bounds for a Cloud Admin package's explicit limits (POST deployments / resize with `package`).
    'package_limits' => ['app_cpus' => [0.5, 32], 'app_ram_mb' => [512, 131072], 'worker_cpus' => [0.25, 16], 'worker_ram_mb' => [256, 65536],
        'db_ram_mb' => [512, 131072], 'redis_ram_mb' => [128, 16384], 'fpm_max_children' => [4, 512], 'disk_gb' => [10, 4000]],

    // Custom limits (resize): bounds for the web container.
    'custom_limits' => ['cpus' => [0.5, 16], 'ram_mb' => [512, 65536], 'disk_gb' => [10, 2000], 'mb_per_fpm_child' => 80],

    // The staff organisation the service account belongs to (Livezen Technologies).
    'organization_id' => env('ENTERPRISE_ORGANIZATION_ID', '01a1810a-f02c-737b-a05e-381aa9e9f667'),

    // Outbound webhooks: attempts before a delivery is parked as failed, and the backoff base (s).
    'webhook_max_attempts' => 12,
    'webhook_backoff' => 30,

    // 1.75.0: WorkSuite CMS hosting (owner 2026-12-07: "Add WorkSuite CMS as a product with three web hosting packages
    // integrated into the WorkSuite Cloud panel"). A deployment of kind `cms` reuses this whole machine (project, node
    // placement, managed MariaDB, the public app on <slug>.<domain> with DNS + TLS, the set-up wizard's configure,
    // Domain & DNS, backups) with a lighter template: the worksuite-cms image (LHCP-deploys worksuite-cms Dockerfile),
    // one web container, no worker, no Redis. Every key here overrides the server's for that kind only.
    'kinds' => [
        'cms' => [
            'label' => 'WorkSuite CMS',
            'image' => env('ENTERPRISE_CMS_IMAGE', 'worksuite-cms'),
            'port' => 80,
            'health_path' => '/api/health',
            // The image's own ENTRYPOINT (docker/entrypoint.sh: key, writable, migrate) and CMD (Apache).
            'app_cmd' => null,
            'worker' => false,
            'redis' => false,
            // `wscms-exec` runs `php spark …` as www-data with the container's encryption key; stdin passes through.
            'bootstrap_command' => 'wscms-exec cms:bootstrap --json',
            'status_command' => 'wscms-exec cms:status --json',
            'volumes' => ['writable' => '/var/www/html/writable', 'keys' => '/var/lib/wscms'],
            'database' => ['engine' => 'mariadb', 'version' => '10.11', 'name' => 'wscms', 'user' => 'root', 'port' => 3306],
            'env' => [
                'base_url' => 'app_baseURL',
                'db_host' => 'database_default_hostname',
                'db_port' => 'database_default_port',
                'db_name' => 'database_default_database',
                'db_user' => 'database_default_username',
                'db_password' => 'database_default_password',
                'deployment_id' => 'WORKSUITE_ENTERPRISE_ID',
            ],
            'static_env' => ['database_default_DBDriver' => 'MySQLi', 'WSCMS_KEY_FILE' => '/var/lib/wscms/encryption-key', 'TZ' => 'UTC'],
            'reserved_env' => ['encryption_key', 'WSCMS_PLAN', 'WSCMS_FEATURE_STORE', 'WSCMS_LIMIT_PAGES', 'WSCMS_LIMIT_PRODUCTS', 'WSCMS_LIMIT_STORAGE_MB'],
            // The plans Cloud sells (Cloud's wscloud_cms_plans is the source; these are the fallback when a create
            // carries only a plan code). PROPOSED limits, not confirmed by the owner yet.
            'plans' => [
                'basic' => ['label' => 'Basic', 'ecommerce' => false, 'pages' => 10, 'products' => 0, 'storage_gb' => 2,
                    'app_cpus' => 0.5, 'app_ram_mb' => 512, 'db_ram_mb' => 512, 'fpm_max_children' => 4, 'disk_gb' => 10],
                'pro' => ['label' => 'Pro', 'ecommerce' => true, 'pages' => 50, 'products' => 200, 'storage_gb' => 10,
                    'app_cpus' => 1.0, 'app_ram_mb' => 768, 'db_ram_mb' => 512, 'fpm_max_children' => 8, 'disk_gb' => 20],
                'ultimate' => ['label' => 'Ultimate', 'ecommerce' => true, 'pages' => 0, 'products' => 0, 'storage_gb' => 30,
                    'app_cpus' => 1.0, 'app_ram_mb' => 1024, 'db_ram_mb' => 1024, 'fpm_max_children' => 12, 'disk_gb' => 40],
            ],
        ],
    ],

    // Updates (EnterpriseUpdateService, `enterprise:updates` every minute): backup first, redeploy, roll back on failure.
    'updates' => [
        'backup_timeout_minutes' => (int) env('ENTERPRISE_UPDATE_BACKUP_TIMEOUT', 60),
        'deploy_timeout_minutes' => (int) env('ENTERPRISE_UPDATE_DEPLOY_TIMEOUT', 20),
        'restore_timeout_minutes' => (int) env('ENTERPRISE_UPDATE_RESTORE_TIMEOUT', 90),
    ],
];
