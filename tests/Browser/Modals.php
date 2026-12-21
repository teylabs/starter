<?php

require_once __DIR__.'/../Concerns/FreshClone.php';

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\FreshClone;
use Tey\Concierge\Actions\AcceptInvitation;
use Tey\Concierge\Actions\InviteMember;
use Tey\Concierge\LocalAuth\LocalAuthServiceProvider;
use Tey\Concierge\Support\ConciergeModels;
use Tey\Concierge\Support\GrantSet;
use Tey\Kit\Features\Workspaces\Models\Workspace;

// The kit's FormModal in a real browser, on People's Invite member and Change role: the modal opens over People from its server URL (also when that URL is opened directly), validation
// errors stay in it, a successful submit closes it and refreshes People, closing with unsaved edits asks first, and the backdrop never closes a form.
/** Waits until no modal layer is left in the page (its close animation done), then a beat for the modal stack to clear its base URL: opening the next one in the middle of that closes with the wrong URL. */
function modalsSettled(mixed $page): void
{
    $page->script('() => new Promise((resolve) => { const started = Date.now(); const tick = () => (document.querySelectorAll(".im-modal-content, [data-form-modal]").length === 0 || Date.now() - started > 4000 ? setTimeout(() => resolve(true), 400) : setTimeout(tick, 50)); tick(); })');
}

/** Waits (up to four seconds) for the page to settle on a path, instead of a fixed sleep that races a busy machine. */
function modalsWaitForPath(mixed $page, string $path): void
{
    $page->script('() => new Promise((resolve) => { const started = Date.now(); const tick = () => (location.pathname === '.json_encode($path).' || Date.now() - started > 4000 ? resolve(true) : setTimeout(tick, 50)); tick(); })');
}

