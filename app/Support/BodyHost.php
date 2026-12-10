<?php

namespace App\Support;

use App\Models\Body;
use Illuminate\Http\Request;

/**
 * Which body an address belongs to, and the addresses a body has.
 *
 * A body's people sign in at its own sub-address of the console
 * ("bamenda-health.edutrustpay.innovakickstarter.com") or at its own domain,
 * and see a sign-in page in its name. On the main address it is /b/{name}.
 *
 * The body is read from the request's host, never from a header a client can
 * set freely: the console trusts no proxy, so X-Forwarded-Host is ignored,
 * and nginx only sends this app the names it serves. The resolution is kept
 * on the request, so a page asks the database once.
 */
final class BodyHost
{
    /** Sub-addresses no body may take. */
    public const RESERVED = [
        'www', 'admin', 'api', 'app', 'mail', 'smtp', 'imap', 'pop', 'ftp', 'ns1', 'ns2', 'login', 'console',
        'static', 'assets', 'cdn', 'status', 'help', 'support', 'docs', 'blog', 'dev', 'test', 'staging', 'demo',
        'pos', 'install', 'body', 'b', 'webmail', 'autodiscover', 'cpanel',
    ];

    private const ATTRIBUTE = 'etp_host_body';

    /** @var array<string, list<string>> */
    private static array $covered = [];

    public static function base(): string
    {
        return (string) config('platform.hosts.base', '');
    }

    /** Whether bodies have addresses of their own here at all. */
    public static function enabled(): bool
    {
        return self::base() !== '';
    }

    public static function mainHost(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    /** The sub-address label in a host ("bamenda-health"), or null when the host is not one. */
    public static function labelOf(string $host): ?string
    {
        $base = self::base();
        $host = strtolower($host);

        if ($base === '' || ! str_ends_with($host, '.'.$base)) {
            return null;
        }

        $label = substr($host, 0, -strlen('.'.$base));

        return $label === '' || $label === 'www' || str_contains($label, '.') ? null : $label;
    }

    /** The console's own names: its main address, its base, any sub-address, and a developer's machine. */
    public static function isPlatformHost(string $host): bool
    {
        $host = strtolower($host);

        return in_array($host, [self::mainHost(), self::base(), 'localhost', '127.0.0.1'], true)
            || self::labelOf($host) !== null;
    }

    /**
     * The body whose address this request came in on: by its sub-address, or
     * by its own domain (with or without www.). Null on the main address, and
     * for a body that is switched off.
     */
    public static function body(Request $request): ?Body
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            return $request->attributes->get(self::ATTRIBUTE);
        }

        $body = null;

        if (self::enabled()) {
            $host = strtolower($request->getHost());
            $label = self::labelOf($host);

            if ($label !== null) {
                $body = Body::query()->where('subdomain', $label)->where('is_active', true)->first();
            } elseif (! self::isPlatformHost($host)) {
                $body = self::byDomain($host);
            }
        }

        $request->attributes->set(self::ATTRIBUTE, $body);

