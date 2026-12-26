<?php

namespace App\Support;

use App\Models\Body;
use Illuminate\Support\Facades\DB;

/**
 * What a body manages: schools, health facilities, or both.
 *
 * The superadmin says it when creating the body, and it decides the whole
 * console: its menu, its overview, its words, which institutions it may hold.
 * A body below inherits it unless it says otherwise. A body over both sectors
 * (an archdiocese above its education secretariat and its health service)
 * works in one PANEL at a time, Schools or Health, and every page then shows
 * only that panel's institutions and what they sent: the two are never added
 * up or listed together.
 */
final class Sector
{
    public const SCHOOLS = 'schools';

    public const HEALTH = 'health';

    public const BOTH = 'both';

    /** One owner's shops (branches), each on its own install (contract 1.11). */
    public const BUSINESS = 'business';

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::SCHOOLS => __('Schools'),
            self::HEALTH => __('Health facilities (hospitals, health centres, pharmacies)'),
            self::BOTH => __('Both, in separate panels'),
            self::BUSINESS => __('A business: one owner\'s shops or branches'),
        ];
    }

    /**
     * The institution types a sector or panel holds. A shop or other business
     * may sit under either; in a body over both it shows in the Schools panel.
     *
     * @return list<string>
     */
    public static function types(string $sector): array
    {
        $schools = [InstitutionType::PRIMARY, InstitutionType::SECONDARY, InstitutionType::HIGHER];

        return match ($sector) {
            self::HEALTH => [InstitutionType::HEALTH, InstitutionType::BUSINESS],
            self::BUSINESS => [InstitutionType::BUSINESS],
            self::BOTH => array_merge($schools, [InstitutionType::HEALTH, InstitutionType::BUSINESS]),
            default => array_merge($schools, [InstitutionType::BUSINESS]),
        };
    }

    /**
     * The accounting systems offered to a body of this sector, each with what
     * it is for; every one of them to the operator (null). A shop may stand
     * under a school body or a health service too.
     *
     * @return array<string, string>
     */
    public static function systems(?string $sector): array
    {
        $schools = ['edutrustshsm' => __('nursery to high school'), 'paxhitestbed' => __('higher education')];
        $systems = match ($sector) {
            self::BUSINESS => ['posinnova' => __('shops')],
            self::HEALTH => ['posinnova' => __('hospitals, pharmacies, shops')],
            self::SCHOOLS => $schools + ['posinnova' => __('shops')],
            default => $schools + ['posinnova' => __('hospitals, pharmacies, shops')],
        };

        return collect($systems)->map(fn (string $for, string $system) => $system.' — '.$for)->all();
    }

    /** The sector a body manages: its own, else the nearest body above it that says, else what it holds. */
    public static function ofBody(?Body $body): string
    {
        if ($body === null) {
            return self::SCHOOLS;
        }

        if ($body->sector) {
            return $body->sector;
        }

        $above = array_reverse(array_map('intval', array_filter(explode('/', (string) $body->path))));
        $said = DB::table('bodies')->whereIn('id', $above ?: [0])->whereNotNull('sector')->pluck('sector', 'id');

        foreach ($above as $id) {
            if (isset($said[$id])) {
                return $said[$id];
            }
        }

        return self::inferred($body);
    }

    /** What a body holds, for one that has not been told: as the console read it before sectors. */
    public static function inferred(Body $body): string
    {
        $types = DB::table('institutions')
            ->join('bodies', 'bodies.id', '=', 'institutions.body_id')
            ->where('bodies.path', 'like', $body->path.'%')
            ->distinct()->pluck('institutions.type');

        $health = $types->contains(InstitutionType::HEALTH);
        $schools = $types->contains(fn ($t) => InstitutionType::isSchool((string) $t));

        return match (true) {
            $health && $schools => self::BOTH,
            $health => self::HEALTH,
            default => self::SCHOOLS,
        };
    }

    /** The sector of the body this request works in. */
    public static function ofCurrentBody(): string
    {
        $body = BodyContext::isActive() ? BodyContext::currentBody() : null;

        if ($body === null) {
            return self::SCHOOLS;
        }

        $key = 'sector.of.'.$body->id;

        if (! app()->runningInConsole() && app()->bound($key)) {
            return app($key);
        }

        $sector = self::ofBody($body);

        // A person held to one institution has one panel, the one it is in.
        if ($sector === self::BOTH && ($only = auth()->user()?->institution_id)) {
            $sector = DB::table('institutions')->where('id', $only)->value('type') === InstitutionType::HEALTH ? self::HEALTH : self::SCHOOLS;
        }

        if (! app()->runningInConsole()) {
            app()->instance($key, $sector);
        }

        return $sector;
    }

    /**
     * The panel this request works in: the body's sector, or for a body over
     * both, the one chosen (Schools until Health is chosen).
     */
    public static function panel(): string
    {
        $sector = self::ofCurrentBody();

        if ($sector !== self::BOTH) {
            return $sector;
        }

        $chosen = app()->bound('session.store') && request()->hasSession() ? request()->session()->get(self::sessionKey()) : null;

        return in_array($chosen, [self::SCHOOLS, self::HEALTH], true) ? $chosen : self::SCHOOLS;
    }

    public static function sessionKey(): string
    {
        return 'sector.panel.'.(BodyContext::currentBody()?->id ?? 0);
    }

    /**
     * Go to the panel an institution of this type is in, so that its page opens
     * after it was added or its type was put right. One that either panel holds
     * leaves the reader where he is.
     */
    public static function openPanelOf(?string $type): void
    {
        if (self::hasPanels() && request()->hasSession() && ! in_array($type, self::types(self::panel()), true)) {
            request()->session()->put(self::sessionKey(), $type === InstitutionType::HEALTH ? self::HEALTH : self::SCHOOLS);
        }
    }

    /** Whether the body works across both sectors, so its pages need a panel switch. */
    public static function hasPanels(): bool
    {
        return self::ofCurrentBody() === self::BOTH;
    }

    /**
     * The institution types this request may see, or null when nothing needs
     * narrowing: only a body over both sectors is narrowed, to its panel. The
     * operator's own console has no panels: it lists every institution of the
     * platform, and must open each of them.
     *
     * @return list<string>|null
     */
    public static function panelTypes(): ?array
    {
        return ! BodyContext::isSuperAdmin() && self::hasPanels() ? self::types(self::panel()) : null;
    }

    public static function isHealth(): bool
    {
        return self::panel() === self::HEALTH;
    }

    public static function isSchools(): bool
    {
        return self::panel() === self::SCHOOLS;
    }

    /** A business body: an owner following his shops. */
    public static function isBusiness(): bool
    {
        return self::panel() === self::BUSINESS;
    }
}
