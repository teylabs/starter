<?php

use Illuminate\Contracts\Console\Kernel;

// The app every check and test boots: synthetic environment first, then the real bootstrap.
require __DIR__.'/environment.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Say once per run which database the tests use, as connected after .env is read.
if (! defined('STARTER_TEST_DATABASE')) {
    $connection = config('database.connections.'.config('database.default'));
    define('STARTER_TEST_DATABASE', config('database.default') === 'pgsql' ? "pgsql {$connection['username']}@{$connection['host']}:{$connection['port']}/{$connection['database']}" : 'sqlite::memory:');
    fwrite(STDERR, 'Test database: '.STARTER_TEST_DATABASE."\n");
}
// A PostgreSQL run starts each app on an empty database.
if (config('database.default') === 'pgsql') {
    // A separate runtime role (CI's) is created and granted on this database once, before anything connects as it: the grants and default
    // privileges outlive each wipe, and each parallel worker's database needs its own. The wipe runs as the migrator, which owns the tables.
    $runtime = (string) config('database.connections.pgsql.username');
    $database = (string) config('database.connections.pgsql.database');
    if ($runtime !== (string) config('database.connections.pgsql_admin.username')) {
        // Laravel fires no command events under unit tests, so AppServiceProvider's switch to the owner for `migrate` would never run and the
        // tests' own migrations would try to create tables as the runtime role. Fire them, as a real `php artisan migrate` does.
        $app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        // Likewise every schema change a test makes (scratch tables, a package migration run by hand, a dropped table) is the migrator's, as all
        // DDL is in production; queries and writes stay on the runtime role, where RLS applies.
        $app->bind('db.schema', fn ($app) => $app['db']->connection('pgsql_admin')->getSchemaBuilder());
    }
    if ($runtime !== (string) config('database.connections.pgsql_admin.username') && ! defined('STARTER_TEST_RUNTIME_ROLE_'.md5($database))) {
        define('STARTER_TEST_RUNTIME_ROLE_'.md5($database), true);
        // Roles are cluster-wide, so parallel workers' `alter role` can collide ("tuple concurrently updated"): retry a few times.
        for ($attempt = 1; ($code = $app->make(Kernel::class)->call('kit:rls:role', ['role' => $runtime, '--database' => 'pgsql_admin'])) !== 0 && $attempt < 5; $attempt++) {
            usleep(random_int(50_000, 250_000));
        }
        if ($code !== 0) {
            fwrite(STDERR, 'kit:rls:role could not set up the runtime role '.$runtime.': '.$app->make(Kernel::class)->output());
            exit(2);
        }
    }
    $app->make(Kernel::class)->call('db:wipe', ['--force' => true, '--database' => 'pgsql_admin']);
}

return $app;
