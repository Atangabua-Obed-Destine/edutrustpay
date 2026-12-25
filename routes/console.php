<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| Requires a cron entry calling `php artisan schedule:run` every minute.
|
| NOTE for whoever deploys this: posinnova wraps its entire schedule in
| `if ($env === 'live')`, which means nothing runs in any other environment and
| nobody finds out. Do not copy that idea here. The sweep is the only thing on
| the platform triggered by an ABSENCE of data — if it silently stops, the
| console keeps showing the last known position and every institution looks
| fine. `withoutOverlapping` and `onFailure` are there so a stuck run is visible
| rather than merely absent.
|
*/

// Reports are accepted instantly and processed here, so a school on a phone
// hotspot is not kept waiting. Exits when the queue is empty.
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('edutrustpay:sweep')
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error(
            'The EdutrustPay staleness sweep failed. Until it runs, no not_reporting findings will be '
            .'raised and silent institutions will not appear on the console.'
        );
    });

/*
| Each body's own address, for the root scripts on the server (deploy/):
| they read these to know which names to get certificates for. One name per
| line, nothing else, so a script can trust what it reads.
*/
\Illuminate\Support\Facades\Artisan::command('console:subdomains', function () {
    if (! \App\Support\BodyHost::enabled()) {
        return;
    }
    \App\Models\Body::query()->where('is_active', true)->whereNotNull('subdomain')->orderBy('subdomain')->pluck('subdomain')
        ->filter(fn ($l) => \App\Support\BodyHost::validLabel($l))
        ->each(fn ($l) => $this->line($l.'.'.\App\Support\BodyHost::base()));
})->purpose('List the bodies\' own sub-addresses, for the certificate script');

\Illuminate\Support\Facades\Artisan::command('console:domains', function () {
    if (! \App\Support\BodyHost::enabled()) {
        return;
    }
    \App\Models\Body::query()->where('is_active', true)->whereNotNull('custom_domain')->orderBy('custom_domain')->pluck('custom_domain')
        ->filter(fn ($d) => \App\Support\BodyHost::normalizeDomain($d) === $d)
        ->each(fn ($d) => $this->line($d.' www.'.$d));
})->purpose('List the bodies\' own domains ("domain www.domain"), for the certificate script');
