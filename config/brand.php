<?php

// The app's brand, read by tey/kit as `kit.brand` (the product's name is APP_NAME). Same keys and nesting as the kit's stub,
// vendor/tey/kit/resources/stubs/brand.php, which lists every key with its default.
//
// This file is the only brand source: a key left out uses the kit's default, and KIT_BRAND_* env is ignored (since tey/kit 0.17;
// php artisan kit:brand:migrate lists any that is left). Colours are a #rgb or #rrggbb; null means "use the theme"; an empty string is refused.
//
// The template sets `header`, `credit_org` and the operator (below) as its own; every other line below is the kit's default, the stand-in an app
// replaces with its own before it deploys (php artisan kit:preflight and /up refuse these in production; kit's Brand::placeholders() lists what is
// left). Nothing refuses the template's own values: a fork replaces them itself. Uncomment a key to set it, commit this file, and keep brand values
// out of .env (the operator's four, below, are the exception). `php artisan kit:brand` then makes the favicons, touch icon, mail mark
// and social image from the logomark and accent.
return [
    // 'logomark' => '/logomark.svg',
    // The default accent is a neutral zinc. A brand may also set its companions (each #rrggbb): accent_foreground (text on the
    // accent), accent_strong (the accent as links and focus on white: 4.5:1), accent_dark (fills in dark mode), and
    // 'style' => 'fill'|'mono' (mono: an ink header and primary buttons, the accent only a highlight).
    // 'accent' => '#52525b',
    // The one key the template sets. The app's bar is near-black in light and dark (`--shell-bar` in resources/css/app.css), so the header role is ink:
    // the kit then gives what sits on the bar (the search field, its edge and placeholder, the phone search button, hover washes and the focus ring) the
    // bar's own colours instead of the page's. An app with a light bar removes this line and sets `--shell-bar` to match.
    'header' => 'ink',
    // To compare variants side by side in a LOCAL environment, name them here and open any page with ?brand=<name> (?brand= clears
    // it); the switch is ignored everywhere else.
    // 'presets' => ['example' => ['accent' => '#2563eb', 'accent_foreground' => '#ffffff', 'accent_strong' => '#1d4ed8', 'accent_dark' => '#60a5fa']],

    // The four address roles: updates@ is the From of system mail, support@ its Reply-To and the help link, hello@ general contact,
    // privacy@ data requests (left out of a private app).
    // 'hello_email' => 'hello@example.com',
    // 'privacy_email' => 'privacy@example.com',
    // 'mail_from_address' => 'updates@example.com',

    // The operator every kit mail names in its footer (tey/kit 0.190): its legal name, its postal address, and a support contact, `support_email` or else
    // `support_url`. The kit has no defaults for them, and in production every kit mail but one the reader asked for (a password reset, an address check) is
    // refused until all three are set; `php artisan kit:preflight` names each missing one. The template names Tey Labs, its operator, and support@ at the
    // host APP_URL serves (less a leading www.), unless BRAND_SUPPORT_URL is set. Env overrides each (BRAND_*, never KIT_BRAND_*, which the kit ignores), and an empty variable keeps the
    // default. The address is fixed when the config is cached, and preflight refuses a localhost, IP or platform-domain one: set BRAND_SUPPORT_EMAIL
    // there. An app replaces these with its own operator (preflight cannot tell Tey Labs from it); the mail credit must contain the legal name.
    // A private app sets 'private' => true below instead.
    'legal_name' => env('BRAND_LEGAL_NAME') ?: 'Tey Labs Inc.',
    'postal_address' => env('BRAND_POSTAL_ADDRESS') ?: '42 Carden St, Guelph, ON N1H 3A2, Canada',
    'support_email' => env('BRAND_SUPPORT_EMAIL') ?: (env('BRAND_SUPPORT_URL') ? null : 'support@'.preg_replace('/^www\./', '', strtolower((string) (parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost')))),
    'support_url' => env('BRAND_SUPPORT_URL') ?: null,
    // 'terms_url' => '/terms',
    // 'privacy_url' => '/privacy',

    // The web footer's credit line: "Built by Tey Labs Inc.". The kit has no default credit_org, so it is set here. A client build overrides these. 'copyright' => false drops the "© {year}"
    // before the identity.
    // 'credit_verb' => 'Built',
    'credit_org' => 'Tey Labs Inc.',
    // 'copyright' => true,
    // 'credit_for' => null,

    // A private app (an internal tool or a client's own workspace) has no public legal entity: with this on, the legal name, postal
    // address, Terms and Privacy are left out of the web and mail footers, and `php artisan kit:brand` does not ask for them. A part
    // left empty is omitted either way.
    // 'private' => false,
];
