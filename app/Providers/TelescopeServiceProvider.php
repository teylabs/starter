<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;
use Tey\Kit\Features\Workspaces\Operators;
use Tey\Kit\Telescope\ProductionFilter;

/**
 * Telescope, on from day one. Only the app's operators (the kit's operators table, seeded with kit:operators:seed) open it: it shows
 * every workspace's requests, so workspace owners do not. Off production it records everything. In production the kit's ProductionFilter decides (tey/kit
 * docs/deploy.md): reportable exceptions, 5xx requests, slow queries (100 ms) and warnings and up for everyone, the rest of a signed-in request's or
 * background work's entries, anything a monitored tag or TELESCOPE_LOG_EVERYTHING asks for, and nothing else from a guest; it redacts each entry it
 * keeps. The app's own redaction runs first, everywhere, on every entry and on every update to a stored one (a failed job's exception), and the cache's,
 * sessions', Telescope's own and credential-naming SQL is never recorded. Query SQL is otherwise stored with its bound values: neither redaction reads it.
 * telescope:prune keeps 48 hours (routes/console.php).
 */
class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    public function register(): void
    {
        $this->hideSensitiveRequestDetails();
        // Telescope keeps an entry only when every filter passes it: the app's redaction and SQL drops first, then the kit's production filter.
        Telescope::filter(fn (IncomingEntry $entry): bool => self::keeps(self::redact($entry)));
        // Updates to an entry already stored (a failed job's exception) pass no filter, so the same redaction runs on them before each batch is stored.
        Telescope::filterBatch(function (): bool {
            foreach (Telescope::$updatesQueue as $update) {
                $update->changes = self::redactValue($update->changes);
            }

            return true;
        });
        ProductionFilter::register();
    }

    /** Keys whose value is a secret wherever it sits: a nested JSON body, an OAuth token response, or a URL's query. */
    private const array SECRET_KEYS = [
        '_token', 'password', 'password_confirmation', 'current_password', 'token', 'access_token', 'refresh_token', 'id_token',
        'client_secret', 'secret', 'code', 'recovery_code', 'state', 'signature', 'api_key', 'two_factor_secret',
        'apikey', 'api-key', 'x-api-key', 'x-amz-signature', 'x-amz-credential', 'x-amz-security-token', 'remember_token',
    ];

    /**
     * Telescope hides request parameters only at the exact top-level paths it is given, so this redacts the whole entry before it
     * is stored: secret keys at any depth, the same keys in any URL query (a redirect's OAuth state, a signed link), and every
     * session value, which keeps the session's keys only.
     */
    public static function redact(IncomingEntry $entry): IncomingEntry
    {
        if (is_array($entry->content['session'] ?? null)) {
            $entry->content['session'] = array_map(fn (): string => '********', $entry->content['session']);
        }
        $entry->content = self::redactValue($entry->content);

        return $entry;
    }

    private static function redactValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (in_array($trimmed[0] ?? '', ['{', '['], true) && in_array(substr($trimmed, -1), ['}', ']'], true)) {
                $decoded = json_decode($trimmed, true);

                return is_array($decoded) ? (string) json_encode(self::redactValue($decoded)) : '[unreadable JSON, not stored]';
            }
            $keys = implode('|', array_map(fn (string $key): string => preg_quote($key, '/'), self::SECRET_KEYS));
            $value = (string) preg_replace('/((?:%3F|%26)(?:'.$keys.')%3D)(?:(?!%26)[^&#\s"\'])*/i', '$1********', $value);

            return (string) preg_replace('/((?:[?&]|&amp;)(?:'.$keys.')=)[^&#\s"\']*/i', '$1********', $value);
        }
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true) && $item !== null ? '********' : self::redactValue($item);
        }

        return $value;
    }

    /** Whether the app lets Telescope store an entry: anything but the cache's, sessions' and Telescope's own SQL and SQL naming a credential column. */
    public static function keeps(IncomingEntry $entry): bool
    {
        $sql = (string) ($entry->content['sql'] ?? '');
        if ($entry->type === EntryType::QUERY && preg_match('/\b(?:from|into|update)\s+"?(?:cache|cache_locks|sessions|telescope_\w+)"?(?=[\s(;]|$)/i', $sql) === 1) {
            return false;
        }
        // Telescope writes the bound values into the stored SQL, so a query naming a credential column is never kept.
        if ($entry->type === EntryType::QUERY && preg_match('/\b"?(?:password|remember_token|two_factor_secret|two_factor_recovery_codes|token)"?\b/i', $sql) === 1) {
            return false;
        }

        return true;
    }

    protected function hideSensitiveRequestDetails(): void
    {
        Telescope::hideRequestParameters(['_token', 'password', 'password_confirmation', 'current_password', 'token', 'code', 'recovery_code']);
        Telescope::hideRequestHeaders(['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-csrf-token', 'x-xsrf-token']);
    }

    protected function gate(): void
    {
        Gate::define('viewTelescope', fn ($user = null): bool => Operators::allows($user));
    }
}
