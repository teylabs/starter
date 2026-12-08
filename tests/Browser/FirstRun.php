<?php

require_once __DIR__.'/../Concerns/FreshClone.php';

use Illuminate\Contracts\Console\Kernel;
use Tests\Concerns\FreshClone;
use Tey\Concierge\Actions\InviteMember;
use Tey\Concierge\Concierge;
use Tey\Concierge\LocalAuth\LocalAuthServiceProvider;
use Tey\Concierge\Support\GrantSet;
use Tey\Kit\Features\SessionUi\UserState;
use Tey\Kit\Features\Workspaces\Models\Workspace;

// The invitee's first run in a real browser: the invitation creates the account and joins, the FocusShell walks the steps ("Step n of m"), skipping never blocks,
// and the dashboard greets them by name, with what was skipped on the You card's checklist (tey/kit 0.17 removed the welcome card).
it('walks an invitee from the invitation through the welcome steps to the dashboard card', function (): void {
    $environment = getenv('APP_ENV');
    try {
        putenv('APP_ENV=local');
        app()['env'] = 'local';
        expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
        expect(app(Kernel::class)->call('starter:first-owner', ['--no-interaction' => true]))->toBe(0);
        $workspace = Workspace::query()->firstOrFail();
        $token = InviteMember::run(app(Concierge::class)->ownerOf($workspace)->user, $workspace, 'browser.person@example.test', new GrantSet(['viewer']), 'Glad to have you.')->token;

        $page = visit('/invitations/'.$token)->assertSee('Join '.$workspace->name.' on '.config('app.name'))->assertSee('invited you')->assertPresent('[data-invitation-note]')->assertPresent('[data-guest-card]');
        assertAccessible($page, 'the invitation page');
        // The locked email reads as read-only, not as an editable field: a muted surface, the default cursor, in both themes; it is still a native readonly input.
        foreach (['light', 'dark'] as $theme) {
            $page->script('() => document.documentElement.classList.toggle("dark", '.($theme === 'dark' ? 'true' : 'false').')');
            $look = $page->script('() => { const a = getComputedStyle(document.getElementById("invite-email")); const b = getComputedStyle(document.getElementById("name")); return { readonly: document.getElementById("invite-email").readOnly, cursor: a.cursor, bg: a.backgroundColor, editableBg: b.backgroundColor, editableCursor: b.cursor }; }');
            expect($look['readonly'])->toBeTrue()->and($look['cursor'])->toBe('default')->and($look['bg'])->not->toBe($look['editableBg']);
        }
        $page->script('() => document.documentElement.classList.remove("dark")');
        // The first editable field has the focus on arrival: the name, never the locked email.
        expect($page->script('() => document.activeElement && document.activeElement.id'))->toBe('name');
        $page->fill('name', 'Bea Browser')->fill('password', 'a-long-password-1')->fill('password_confirmation', 'a-long-password-1')
            ->click('[data-test="invitation-register"]')
            ->assertPathIs('/welcome/timezone')
            ->assertPresent('[data-focus-shell] [data-focus-step]')
            ->assertSeeIn('[data-focus-step]', 'Step 1 of 2')
            ->assertScript('document.activeElement.id', 'timezone')
            ->assertMissing('[data-shell-bar]')
            ->assertNoJavaScriptErrors();
        assertAccessible($page, 'the timezone welcome step');
        $page->click('[data-welcome-submit]')->assertPathIs('/welcome/photo')->assertSeeIn('[data-focus-step]', 'Step 2 of 2')
            // The photo field has the focus on arrival: its dropzone (kit 0.28), which holds the field's own file input.
            ->assertScript('document.activeElement.matches("[data-dropzone]") && document.activeElement.contains(document.getElementById("avatar"))', true);
        assertAccessible($page, 'the photo welcome step');
        foreach ([[390, 844], [1440, 900]] as [$width, $height]) {
            $page->resize($width, $height);
            expect($page->script('() => document.documentElement.scrollWidth - document.documentElement.clientWidth'))->toBeLessThanOrEqual(0);
        }
        $page->click('[data-welcome-skip]')
            ->assertPathIs('/@local-owner')
            ->assertSeeIn('[data-slot="page-heading"]', 'Good')->assertSeeIn('[data-slot="page-heading"]', 'Bea')
            ->assertMissing('[data-welcome-card]')
            // The skipped steps come back as the dashboard's setup banner (kit 0.93), which replaced the You card's checklist.
            ->assertSeeIn('[data-setup-banner="progress"]', 'set up')->assertSeeIn('[data-setup-banner="progress"]', 'next:')->assertPresent('[data-setup-banner-continue]')
            ->assertPresent('[data-shell-bar]')
            ->assertNoJavaScriptErrors();
        assertAccessible($page, 'the dashboard with the setup banner');
        foreach ([[390, 844], [1440, 900]] as [$width, $height]) {
            foreach (['light', 'dark'] as $theme) {
                $page->resize($width, $height)->script('() => document.documentElement.classList.toggle("dark", '.($theme === 'dark' ? 'true' : 'false').')');
                expect($page->script('() => document.documentElement.scrollWidth - document.documentElement.clientWidth'))->toBeLessThanOrEqual(0);
            }
        }
    } finally {
        putenv('APP_ENV='.$environment);
        app()['env'] = $environment;
    }
});

