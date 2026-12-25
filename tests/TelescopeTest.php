<?php

use App\Models\User;
use App\Providers\TelescopeServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;

test('only an operator opens telescope, never a workspace owner by email', function () {
    expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
    $operator = User::query()->forceCreate(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => bcrypt('x'), 'email_verified_at' => now()]);
    $owner = User::query()->forceCreate(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => bcrypt('x'), 'email_verified_at' => now()]);
    DB::table('operators')->insert(['actor_id' => $operator->getKey()]);

    expect(Gate::forUser($operator)->allows('viewTelescope'))->toBeTrue();
    expect(Gate::forUser($owner)->allows('viewTelescope'))->toBeFalse();
    expect(Gate::allows('viewTelescope'))->toBeFalse('a guest');
    expect((string) file_get_contents(app_path('Providers/TelescopeServiceProvider.php')))->not->toMatch('/[\w.+-]+@[\w-]+\.[\w.]+/', 'no addresses in the gate');
});

test('telescope stores no redirect secrets, session values, oauth tokens or nested passwords', function () {
    $entry = fn (string $type, array $content): IncomingEntry => TelescopeServiceProvider::redact(tap(IncomingEntry::make($content), fn (IncomingEntry $e) => $e->type($type)));

    $redirect = $entry(EntryType::REQUEST, [
        'uri' => '/auth/callback?state=st4te&code=c0de&page=2',
        'response' => 'Redirected to https://app.test/invite?signature=s1gned&expires=99',
        'session' => ['_token' => 'csrf', 'login_web_abc' => 7, 'url' => ['intended' => '/home']],
        'payload' => ['user' => ['profile' => ['password' => 'hunter2', 'name' => 'Ada']], 'items' => [['token' => 't0k']]],
    ]);
    $oauth = $entry(EntryType::CLIENT_REQUEST, ['response' => ['access_token' => 'at', 'refresh_token' => 'rt', 'id_token' => 'it', 'expires_in' => 3600]]);

    $stored = json_encode([$redirect->content, $oauth->content]);
    foreach (['st4te', 'c0de', 's1gned', 'csrf', 'hunter2', 't0k', '"at"', '"rt"', '"it"', '/home'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
    expect($redirect->content['uri'])->toContain('page=2');
    expect($redirect->content['response'])->toContain('expires=99');
    expect($redirect->content['session'])->toHaveKeys(['_token', 'login_web_abc', 'url']);
    expect($redirect->content['payload']['user']['profile']['name'])->toBe('Ada');
    expect($oauth->content['response']['expires_in'])->toBe(3600);

    $nested = $entry(EntryType::REQUEST, [
        'uri' => '/login?intended='.urlencode('https://app.test/cb?code=n3sted&state=st8&page=3'),
        'response' => '[{"password":"arr4y","name":"Bo"}]',
    ]);
    $stored = json_encode($nested->content);
    foreach (['n3sted', 'st8', 'arr4y'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
    expect($nested->content['uri'])->toContain('page%3D3');
    expect($nested->content['response'])->toContain('Bo');

    $escaped = $entry(EntryType::LOG, [
        'message' => 'Sent https://app.test/cb?page=1&amp;code=amp3d',
        'context' => ['body' => '{"password":"br0ken",}', 'deep' => str_repeat('[', 600).'"d33p"'.str_repeat(']', 600)],
    ]);
    $stored = json_encode($escaped->content);
    foreach (['amp3d', 'br0ken', 'd33p'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
    expect($escaped->content['message'])->toContain('page=1');

    $keys = $entry(EntryType::CLIENT_REQUEST, [
        'uri' => 'https://s3.test/f.pdf?X-Amz-Signature=s3sig&apikey=k3y&v=2',
        'headers' => ['x-api-key' => 'h3ader', 'accept' => 'application/json'],
    ]);
    $stored = json_encode($keys->content);
    foreach (['s3sig', 'k3y', 'h3ader'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
    expect($keys->content['uri'])->toContain('v=2');
    expect($keys->content['headers']['accept'])->toBe('application/json');

    // Two-factor secrets: /me/security's no-store answer and Fortify's secret routes keep no body, and the keys are masked on any other answer.
    $security = $entry(EntryType::REQUEST, ['uri' => '/me/security', 'response_headers' => ['cache-control' => 'no-store, private'], 'response' => ['two_factor' => ['state' => 'pending', 'qr_svg' => '<svg>qrs3cret</svg>']]]);
    $fortify = [
        $entry(EntryType::REQUEST, ['uri' => '/user/two-factor-qr-code', 'response' => ['svg' => '<svg>fqr</svg>', 'url' => 'otpauth://totp/A?issuer=Kit']]),
        $entry(EntryType::REQUEST, ['uri' => '/user/two-factor-secret-key', 'response' => ['secretKey' => 'SKEY2FA']]),
        $entry(EntryType::REQUEST, ['uri' => '/user/two-factor-recovery-codes', 'response' => ['rc0de-1', 'rc0de-2']]),
    ];
    $props = $entry(EntryType::REQUEST, ['uri' => '/me/other', 'response' => ['two_factor' => ['codes_left' => 8, 'secret_key' => 'pr0pkey', 'qr_svg' => 'pr0psvg', 'recovery_codes' => ['pr0prc']]]]);
    $stored = json_encode([$security->content, $props->content, ...array_map(fn (IncomingEntry $e): array => $e->content, $fortify)]);
    foreach (['qrs3cret', 'fqr', 'issuer=Kit', 'SKEY2FA', 'rc0de', 'pr0pkey', 'pr0psvg', 'pr0prc'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
    expect($props->content['response']['two_factor']['codes_left'])->toBe(8);
    // A cacheable answer on a path that only starts like a secret route keeps its body.
    $plain = $entry(EntryType::REQUEST, ['uri' => '/user/two-factor-authentication-help', 'response_headers' => ['cache-control' => 'max-age=0, private'], 'response' => ['name' => 'Ada']]);
    expect($plain->content['response'])->toBe(['name' => 'Ada']);

    $query = fn (string $sql): IncomingEntry => tap(IncomingEntry::make(['sql' => $sql, 'slow' => true]), fn (IncomingEntry $e) => $e->type(EntryType::QUERY));
    expect(TelescopeServiceProvider::keeps($query('update "sessions" set "payload" = \'abc\''), true))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($query('update "users" set "remember_token" = \'r3m\''), true))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($query('update "users" set "password" = \'$2y$h\''), true))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($query('select * from "users" where "id" = 1'), true))->toBeTrue();
});

test('in production telescope keeps the steady-state entries and drops the rest and the cache SQL', function () {
    $entry = fn (string $type, array $content): IncomingEntry => tap(IncomingEntry::make($content), fn (IncomingEntry $e) => $e->type($type));

    expect(TelescopeServiceProvider::keeps($entry(EntryType::REQUEST, ['response_status' => 200]), false))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::REQUEST, ['response_status' => 404]), false))->toBeTrue();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::REQUEST, ['response_status' => 500]), false))->toBeTrue();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::QUERY, ['sql' => 'select * from "users"', 'slow' => false]), false))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::QUERY, ['sql' => 'select * from "users"', 'slow' => true]), false))->toBeTrue();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::LOG, ['level' => 'warning']), false))->toBeTrue();

    // Everything is kept off production, except the cache's and Telescope's own SQL, even when slow.
    expect(TelescopeServiceProvider::keeps($entry(EntryType::REQUEST, ['response_status' => 200]), true))->toBeTrue();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::QUERY, ['sql' => 'update "cache_locks" set "owner" = ?', 'slow' => true]), true))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($entry(EntryType::QUERY, ['sql' => 'insert into "telescope_entries" ("uuid") values (?)', 'slow' => false]), true))->toBeFalse();

    $watchers = config('telescope.watchers');
    foreach (['Cache', 'Redis', 'Model', 'View', 'Event'] as $noisy) {
        $setting = $watchers['Laravel\\Telescope\\Watchers\\'.$noisy.'Watcher'];
        expect(is_array($setting) ? $setting['enabled'] : $setting)->toBeFalse($noisy);
    }
    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode("\n");
    expect($commands)->toContain('telescope:prune')->toContain('--hours=48');
});
