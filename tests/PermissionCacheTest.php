<?php

use App\Models\User;
use Illuminate\Cache\FileStore;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\PermissionRegistrar;
use Tey\Concierge\Support\Roles;
use Tey\Kit\Features\Core\Registry;
use Tey\Kit\Features\Workspaces\TenantBoundary;

// config/permission.php keeps spatie's permission cache on the app's cache store (issue #122), so a cached permission set outlives the
// request: every role or permission write must refresh it, and a role's grant must still only count in the workspaces where the person holds it.
test('role and permission writes refresh the cached permissions, per workspace', function () {
    require dirname(__DIR__).'/database/fixture.php';
    $holds = fn (int $user, int $workspace, string $permission): bool => app(TenantBoundary::class)
        ->run($workspace, fn (): bool => User::findOrFail($user)->hasPermissionTo($permission));

    // Loaded once into the cache: the viewer can't write settings, and the owner can, each in their own workspace.
    expect($holds(3, 1, 'workspace.settings.update'))->toBeFalse();
    expect($holds(2, 2, 'workspace.settings.update'))->toBeTrue();

    // A grant made through spatie is seen by the next check, in the viewer's workspace only.
    Roles::find('viewer')->givePermissionTo('workspace.settings.update');
    expect($holds(3, 1, 'workspace.settings.update'))->toBeTrue();
    expect($holds(3, 2, 'workspace.settings.update'))->toBeFalse();
    Roles::find('viewer')->revokePermissionTo('workspace.settings.update');
    expect($holds(3, 1, 'workspace.settings.update'))->toBeFalse();

    // kit:permissions:sync grants on the pivot directly and must refresh the cache as well: the permission already exists and is cached ungranted.
    app(PermissionRegistrar::class)->getPermissionClass()::create(['name' => 'workspace.exports.run', 'guard_name' => Roles::guard()]);
    expect($holds(3, 1, 'workspace.exports.run'))->toBeFalse();
    app(Registry::class)->permission('workspace.exports.run', ['viewer']);
    expect(Artisan::call('kit:permissions:sync', ['--no-interaction' => true]))->toBe(0);
    expect($holds(3, 1, 'workspace.exports.run'))->toBeTrue();
    expect($holds(1, 1, 'workspace.exports.run'))->toBeFalse();
});
test('the permission cache lives on the app cache store', function () {
    // The tests run on the array store, so pick another to tell the two apart: the registrar must follow cache.default, not pin its own store.
    config(['cache.default' => 'file']);
    app()->forgetInstance(PermissionRegistrar::class);

    expect(app(PermissionRegistrar::class)->getCacheStore())->toBeInstanceOf(FileStore::class);
});
