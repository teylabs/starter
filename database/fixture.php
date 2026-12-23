<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tey\Concierge\Actions\AcceptInvitation;
use Tey\Concierge\Actions\InviteMember;
use Tey\Concierge\Actions\InviteTenant;
use Tey\Concierge\Support\GrantSet;
use Tey\Kit\Features\Core\Principal;
use Tey\Kit\Features\Workspaces\Models\Workspace;
use Tey\Kit\Features\Workspaces\Operations\AcceptWorkspaceInvitation;

// The schema is the migrator's (pgsql_admin), as `migrate` builds it, and the rows below are written as the app's runtime role. With one login
// (local default) the switch changes nothing; with a separate runtime role (CI) that role may not create or alter tables.
$serving = DB::getDefaultConnection();
if ($serving === 'pgsql' && config('database.connections.pgsql_admin') !== null) {
    DB::setDefaultConnection('pgsql_admin');
}
// Restored in finally: a failed setup call must not leave later tests on the owner, which bypasses RLS.
try {
    Schema::create('workspaces', function (Blueprint $t): void {
        $t->id();
        $t->string('name');
        $t->string('slug', 63)->nullable()->unique();
        $t->unsignedBigInteger('provisioning_invitation_id')->nullable()->unique();
        $t->unsignedInteger('settings_version')->default(1);
        $t->boolean('admitted')->default(true);
        $t->timestamp('deleting_at')->nullable();
        $t->unsignedBigInteger('deleting_by')->nullable();
    });
    Schema::create('users', function (Blueprint $t): void {
        $t->id();
        $t->string('name');
        $t->string('email')->unique();
        $t->timestamp('email_verified_at')->nullable();
        $t->string('password')->nullable();
        $t->text('two_factor_secret')->nullable();
        $t->text('two_factor_recovery_codes')->nullable();
        $t->timestamp('two_factor_confirmed_at')->nullable();
        $t->rememberToken();
        $t->timestamps();
    });
    Schema::create('settings', function (Blueprint $t): void {
        $t->id();
        $t->string('group');
        $t->string('name');
        $t->boolean('locked')->default(false);
        $t->json('payload');
        $t->timestamps();
        $t->unique(['group', 'name']);
    });
    Schema::create('mcp_connections', function (Blueprint $t): void {
        $t->id();
        $t->foreignId('workspace_id')->constrained();
        $t->unsignedBigInteger('actor_id');
        $t->json('scopes');
        $t->string('oauth_token_id', 100)->nullable();
        $t->string('intent_key')->nullable();
        $t->string('fingerprint')->nullable();
        $t->unique(['actor_id', 'intent_key']);
        $t->timestamp('expires_at')->nullable();
        $t->timestamp('revoked_at')->nullable();
        $t->string('oauth_client_id')->nullable();
        // kit 0.77: a connection may cover every workspace (all_workspaces), and records when it was made.
        $t->json('all_workspaces')->nullable();
        $t->timestamps();
    });
    // kit 0.77: the workspaces a connection covers besides its default one, each with its own consented scopes.
    Schema::create('mcp_connection_workspaces', function (Blueprint $t): void {
        $t->id();
        $t->foreignId('connection_id')->constrained('mcp_connections')->cascadeOnDelete();
        $t->foreignId('workspace_id')->constrained()->cascadeOnDelete();
        $t->json('scopes');
        $t->string('added_via', 20);
        $t->timestamp('created_at')->nullable();
        $t->timestamp('revoked_at')->nullable();
        $t->unsignedBigInteger('revoked_by')->nullable();
        $t->unique(['connection_id', 'workspace_id']);
        $t->index('workspace_id');
    });
    Schema::create('workspace_entitlements', function (Blueprint $t): void {
        $t->id();
        $t->foreignId('workspace_id')->constrained();
        $t->string('kind');
        $t->timestamp('revoked_at')->nullable();
    });
    Schema::create('operators', function (Blueprint $t): void {
        $t->unsignedBigInteger('actor_id')->primary();
    });
    Schema::create('complimentary_grants', function (Blueprint $t): void {
        $t->id();
        $t->foreignId('workspace_id')->constrained();
        $t->unsignedBigInteger('granted_by');
        $t->string('intent_key');
        $t->string('fingerprint');
        $t->unsignedBigInteger('revoked_by')->nullable();
        $t->string('revocation_reason')->nullable();
        $t->unique(['granted_by', 'intent_key']);
        $t->string('reason');
        $t->timestamp('expires_at');
        $t->timestamp('revoked_at')->nullable();
    });
    Schema::create('settings_intents', function (Blueprint $t): void {
        $t->id();
        $t->foreignId('workspace_id')->constrained();
        $t->unsignedBigInteger('actor_id');
        $t->string('intent_key');
        $t->string('fingerprint');
        $t->json('result');
        $t->unique(['workspace_id', 'actor_id', 'intent_key']);
    });
    Schema::create('audit_events', function (Blueprint $t): void {
        $t->id();
        $t->unsignedBigInteger('actor_id');
        $t->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
        $t->string('event');
        $t->json('details');
        $t->timestamp('created_at');
        $t->string('workspace_name')->nullable();
        $t->index('workspace_id');
    });

    Schema::create('password_reset_tokens', function (Blueprint $t): void {
        $t->string('email')->primary();
        $t->string('token');
        $t->timestamp('created_at')->nullable();
    });
    // Avatars are media on the user row.
    (require base_path('database/migrations/0001_01_01_000001_create_media_table.php'))->up();
    // The database cache store's tables and the database queue's.
    (require base_path('database/migrations/0001_01_01_000005_create_cache_table.php'))->up();
    (require base_path('database/migrations/0001_01_01_000006_create_jobs_table.php'))->up();
    // The kit's migrations load from the package (0.18), with its 0.18 renames of the infrastructure tables, its 0.24 signed-in devices table, its 0.39 flag and
    // tag tables and its 0.43 renames (kit_meta to app_meta; tags, taggables and flag_dismissals).
    foreach ([
        'session-ui/0001_01_02_000500_create_kit_security_events_table.php',
        'session-ui/0001_01_02_000501_add_user_foreign_key_to_kit_security_events_table.php',
        'access/0001_01_02_000301_create_kit_permission_defaults_table.php',
        'access/0001_01_02_000302_create_kit_capability_overrides_table.php',
        'access/2026_11_14_000304_rename_access_tables.php',
        'core/0001_01_02_000101_create_kit_meta_table.php',
        'core/0001_01_02_000102_unprefix_kit_tables.php',
        'session-ui/0001_01_02_000502_create_kit_user_state_table.php',
        'session-ui/0001_01_02_000503_add_user_foreign_key_to_kit_user_state_table.php',
        'settings/0001_01_02_000403_create_workspace_mail_identities_table.php',
        'settings/0001_01_02_000405_add_domain_added_at_to_workspace_mail_identities.php',
        // kit 0.167's kept shared local part, and 0.171.2's reservation of it (shared_mail_locals, a unique shared_local).
        'settings/0001_01_02_000406_add_shared_local_to_workspace_mail_identities.php',
        'settings/0001_01_02_000407_reserve_shared_mail_locals.php',
        // kit 0.171.12's sign-off and mailing address on workspace mail.
        'settings/0001_01_02_000408_add_sign_off_to_workspace_mail_identities.php',
        'session-ui/0001_01_02_000504_create_kit_account_deletions_table.php',
        'session-ui/0001_01_02_000505_add_finished_at_to_kit_account_deletions_table.php',
        'session-ui/2026_11_14_000506_rename_session_ui_tables.php',
        'session-ui/2026_11_14_000507_create_signed_in_devices_table.php',
        'session-ui/2026_11_14_000508_add_user_foreign_key_to_signed_in_devices_table.php',
        'workspaces/0001_01_02_000211_create_kit_tags_tables.php',
        'workspaces/0001_01_02_000212_unprefix_and_protect_tags_tables.php',
        'settings/0001_01_02_000404_create_workspace_secrets_table.php',
    ] as $migration) {
        (require base_path('vendor/tey/kit/database/migrations/'.$migration))->up();
    }
    // Execute pinned package migrations rather than copying membership/role internals.
    (require base_path('vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub'))->up();
    // In migrate's order. Concierge 0.16's signed_in_devices keeps the kit's table, 0.18's stamp does nothing (the kit hands it no tenant tables), and
    // 0.20 renames memberships, ownerships, invitations and account_statuses to workspace_memberships, workspace_ownerships, member_invitations and user_statuses.
    foreach (['create_concierge_tables.php', 'create_concierge_user_accounts_table.php', 'create_concierge_tenant_invitations_table.php', 'create_signed_in_devices_table.php', 'stamp_tenant_tables.php', 'update_concierge_invitations_with_acceptor.php', 'update_concierge_invitations_with_message.php', 'update_concierge_invitations_with_scope.php', 'update_concierge_tables_to_plain_names.php', 'update_concierge_tenant_invitations_to_owner_invitations.php', 'update_invitations_with_send_failed_at.php', 'update_tables_to_descriptive_names.php'] as $migration) {
        (require base_path('vendor/tey/concierge/database/migrations/'.$migration))->up();
    }
} finally {
    DB::setDefaultConnection($serving);
}
app(Kernel::class)->call('concierge:sync-roles', ['--no-interaction' => true]);
app(Kernel::class)->call('kit:permissions:sync', ['--no-interaction' => true]);
foreach ([1 => 'Alpha', 2 => 'Beta', 3 => 'Viewer', 99 => 'Platform operator'] as $id => $name) {
    User::create(['id' => $id, 'name' => $name, 'email' => 'actor'.$id.'@example.test', 'email_verified_at' => now()]);
}
DB::table('operators')->insert(['actor_id' => 99]);
$platform = User::findOrFail(99);
foreach ([1, 2] as $id) {
    $owner = User::findOrFail($id);
    $issued = InviteTenant::run($platform, $owner->email);
    $accepted = app(AcceptWorkspaceInvitation::class)->handle(new Principal($id), $issued->token);
}
$viewer = InviteMember::run(User::findOrFail(1), Workspace::findOrFail(1), 'actor3@example.test', new GrantSet(['viewer']));
AcceptInvitation::run(User::findOrFail(3), $viewer->token);
DB::table('mcp_connections')->insert(['id' => 1, 'workspace_id' => 1, 'actor_id' => 1, 'scopes' => json_encode(['settings.read', 'settings.write'])]);
DB::table('mcp_connections')->insert(['id' => 2, 'workspace_id' => 1, 'actor_id' => 1, 'scopes' => json_encode(['settings.read'])]);
// Each connection covers its default workspace through a row, as kit's 0.77 migration backfills it.
foreach ([1 => ['settings.read', 'settings.write'], 2 => ['settings.read']] as $connection => $scopes) {
    DB::table('mcp_connection_workspaces')->insert(['connection_id' => $connection, 'workspace_id' => 1, 'scopes' => json_encode($scopes), 'added_via' => 'backfill', 'created_at' => now()]);
}
// PostgreSQL sequences do not follow explicit ids; move them past the synthetic rows.
if (DB::getDriverName() === 'pgsql') {
    foreach (['users', 'mcp_connections'] as $table) {
        DB::statement("select setval(pg_get_serial_sequence('{$table}', 'id'), (select max(id) from {$table}))");
    }
}
