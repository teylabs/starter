<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;
use Tey\Kit\Features\Workspaces\Operators;

/**
 * Telescope, on from day one. Only the app's operators (the kit's operators table, seeded with kit:operators:seed) open it: it shows
 * every workspace's requests, so workspace owners do not. Off production it records everything; in production only exceptions, failed requests and jobs,
 * scheduled tasks, slow queries (100 ms), warnings and up, and anything a monitored tag or TELESCOPE_LOG_EVERYTHING asks for. The cache's and Telescope's
 * own SQL is never recorded. telescope:prune keeps 48 hours (routes/console.php).
 */
class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    public function register(): void
    {
        $this->hideSensitiveRequestDetails();
        Telescope::filter(fn (IncomingEntry $entry): bool => self::keeps(self::redact($entry), ! $this->app->isProduction() || (bool) config('telescope.log_everything')));
    }

    /** Keys whose value is a secret wherever it sits: a nested JSON body, an OAuth token response, or a URL's query. */
    private const array SECRET_KEYS = [
        '_token', 'password', 'password_confirmation', 'current_password', 'token', 'access_token', 'refresh_token', 'id_token',
        'client_secret', 'secret', 'code', 'recovery_code', 'state', 'signature', 'api_key', 'two_factor_secret',
        'apikey', 'api-key', 'x-api-key', 'x-amz-signature', 'x-amz-credential', 'x-amz-security-token', 'remember_token',
        'secret_key', 'secretkey', 'qr_svg', 'recovery_codes',
    ];

    /** Fortify's answers that are the two-factor secret itself: its key, its QR code (an SVG that decodes to it) and the recovery codes, a bare list. */
    private const string SECRET_ROUTES = '#^/user/two-factor-(?:secret-key|qr-code|recovery-codes)(?:[/?]|$)#';

    /**
     * Telescope hides request parameters only at the exact top-level paths it is given, so this redacts the whole entry before it
     * is stored: secret keys at any depth, the same keys in any URL query (a redirect's OAuth state, a signed link), and every
     * session value, which keeps the session's keys only. A request keeps no response body when the answer is one of Fortify's two-factor secrets or was sent
     * with Cache-Control: no-store, as /me/security is (kit 0.189.1) while it carries the QR code, the key or the recovery codes.
     */
    public static function redact(IncomingEntry $entry): IncomingEntry
    {
        if ($entry->type === EntryType::REQUEST && (preg_match(self::SECRET_ROUTES, (string) ($entry->content['uri'] ?? '')) === 1
            || str_contains(strtolower((string) ($entry->content['response_headers']['cache-control'] ?? '')), 'no-store'))) {
            $entry->content['response'] = 'Purged By Telescope';
        }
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

    /** Whether Telescope stores an entry; everything is true where every entry is recorded, except the cache's and Telescope's own SQL. */
    public static function keeps(IncomingEntry $entry, bool $everything): bool
    {
        $sql = (string) ($entry->content['sql'] ?? '');
        if ($entry->type === EntryType::QUERY && preg_match('/\b(?:from|into|update)\s+"?(?:cache|cache_locks|sessions|telescope_\w+)"?(?=[\s(;]|$)/i', $sql) === 1) {
            return false;
        }
        // Telescope writes the bound values into the stored SQL, so a query naming a credential column is never kept.
        if ($entry->type === EntryType::QUERY && preg_match('/\b"?(?:password|remember_token|two_factor_secret|two_factor_recovery_codes|token)"?\b/i', $sql) === 1) {
            return false;
        }

        return $everything
            || $entry->isReportableException()
            || $entry->isFailedRequest()
            || ($entry->type === EntryType::REQUEST && ($entry->content['response_status'] ?? 200) >= 400)
            || $entry->isFailedJob()
            || $entry->isScheduledTask()
            || $entry->isSlowQuery()
            || $entry->type === EntryType::LOG
            || $entry->hasMonitoredTag();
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