it('opens, validates, submits and closes the form modals over People', function (): void {
    $environment = getenv('APP_ENV');
    try {
        putenv('APP_ENV=local');
        app()['env'] = 'local';
        config(['concierge.local_login' => FreshClone::localLogin('local')]);
        app()->getProvider(LocalAuthServiceProvider::class)->registerRoutes();
        app('router')->getRoutes()->refreshNameLookups();
        expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
        expect(app(Kernel::class)->call('starter:first-owner', ['--no-interaction' => true]))->toBe(0);
        $owner = ConciergeModels::user()::query()->where('email', config('concierge.local_login.account.email'))->firstOrFail();
        $owner->forceFill(['password' => Hash::make('modal-test-pass-1')])->save();
        $user = User::query()->where('email', 'modal-member@example.test')->first() ?? User::create(['name' => 'Modal Member', 'email' => 'modal-member@example.test', 'email_verified_at' => now(), 'password' => Hash::make('x')]);
        if ($user->wasRecentlyCreated) {
            AcceptInvitation::run($user, InviteMember::run($owner, Workspace::query()->firstOrFail(), $user->email, new GrantSet(['viewer']))->token);
        }

        $page = visit('/login')->click('[data-local-login] button')->assertPathIs('/@local-owner');
        $page->resize(1440, 900)->navigate('/settings/people')->assertSee('People');
        assertAccessible($page, 'the People settings page');
        $count = fn (string $tab): string => (string) $page->script('() => document.querySelector(`[data-tab="'.$tab.'"] [data-tab-count]`).textContent.trim()');

        // Opening: the modal is over People, at its own URL, with focus in the first field.
        $page->click('[data-header-action="primary"]')->assertPresent('[data-form-modal]')->assertPathIs('/settings/people/invitations')->assertSee('Invite member');
        // Focus moves twice as the modal opens: the panel puts it in the first field, the package's trap moves it to Close when the enter animation ends, and the
        // panel takes it back. A fixed pause lands inside that window on a busy machine, so this retries (the plugin's waiting assertion) until the enter animation
        // has finished (a looping spinner never does) and focus has settled in the field.
        $page->assertScript('() => document.activeElement?.id === "invite-email" && document.querySelector("[data-form-modal]").closest("[role=dialog]").getAnimations({ subtree: true }).every((animation) => animation.playState !== "running" || animation.effect?.getComputedTiming().iterations === Infinity)', true);
        // The modal stack sits above all shell chrome: at the header's and the sub-bar's own coordinates the top element is the backdrop or the modal, never the chrome, and the
        // panel is centred in the viewport (not in the area below the header).
        $layers = $page->script('() => { const at = (x, y) => document.elementFromPoint(x, y); const inChrome = (el) => !!el?.closest("[data-shell-top]"); const panel = document.querySelector("[data-form-modal]").closest(".im-modal-content").getBoundingClientRect(); return { header: inChrome(at(200, 30)), subbar: inChrome(at(200, 84)), centreY: Math.round(panel.top + panel.height / 2), viewportY: Math.round(window.innerHeight / 2) }; }');
        expect([$layers['header'], $layers['subbar']])->toBe([false, false]);
        expect(abs($layers['centreY'] - $layers['viewportY']))->toBeLessThanOrEqual(12);
        // The backdrop never closes a form: a click outside leaves it open.
        $page->script('() => { const backdrop = document.elementFromPoint(8, 8); backdrop?.dispatchEvent(new MouseEvent("click", { bubbles: true })); return true; }');
        $page->assertPresent('[data-form-modal]');
        // A server validation error (already a member) stays in the modal.
        $page->type('#invite-email', 'modal-member@example.test')->click('[data-form-submit]');
        $page->script('() => new Promise((resolve) => setTimeout(() => resolve(true), 800))');
        $page->assertPresent('[data-form-modal]')->assertPathIs('/settings/people/invitations');
        expect((int) $page->script('() => document.querySelectorAll("[data-form-modal] [id$=-error]").length'))->toBeGreaterThan(0);
        // Closing with edits asks first; "Keep editing" stays, "Discard & close" leaves.
        $page->click('[data-modal-cancel]')->assertPresent('[data-confirm-dialog]')->assertSee('Keep editing');
        $page->click('[data-cancel-action]')->assertPresent('[data-form-modal]');
        $page->script('() => { document.querySelector("#invite-email").dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true })); return true; }');
        $page->assertPresent('[data-confirm-dialog]')->click('[data-confirm-action]')->assertMissing('[data-form-modal]');
        modalsWaitForPath($page, '/settings/people');
        expect($page->script('() => location.pathname'))->toBe('/settings/people');
        expect($count('invitations'))->toBe('0');
        modalsSettled($page);

        // Success closes the modal and People refreshes (the invitation count moves).
        $page->click('[data-header-action="primary"]')->assertPresent('[data-form-modal]');
        $page->type('#invite-email', 'new.person@example.test')->click('[data-form-submit]');
        $page->assertMissing('[data-form-modal]');
        modalsWaitForPath($page, '/settings/people');
        expect($page->script('() => location.pathname'))->toBe('/settings/people');
        expect($count('invitations'))->toBe('1');
        modalsSettled($page);

        // Opened directly, the URL shows People with the modal on top.
        $page->navigate('/settings/people/invitations')->assertPresent('[data-form-modal]')->assertSee('People');
        assertAccessible($page, 'the Invite member modal over People');
        $page->click('[data-modal-close]')->assertMissing('[data-form-modal]');
        modalsWaitForPath($page, '/settings/people');
        expect($page->script('() => location.pathname'))->toBe('/settings/people');

        // On a phone a small form modal is a bottom sheet: full width, its bottom on the viewport's bottom, rounded on top only.
        $page->resize(390, 844)->navigate('/settings/people')->click('[data-header-action="primary"]')->assertPresent('[data-form-modal]');
        $page->script('() => new Promise((resolve) => setTimeout(() => resolve(true), 600))');
        $sheet = $page->script('() => { const panel = document.querySelector("[data-form-modal]").closest(".im-modal-content"); const r = panel.getBoundingClientRect(); const s = getComputedStyle(panel); return { left: Math.round(r.left), right: Math.round(r.right), bottom: Math.round(r.bottom), viewport: window.innerHeight, clientWidth: panel.closest(".im-modal-container").clientWidth, topRadius: s.borderTopLeftRadius, bottomRadius: s.borderBottomLeftRadius, scrolls: document.documentElement.scrollWidth <= window.innerWidth }; }');
        expect([$sheet['left'], $sheet['right'], $sheet['bottom']])->toBe([0, $sheet['clientWidth'], $sheet['viewport']]);
        expect($sheet['topRadius'])->not->toBe('0px')->and($sheet['bottomRadius'])->toBe('0px')->and($sheet['scrolls'])->toBeTrue();
        assertAccessible($page, 'the Invite member bottom sheet on a phone');
        $page->click('[data-modal-close]')->assertMissing('[data-form-modal]');
        $page->resize(1440, 900)->navigate('/settings/people')->assertSee('Modal Member');
        assertAccessible($page, 'the People settings page with an invitation');

        // Change role is the same pattern, from the row menu.
        $page->click('[data-row]:has-text("Modal Member") [data-action="change-role"]')->assertPresent('[data-form-modal]')->assertSee('Change role for Modal Member');
        $page->click('[data-form-submit]')->assertMissing('[data-form-modal]')->assertNoJavaScriptErrors();
    } finally {
        putenv('APP_ENV='.$environment);
        app()['env'] = $environment;
    }
});

