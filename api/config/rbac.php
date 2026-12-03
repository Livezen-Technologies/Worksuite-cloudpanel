<?php

/*
 * Role / permission matrix (SRS 3.1 platform roles, 3.2 customer roles).
 * Grant value: 'all' | 'own_org' | 'assigned' | 'read', optionally suffixed
 * with '+approval' when the action needs a second approver (subject to the
 * security.require_approval_destructive setting).
 */
return [
    'permissions' => [
        'resources.view' => ['View resources', 'General'],
        'servers.view' => ['View servers & agents', 'Servers'],
        'servers.manage' => ['Manage servers & agents', 'Servers'],
        'deploy' => ['Deploy apps', 'Applications'],
        'containers.operate' => ['Start/stop containers', 'Containers'],
        'terminal' => ['Open terminal', 'Containers'],
        'production.delete' => ['Delete production resources', 'Safety'],
        'network_storage.manage' => ['Manage networks & storage', 'Infrastructure'],
        'billing.manage' => ['Billing', 'Billing'],
        'logs.view' => ['Logs', 'Logs & audit'],
        'audit.view' => ['Audit log', 'Logs & audit'],
        'customers.manage' => ['Manage customers, companies and groups', 'Customers'],
        'project_domains.manage' => ['Project domains: view every customer\'s project domains and run validation', 'Hosting'],
        'users.manage' => ['Manage users & roles', 'Administration'],
        'settings.manage' => ['Manage settings & integrations', 'Administration'],
        'approvals.decide' => ['Approve requests', 'Administration'],
        'firewall.view' => ['Firewall: view rules, blocked IPs and logs', 'Firewall'],
        'firewall.unblock' => ['Firewall: unblock addresses', 'Firewall'],
        'firewall.ips' => ['Firewall: manage allow and block lists', 'Firewall'],
        'firewall.manage' => ['Firewall: change rules, rate limits and access modes', 'Firewall'],
        'app.lock' => ['Lock and unlock public access to an app', 'Firewall'],
        'app.manage' => ['Customer panel: host and manage apps, domains, backups', 'Customer panel'],
        'app.billing' => ['Customer panel: billing', 'Customer panel'],
        'app.team' => ['Customer panel: team & tokens', 'Customer panel'],
        'enterprise.deploy' => ['Enterprise: provision and operate WorkSuite Server deployments (Cloud Admin service API)', 'Enterprise'],
        // SSH Access Management (docs/ssh-access/PLAN.md §7). Own accesses are always visible and revocable with ssh.view.
        'ssh.view' => ['SSH access: see the SSH tab, your own accesses and their logs', 'SSH access'],
        'ssh.view_all' => ['SSH access: see everyone\'s accesses and logs', 'SSH access'],
        'ssh.request' => ['SSH access: create or request temporary access for yourself', 'SSH access'],
        'ssh.assign' => ['SSH access: give temporary access to someone else', 'SSH access'],
        'ssh.approve' => ['SSH access: approve or reject requests', 'SSH access'],
        'ssh.extend' => ['SSH access: extend an active access', 'SSH access'],
        'ssh.revoke' => ['SSH access: revoke anyone\'s access', 'SSH access'],
        'ssh.policies' => ['SSH access: configure access policies', 'SSH access'],
        'ssh.emergency' => ['SSH access: emergency revoke of every open access', 'SSH access'],
        'ssh.connect.web' => ['SSH access: may be granted the web terminal', 'SSH access'],
        'ssh.connect.ssh' => ['SSH access: may be granted external SSH', 'SSH access'],
        'ssh.connect.sftp' => ['SSH access: may be granted SFTP file transfer', 'SSH access'],
        'ssh.super_access' => ['SSH access: open-ended access without approval, task or time limit (Super Admin role only)', 'SSH access'],
        // Attention Center and Approval Center (docs/attention-approvals/PLAN.md §4).
        'attention.view' => ['Attention Center: see cases, rules and activity', 'Attention & approvals'],
        'attention.manage' => ['Attention Center: acknowledge, assign, comment on and resolve cases', 'Attention & approvals'],
        'attention.rules' => ['Attention Center: configure automation rules and SLAs', 'Attention & approvals'],
        'approvals.view' => ['Approval Center: see every request in the organisation', 'Attention & approvals'],
        'approvals.configure' => ['Approval Center: configure approval types and role exemptions', 'Attention & approvals'],
    ],

    'roles' => [
        'super_admin' => ['label' => 'Super Admin', 'scope' => 'platform', 'grants' => '*'],
        'infra_admin' => ['label' => 'Infrastructure Admin', 'scope' => 'platform', 'grants' => [
            'resources.view' => 'all', 'servers.view' => 'all', 'servers.manage' => 'all', 'deploy' => 'all',
            'containers.operate' => 'all', 'terminal' => 'all+approval', 'network_storage.manage' => 'all',
            'logs.view' => 'all', 'audit.view' => 'all', 'approvals.decide' => 'all',
            'firewall.view' => 'all', 'firewall.unblock' => 'all', 'firewall.ips' => 'all', 'firewall.manage' => 'all', 'app.lock' => 'all',
            'project_domains.manage' => 'all',
            'ssh.view' => 'all', 'ssh.view_all' => 'all', 'ssh.request' => 'all', 'ssh.assign' => 'all', 'ssh.approve' => 'all',
            'ssh.extend' => 'all', 'ssh.revoke' => 'all', 'ssh.policies' => 'all',
            'ssh.connect.web' => 'all', 'ssh.connect.ssh' => 'all', 'ssh.connect.sftp' => 'all',
            'attention.view' => 'all', 'attention.manage' => 'all', 'attention.rules' => 'all', 'approvals.view' => 'all',
        ]],
        'owner' => ['label' => 'Organisation Owner', 'scope' => 'both', 'grants' => [
            'resources.view' => 'own_org', 'servers.view' => 'own_org', 'servers.manage' => 'own_org', 'deploy' => 'own_org',
            'containers.operate' => 'own_org', 'terminal' => 'own_org+approval', 'production.delete' => 'own_org+approval',
            'network_storage.manage' => 'own_org', 'billing.manage' => 'own_org', 'logs.view' => 'own_org', 'audit.view' => 'own_org',
            'users.manage' => 'own_org', 'settings.manage' => 'own_org', 'approvals.decide' => 'own_org', 'approvals.view' => 'own_org',
            'app.manage' => 'own_org', 'app.billing' => 'own_org', 'app.team' => 'own_org',
            'firewall.view' => 'own_org', 'firewall.unblock' => 'own_org', 'firewall.ips' => 'own_org', 'firewall.manage' => 'own_org', 'app.lock' => 'own_org',
        ]],
        'devops' => ['label' => 'DevOps Engineer', 'scope' => 'platform', 'grants' => [
            'resources.view' => 'all', 'servers.view' => 'all', 'servers.manage' => 'all', 'deploy' => 'all',
            'containers.operate' => 'all', 'terminal' => 'all+approval', 'production.delete' => 'all+approval',
            'logs.view' => 'all', 'audit.view' => 'all', 'approvals.decide' => 'all',
            'firewall.view' => 'all', 'firewall.unblock' => 'all', 'firewall.ips' => 'all', 'firewall.manage' => 'all', 'app.lock' => 'all',
            'project_domains.manage' => 'all',
            'ssh.view' => 'all', 'ssh.view_all' => 'all', 'ssh.request' => 'all', 'ssh.assign' => 'all', 'ssh.approve' => 'all',
            'ssh.extend' => 'all', 'ssh.revoke' => 'all', 'ssh.policies' => 'all',
            'ssh.connect.web' => 'all', 'ssh.connect.ssh' => 'all', 'ssh.connect.sftp' => 'all',
            'attention.view' => 'all', 'attention.manage' => 'all', 'attention.rules' => 'all', 'approvals.view' => 'all',
        ]],
        'developer' => ['label' => 'Developer', 'scope' => 'both', 'grants' => [
            'resources.view' => 'assigned', 'deploy' => 'assigned', 'containers.operate' => 'assigned', 'logs.view' => 'assigned',
            'app.manage' => 'own_org',
            'firewall.view' => 'own_org', // managing IPs and app lock are optional: grant them through a custom role
        ]],
        'support' => ['label' => 'Support Engineer', 'scope' => 'platform', 'grants' => [
            'resources.view' => 'all', 'servers.view' => 'all', 'deploy' => 'all', 'terminal' => 'all+approval',
            'logs.view' => 'all', 'audit.view' => 'all', 'customers.manage' => 'all',
            'firewall.view' => 'all', 'firewall.unblock' => 'all', 'project_domains.manage' => 'all',
            'ssh.view' => 'all', 'ssh.request' => 'all', 'ssh.connect.web' => 'all', 'ssh.connect.ssh' => 'all', 'ssh.connect.sftp' => 'all',
            'attention.view' => 'all', 'attention.manage' => 'all', 'approvals.view' => 'all',
        ]],
        // SSH access, spec v2 (docs/ssh-access/PLAN.md §11): manages SSH access on the servers a Super Admin assigns
        // (ssh_server_managers), within the limits the server's policy sets. 'assigned' = assigned servers only.
        // No servers.* grant and no Linux privilege: the manager's own shell is a grant like anyone else's.
        'server_manager' => ['label' => 'Server Manager', 'scope' => 'platform', 'grants' => [
            'ssh.view' => 'assigned', 'ssh.view_all' => 'assigned', 'ssh.request' => 'assigned', 'ssh.approve' => 'assigned',
            'ssh.extend' => 'assigned', 'ssh.revoke' => 'assigned',
            'ssh.connect.web' => 'all', 'ssh.connect.ssh' => 'all', 'ssh.connect.sftp' => 'all',
        ]],
        'billing' => ['label' => 'Billing Manager', 'scope' => 'both', 'grants' => [
            'billing.manage' => 'all', 'logs.view' => 'read', 'audit.view' => 'read', 'app.billing' => 'own_org',
        ]],
        // The Cloud Admin service account (php artisan enterprise:service-account): the enterprise API only.
        'enterprise_service' => ['label' => 'Enterprise service (Cloud Admin)', 'scope' => 'platform', 'grants' => [
            'enterprise.deploy' => 'all',
        ]],
        'viewer' => ['label' => 'Viewer / Auditor', 'scope' => 'platform', 'grants' => [
            'resources.view' => 'read', 'servers.view' => 'read', 'logs.view' => 'read', 'audit.view' => 'read',
            'firewall.view' => 'read', 'ssh.view' => 'read', 'ssh.view_all' => 'read', 'attention.view' => 'read', 'approvals.view' => 'read',
        ]],
    ],

    'customer_roles' => ['owner', 'developer', 'billing'],
];
