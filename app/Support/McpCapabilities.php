<?php

namespace App\Support;

use Laravel\Mcp\Server\Tool;
use ReflectionClass;
use RuntimeException;
use Tey\Kit\Dashboard\ReadDashboard;
use Tey\Kit\Features\Core\Mcp\ServedBeside;
use Tey\Kit\Features\Core\Registry;
use Tey\Kit\Features\Mcp\WorkspaceServer;
use Tey\Kit\Features\Settings\Integrations\Mcp\ReadMailIdentity;
use Tey\Kit\Features\Settings\Integrations\Mcp\ReadSettings;
use Tey\Kit\Features\Settings\Integrations\Mcp\ReadSetup;
use Tey\Kit\Features\Settings\Integrations\Mcp\UpdateSettings;
use Tey\Kit\Search\SearchWorkspace;

/**
 * The MCP capability declaration (version 1, docs/schemas/mcp-capabilities.schema.json) committed as
 * docs/mcp-capabilities.json. Every path is a file in this checkout (the kit's under vendor/tey/kit) and every symbol
 * a function, class or const that file declares; McpCapabilitiesTest checks both and validates the schema.
 */
final class McpCapabilities
{
    public const PATH = 'docs/mcp-capabilities.json';

    public const SCHEMA = 'docs/schemas/mcp-capabilities.schema.json';

    private const KIT = 'vendor/tey/kit/src/Features/';

    private const SETTINGS_PAGE = 'resources/js/pages/Workspace/Settings/General/Page.vue';

    private const SETTINGS_CONTROLLER = self::KIT.'Settings/Http/SettingsController.php';

    private const MAIL_PAGE = 'resources/js/pages/Workspace/Settings/Email/Page.vue';

    private const MAIL_CONTROLLER = self::KIT.'Settings/Http/MailIdentityController.php';

    // The kit's dashboard page (0.17) has no `props` const to anchor on, so the dashboard read is anchored on its controller alone.
    private const SETUP_PAGE = 'resources/js/pages/Workspace/Settings/Setup/Page.vue';

    private const SETUP_CONTROLLER = self::KIT.'Settings/Http/SetupController.php';

    private const DASHBOARD_CONTROLLER = self::KIT.'SessionUi/Http/DashboardController.php';

    private const SEARCH_PAGE = 'resources/js/pages/Workspace/Search/Page.vue';

    private const SEARCH_CONTROLLER = self::KIT.'SessionUi/Http/SearchController.php';

    /** UI source file (each page and the kit controller that serves it) => the capabilities it reaches. */
    public const INVENTORY = [
        self::SETTINGS_PAGE => ['workspace.settings.read', 'workspace.settings.update'],
        self::SETTINGS_CONTROLLER => ['workspace.settings.read', 'workspace.settings.update'],
        self::MAIL_PAGE => ['workspace.mail_identity.read'],
        self::MAIL_CONTROLLER => ['workspace.mail_identity.read'],
        self::SETUP_PAGE => ['workspace.setup.read'],
        self::SETUP_CONTROLLER => ['workspace.setup.read'],
        self::DASHBOARD_CONTROLLER => ['workspace.dashboard.read'],
        self::SEARCH_PAGE => ['workspace.search.read'],
        self::SEARCH_CONTROLLER => ['workspace.search.read'],
    ];

    /** The parity tests: name => [path, what they cover on both transports]. */
    private const TESTS = [
        'session_settings' => ['tests/TransportTest.php', 'test_session_settings', ['success', 'authorization', 'retry', 'stale', 'audit', 'no_bypass', 'error', 'recovery']],
        'delegated_settings' => ['tests/McpTransportTest.php', 'test_delegated_settings', ['success', 'authorization', 'validation', 'retry', 'stale', 'audit', 'privacy', 'no_bypass', 'error', 'recovery']],
        'session_mail_identity' => ['tests/MailIdentityTest.php', 'test_session_mail_identity', ['success', 'authorization', 'no_bypass']],
        'session_setup' => ['tests/SetupTest.php', 'test_session_setup', ['success', 'authorization', 'no_bypass']],
        'session_dashboard' => ['tests/DashboardTest.php', 'test_session_dashboard', ['success', 'authorization', 'privacy', 'no_bypass']],
        'session_search' => ['tests/SearchTest.php', 'test_session_search', ['success', 'authorization', 'privacy', 'no_bypass', 'error']],
        'inertia_pages' => ['tests/InertiaTransportTest.php', 'test_inertia_session_pages_share_real_operations_and_fresh_navigation', ['success', 'authorization', 'validation', 'retry', 'stale', 'error']],
    ];