// The same <Modal> and <Dialog> used locally, with v-model:open (no server route): they open, close from their own controls, and the modal asks before discarding edits.
it('works locally with v-model:open: the same Modal and Dialog', function (): void {
    $environment = getenv('APP_ENV');
    try {
        putenv('APP_ENV=local');
        app()['env'] = 'local';
        config(['concierge.local_login' => FreshClone::localLogin('local')]);
        app()->getProvider(LocalAuthServiceProvider::class)->registerRoutes();
        app('router')->getRoutes()->refreshNameLookups();
        expect(app(Kernel::class)->call('migrate', ['--force' => true]))->toBe(0);
        expect(app(Kernel::class)->call('starter:first-owner', ['--no-interaction' => true]))->toBe(0);
        app('router')->middleware(['web', 'auth:web', 'concierge.active'])->get('/_test/local-modal', fn () => Inertia\Inertia::render('Workspace/Examples/LocalModal/Page', ['title' => 'Local modal']));
        $page = visit('/login')->click('[data-local-login] button')->assertPathIs('/@local-owner');
        $page->resize(1440, 900)->navigate('/_test/local-modal')->assertPresent('[data-open-local]');
        assertAccessible($page, 'the local modal example page');
        $page->click('[data-open-local]')->assertSee('A local modal')->assertSee('Local content.');
        $page->click('[data-local-done]')->assertDontSee('A local modal');
        // Edits make closing ask; the ask is a Dialog over the modal.
        $page->click('[data-open-local]')->assertSee('A local modal');
        $page->click('[data-make-dirty]')->click('[data-modal-close]')->assertPresent('[data-confirm-dialog]')->assertSee('Keep editing');
        $page->click('[data-cancel-action]')->assertSee('A local modal');
        $page->click('[data-modal-close]')->click('[data-confirm-action]')->assertDontSee('A local modal');
        // A disabled menu item shows not-allowed (it is not pointer-events: none) and still does nothing when clicked; a usable one shows the pointer.
        $page->click('[data-open-menu]')->assertPresent('[data-disabled-item]');
        $cursors = $page->script('() => [getComputedStyle(document.querySelector("[data-enabled-item]")).cursor, getComputedStyle(document.querySelector("[data-disabled-item]")).cursor, getComputedStyle(document.querySelector("[data-open-menu]")).cursor]');
        expect($cursors)->toBe(['pointer', 'not-allowed', 'pointer']);
        $page->script('() => { document.querySelector("[data-disabled-item]").click(); return true; }');
        expect((string) $page->script('() => document.querySelector("[data-picked]").textContent.trim()'))->toBe('0');
        $page->click('[data-enabled-item]');
        expect((string) $page->script('() => document.querySelector("[data-picked]").textContent.trim()'))->toBe('1');
        // A Dialog is a confirmation: static, and it closes from its own buttons.
        $page->click('[data-open-dialog]')->assertSee('Delete it?')->click('[data-confirm-dialog] button:has-text("Cancel")')->assertDontSee('Delete it?')->assertNoJavaScriptErrors();
    } finally {
        putenv('APP_ENV='.$environment);
        app()['env'] = $environment;
    }
});