        return $body;
    }

    /** The body that owns a domain, written with or without www. */
    public static function byDomain(string $host): ?Body
    {
        $host = strtolower($host);
        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        return Body::query()->whereIn('custom_domain', array_unique([$host, $bare]))->where('is_active', true)->first();
    }

    /** A body by the name in /b/{name}: its sub-address label, else its slug. Active bodies only. */
    public static function byName(string $name): ?Body
    {
        $name = strtolower($name);

        return Body::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('subdomain', $name)->orWhere('slug', $name))
            ->orderByRaw('subdomain = ? desc', [$name])
            ->first();
    }

    /** "bamenda-health.edutrustpay.innovakickstarter.com", or null. */
    public static function subdomainHost(Body $body): ?string
    {
        return self::enabled() && $body->subdomain ? $body->subdomain.'.'.self::base() : null;
    }

    /**
     * Where the body's own address is ready to open over https: its own
     * domain once its certificate is in, else its sub-address once covered.
     */
    public static function ownUrl(Body $body): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        if ($body->custom_domain && self::isCovered('domains', $body->custom_domain)) {
            return 'https://'.$body->custom_domain;
        }

        $sub = self::subdomainHost($body);

        return $sub && self::isCovered('subdomains', $sub) ? 'https://'.$sub : null;
    }

    /** The body's sign-in page: on its own address when ready, else /b/{name} on the main address. */
    public static function loginUrl(Body $body): string
    {
        $own = self::ownUrl($body);

        return $own ? $own.'/login' : rtrim((string) config('app.url'), '/').'/b/'.($body->subdomain ?: $body->slug);
    }

    /** Whether the server's certificate covers a name. $kind: subdomains | domains. */
    public static function isCovered(string $kind, string $name): bool
    {
        if (! isset(self::$covered[$kind])) {
            $file = rtrim((string) config('platform.hosts.covered_dir'), '/\\').DIRECTORY_SEPARATOR.$kind.'_covered.txt';
            self::$covered[$kind] = is_readable($file)
                ? array_values(array_filter(array_map(fn ($l) => strtolower(trim($l)), file($file) ?: [])))
                : [];
        }

        return in_array(strtolower($name), self::$covered[$kind], true);
    }

    /**
     * Where the server has got with a body's own domain, from the root
     * script's report: ['state' => live|dns|failed, 'at' => time, 'note' => text], or null.
     *
     * @return array{state: string, at: string, note: string}|null
     */
    public static function domainState(string $domain): ?array
    {
        $file = rtrim((string) config('platform.hosts.covered_dir'), '/\\').DIRECTORY_SEPARATOR.'domains_state.txt';

        foreach (is_readable($file) ? (file($file) ?: []) : [] as $line) {
            $parts = explode("\t", rtrim($line, "\r\n"));
            if (strtolower($parts[0]) === strtolower($domain)) {
                return ['state' => $parts[1] ?? '', 'at' => $parts[2] ?? '', 'note' => $parts[3] ?? ''];
            }
        }

        return null;
    }

    /** Forget what was read from the server's files (tests, and a long-running worker). */
    public static function flush(): void
    {
        self::$covered = [];
    }

    /** Whether a sub-address label may be given to a body: 3 to 40 letters, digits and hyphens, not reserved. */
    public static function validLabel(string $label): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38})[a-z0-9]$/', $label) === 1
            && ! str_contains($label, '--')
            && ! in_array($label, self::RESERVED, true);
    }

    /** A free label made from a body's name or slug: "archdiocese-of-bamenda-health-services" stays readable but short. */
    public static function suggest(string $from, ?int $ignoreBodyId = null): ?string
    {
        $label = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9-]/', '-', strtolower(\Illuminate\Support\Str::ascii($from)))), '-');
        $label = trim(substr($label, 0, 36), '-');

        if (strlen($label) < 3) {
            return null;
        }

        for ($i = 1; $i < 50; $i++) {
            $try = $i === 1 ? $label : $label.'-'.$i;
            $taken = Body::query()->where('subdomain', $try)->when($ignoreBodyId, fn ($q) => $q->where('id', '!=', $ignoreBodyId))->exists();
            if (self::validLabel($try) && ! $taken) {
                return $try;
            }
        }

        return null;
    }

    /**
     * A domain as typed ("https://www.Diocese.org/home") made plain
     * ("diocese.org"), or null when it is not one a body may use: an address,
     * a bare word, an IP, or one of the platform's own.
     */
    public static function normalizeDomain(?string $input): ?string
    {
        $d = strtolower(trim((string) $input));
        $d = preg_replace('#^[a-z]+://#', '', $d);
        $d = preg_replace('#[/?\#].*$#', '', $d);
        $d = preg_replace('#:\d+$#', '', $d);
        $d = rtrim($d, '.');

        if (str_starts_with($d, 'www.')) {
            $d = substr($d, 4);
        }

        if ($d === '' || strlen($d) > 190 || filter_var($d, FILTER_VALIDATE_IP)) {
            return null;
        }

        if (preg_match('/^(?=.{4,190}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) !== 1) {
            return null;
        }

        $own = array_filter(array_merge([self::mainHost(), self::base()], (array) config('platform.hosts.reserved_domains', [])));
        foreach ($own as $platform) {
            $platform = strtolower($platform);
            if ($d === $platform || str_ends_with($d, '.'.$platform)) {
                return null;
            }
        }

        return $d;
    }

    /** Whether a name points at this server, by its A records. */
    public static function pointsHere(string $name): bool
    {
        $ip = (string) config('platform.hosts.server_ip');
        $found = $ip !== '' ? @gethostbynamel($name) : false;

        return is_array($found) && in_array($ip, $found, true);
    }
}
