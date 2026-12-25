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
 * keeps. The app's own redaction runs first, everywhere, on every entry and on every update to a stored one (a failed job's exception): query SQL keeps
 * no quoted literal, and off local, mail, notification, two-factor and no-store bodies go (redact()). The cache's, sessions', Telescope's own and
 * credential-naming SQL is never recorded.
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
        'secret_key', 'secretkey', 'qr_code', 'qr_svg', 'recovery_codes',
    ];

    private const string MASK = '********';

    /** Fortify's answers that are a two-factor secret (its key, its QR code, the recovery codes) or a password confirmation, under any prefix. */
    private const string SENSITIVE_URI = '#(?:^|/)(?:user/(?:two-factor-[a-z-]+|confirmed-two-factor-authentication|confirm-password|confirmed-password-status)|two-factor-challenge)(?:[/?\#]|$)#';

    /**
     * Telescope hides request parameters only at the exact top-level paths it is given, so this redacts the whole entry before it
     * is stored: secret keys at any depth, the same keys in any URL query (a redirect's OAuth state, a signed link), and every
     * session value, which keeps the session's keys only. A query's SQL, which Telescope stores with its bound values written in, keeps no quoted literal.
     * In every environment but local (staging included, where the kit's production filter redacts nothing), a mail keeps only its mailable, whether it was
     * queued and its recipient count, a notification its class, notifiable and channel (each with the signed-in user Telescope tags every entry with), and a request answered by Fortify's two-factor or password
     * confirmation routes, or with Cache-Control: no-store (as /me/security is), no body.
     */
    public static function redact(IncomingEntry $entry): IncomingEntry
    {
        $content = $entry->content;
        // An anonymous notifiable is tagged and named by its routes (an email address, a webhook URL): only that it was anonymous stays.
        $anonymous = fn (mixed $value): mixed => is_string($value) && str_starts_with($value, 'Anonymous:') ? 'Anonymous:'.self::MASK : $value;
        $entry->tags = array_values(array_unique(array_map($anonymous, $entry->tags)));
        if (isset($content['notifiable'])) {
            $content['notifiable'] = $anonymous($content['notifiable']);
        }
        if (is_array($content['session'] ?? null)) {
            $content['session'] = array_map(fn (): string => self::MASK, $content['session']);
        }
        if ($entry->type === EntryType::QUERY) {
            $content['sql'] = self::maskLiterals((string) ($content['sql'] ?? ''));
            if (is_array($content['bindings'] ?? null)) {
                $content['bindings'] = array_map(fn (mixed $binding): mixed => is_string($binding) ? self::MASK : $binding, $content['bindings']);
            }
        }
        if (! app()->environment('local')) {
            $content = match ($entry->type) {
                EntryType::MAIL => [
                    'mailable' => $content['mailable'] ?? null,
                    'queued' => $content['queued'] ?? null,
                    'recipients' => array_sum(array_map(fn (string $key): int => is_array($content[$key] ?? null) ? count($content[$key]) : 0, ['to', 'cc', 'bcc'])),
                ] + (isset($content['user']) ? ['user' => $content['user']] : []),
                EntryType::NOTIFICATION => array_intersect_key($content, array_flip(['notification', 'queued', 'notifiable', 'channel', 'user'])),
                EntryType::REQUEST => self::sensitiveResponse($content) ? array_merge($content, ['response' => self::MASK]) : $content,
                default => $content,
            };
        }
        $entry->content = self::redactValue($content);

        return $entry;
    }

    /**
     * Every quoted string literal in SQL, where Telescope writes a bound string, as the mask. Literals are read as standard SQL quotes them (PDO::quote on
     * PostgreSQL and SQLite): a quote is doubled, a backslash is an ordinary character. PostgreSQL's dollar-quoted constants are masked too. SQL with a quote left over, which another quoting would leave, or
     * that the pattern can't finish, is stored as the mask whole.
     */
    private static function maskLiterals(string $sql): string
    {
        $mask = "'".self::MASK."'";
        // PostgreSQL's dollar-quoted constants ($$…$$, $tag$…$tag$) first, then standard quotes.
        $masked = preg_replace(['/\$(|[A-Za-z_]\w*)\$.*?\$\1\$/s', "/'(?:[^']++|'')*+'/"], $mask, $sql);

        return $masked === null || str_contains(str_replace($mask, '', $masked), "'") ? self::MASK : $masked;
    }

    /** @param  array<array-key, mixed>  $content */
    private static function sensitiveResponse(array $content): bool
    {
        // Telescope stores each header's values joined into one string; a list is joined here too.
        $cacheControl = strtolower(implode(', ', (array) (array_change_key_case((array) ($content['response_headers'] ?? []))['cache-control'] ?? [])));

        return preg_match(self::SENSITIVE_URI, (string) parse_url((string) ($content['uri'] ?? ''), PHP_URL_PATH)) === 1 || str_contains($cacheControl, 'no-store');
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
        // A query naming a credential column or table (access_token, token_hash, client_secret, api_key, private_key, credentials, signature, email_otp)
        // is never kept, even masked: an unquoted value, or one the literal mask misses, would be stored with it. `otp` counts only as a whole part of a name.
        if ($entry->type === EntryType::QUERY && preg_match('/\b\w*(?:password|token|secret|recovery_code|api_?key|private_?key|credential|signature)\w*\b|\b(?:\w*_)?otp(?:_\w*)?\b/i', $sql) === 1) {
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
