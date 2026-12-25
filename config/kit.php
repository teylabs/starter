<?php

// tey/kit's defaults. Publish them with `php artisan vendor:publish --tag=kit-config`;
// the published config/kit.php is the app's own file, and kit updates never touch it.
return [
    // The adopted features: the kit registers exactly these (since 0.18; unset or empty registers none). Each one's pages are
    // the app's own, written once by `kit:scaffold <feature>` (docs/lifecycle.md).
    'features' => ['core', 'workspaces', 'access', 'settings', 'shell', 'session-ui', 'workspace-ui', 'mcp'],

    // The host's user model. Null uses the `users` auth provider's model.
    'models' => ['user' => null],

    // Workspace capabilities that are switched on.
    'capabilities' => ['workspace.dashboard' => true, 'workspace.settings' => true, 'workspace.search' => true],

    // Per-feature route options: enabled, prefix, middleware, name (a route-name prefix).
    'routes' => [],

    // A route name taking `workspace`, where an accepted invitation lands. Null uses the first navigation link.
    'invitation_redirect' => null,

    // Agent Integration is on (KIT_MCP_UI=false turns it off). mergeConfigFrom is one level deep, so this block starts from the kit's whole `mcp` block,
    // keeping its /mcp limits, consent mode and KIT_MCP_* variables instead of dropping them. bin/kit-parity.sh reads this file with plain PHP.
    'mcp' => [
        ...(function_exists('env') ? (require dirname(__DIR__).'/vendor/tey/kit/config/kit.php')['mcp'] : []),
        'connection_ability' => 'settings.read',
        'ui' => function_exists('env') && filter_var(env('KIT_MCP_UI', true), FILTER_VALIDATE_BOOL),
    ],

    // Workspaces add their own sending domains on Email sending, so the kit re-checks them daily (KIT_MAIL_RECHECK: hourly, daily, or empty for off), at
    // midnight with the daily prunes in routes/console.php, so the app still sleeps. Saving a domain and Check now still check at once. This block starts
    // from the kit's whole `mail_identity` block (mergeConfigFrom is one level deep), keeping its shared-domain keys.
    'mail_identity' => [
        ...(function_exists('env') ? (require dirname(__DIR__).'/vendor/tey/kit/config/kit.php')['mail_identity'] : []),
        'recheck' => function_exists('env') ? (env('KIT_MAIL_RECHECK', 'daily') ?: null) : 'daily',
    ],

    // An account deletion is refused while the person is a workspace's only member: they make someone else its owner in People, or delete the workspace
    // first, or ask support to close it while workspace deletion is off (KIT_SOLE_OWNER, the kit's default since 0.189; `delete` would delete the workspace
    // with the account). This block starts from the kit's whole `lifecycle` block (mergeConfigFrom is one level deep), keeping its deletion switches,
    // password confirmation and the rest.
    'lifecycle' => [
        ...(function_exists('env') ? (require dirname(__DIR__).'/vendor/tey/kit/config/kit.php')['lifecycle'] : []),
        'sole_owner' => function_exists('env') ? env('KIT_SOLE_OWNER', 'refuse') : 'refuse',
    ],

    // Row-level security is on by default on PostgreSQL (tey/kit docs/rls.md): every table with a workspace_id is protected unless listed here with its
    // reason. The kit's own list first (Concierge's membership tables and the permission tables), then: audit_events keeps rows with no workspace, user_state
    // uses workspace 0, workspace_mail_identities is read by invitation mail before a workspace is entered, connections is read at OAuth consent, and
    // mcp_runs is read before a workspace is entered, mcp_intents (keyed by connection, with its workspace since kit 0.76) is pruned outside any workspace, and
    // Telescope's tables are written by its recorder whatever workspace a request is in. Set KIT_RLS=false only for a database that can't run it.
    'tenancy' => [
        'rls' => [
            // bin/kit-parity.sh reads this file with plain PHP, where env() doesn't exist.
            'enabled' => function_exists('env') && filter_var(env('KIT_RLS', env('DB_CONNECTION') === 'pgsql'), FILTER_VALIDATE_BOOL),
            'connection' => function_exists('env') ? env('KIT_RLS_CONNECTION') : null,
            'admin_connection' => function_exists('env') ? env('KIT_RLS_ADMIN_CONNECTION', 'pgsql_admin') : 'pgsql_admin',
            'except' => [
                'workspace_memberships', 'membership_scopes', 'workspace_ownerships', 'member_invitations', 'owner_invitations',
                'roles', 'model_has_roles', 'model_has_permissions',
                'audit_events', 'user_state', 'workspace_mail_identities', 'mcp_connections', 'mcp_connection_workspaces', 'mcp_runs', 'mcp_intents',
                'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
            ],
        ],
    ],
];
