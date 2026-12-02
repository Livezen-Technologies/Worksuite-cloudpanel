<?php

/*
 * Users, roles and permissions (docs/iam/PLAN.md). The permissions themselves live in
 * config/rbac.php; this file only arranges them for the Role Manager's permission matrix
 * (modules x actions) and says which roles are System, Template or Custom.
 */
return [
    // Built-in roles nobody can edit, archive or delete, and that the matrix shows as "System".
    // Every other role in config('rbac.roles') is a "Template": fixed, but copyable.
    'system_roles' => ['super_admin', 'owner', 'enterprise_service'],

    // Roles that stand for software rather than a person; their members are shown as service accounts.
    'service_roles' => ['enterprise_service'],

    // Permissions only a role can give: a personal Allow override is refused and ignored (docs/iam/PLAN.md §9).
    // A Deny override still applies to them: restricting is always safe.
    'role_only' => ['ssh.super_access', 'enterprise.deploy'],

    // The matrix columns, in order. A permission whose action is not one of these shows under "Other".
    // The first eight are the standard actions; the rest are the spec's extended actions (§6), shown only for the
    // modules that have a permission for them.
    'actions' => [
        'view' => 'View',
        'manage' => 'Manage',
        'create' => 'Create',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'execute' => 'Execute',
        'approve' => 'Approve',
        'configure' => 'Configure',
        'assign' => 'Assign',
        'import' => 'Import',
        'export' => 'Export',
        'publish' => 'Publish',
        'restore' => 'Restore',
        'manage_permissions' => 'Manage permissions',
        'bypass_approval' => 'Bypass approval',
    ],

    // Module rows, in order: key => label. Permissions not placed below fall back to their rbac group.
    'modules' => [
        'dashboard' => 'Dashboard & resources',
        'servers' => 'Servers',
        'containers' => 'Containers',
        'terminal' => 'Web terminal',
        'deployments' => 'Deployments',
        'production' => 'Production safety',
        'networks' => 'Networks & storage',
        'firewall' => 'Firewall',
        'hosting' => 'Hosting & domains',
        'ssh' => 'SSH access',
        'customers' => 'Customers',
        'billing' => 'Billing',
        'customer_panel' => 'Customer panel',
        'enterprise' => 'Enterprise deployments',
        'logs' => 'Logs',
        'audit' => 'Audit log',
        'approvals' => 'Approvals',
        'users' => 'Users & roles',
        'settings' => 'Settings & integrations',
    ],

    // permission => [module, action, short label shown in the cell].
    'placement' => [
        'resources.view' => ['dashboard', 'view', 'View'],
        'servers.view' => ['servers', 'view', 'View'],
        'servers.manage' => ['servers', 'manage', 'Manage'],
        'containers.operate' => ['containers', 'execute', 'Start / stop'],
        'terminal' => ['terminal', 'execute', 'Open'],
        'deploy' => ['deployments', 'execute', 'Deploy'],
        'production.delete' => ['production', 'delete', 'Delete production'],
        'network_storage.manage' => ['networks', 'manage', 'Manage'],
        'firewall.view' => ['firewall', 'view', 'View'],
        'firewall.ips' => ['firewall', 'edit', 'Allow & block lists'],
        'firewall.unblock' => ['firewall', 'unblock', 'Unblock addresses'],
        'firewall.manage' => ['firewall', 'configure', 'Rules & limits'],
        'app.lock' => ['firewall', 'lock', 'Lock apps'],
        'project_domains.manage' => ['hosting', 'manage', 'Manage'],
        'ssh.view' => ['ssh', 'view', 'Own accesses'],
        'ssh.view_all' => ['ssh', 'view_all', 'See everyone’s'],
        'ssh.request' => ['ssh', 'create', 'Request'],
        'ssh.extend' => ['ssh', 'edit', 'Extend'],
        'ssh.revoke' => ['ssh', 'delete', 'Revoke'],
        'ssh.approve' => ['ssh', 'approve', 'Approve'],
        'ssh.assign' => ['ssh', 'assign', 'Assign'],
        'ssh.policies' => ['ssh', 'configure', 'Policies'],
        'ssh.emergency' => ['ssh', 'emergency', 'Emergency revoke'],
        'ssh.connect.web' => ['ssh', 'connect_web', 'Web terminal'],
        'ssh.connect.ssh' => ['ssh', 'connect_ssh', 'External SSH'],
        'ssh.connect.sftp' => ['ssh', 'connect_sftp', 'SFTP'],
        'ssh.super_access' => ['ssh', 'bypass_approval', 'No approval, task or time limit'],
        'customers.manage' => ['customers', 'manage', 'Manage'],
        'billing.manage' => ['billing', 'manage', 'Manage'],
        'app.manage' => ['customer_panel', 'manage', 'Apps & domains'],
        'app.billing' => ['customer_panel', 'billing', 'Billing'],
        'app.team' => ['customer_panel', 'team', 'Team & tokens'],
        'enterprise.deploy' => ['enterprise', 'execute', 'Provision & operate'],
        'logs.view' => ['logs', 'view', 'View'],
        'audit.view' => ['audit', 'view', 'View'],
        'approvals.decide' => ['approvals', 'approve', 'Decide'],
        'users.manage' => ['users', 'manage', 'Manage'],
        'settings.manage' => ['settings', 'manage', 'Manage'],
    ],
];