    /** Capability id => [kind, UI references, domain operation, MCP tool class, scope, tests, effects]. */
    private const CAPABILITIES = [
        'workspace.settings.read' => ['read', [[self::SETTINGS_PAGE, 'props'], [self::SETTINGS_CONTROLLER, 'show']], [self::KIT.'Settings/Operations/WorkspaceProfile.php', 'read'], ReadSettings::class, 'settings.read', ['session_settings', 'delegated_settings', 'inertia_pages'], ['returns the display name, timezone and version']],
        'workspace.settings.update' => ['write', [[self::SETTINGS_PAGE, 'props'], [self::SETTINGS_CONTROLLER, 'update']], [self::KIT.'Settings/Operations/WorkspaceProfile.php', 'update'], UpdateSettings::class, 'settings.write', ['session_settings', 'delegated_settings', 'inertia_pages'], ['writes the settings at the expected version', 'audits workspace.settings.updated once per intent key']],
        'workspace.mail_identity.read' => ['read', [[self::MAIL_PAGE, 'props'], [self::MAIL_CONTROLLER, 'show']], [self::KIT.'Settings/Mail/WorkspaceMailIdentity.php', 'read'], ReadMailIdentity::class, 'settings.read', ['session_mail_identity', 'delegated_settings'], ['returns the sender name, from mode and address, the custom domain\'s status and DNS records, and the reply-to']],
        'workspace.setup.read' => ['read', [[self::SETUP_PAGE, 'props'], [self::SETUP_CONTROLLER, 'show']], [self::KIT.'Settings/Setup/Setup.php', 'read'], ReadSetup::class, 'settings.write', ['session_setup', 'delegated_settings'], ['returns each setup row\'s state, detail and fix; the app\'s own rows only to an operator']],
        'workspace.dashboard.read' => ['read', [[self::DASHBOARD_CONTROLLER, 'show']], [self::KIT.'SessionUi/Dashboard/Widgets.php', 'resolve'], ReadDashboard::class, 'dashboard.read', ['session_dashboard', 'delegated_settings'], ['returns the workspace and the widgets the person may see, each gated by its own ability']],
        'workspace.search.read' => ['read', [[self::SEARCH_PAGE, 'props'], [self::SEARCH_CONTROLLER, 'index']], [self::KIT.'SessionUi/Search/Searches.php', 'run'], SearchWorkspace::class, 'search.read', ['session_search', 'delegated_settings'], ['returns each registered provider\'s results the person may see in the workspace, grouped, with partial when a provider failed']],
    ];

