<?php

use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\Template;
use Tey\Concierge\Actions\InviteTenant;
use Tey\Concierge\Concierge;
use Tey\Kit\Features\Core\Principal;
use Tey\Kit\Features\Settings\Operations\WorkspaceProfile;
use Tey\Kit\Features\Workspaces\Models\Workspace;
use Tey\Kit\Features\Workspaces\Operations\AcceptWorkspaceInvitation;
use Tey\Kit\Features\Workspaces\TenantBoundary;

require_once __DIR__.'/Concerns/Template.php';

test('clean framework schema and explicit synthetic package onboarding', function () {
    expect([':memory:', 'pgsql'])->toContain(config('database.default') === 'sqlite' ? config('database.connections.sqlite.database') : 'pgsql');
    expect(Schema::hasTable('users'))->toBeFalse();
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
    foreach (['users', 'media', 'workspaces', 'settings', 'mcp_connections', 'workspace_entitlements', 'operators', 'complimentary_grants', 'settings_intents', 'audit_events', 'permissions', 'roles', 'model_has_roles', 'workspace_memberships', 'workspace_ownerships', 'member_invitations', 'user_statuses', 'owner_invitations', 'oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_device_codes'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
        expect(DB::table($table)->count())->toBe(0, 'Migrate must not seed '.$table);
    }
    // Notes is opt-in (kit.features, kit:scaffold notes): a new starter has no kit_notes table.
    expect(Schema::hasTable('kit_notes'))->toBe(notesAdopted());
    $migrations = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
    expect($migrations)->toBe([
        '0001_01_01_000000_create_users_table',
        '0001_01_01_000001_create_media_table',
        '0001_01_01_000002_add_two_factor_columns_to_users_table',
        '0001_01_01_000003_create_password_reset_tokens_table',
        '0001_01_01_000004_create_sessions_table',
        '0001_01_01_000005_create_cache_table',
        '0001_01_01_000006_create_jobs_table',
        '0001_01_02_000100_create_kit_core_tables',
        '0001_01_02_000101_create_kit_meta_table',
        // kit 0.43: kit_meta becomes app_meta, and stored `kit-` morph aliases the plain ones.
        '0001_01_02_000102_unprefix_kit_tables',
        '0001_01_02_000200_create_kit_workspaces_table',
        '0001_01_02_000201_create_permission_tables',
        '0001_01_02_000202_create_kit_operators_table',
        '0001_01_02_000203_add_slug_to_kit_workspaces_table',
        '0001_01_02_000204_constrain_audit_events_workspace_id',
        '0001_01_02_000205_make_audit_events_workspace_id_nullable',
        '0001_01_02_000206_null_orphaned_audit_events_workspace_ids',
        '0001_01_02_000207_audit_events_workspace_id_null_on_delete',
        '0001_01_02_000208_add_workspace_name_to_audit_events',
        '0001_01_02_000209_add_missing_audit_events_workspace_id_index',
        '0001_01_02_000210_add_deleting_at_to_kit_workspaces_table',
        // kit 0.39's flag and tag tables, and 0.43's rename of them to tags, taggables and flag_dismissals.
        '0001_01_02_000211_create_kit_tags_tables',
        '0001_01_02_000212_unprefix_and_protect_tags_tables',
        '0001_01_02_000300_create_kit_access_tables',
        '0001_01_02_000301_create_kit_permission_defaults_table',
        '0001_01_02_000302_create_kit_capability_overrides_table',
        '0001_01_02_000303_create_kit_entitlements_table',
        '0001_01_02_000400_create_settings_table',
        '0001_01_02_000401_create_kit_settings_tables',
        '0001_01_02_000402_adopt_display_name_as_workspace_name',
        '0001_01_02_000403_create_workspace_mail_identities_table',
        '0001_01_02_000404_create_workspace_secrets_table',
        '0001_01_02_000405_add_domain_added_at_to_workspace_mail_identities',
        '0001_01_02_000406_add_shared_local_to_workspace_mail_identities',
        // kit 0.171.2: a kept shared local part is reserved for its workspace.
        '0001_01_02_000407_reserve_shared_mail_locals',
        // kit 0.171.12: a sign-off and mailing address on workspace mail.
        '0001_01_02_000408_add_sign_off_to_workspace_mail_identities',
        '0001_01_02_000500_create_kit_security_events_table',
        '0001_01_02_000501_add_user_foreign_key_to_kit_security_events_table',
        '0001_01_02_000502_create_kit_user_state_table',
        '0001_01_02_000503_add_user_foreign_key_to_kit_user_state_table',
        '0001_01_02_000504_create_kit_account_deletions_table',
        '0001_01_02_000505_add_finished_at_to_kit_account_deletions_table',
        '0001_01_02_000600_create_kit_mcp_tables',
        '0001_01_02_000601_create_kit_mcp_intents_table',
        '0001_01_02_000602_add_oauth_client_to_kit_mcp_connections',
        '0001_01_02_000603_create_kit_mcp_registrations_table',
        '0001_01_02_000604_create_kit_mcp_runs_table',
        ...(notesAdopted() ? ['0001_01_02_000701_create_kit_notes_table'] : []),
        '2016_06_01_000001_create_oauth_auth_codes_table',
        '2016_06_01_000002_create_oauth_access_tokens_table',
        '2016_06_01_000003_create_oauth_refresh_tokens_table',
        '2016_06_01_000004_create_oauth_clients_table',
        '2024_06_01_000001_create_oauth_device_codes_table',
        // kit 0.18's renames of the infrastructure tables, and 0.24's signed-in devices.
        '2026_11_14_000304_rename_access_tables',
        '2026_11_14_000506_rename_session_ui_tables',
        '2026_11_14_000507_create_signed_in_devices_table',
        '2026_11_14_000508_add_user_foreign_key_to_signed_in_devices_table',
        '2026_11_14_000605_rename_mcp_tables',
        '2026_11_27_000001_protect_workspace_tables',
        '2026_11_27_000305_rename_entitlements_table',
        '2026_11_27_000606_rename_connections_table',
        '2026_11_27_023626_create_telescope_entries_table',
        // kit 0.76: one MCP connection across several workspaces.
        '2026_12_03_000607_create_mcp_connection_workspaces_table',
        '2026_12_03_000608_add_all_workspaces_to_mcp_connections',
        '2026_12_03_000609_add_timestamps_to_mcp_connections',
        '2026_12_25_000103_create_mail_suppressions_table',
        '2026_12_26_000104_index_mail_suppressions_by_workspace',
        '2026_12_26_000213_add_missing_foreign_key_indexes',
        '2026_12_26_000306_add_missing_foreign_key_indexes',
        '2026_12_26_000610_add_missing_foreign_key_indexes',
        'create_concierge_tables',
        'create_concierge_tenant_invitations_table',
        'create_concierge_user_accounts_table',
        // Concierge 0.16 keeps the kit's signed_in_devices, 0.18's stamp has no tenant tables from the kit, and 0.20 takes descriptive table names.
        'create_signed_in_devices_table',
        'stamp_tenant_tables',
        'update_concierge_invitations_with_acceptor',
        'update_concierge_invitations_with_message',
        'update_concierge_invitations_with_scope',
        'update_concierge_tables_to_plain_names',
        'update_concierge_tenant_invitations_to_owner_invitations',
        'update_invitations_with_send_failed_at',
        'update_tables_to_descriptive_names',
    ]);

    // A fresh install keeps sessions in the database, with the table in place: the security page lists devices out of the box.
    if (Template::isTemplate()) {
        expect(Dotenv::parse((string) file_get_contents(base_path('.env.example')))['SESSION_DRIVER'] ?? null)->toBe('database');
    }
    expect(Schema::hasTable('sessions'))->toBeTrue();
    $this->assertStringContainsString('artisan migrate', (string) file_get_contents(base_path('bin/setup.php')));
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
    expect(DB::table('migrations')->orderBy('id')->pluck('migration')->all())->toBe($migrations);
    expect(User::count())->toBe(0);
    $this->get('/register')->assertNotFound();
    $this->postJson('/local-login')->assertNotFound();

    // Explicit synthetic test data only; migrations/public bootstrap never run this.
    expect(app(Kernel::class)->call('concierge:sync-roles', ['--no-interaction' => true]))->toBe(0);
    expect(app(Kernel::class)->call('kit:permissions:sync', ['--no-interaction' => true]))->toBe(0);

    // A fresh install configures every default role, so the sync grants each one its defaults and skips none.
    $this->assertStringNotContainsString('skipped', app(Kernel::class)->output());
    expect(DB::table('roles')->orderBy('name')->pluck('name')->unique()->values()->all())->toBe(['admin', 'owner', 'viewer']);
    expect(DB::table('role_has_permissions')->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')->where('roles.name', 'admin')->where('permissions.name', 'workspace.settings.update')->exists())->toBeTrue();
    foreach ([1 => 'Schema Alpha', 2 => 'Schema Beta', 99 => 'Synthetic operator'] as $id => $name) {
        User::create(['id' => $id, 'name' => $name, 'email' => 'schema-'.$id.'@example.test', 'email_verified_at' => now()]);
    }
    DB::table('operators')->insert(['actor_id' => 99]);
    $platform = User::findOrFail(99);
    $workspaces = [];
    foreach ([1, 2] as $id) {
        $owner = User::findOrFail($id);
        $invitation = InviteTenant::run($platform, $owner->email);
        $accepted = app(AcceptWorkspaceInvitation::class)->handle(new Principal($id), $invitation->token);
        $workspaces[$id] = $accepted['workspace_id'];
    }
    $this->assertNotSame($workspaces[1], $workspaces[2]);
    expect(DB::table('workspace_memberships')->count())->toBe(2);
    expect(DB::table('workspace_ownerships')->count())->toBe(2);
    expect(DB::table('owner_invitations')->where('status', 'accepted')->count())->toBe(2);
    $boundary = app(TenantBoundary::class);
    foreach ([1, 2] as $id) {
        $boundary->run($workspaces[$id], function () use ($id): void {
            $principal = new Principal($id);
            $profile = app(WorkspaceProfile::class);
            $original = $profile->read($principal);
            $updated = $profile->update($principal, ['display_name' => 'Migrated '.$id, 'timezone' => 'America/Toronto', 'expected_version' => $original->version, 'intent_key' => 'schema-profile-'.$id]);
            expect($updated->display_name)->toBe('Migrated '.$id);
            expect($updated->version)->toBe(2);
            try {
                $profile->read(new Principal($id === 1 ? 2 : 1));
                $this->fail('Foreign owner was accepted');
            } catch (RuntimeException $exception) {
                expect($exception->getMessage())->toBe('workspace_not_found');
            }
        });
        expect(Workspace::current())->toBeNull();
        expect(app(Concierge::class)->context()->current())->toBeNull();
        expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull();
    }
    $before = [];
    foreach (['users', 'workspaces', 'settings', 'audit_events', 'workspace_memberships', 'workspace_ownerships'] as $table) {
        $before[$table] = DB::table($table)->get()->toJson();
    }
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
    foreach ($before as $table => $bytes) {
        expect(DB::table($table)->get()->toJson())->toBe($bytes, 'Repeat migrate preserves '.$table);
    }
});