// Someone who left lands on their (empty) workspace list, which no longer redirects (kit 0.15.33); the no-workspace page is in the FocusShell,
// and the account pages name the product where the switcher would be.
it('lands a person with no workspace on their account, shows their empty workspace list, and shows the no-workspace page in the FocusShell', function (): void {
    $environment = getenv('APP_ENV');
    try {
        putenv('APP_ENV=local');
        app()['env'] = 'local';
        expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
        expect(app(Kernel::class)->call('starter:first-owner', ['--no-interaction' => true]))->toBe(0);
        expect(app(Kernel::class)->call('kit:first-run-demo', ['--fork' => 'left']))->toBe(0);
        preg_match('#https?://\S+/demo-login/\d+\?\S+#', app(Kernel::class)->output(), $link);

        // Kit 0.80 sends someone with no workspace to /me rather than the chooser.
        $page = visit($link[0])->assertPathIs('/me')->navigate('/me/workspaces');
        $page->assertSeeIn('[data-workspaces-empty]', 'No workspaces yet')->assertNoJavaScriptErrors();
        assertAccessible($page, 'the empty workspace list');
        $page->navigate('/no-workspace')
            ->assertPresent('[data-focus-shell] [data-no-workspace]')
            ->assertSeeIn('[data-no-workspace-explanation]', "You're not in a workspace yet.")
            ->assertMissing('[data-test="create-workspace"]')
            ->assertMissing('[data-shell-bar]')
            ->assertNoJavaScriptErrors();
        assertAccessible($page, 'the no-workspace page');
        foreach ([[1440, 900], [390, 844]] as [$width, $height]) {
            $page->resize($width, $height);
            expect($page->script('() => document.documentElement.scrollWidth - document.documentElement.clientWidth'))->toBeLessThanOrEqual(0);
        }
        $page->navigate('/me/profile')->assertPresent('[data-shell-bar] [data-shell-product-name]')->assertMissing('[data-shell-switcher]')->assertNoJavaScriptErrors();
        assertAccessible($page, 'the Profile page without a workspace');
    } finally {
        putenv('APP_ENV='.$environment);
        app()['env'] = $environment;
    }
});

// The browser's zone travels in the `tz` cookie: set by the first full page load, carried by the next request, and saved for an unconfirmed person.
it('sets the tz cookie on the first load and the server saves the zone from it', function (): void {
    $environment = getenv('APP_ENV');
    try {
        putenv('APP_ENV=local');
        app()['env'] = 'local';
        config(['concierge.local_login' => FreshClone::localLogin('local')]);
        app()->getProvider(LocalAuthServiceProvider::class)->registerRoutes();
        app('router')->getRoutes()->refreshNameLookups();
        expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
        expect(app(Kernel::class)->call('starter:first-owner', ['--no-interaction' => true]))->toBe(0);

        $page = visit('/login');
        $zone = $page->script('() => Intl.DateTimeFormat().resolvedOptions().timeZone');
        expect($page->script('() => document.cookie.split("; ").find((c) => c.startsWith("tz="))'))->toBe('tz='.rawurlencode($zone));
        assertAccessible($page, 'the sign-in page');
        $page->click('[data-local-login] button')->assertPathIs('/@local-owner')->navigate('/me/profile')->assertNoJavaScriptErrors();
        assertAccessible($page, 'the Profile page');
        expect(UserState::get(1, 'timezone'))->toBe($zone);
    } finally {
        putenv('APP_ENV='.$environment);
        app()['env'] = $environment;
    }
});