    /** @param  ?string  $committed  the committed declaration's JSON, whose recorded entries carry over; null reads docs/mcp-capabilities.json */
    public static function inventory(?string $committed = null): array
    {
        $served = [];
        foreach (app(Registry::class)->mcpTools() as $class) {
            $served[$class] = app($class);
        }
        $capabilities = [];
        foreach (self::CAPABILITIES as $id => [$kind, $ui, $domain, $class, $scope, $tests, $effects]) {
            /** @var Tool $tool */
            $tool = $served[$class] ?? throw new RuntimeException('Capability '.$id.' names a tool the server does not serve: '.$class.'.');
            $definition = $tool->toArray();
            $evidence = array_map(fn (string $test): array => ['path' => self::TESTS[$test][0], 'name' => self::TESTS[$test][1], 'covers' => self::TESTS[$test][2]], $tests);
            $inputs = self::inputs($definition['inputSchema']);
            $capabilities[] = [
                'id' => $id,
                'kind' => $kind,
                'ui' => array_map(fn (array $reference): array => ['path' => $reference[0], 'symbol' => $reference[1]], $ui),
                'domain' => ['path' => $domain[0], 'symbol' => $domain[1]],
                'mcp' => [
                    'status' => 'implemented',
                    'kind' => 'tool',
                    'name' => $definition['name'],
                    'entrypoint' => ['path' => self::path($class), 'symbol' => (new ReflectionClass($class))->getShortName()],
                    'scopes' => ['mcp:use', $scope],
                    'description' => $definition['description'],
                    'input_schema' => $definition['inputSchema'],
                ],
                'tests' => $evidence,
                'variants' => [[
                    'id' => 'default',
                    // The UI and MCP take the same canonical inputs, defaults and effects: they call one operation.
                    'ui' => ['options' => $inputs, 'defaults' => (object) [], 'effects' => $effects],
                    'mcp' => ['options' => $inputs, 'defaults' => (object) [], 'effects' => $effects, 'status' => 'implemented'],
                    'tests' => $evidence,
                ]],
            ];
        }
        // A tool served beside the workspace tools (kit's workspaces_list) describes the connection, not a capability any UI reaches.
        $unmapped = array_filter(array_diff(array_keys($served), array_column(self::CAPABILITIES, 3)), fn (string $class): bool => ! is_subclass_of($class, ServedBeside::class));
        if ($unmapped !== []) {
            throw new RuntimeException('MCP tools without a capability: '.implode(', ', $unmapped).'.');
        }
        $server = (new ReflectionClass(WorkspaceServer::class))->getDefaultProperties();

        return [
            'version' => 1,
            'inventory' => array_map(fn (string $path, array $ids): array => ['path' => $path, 'capabilities' => $ids, 'variants' => array_fill_keys($ids, ['default'])], array_keys(self::INVENTORY), self::INVENTORY),
            'capabilities' => [...$capabilities, ...self::recorded($committed, array_column($capabilities, 'id'))],
            'server' => [
                'name' => $server['name'],
                'version' => $server['version'],
                'transport' => 'streamable-http',
                'endpoint' => '/mcp/connections/{connection}',
                'entrypoint' => ['path' => self::path(WorkspaceServer::class), 'symbol' => 'WorkspaceServer'],
                'auth' => ['type' => 'oauth2', 'flow' => 'authorization_code_pkce', 'dynamic_client_registration' => false, 'binding' => 'one approved workspace connection per token'],
                'scopes' => app(Registry::class)->tokenScopes(),
            ],
        ];
    }

    public static function json(?string $committed = null): string
    {
        return json_encode(self::inventory($committed), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * The committed entries no served tool produces, kept as written so a rebuild never drops them: a gap recorded as `status: "missing"` (the
     * `generated.<unit>.<name>` entry standards:make writes for routes with no MCP tool yet) and a `uiOnly` exception. Rule 55 reads both.
     *
     * @param  list<string>  $built
     * @return list<array<string, mixed>>
     */
    private static function recorded(?string $committed, array $built): array
    {
        $committed ??= is_file(base_path(self::PATH)) ? (string) file_get_contents(base_path(self::PATH)) : '{}';
        $document = json_decode($committed, true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_filter((array) ($document['capabilities'] ?? []), fn (mixed $capability): bool => is_array($capability)
            && ! isset($capability['mcp']) && ! in_array($capability['id'] ?? null, $built, true)
            && (($capability['status'] ?? null) === 'missing' || isset($capability['uiOnly']))));
    }

    /** The canonical inputs of an operation, from its tool's input schema: name => "type, required|optional". */
    private static function inputs(array $schema): object
    {
        $required = $schema['required'] ?? [];
        $inputs = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $inputs[$name] = ((array) $property)['type'].', '.(in_array($name, $required, true) ? 'required' : 'optional');
        }

        return (object) $inputs;
    }

    /** A class's file, relative to the checkout. */
    private static function path(string $class): string
    {
        $file = (string) (new ReflectionClass($class))->getFileName();
        // TEMP: the kit is a symlinked path repo, so its real path is outside the checkout.
        $kit = (string) realpath(base_path('vendor/tey/kit'));
        if (str_starts_with($file, $kit.'/')) {
            return 'vendor/tey/kit/'.substr($file, strlen($kit) + 1);
        }

        return substr($file, strlen(base_path()) + 1);
    }
}
