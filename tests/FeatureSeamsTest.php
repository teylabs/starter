<?php

use App\Support\KitMigrationRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Laravel\Pennant\Feature;
use Tey\Kit\Dashboard\ReadDashboard;
use Tey\Kit\Features\Core\Registry;
use Tey\Kit\Features\Mcp\Tools\ListWorkspaces;
use Tey\Kit\Features\Notes\Integrations\Mcp\DeleteNote;
use Tey\Kit\Features\Notes\Integrations\Mcp\ListNotes;
use Tey\Kit\Features\Notes\Integrations\Mcp\ReadNote;
use Tey\Kit\Features\Notes\Integrations\Mcp\WriteNote;
use Tey\Kit\Features\Settings\Integrations\Mcp\ReadMailIdentity;
use Tey\Kit\Features\Settings\Integrations\Mcp\ReadSettings;
use Tey\Kit\Features\Settings\Integrations\Mcp\ReadSetup;
use Tey\Kit\Features\Settings\Integrations\Mcp\UpdateSettings;
use Tey\Kit\Features\Workspaces\Http\Middleware\ResolveWorkspace;
use Tey\Kit\Search\SearchWorkspace;

test('fresh schema equals the released schema', function () {
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The released schema fixture is a SQLite dump; on PostgreSQL only the migrations are checked.');
    }

    // A fresh starter has none of the legacy notes tables an earlier kit release made, and no kit_notes either: notes is opt-in (kit.features, kit:scaffold notes).
    expect(DB::getSchemaBuilder()->hasTable('kit_notes'))->toBe(notesAdopted());
    // A fresh install has core's index on audit_events.workspace_id under the workspaces foreign key; the 0.2.1 dump had the key alone.
    $released = featureSeamsReleased(withNotes: false);
    $released['audit_events']['indexes'] = [[0, 'c', ['workspace_id']]];
    expect(featureSeamsSchema())->toBe($released);
});
test('databases migrated by 0 2 move onto the kit migrations with their schema and data', function () {
    expect(app(Kernel::class)->call('migrate', ['--force' => true, '--path' => 'tests/Fixtures/v0.2.1-migrations']))->toBe(0);
    featureSeamsAssertKeptOnUpgrade(array_keys(array_diff_key(KitMigrationRepository::MAP, ['create_starter_domain_tables' => true])));
});
test('databases migrated before the split keep their schema and data', function () {
    $paths = ['0001_01_01_000000_create_starter_identity_tables', '0001_01_01_000001_create_permission_tables', '0001_01_01_000002_create_settings_table'];
    expect(app(Kernel::class)->call('migrate', ['--force' => true, '--path' => [...array_map(fn (string $id): string => 'tests/Fixtures/v0.2.1-migrations/'.$id.'.php', $paths), 'tests/Fixtures/legacy-migrations/create_starter_domain_tables.php']]))->toBe(0);
    featureSeamsAssertKeptOnUpgrade([...$paths, 'create_starter_domain_tables']);
});
test('a new starter does not adopt notes', function () {
    // Notes is opt-in: apps add it with `php artisan kit:scaffold notes`, listed in kit.features (README). The template ships no notes files or installed record.
    expect(config('kit.features'))->not->toContain('notes');
    expect(config('kit.capabilities'))->not->toHaveKey('workspace.notes');
    expect(glob(base_path('database/migrations/kit/notes/*')))->toBe([]);
    expect(file_exists(base_path('resources/js/widgets/Notes.vue')))->toBeFalse();
    expect(is_dir(base_path('resources/js/pages/Workspace/Notes')))->toBeFalse();
    expect(Route::has('kit.notes.index') || collect(Route::getRoutes())->contains(fn ($route) => str_contains($route->uri(), 'notes')))->toBeFalse();
})->skip(fn () => notesAdopted(), 'This app adopted notes.');
test('registry contributions match the released wiring', function () {
    $registry = app(Registry::class);
    // Notes contributes only once adopted (kit.features, kit:scaffold notes); these pins hold for both.
    $notes = notesAdopted();
    expect($registry->mcpTools())->toBe([ListWorkspaces::class, ReadSettings::class, UpdateSettings::class, ReadMailIdentity::class, ReadSetup::class, ...($notes ? [ListNotes::class, ReadNote::class, WriteNote::class, DeleteNote::class] : []), ReadDashboard::class, SearchWorkspace::class]);
    expect($registry->navigationLinks())->toBe([['ability' => 'dashboard.read', 'label' => 'Dashboard', 'suffix' => '', 'group' => 'workspace', 'order' => -10, 'active' => '', 'slot' => 'primary'], ...($notes ? [['ability' => 'notes.read', 'label' => 'Notes', 'suffix' => 'notes', 'group' => 'workspace', 'order' => 10, 'active' => null, 'slot' => 'primary']] : [])]);
    $scopes = ['mcp:use' => 'Act as you in the workspaces you approve, with what your role there allows', 'mcp:act' => 'Act as you in the workspaces you approve', 'settings.read' => 'Read workspace settings', 'settings.write' => 'Update workspace settings', 'dashboard.read' => 'Read the workspace dashboard', 'search.read' => 'Search the workspace', ...($notes ? ['notes.read' => 'Read workspace notes', 'notes.write' => 'Create, change and delete your workspace notes'] : [])];
    expect($registry->tokenScopes())->toBe($scopes);
    expect(Passport::scopeIds())->toBe(array_keys($scopes));
    $capabilities = ['workspace.settings', 'workspace.dashboard', 'workspace.search', ...($notes ? ['workspace.notes'] : [])];
    expect($registry->workspaceCapabilities())->toBe($capabilities);
    expect(Feature::defined())->toEqualCanonicalizing($capabilities);
    $statuses = [
        // A capability that is off is absent, not forbidden: a 404 like a page that is not there.
        404 => ['workspace_not_found', 'workspace_mismatch', 'capability_unavailable'],
        403 => ['account_inactive', 'verification_required', 'admission_required', 'permission_denied', 'connection_denied', 'entitlement_required'],
        409 => ['stale_settings', 'intent_conflict', 'connection_intent_conflict', 'connection_revoked', 'connection_active'],
        422 => ['unknown_arguments'],
        429 => ['rate_limited'],
    ];
    foreach ($statuses as $status => $codes) {
        foreach ($codes as $code) {
            expect($registry->status($code))->toBe($status, $code);
        }
    }
    expect($registry->status('something_else'))->toBeNull();

    // The route seams, read from each route's own declaration rather than a stored table: every workspace page under `/@{workspace}` is signed in,
    // active and resolves its workspace (a bare `/@{workspace}/dashboard` is the short redirect to it, open to any method); the chooser is at
    // /me/workspaces, signed in; the old /workspaces URLs are not registered (kit.legacy_redirects is off).
    $workspacePages = 0;
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), '@{workspace}') || $route->uri() === '@{workspace}/dashboard') {
            continue;
        }
        $workspacePages++;
        expect($route->gatherMiddleware())->toContain('auth:web', 'concierge.active', ResolveWorkspace::class);
    }
    expect($workspacePages)->toBeGreaterThan(0);
    $route = Route::getRoutes()->match(Request::create('/me/workspaces'));
    expect($route->uri())->toBe('me/workspaces');
    expect($route->gatherMiddleware())->toContain('auth:web', 'concierge.active');
    expect(Route::has('workspaces'))->toBeFalse();
});
/** @param list<string> $legacy the template ids the database recorded */
function featureSeamsAssertKeptOnUpgrade(array $legacy): void
{
    DB::table('workspaces')->insert(['id' => 1, 'name' => 'Legacy']);
    DB::table('notes')->insert(['workspace_id' => 1, 'body' => 'Kept']);
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);

    // The released schema fixture is a SQLite dump; on PostgreSQL the migrations and data are checked.
    if (DB::getDriverName() === 'sqlite') {
        // An upgraded database keeps the notes tables it had, unused.
        expect(featureSeamsSchema())->toBe(featureSeamsReleased(withNotes: true));
    }
    expect(DB::table('notes')->pluck('body')->all())->toBe(['Kept']);
    $ran = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
    foreach ($legacy as $id) {
        expect($ran)->toContain($id);
        foreach (KitMigrationRepository::MAP[$id] as $kit) {
            expect($ran)->toContain($kit);
        }
    }
    // Since kit 0.18 each adopted feature's migrations load from the package: the 32 baselines, the three 0.18 renames, 0.24's two signed-in device migrations,
    // 0.39's flag and tag tables, 0.43's two renames (kit_meta to app_meta, and the tag tables), and 0.51's two renames (mcp_connections, workspace_entitlements) and workspace_secrets, and by 0.105 four more (the MCP connection workspaces table, all_workspaces and timestamps on mcp_connections, and domain_added_at), 0.167's shared_local on workspace_mail_identities and 0.171.2's reservation of it (shared_mail_locals), 0.171.12's sign-off on workspace_mail_identities, 0.190's mail_suppressions, and 0.191's mail_suppressions workspace index and three foreign-key index migrations.
    $kit = array_map(fn (string $path): string => basename($path, '.php'), array_merge(...array_map(fn (string $feature): array => glob(base_path('vendor/tey/kit/database/migrations/'.$feature.'/*.php')), config('kit.features'))));
    expect($kit)->toHaveCount(notesAdopted() ? 56 : 55);
    expect(array_diff($kit, $ran))->toBe([]);
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
    expect(DB::table('migrations')->orderBy('id')->pluck('migration')->all())->toBe($ran);
}
function featureSeamsSchema(): array
{
    // Telescope's tables are diagnostics, not the app's released schema.
    return array_filter(json_decode(json_encode((require __DIR__.'/schema.php')()), true), fn (string $table): bool => ! str_starts_with($table, 'telescope_'), ARRAY_FILTER_USE_KEY);
}
/** The 0.2.1 schema plus the media table 0.3 adds for spatie/laravel-medialibrary, and the slug the kit adds to workspaces. */
function featureSeamsReleased(bool $withNotes): array
{
    $schema = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-v0.2.1.json'), true);
    test()->assertArrayNotHasKey('media', $schema);
    $schema['media'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-media.json'), true);
    if (! $withNotes) {
        unset($schema['notes'], $schema['note_intents']);
    }

    // The kit's permission-defaults table, which the sync records its applied grants in.
    // Concierge 0.8: an optional note from the inviter on an invitation.
    // Concierge 0.8.1: whether the accepting account's email differed from the invited one.
    $schema['concierge_invitations']['columns'][] = ['accepted_with_other_email', 'tinyint(1)', 1, "'0'", 0];
    $schema['concierge_invitations']['columns'][] = ['message', 'varchar', 0, null, 0];

    // Laravel's own cache and queue tables (the database cache store and the database queue).
    $schema = [...$schema, ...json_decode(file_get_contents(__DIR__.'/Fixtures/schema-cache.json'), true), ...json_decode(file_get_contents(__DIR__.'/Fixtures/schema-queue.json'), true)];

    // The kit's own bookkeeping table: the fingerprint the deploy's role and permission syncs are gated by.
    $schema['kit_meta'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-meta.json'), true);

    // The kit's MCP intent ledger (0.4): one remembered result per actor, connection and intent key.
    $schema['kit_mcp_intents'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-mcp-intents.json'), true);

    // A capability switched for one person in one workspace.
    $schema['kit_capability_overrides'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-capability-overrides.json'), true);
    $schema['kit_permission_defaults'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-permission-defaults.json'), true);
    // Entitlements per feature: what a workspace's plan includes, and its limits.
    $schema['kit_entitlements'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-entitlements.json'), true);

    // The account pages: Fortify's two-factor columns on users (the starter's own migration) and the kit's per-user security log.
    $schema['users']['columns'] = [...$schema['users']['columns'], ['two_factor_secret', 'text', 0, null, 0], ['two_factor_recovery_codes', 'text', 0, null, 0], ['two_factor_confirmed_at', 'datetime', 0, null, 0]];
    $schema['sessions'] = ['columns' => [['id', 'varchar', 1, null, 1], ['user_id', 'integer', 0, null, 0], ['ip_address', 'varchar', 0, null, 0], ['user_agent', 'text', 0, null, 0], ['payload', 'text', 1, null, 0], ['last_activity', 'integer', 1, null, 0]], 'indexes' => [[0, 'c', ['last_activity']], [0, 'c', ['user_id']], [1, 'pk', ['id']]], 'foreign_keys' => []];
    $schema['password_reset_tokens'] = ['columns' => [['email', 'varchar', 1, null, 1], ['token', 'varchar', 1, null, 0], ['created_at', 'datetime', 0, null, 0]], 'indexes' => [[1, 'pk', ['email']]], 'foreign_keys' => []];
    $schema['kit_security_events'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-security-events.json'), true);

    // What the kit remembers about a person: timezone, onboarding steps and dismissed welcome cards.
    $schema['kit_user_state'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-user-state.json'), true);

    // The kit's notes feature (0.4.9), once an app adopts it (kit.features, kit:scaffold notes): its own kit_notes and kit_note_intents, beside any legacy notes tables, which it never touches.
    if (notesAdopted()) {
        $schema = [...$schema, ...json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-notes.json'), true)];
    }

    // kit 0.14 with Concierge 0.9. Concierge: an invitation and a membership scoped below the workspace, and guest members. The kit: an audit
    // event outlives its workspace (nullable, null on delete, with the workspace's name kept), an MCP connection names its OAuth client, a
    // workspace or account deletion runs in the background, MCP clients register and run tools as tracked runs, and a workspace has its own mail identity.
    $schema = [...$schema, ...json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-0.14.json'), true)];
    $schema['concierge_invitations']['columns'][] = ['scope_type', 'varchar', 0, null, 0];
    $schema['concierge_invitations']['columns'][] = ['scope_id', 'varchar', 0, null, 0];
    $schema['concierge_invitations']['indexes'][] = [0, 'c', ['workspace_id', 'scope_type', 'scope_id']];
    sort($schema['concierge_invitations']['indexes']);
    $schema['concierge_memberships']['columns'][] = ['guest', 'tinyint(1)', 1, "'0'", 0];
    $schema['audit_events']['columns'] = array_map(fn (array $column): array => $column[0] === 'workspace_id' ? ['workspace_id', 'integer', 0, null, 0] : $column, $schema['audit_events']['columns']);
    $schema['audit_events']['columns'][] = ['workspace_name', 'varchar', 0, null, 0];
    $schema['audit_events']['foreign_keys'] = [['workspace_id', 'workspaces', 'id', 'NO ACTION', 'SET NULL']];
    // An upgraded database gets the index on audit_events.workspace_id a fresh one has (the workspaces migration's missing-index step).
    $schema['audit_events']['indexes'] = [[0, 'c', ['workspace_id']]];
    $schema['connections']['columns'][] = ['oauth_client_id', 'varchar', 0, null, 0];

    // The kit's slug migration: a workspace's slug is the segment after the `@` in its pages' URLs.
    $schema['workspaces']['columns'][] = ['slug', 'varchar', 0, null, 0];
    $schema['workspaces']['indexes'][] = [1, 'c', ['slug']];
    // kit 0.14: a workspace being deleted in the background, and who asked.
    $schema['workspaces']['columns'][] = ['deleting_at', 'datetime', 0, null, 0];
    $schema['workspaces']['columns'][] = ['deleting_by', 'integer', 0, null, 0];
    sort($schema['workspaces']['indexes']);

    // kit 0.18: the infrastructure tables lose the kit_ prefix (the package's rename migrations), and the foreign keys that name them follow.
    $renamed = ['kit_user_state' => 'user_state', 'kit_account_deletions' => 'account_deletions', 'kit_entitlements' => 'plan_entitlements', 'kit_permission_defaults' => 'permission_defaults', 'kit_capability_overrides' => 'capability_overrides', 'kit_mcp_intents' => 'mcp_intents', 'kit_mcp_registrations' => 'mcp_registrations', 'kit_mcp_runs' => 'mcp_runs'];
    foreach ($renamed as $from => $to) {
        test()->assertArrayHasKey($from, $schema);
        $schema[$to] = $schema[$from];
        unset($schema[$from]);
    }
    foreach ($schema as $name => $table) {
        $schema[$name]['foreign_keys'] = array_map(fn (array $key): array => [$key[0], $renamed[$key[1]] ?? $key[1], ...array_slice($key, 2)], $table['foreign_keys']);
        sort($schema[$name]['foreign_keys']);
    }
    // kit 0.24: one row per signed-in session, on every session driver.
    $schema['signed_in_devices'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-signed-in-devices.json'), true);
    // kit 0.43: no `kit` in the schema. The bookkeeping table is app_meta, and 0.39's flag and tag tables are tags, taggables and flag_dismissals.
    test()->assertArrayHasKey('kit_meta', $schema);
    $schema['app_meta'] = $schema['kit_meta'];
    unset($schema['kit_meta']);
    $schema = [...$schema, ...json_decode(file_get_contents(__DIR__.'/Fixtures/schema-tags.json'), true)];
    // kit 0.51 and Concierge 0.12: plain table names (generic nouns take their feature's prefix), foreign keys following, and the encrypted workspace_secrets.
    $plain = ['connections' => 'mcp_connections', 'entitlements' => 'workspace_entitlements', 'concierge_memberships' => 'memberships', 'concierge_membership_scopes' => 'membership_scopes', 'concierge_ownerships' => 'ownerships', 'concierge_invitations' => 'invitations', 'concierge_accounts' => 'account_statuses', 'concierge_tenant_invitations' => 'owner_invitations'];
    foreach ($plain as $from => $to) {
        test()->assertArrayHasKey($from, $schema);
        $schema[$to] = $schema[$from];
        unset($schema[$from]);
    }
    foreach ($schema as $name => $table) {
        $schema[$name]['foreign_keys'] = array_map(fn (array $key): array => [$key[0], $plain[$key[1]] ?? $key[1], ...array_slice($key, 2)], $table['foreign_keys']);
        sort($schema[$name]['foreign_keys']);
    }
    $schema['workspace_secrets'] = json_decode(file_get_contents(__DIR__.'/Fixtures/schema-workspace-secrets.json'), true);
    // kit 0.76 to 0.105: one MCP connection across several workspaces (mcp_connection_workspaces, all_workspaces and timestamps on mcp_connections,
    // workspace_id on mcp_intents) and when a mail identity's custom domain was added.
    $schema = [...$schema, ...json_decode(file_get_contents(__DIR__.'/Fixtures/schema-kit-0.105.json'), true)];
    // kit 0.167 and 0.171.2: the shared-domain local part a mail identity keeps, unique to it, and every kept one reserved in shared_mail_locals.
    $schema['workspace_mail_identities']['columns'][] = ['shared_local', 'varchar', 0, null, 0];
    $schema['workspace_mail_identities']['indexes'][] = [1, 'c', ['shared_local']];
    sort($schema['workspace_mail_identities']['indexes']);
    // kit 0.171.12: a workspace's sign-off and the mailing address at the foot of its mails.
    $schema['workspace_mail_identities']['columns'][] = ['sign_off', 'varchar', 0, null, 0];
    $schema['workspace_mail_identities']['columns'][] = ['mailing_address', 'varchar', 0, null, 0];
    // kit 0.190: a stopped sender and address pair, global (no tenant column), unique per pair.
    $schema['mail_suppressions'] = ['columns' => [['id', 'integer', 1, null, 1], ['sender', 'varchar', 1, null, 0], ['workspace', 'varchar', 1, "''", 0], ['address', 'varchar', 1, null, 0], ['created_at', 'datetime', 0, null, 0]], 'indexes' => [[1, 'c', ['sender', 'workspace', 'address']]], 'foreign_keys' => []];
    $schema['shared_mail_locals'] = ['columns' => [['local', 'varchar', 1, null, 1], ['created_at', 'datetime', 0, null, 0]], 'indexes' => [[1, 'pk', ['local']]], 'foreign_keys' => []];
    // Concierge 0.14: when an invitation's mail could not be sent. Concierge 0.20: descriptive names for four of its tables, foreign keys following.
    $schema['invitations']['columns'][] = ['send_failed_at', 'datetime', 0, null, 0];
    $descriptive = ['memberships' => 'workspace_memberships', 'ownerships' => 'workspace_ownerships', 'invitations' => 'member_invitations', 'account_statuses' => 'user_statuses'];
    foreach ($descriptive as $from => $to) {
        test()->assertArrayHasKey($from, $schema);
        $schema[$to] = $schema[$from];
        unset($schema[$from]);
    }
    foreach ($schema as $name => $table) {
        $schema[$name]['foreign_keys'] = array_map(fn (array $key): array => [$key[0], $descriptive[$key[1]] ?? $key[1], ...array_slice($key, 2)], $table['foreign_keys']);
        sort($schema[$name]['foreign_keys']);
    }
    ksort($schema);

    return $schema;
}
