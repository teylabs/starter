<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tey\Kit\Features\Workspaces\Rls;

test('row-level security is on and every workspace table is protected or listed with its reason', function () {
    if (config('database.default') !== 'pgsql') {
        $this->markTestSkipped('Row-level security is PostgreSQL only.');
    }

    // The fixture holds only the kit's tables; migrate so Concierge's and the app's own workspace tables are checked too, as the deploy preflight does.
    Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);

    expect(Rls::enabled())->toBeTrue();
    expect(Rls::unprotected())->toBe([]);
});

test('the runtime role sees only the current workspace\'s rows and cannot write into another workspace', function () {
    if (config('database.default') !== 'pgsql') {
        $this->markTestSkipped('Row-level security is PostgreSQL only.');
    }
    $previous = DB::getDefaultConnection();
    // Since kit 0.170 Rls::within() is Concierge's, which reads concierge.tenancy.rls (the kit copies kit.tenancy.rls there at boot), so a run-time switch sets both.
    $previousRls = config('kit.tenancy.rls.connection');
    $previousConcierge = config('concierge.tenancy.rls.connection');
    try {
        // The probe runs as the migrator, which owns the tables: with a separate runtime role (CI's) the default connection is that role instead.
        if (config('database.connections.pgsql_admin') !== null && config('database.connections.pgsql.username') !== config('database.connections.pgsql_admin.username')) {
            DB::setDefaultConnection('pgsql_admin');
        }
        $owner = DB::connection();
        if (! $owner->selectOne('select rolsuper or rolcreaterole as can from pg_roles where rolname = current_user')->can) {
            $this->markTestSkipped('The test database user cannot create roles (CI\'s can).');
        }
        $role = 'rls_probe_'.bin2hex(random_bytes(4));
        $owner->statement('create table rls_probe (id bigserial primary key, workspace_id bigint not null, label text not null)');
        Rls::protect('rls_probe');
        // FORCE applies the policy to the table's owner too, so even the seed rows go in inside their own workspace.
        Rls::within(1, fn () => $owner->table('rls_probe')->insert(['workspace_id' => 1, 'label' => 'one']));
        Rls::within(2, fn () => $owner->table('rls_probe')->insert(['workspace_id' => 2, 'label' => 'two']));
        Rls::grantRuntimeRole($role, 'probe-password', $owner);
        config(['database.connections.rls_runtime' => ['username' => $role, 'password' => 'probe-password'] + config('database.connections.pgsql'), 'kit.tenancy.rls.connection' => 'rls_runtime', 'concierge.tenancy.rls.connection' => 'rls_runtime']);
        $runtime = DB::connection('rls_runtime');

        // The owner the migrations run as is not the role requests run as.
        expect($runtime->selectOne('select current_user as name')->name)->toBe($role);
        expect($runtime->table('rls_probe')->pluck('label')->all())->toBe([], 'outside a workspace nothing is visible');
        expect(Rls::within(1, fn () => $runtime->table('rls_probe')->pluck('label')->all()))->toBe(['one']);
        expect(Rls::within(2, fn () => $runtime->table('rls_probe')->pluck('label')->all()))->toBe(['two']);
        expect(fn () => Rls::within(1, fn () => $runtime->table('rls_probe')->insert(['workspace_id' => 2, 'label' => 'smuggled'])))
            ->toThrow(QueryException::class);
        expect(Rls::within(2, fn () => $runtime->table('rls_probe')->pluck('label')->all()))->toBe(['two'], 'the refused row was not written');
    } finally {
        // Back to the runtime role and RLS connection, first, before any cleanup that could throw, so later tests in this worker don't run as the table owner.
        DB::setDefaultConnection($previous);
        config(['kit.tenancy.rls.connection' => $previousRls, 'concierge.tenancy.rls.connection' => $previousConcierge]);
        // Cleanup covers a setup that failed part-way: whatever the probe created goes, so later tests in this worker start clean.
        DB::purge('rls_runtime');
        if (isset($owner, $role)) {
            $owner->statement('drop table if exists rls_probe');
            if ($owner->selectOne('select count(*) as n from pg_roles where rolname = ?', [$role])->n > 0) {
                foreach (['revoke all on all tables in schema public from %s', 'revoke all on all sequences in schema public from %s', 'alter default privileges in schema public revoke all on tables from %s', 'alter default privileges in schema public revoke all on sequences from %s', 'revoke usage on schema public from %s', 'drop role %s'] as $sql) {
                    $owner->statement(sprintf($sql, $role));
                }
            }
        }
    }
});
test('a test run without a separate runtime role refuses to start', function () {
    if (config('database.default') !== 'pgsql') {
        $this->markTestSkipped('The runtime role is PostgreSQL only.');
    }
    // tests/environment.php in a child, as a run's bootstrap: TEST_TOKEN unset, so it touches no worker storage.
    $boot = fn (array $env): Process => tap(new Process([PHP_BINARY, '-r', 'require "tests/environment.php"; echo "booted";'], base_path(), ['TEST_TOKEN' => false, ...$env]))->run();

    // The run's own environment boots (the control), so a refusal below is the guard and not a broken child.
    expect($boot([])->getOutput())->toBe('booted');
    foreach (['missing' => '', 'the table owner' => (string) getenv('DB_USERNAME')] as $case => $role) {
        $process = $boot(['DB_RUNTIME_USERNAME' => $role]);
        expect($process->getExitCode())->toBe(2, $case);
        expect($process->getOutput())->toBe('', $case);
        expect($process->getErrorOutput())->toContain('The tests need DB_RUNTIME_USERNAME');
    }
});
