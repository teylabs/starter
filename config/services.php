<?php

// Only the entries the starter changes; Laravel merges these over its own config/services.php.
return [
    // Laravel Cloud's Resend integration injects RESEND_API_KEY; RESEND_KEY (Laravel's own name) still works for Forge and older .env files.
    'resend' => [
        'key' => env('RESEND_API_KEY', env('RESEND_KEY')),
    ],
];
