<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform identity
    |--------------------------------------------------------------------------
    |
    | Brief §16: "EdutrustPay" is a payments brand. Once the platform carries
    | hospitals, pharmacies and shops, the name describes one part of what it
    | does. The public fee-payment portal can keep it; the body console probably
    | should not. So the name is configuration, never a literal in a Blade file.
    |
    | Read these through the platform_name() / console_name() helpers.
    |
    */

    'name' => env('PLATFORM_NAME', 'EdutrustPay'),

    'console_name' => env('PLATFORM_CONSOLE_NAME', 'EdutrustPay'),

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | XAF (Central African CFA franc) is the statutory currency in Cameroon and
    | has no minor unit in practice. Amounts are still carried as decimal(18,2)
    | throughout, and as decimal *strings* on the wire — see the reporting
    | contract package for why floats are never used for money here.
    |
    */

    'currency' => env('PLATFORM_CURRENCY', 'XAF'),

    /*
    |--------------------------------------------------------------------------
    | The clock people read
    |--------------------------------------------------------------------------
    |
    | Times are stored in UTC and shown in this zone, through local_time().
    |
    */

    'timezone' => env('PLATFORM_TIMEZONE', 'Africa/Douala'),

    /*
    |--------------------------------------------------------------------------
    | The school year
    |--------------------------------------------------------------------------
    |
    | First and last month of each term, in the order of the school year, for
    | the statistics forms filled once a term or once a year. The year runs from
    | the first month of the first term to the last month of the last one. The
    | long holiday belongs to the third term, so that every month is in one.
    |
    */

    'school_terms' => [[9, 12], [1, 3], [4, 8]],

    /*
    |--------------------------------------------------------------------------
    | Default accent colour
    |--------------------------------------------------------------------------
    |
    | Used when a body has set none of its own, and by every operator page —
    | the operator is outside every body and so wears the platform's colour
    | rather than any one body's.
    |
    | A body's own accent overrides this at runtime through a CSS custom
    | property on the html element, so no rebuild is needed to add one.
    |
    */

    'accent' => env('PLATFORM_ACCENT', '#1f3a5f'),

    /*
    |--------------------------------------------------------------------------
    | The first operator account
    |--------------------------------------------------------------------------
    |
    | Read by PlatformSeeder when standing up a new deployment.
    |
    | Read through config so the seeder works whether or not the config is cached.
    |
    | A blank password means "generate one and print it once".
    |
    */

    'operator' => [
        'name' => env('OPERATOR_NAME', 'EdutrustPay Operator'),
        'email' => env('OPERATOR_EMAIL', 'operator@edutrustpay.test'),
        'password' => env('OPERATOR_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Each body's own address
    |--------------------------------------------------------------------------
    |
    | A body signs in at its own sub-address of `base` ("bamenda-health." +
    | base) or at its own domain. Empty `base` switches both off: every body
    | then signs in at /b/{name} on the main address. Live:
    | BODY_SUBDOMAINS=edutrustpay.innovakickstarter.com.
    |
    | The certificates are got by root scripts on the server (deploy/), which
    | write the names they cover into `covered_dir`. The console only sends
    | people to an address listed there, so nobody is sent to a page the
    | browser would refuse.
    |
    | `reserved_domains`: domains no body may claim as its own (the platform's).
    |
    */

    'hosts' => [
        'base' => strtolower(trim((string) env('BODY_SUBDOMAINS', ''))),
        'server_ip' => env('SERVER_IP', ''),
        'covered_dir' => env('HOSTS_COVERED_DIR', storage_path('app')),
        'reserved_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('RESERVED_DOMAINS', 'innovakickstarter.com'))))),
    ],


    /*
    | "How to use this page" on every console page (App\Support\PageHelp).
    | Off in the test suite, so a test that checks a button is absent is not
    | answered by the help text that names it; tests/Feature/PageHelpTest
    | turns it on and checks the help itself.
    */
    'page_help' => (bool) env('PAGE_HELP', true),

];
