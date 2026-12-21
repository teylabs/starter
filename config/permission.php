<?php

$defaults = require dirname(__DIR__).'/vendor/spatie/laravel-permission/config/permission.php';
$defaults['teams'] = true;
$defaults['column_names']['team_foreign_key'] = 'workspace_id';
// The permission cache stays on spatie's default, the app's cache store (CACHE_STORE), so a request reads one cache entry instead of five
// permission and role queries. It holds the global roles and their permissions only; who holds a role in which workspace is read per person.
// Every write refreshes it: spatie's models and grants flush it, and concierge:sync-roles and kit:permissions:sync forget it when they finish
// (tests/PermissionCacheTest.php). A deployment with several servers needs a shared cache store (database or redis), as sessions already do.

return $defaults;
