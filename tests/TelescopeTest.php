<?php

use App\Models\User;
use App\Providers\TelescopeServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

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

    $query = fn (string $sql): IncomingEntry => tap(IncomingEntry::make(['sql' => $sql, 'slow' => true]), fn (IncomingEntry $e) => $e->type(EntryType::QUERY));
    expect(TelescopeServiceProvider::keeps($query('update "sessions" set "payload" = \'abc\'')))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($query('update "users" set "remember_token" = \'r3m\'')))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($query('update "users" set "password" = \'$2y$h\'')))->toBeFalse();
    expect(TelescopeServiceProvider::keeps($query('select * from "users" where "id" = 1')))->toBeTrue();
});

test('stored SQL keeps no bound value, credential queries are dropped, and off local mail and two-factor bodies go', function () {
    $redact = fn (string $type, array $content): IncomingEntry => TelescopeServiceProvider::redact(tap(IncomingEntry::make($content), fn (IncomingEntry $e) => $e->type($type)));
    $environment = app()->environment();

    try {
        // A slow query, or any under TELESCOPE_LOG_EVERYTHING, is stored with its bound strings written in: each quoted literal is masked, numbers stay.
        $query = $redact(EntryType::QUERY, ['sql' => 'select * from "users" where "email" = \'ada@example.test\' and "name" = \'O\'\'Brien\' and "id" = 7', 'bindings' => ['ada@example.test', 7], 'slow' => true]);
        expect($query->content['sql'])->toBe('select * from "users" where "email" = \'********\' and "name" = \'********\' and "id" = 7')
            ->and($query->content['bindings'])->toBe(['********', 7])
            ->and(TelescopeServiceProvider::keeps($query))->toBeTrue();
        // A query naming a credential column or table is never kept, the underscore-joined names included.
        foreach (['update "oauth_access_tokens" set "revoked" = true where "id" = 9', 'select * from "keys" where "token_hash" = \'x\'', 'select "client_secret" from "clients"', 'select "secret" from "workspace_secrets" where "id" = 1', 'select "api_key" from "integrations" where "id" = 1', 'select "apikey" from "hooks"', 'select "private_key" from "signers"', 'update "integrations" set "credentials" = 3', 'select "signature" from "uploads"', 'update "users" set "email_otp" = 482913 where "id" = 2', 'select "otp" from "codes"'] as $sql) {
            expect(TelescopeServiceProvider::keeps($redact(EntryType::QUERY, ['sql' => $sql, 'slow' => true])))->toBeFalse($sql);
        }
        expect(TelescopeServiceProvider::keeps($redact(EntryType::QUERY, ['sql' => 'select * from "workspaces" where "id" = 1', 'slow' => true])))->toBeTrue();
        // `otp` inside a longer word is not a credential.
        expect(TelescopeServiceProvider::keeps($redact(EntryType::QUERY, ['sql' => 'select "footprint", "otpauth_hint" from "workspaces"', 'slow' => true])))->toBeTrue();
        // An anonymous notifiable's routes go from its name and its tag, in every environment; a model notifiable and other tags stay.
        $anonymous = TelescopeServiceProvider::redact(tap(IncomingEntry::make(['notification' => 'App\\Notifications\\Setup', 'notifiable' => 'Anonymous:ops@example.test,https://hooks.example.test/T0K']), fn (IncomingEntry $e) => $e->type(EntryType::NOTIFICATION)->tags(['Anonymous:ops@example.test,https://hooks.example.test/T0K', 'App\\Models\\User:7'])));
        expect(json_encode([$anonymous->content, $anonymous->tags]))->not->toContain('ops@example.test')->not->toContain('T0K');
        expect($anonymous->content['notifiable'])->toBe('Anonymous:********')->and($anonymous->tags)->toBe(['Anonymous:********', 'App\\Models\\User:7']);
        expect($redact(EntryType::NOTIFICATION, ['notifiable' => 'App\\Models\\User:7'])->content['notifiable'])->toBe('App\\Models\\User:7');
        // A failed query's exception, which every environment keeps, names its placeholders, not its bound values.
        try {
            DB::select('select * from "no_such_table" where "token" = ?', ['b0undvalue']);
            $this->fail('the query should fail');
        } catch (QueryException $e) {
            expect($e->getMessage())->not->toContain('b0undvalue')->toContain('"token" = ?');
        }
        // A backslash ends nothing in standard SQL, so a value ending in one doesn't unmask the next; a quote left over stores the mask whole.
        expect($redact(EntryType::QUERY, ['sql' => 'select 1 where "path" = \'tok\\\' and "note" = \'n3xt\''])->content['sql'])->toBe('select 1 where "path" = \'********\' and "note" = \'********\'');
        expect($redact(EntryType::QUERY, ['sql' => 'select 1 where "a" = \'unclosed s3cret'])->content['sql'])->toBe('********');
        expect($redact(EntryType::QUERY, ['sql' => 'select $$d0llar$$, $k$t4g$k$, $1 as "n"'])->content['sql'])->toBe('select \'********\', \'********\', $1 as "n"');

        // Staging, where the kit's production filter redacts nothing: mail, notification, two-factor and no-store bodies go.
        app()->detectEnvironment(fn (): string => 'staging');
        $mail = $redact(EntryType::MAIL, ['mailable' => 'App\\Mail\\Invite', 'queued' => true, 'to' => ['a@example.test' => null, 'b@example.test' => null], 'subject' => 'Code 482913', 'html' => '<a href="https://app.test/invitations/Zx9QpL2mN8vR4tY6wB1cD3fG">Join</a>']);
        expect($mail->content)->toBe(['mailable' => 'App\\Mail\\Invite', 'queued' => true, 'recipients' => 2]);
        $notification = $redact(EntryType::NOTIFICATION, ['notification' => 'App\\Notifications\\Hi', 'queued' => false, 'notifiable' => 'User:7', 'channel' => 'mail', 'response' => '<p>link n0tbody</p>']);
        expect($notification->content)->toBe(['notification' => 'App\\Notifications\\Hi', 'queued' => false, 'notifiable' => 'User:7', 'channel' => 'mail']);
        $secrets = [
            $redact(EntryType::REQUEST, ['uri' => '/user/two-factor-qr-code', 'response' => ['svg' => '<svg>fqr</svg>', 'url' => 'otpauth://totp/A?issuer=Kit']]),
            $redact(EntryType::REQUEST, ['uri' => '/user/two-factor-recovery-codes', 'response' => ['rc0de-1', 'rc0de-2']]),
            $redact(EntryType::REQUEST, ['uri' => '/me/security', 'response_headers' => ['Cache-Control' => ['no-store, private']], 'response' => ['two_factor' => ['codes_left' => 8, 'qr_svg' => 'qrs3cret']]]),
        ];
        expect(json_encode(array_map(fn (IncomingEntry $e): array => $e->content, $secrets)))->not->toContain('fqr')->not->toContain('issuer=Kit')->not->toContain('rc0de')->not->toContain('qrs3cret');
        // A secret key on any other answer is masked, its neighbours kept, and an ordinary page keeps its body.
        $props = $redact(EntryType::REQUEST, ['uri' => '/me/other', 'response' => ['two_factor' => ['codes_left' => 8, 'secret_key' => 'pr0pkey', 'recovery_codes' => ['pr0prc']]]]);
        expect(json_encode($props->content))->not->toContain('pr0pkey')->not->toContain('pr0prc');
        expect($props->content['response']['two_factor']['codes_left'])->toBe(8);
        $plain = $redact(EntryType::REQUEST, ['uri' => '/help/two-factor-setup', 'response_headers' => ['cache-control' => 'max-age=0, private'], 'response' => ['name' => 'Ada']]);
        expect($plain->content['response'])->toBe(['name' => 'Ada']);

        // Locally a mail keeps its body, for previewing templates.
        app()->detectEnvironment(fn (): string => 'local');
        expect($redact(EntryType::MAIL, ['mailable' => 'App\\Mail\\Invite', 'html' => '<p>Hello</p>'])->content['html'])->toBe('<p>Hello</p>');
    } finally {
        app()->detectEnvironment(fn (): string => $environment);
    }
});
test('in production the kit filter keeps the steady-state entries redacted, after the app redaction and SQL drops', function () {
    // Every filter the provider registers, run as Telescope runs them: an entry is stored only when all of them pass it.
    $filters = [Telescope::$filterUsing, Telescope::$filterBatchUsing];
    $console = (fn () => $this->isRunningInConsole)->call(app());
    $environment = app()->environment();
    $everythingBefore = config('telescope.log_everything');
    Telescope::$filterUsing = [];
    Telescope::$filterBatchUsing = [];
    (new TelescopeServiceProvider(app()))->register();
    $stores = fn (IncomingEntry $entry): bool => collect(Telescope::$filterUsing)->every->__invoke($entry);
    $entry = fn (string $type, array $content, bool $signedIn = false): IncomingEntry => tap(IncomingEntry::make($content), function (IncomingEntry $e) use ($type, $signedIn): void {
        $e->type($type);
        $signedIn && $e->user((new User)->forceFill(['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.test']));
    });

    try {
        // A web request, not background work, so a guest's entries are a guest's.
        (fn () => $this->isRunningInConsole = false)->call(app());
        app()->detectEnvironment(fn (): string => 'production');

        // A guest keeps only a 5xx, a slow query and warnings and up: a 404 and an info log go (the starter's own filter kept every 4xx and log).
        expect($stores($entry(EntryType::REQUEST, ['uri' => '/', 'response_status' => 200])))->toBeFalse();
        expect($stores($entry(EntryType::REQUEST, ['uri' => '/nope', 'response_status' => 404])))->toBeFalse();
        expect($stores($entry(EntryType::REQUEST, ['uri' => '/boom', 'response_status' => 500])))->toBeTrue();
        expect($stores($entry(EntryType::LOG, ['level' => 'info', 'message' => 'hi'])))->toBeFalse();
        expect($stores($entry(EntryType::LOG, ['level' => 'warning', 'message' => 'hm'])))->toBeTrue();
        expect($stores($entry(EntryType::QUERY, ['sql' => 'select * from "users"', 'slow' => false])))->toBeFalse();
        expect($stores($entry(EntryType::QUERY, ['sql' => 'select * from "users"', 'slow' => true])))->toBeTrue();
        // The app's drops still apply to a slow query the kit would keep.
        expect($stores($entry(EntryType::QUERY, ['sql' => 'update "cache_locks" set "owner" = ?', 'slow' => true])))->toBeFalse();
        expect($stores($entry(EntryType::QUERY, ['sql' => 'update "users" set "password" = \'$2y$h\'', 'slow' => true])))->toBeFalse();

        // A signed-in request is kept, redacted by both: /me/security's no-store answer keeps no body and the session keeps its keys only.
        $security = $entry(EntryType::REQUEST, ['uri' => '/me/security', 'response_status' => 200, 'response_headers' => ['cache-control' => 'no-store, private'], 'response' => ['two_factor' => ['qr_svg' => '<svg>qrs3cret</svg>', 'secret_key' => 'SKEY2FA']], 'session' => ['login_web_abc' => 7]], signedIn: true);
        expect($stores($security))->toBeTrue();
        expect(json_encode($security->content))->not->toContain('qrs3cret')->not->toContain('SKEY2FA')->not->toContain('"login_web_abc":7');
        expect($security->content['session'])->toHaveKey('login_web_abc');
        // A mail from a signed-in request keeps who and what, not the body with its links.
        $mail = $entry(EntryType::MAIL, ['mailable' => 'App\\Mail\\Invite', 'queued' => false, 'to' => ['a@example.test' => null], 'html' => '<a href="https://app.test/invitations/Zx9QpL2mN8vR4tY6wB1cD3fG">Join</a>'], signedIn: true);
        expect($stores($mail))->toBeTrue();
        expect(json_encode($mail->content))->not->toContain('Zx9QpL2mN8vR4tY6wB1cD3fG');

        // An update to a stored entry passes no filter: a failed job's exception is scrubbed by the batch hooks, the app's keys (an OAuth state) and the kit's alike.
        $update = new EntryUpdate('job-uuid', EntryType::JOB, ['status' => 'failed', 'exception' => ['message' => 'Callback https://app.test/cb?state=st4te&signature=s1gned&page=2 failed']]);
        Telescope::$updatesQueue = [$update];
        expect(collect(Telescope::$filterBatchUsing)->every->__invoke(collect()))->toBeTrue();
        expect(json_encode($update->changes))->not->toContain('st4te')->not->toContain('s1gned')->toContain('page=2');

        // TELESCOPE_LOG_EVERYTHING keeps a guest's request, still redacted.
        config(['telescope.log_everything' => true]);
        $everything = $entry(EntryType::REQUEST, ['uri' => '/user/two-factor-secret-key', 'response_status' => 200, 'response' => ['secretKey' => 'SKEY2FA']]);
        expect($stores($everything))->toBeTrue();
        expect(json_encode($everything->content))->not->toContain('SKEY2FA');
        config(['telescope.log_everything' => false]);

        // Everything is kept off production, except the app's SQL drops, even when slow.
        app()->detectEnvironment(fn (): string => 'local');
        expect($stores($entry(EntryType::REQUEST, ['uri' => '/', 'response_status' => 200])))->toBeTrue();
        expect($stores($entry(EntryType::QUERY, ['sql' => 'insert into "telescope_entries" ("uuid") values (?)', 'slow' => false])))->toBeFalse();
    } finally {
        [Telescope::$filterUsing, Telescope::$filterBatchUsing] = $filters;
        Telescope::$updatesQueue = [];
        (fn () => $this->isRunningInConsole = $console)->call(app());
        app()->detectEnvironment(fn (): string => $environment);
        config(['telescope.log_everything' => $everythingBefore]);
    }

    $watchers = config('telescope.watchers');
    foreach (['Cache', 'Redis', 'Model', 'View', 'Event'] as $noisy) {
        $setting = $watchers['Laravel\\Telescope\\Watchers\\'.$noisy.'Watcher'];
        expect(is_array($setting) ? $setting['enabled'] : $setting)->toBeFalse($noisy);
    }
    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode("\n");
    expect($commands)->toContain('telescope:prune')->toContain('--hours=48');
});
