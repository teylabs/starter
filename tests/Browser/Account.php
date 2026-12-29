<?php

require_once __DIR__.'/../Concerns/FreshClone.php';

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\FreshClone;
use Tey\Concierge\LocalAuth\LocalAuthServiceProvider;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Kit\Features\SessionUi\Account\SignedInDevices;

// The account pages in a real browser: the two-factor setup flow (password, QR code and key, a code from the authenticator, the recovery codes shown once,
// then turned off again) and the signed-in devices section. The harness runs on the array session driver, which can't list devices (the page says so); this
// test runs on the database driver, so the list shows this device and one signed in before kit 0.24, adopted as kit:devices:backfill adopts it, then signs that one out.
it('sets two-factor authentication up with a code and shows the devices section', function (): void {
    $environment = getenv('APP_ENV');
    $driver = config('session.driver');
    try {
        config(['session.driver' => 'database']);
        putenv('APP_ENV=local');
        app()['env'] = 'local';
        config(['concierge.local_login' => FreshClone::localLogin('local')]);
        app()->getProvider(LocalAuthServiceProvider::class)->registerRoutes();
        app('router')->getRoutes()->refreshNameLookups();
        expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
        expect(app(Kernel::class)->call('starter:first-owner', ['--no-interaction' => true]))->toBe(0);
        $user = ConciergeModels::user()::query()->where('email', config('concierge.local_login.account.email'))->firstOrFail();
        $user->forceFill(['password' => Hash::make('account-test-pass-1')])->save();

        $page = visit('/login')->click('[data-local-login] button')->assertPathIs('/@local-owner');
        $page->navigate('/me/security')->assertSee('Two-factor authentication')->assertSee('Security log')->assertNoJavaScriptErrors();
        // The devices section lists this device, with no Sign out of its own.
        $page->assertMissing('[data-sessions-unsupported]')->assertCount('[data-sessions] [data-device]', 1)->assertPresent('[data-sessions] [data-this-device]')->assertMissing('[data-device-sign-out]');
        // The list reads signed_in_devices, not the sessions table: a session signed in before kit 0.24 is listed once it has its row.
        $phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Safari/604';
        DB::table('sessions')->insert(['id' => 'phone-session', 'user_id' => $user->id, 'ip_address' => '198.51.100.4', 'user_agent' => $phone, 'payload' => '', 'last_activity' => time() - 3600]);
        $page->navigate('/me/security')->assertCount('[data-sessions] [data-device]', 1);
        expect(SignedInDevices::adopt('phone-session', $user->id, $phone, '198.51.100.4', now()->subHour()))->toBeTrue();
        $page->navigate('/me/security')->assertCount('[data-sessions] [data-device]', 2)->assertSeeIn('[data-sessions]', 'Safari on iOS')->assertSeeIn('[data-sessions]', '198.51.100.0/24');
        assertAccessible($page, 'the Security page with two devices');
        // Signing it out asks for the password and confirms, naming the device; this device stays.
        $page->click('[data-device-sign-out]')->assertPresent('[data-form-modal]')->assertSee('Sign out Safari on iOS?');
        $page->type('[data-form-modal] input[name=password]', 'account-test-pass-1')->click('[data-form-modal] [data-form-submit]')->assertSee('Signed out Safari on iOS.')->assertNoJavaScriptErrors();
        $page->navigate('/me/security')->assertCount('[data-sessions] [data-device]', 1)->assertPresent('[data-sessions] [data-this-device]');
        expect(DB::table('sessions')->where('id', 'phone-session')->exists())->toBeFalse();
        // The sign-in is in the log.
        $page->assertPresent('[data-security-log] [data-event="sign_in"]');
        assertAccessible($page, 'the Security page');

        // Start: the password, then the QR code and the key.
        $page->type('#two-factor-password', 'account-test-pass-1')->click('Turn on')->assertPresent('[data-two-factor-qr] svg')->assertPresent('[data-two-factor-key]');
        $key = (string) $page->script('() => document.querySelector("[data-two-factor-key]").textContent.trim()');
        expect($key)->not->toBe('');
        // A wrong code does not turn it on (the password is asked for with it).
        $page->type('#two-factor-confirm-password', 'account-test-pass-1')->type('#two-factor-code', '000000')->click('Confirm and turn on')->assertSee('invalid');
        // The right one does, and the recovery codes are shown, once.
        $page->type('#two-factor-confirm-password', 'account-test-pass-1')->type('#two-factor-code', app(Google2FA::class)->getCurrentOtp($key))->click('Confirm and turn on');
        $page->assertSee('Two-factor authentication is on')->assertCount('[data-recovery-codes] li', 8)->assertNoJavaScriptErrors();
        settled($page)->screenshot(filename: 'account-two-factor');
        $page->navigate('/me/security')->assertMissing('[data-recovery-codes]')->assertSee('8 recovery codes left');
        assertAccessible($page, 'the Security page with two-factor on');

        // Turning it off asks for the password and confirms first.
        $page->type('#off-password', 'account-test-pass-1')->click('Turn off')->assertPresent('[data-confirm-dialog]');
        $page->click('[data-confirm-action]')->assertSee('Add a second step to signing in')->assertNoJavaScriptErrors();
        expect($user->fresh()->two_factor_secret)->toBeNull();

        // Sibling sections keep one persistent sublayout: a sentinel on the sidebar's frame survives moving between them (a client visit, no reload) while the current item,
        // the heading and the trail change; back and forward restore them.
        $page->navigate('/me/security')->assertPresent('[data-settings-frame]');
        assertAccessible($page, 'the Security page with two-factor off');
        $page->script('() => { document.querySelector("[data-settings-frame]").dataset.sentinel = "kept"; return true; }');
        $state = fn (): array => $page->script('() => [document.querySelector("[data-settings-frame]").dataset.sentinel ?? null, document.querySelector("[data-settings-sidebar] [aria-current=page]")?.textContent.trim(), document.querySelector("[data-slot=page-heading]")?.textContent.trim(), location.pathname]');
        expect($state())->toBe(['kept', 'Security', 'Security', '/me/security']);
        $page->click('[data-settings-sidebar] a[href="/me/password"]')->assertPathIs('/me/password');
        expect($state())->toBe(['kept', 'Password', 'Password', '/me/password']);
        $page->click('[data-settings-sidebar] a[href="/me/profile"]')->assertPathIs('/me/profile');
        expect($state())->toBe(['kept', 'Profile', 'Profile', '/me/profile']);
        // The path changes before the restored page has rendered: wait for its heading, then read the state.
        $page->script('() => { history.back(); return true; }');
        $page->assertPathIs('/me/password')->assertSeeIn('[data-slot=page-heading]', 'Password');
        expect($state())->toBe(['kept', 'Password', 'Password', '/me/password']);
        $page->script('() => { history.forward(); return true; }');
        $page->assertPathIs('/me/profile')->assertSeeIn('[data-slot=page-heading]', 'Profile');
        expect($state())->toBe(['kept', 'Profile', 'Profile', '/me/profile']);
        // Leaving the section for one without a sidebar drops the sublayout and the item does not linger.
        $page->navigate('/@local-owner')->assertMissing('[data-settings-sidebar]');
        assertAccessible($page, 'the dashboard');

        // Password page and profile page render on the same pieces.
        $page->navigate('/me/password')->assertPresent('[data-form-card] [data-form-actions]')->assertSee('Update password')->assertNoJavaScriptErrors();
        assertAccessible($page, 'the Password page');
        $page->navigate('/me/profile')->assertPresent('#profile-email')->assertNoJavaScriptErrors();
        assertAccessible($page, 'the Profile page');
    } finally {
        config(['session.driver' => $driver]);
        putenv('APP_ENV='.$environment);
        app()['env'] = $environment;
    }
});
