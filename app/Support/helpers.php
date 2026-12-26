<?php

/**
 * Global helpers, autoloaded via composer's `files` entry.
 *
 * Mirrors edutrustshsm's app/Support/helpers.php convention. Every helper is
 * wrapped in a function_exists() guard so the file stays safe to autoload even
 * if a name later collides with a framework or package helper.
 */

if (! function_exists('platform_name')) {
    /**
     * The platform's display name.
     *
     * Brief §16: EdutrustPay is a payments brand, and the console will outgrow it
     * once it carries hospitals, pharmacies and shops. The name must therefore
     * never be hard-coded into a UI string — read it from here instead.
     */
    function platform_name(): string
    {
        return config('platform.name');
    }
}

if (! function_exists('console_name')) {
    /**
     * The body-facing console's display name, which is deliberately allowed to
     * differ from the platform name (see platform_name() above).
     */
    function console_name(): string
    {
        return config('platform.console_name');
    }
}

if (! function_exists('ohada_group_name')) {
    /**
     * A safe description of an account group: its OHADA class, nothing finer.
     *
     * This used to print the textbook SYSCOHADA name for each group, and on real
     * data that was false. PAX HIGHER INSTITUTE posts tuition to 711 and subsidies
     * to 73, so tuition read as "Subsidies and grants" and subsidies as "Change in
     * stock". edutrustshsm posts tuition to 701. The same two digits mean different
     * things at different schools, so only the school can name its accounts.
     */
    function ohada_group_name(string $group): string
    {
        static $classes = [
            '1' => 'Capital and long-term resources',
            '2' => 'Fixed assets',
            '3' => 'Stocks',
            '4' => 'Third parties',
            '5' => 'Treasury',
            '6' => 'Expenditure',
            '7' => 'Income',
            '8' => 'Other charges and income',
            '9' => 'Analytical accounts',
        ];

        return __($classes[mb_substr($group, 0, 1)] ?? 'Unclassified');
    }
}

if (! function_exists('share_number')) {
    /**
     * A share (0.996) as the number written before its % sign.
     *
     * Rounding must not turn nearly all into all, nor a little into nothing:
     * 99.6% is not 100%, 0.3% is not 0%, and 100.4% of a budget is not 100%.
     * One decimal more is given there, and where that would still say 0 or 100,
     * the nearest number that does not.
     */
    function share_number(float|int|string|null $share, int $decimals = 0): int|float
    {
        $percent = round((float) $share * 100, 8);
        $shown = round($percent, $decimals);

        foreach ([0, 100] as $edge) {
            if ($percent != $edge && $shown == $edge) {
                $finer = max(1, $decimals);
                $shown = round($percent, $finer);
                $shown = $shown == $edge ? round($edge + ($percent > $edge ? 1 : -1) / 10 ** $finer, $finer) : $shown;
            }
        }

        return $shown == (int) $shown ? (int) $shown : $shown;
    }
}

if (! function_exists('share_decimals')) {
    /** How many decimals two shares need side by side, so that two that differ do not read the same. */
    function share_decimals(float|int|string|null $before, float|int|string|null $after): int
    {
        return $before !== null && $after !== null && (float) $before !== (float) $after && share_number($before, 1) === share_number($after, 1) ? 2 : 1;
    }
}

if (! function_exists('money_text')) {
    /**
     * An amount as a reader would write it in a sentence: "1 155 341".
     */
    function money_text(string|int|float|null $value): string
    {
        return number_format((float) $value, 0, '.', ' ');
    }
}

if (! function_exists('institution_words')) {
    /**
     * What to call the institutions in view: "schools" when they are all
     * schools, "health facilities" when they are all health facilities, and
     * "institutions" for a mix. Read through the body scope, once a request.
     *
     * @return array{one: string, many: string}
     */
    function institution_words(): array
    {
        // Remembered for one web request only: a queue worker or a command
        // serves many bodies in one process, and must look each time.
        if (! app()->runningInConsole() && app()->bound('institution.words')) {
            return app('institution.words');
        }

        // In a body's console the words follow what it manages, not a guess.
        if (\App\Support\BodyContext::isActive() && \App\Support\BodyContext::currentBody()) {
            $words = institution_words_for(match (\App\Support\Sector::panel()) {
                \App\Support\Sector::HEALTH => \EdutrustPay\Contract\Capability::HEALTH_TYPE,
                \App\Support\Sector::BUSINESS => \App\Support\InstitutionType::BUSINESS,
                default => 'school',
            });

            if (! app()->runningInConsole()) {
                app()->instance('institution.words', $words);
            }

            return $words;
        }

        try {
            $types = collect(\App\Models\Institution::query()->distinct()->pluck('type'));
        } catch (\Throwable) {
            // No database to ask (a unit test, an early boot): say "schools", as before.
            return institution_words_for('school');
        }

        $words = match (true) {
            $types->isEmpty() || $types->every(fn ($t) => \App\Support\InstitutionType::isSchool((string) $t)) => institution_words_for('school'),
            $types->every(fn ($t) => $t === \EdutrustPay\Contract\Capability::HEALTH_TYPE) => institution_words_for(\EdutrustPay\Contract\Capability::HEALTH_TYPE),
            default => institution_words_for(null),
        };

        if (! app()->runningInConsole()) {
            app()->instance('institution.words', $words);
        }

        return $words;
    }
}

if (! function_exists('institution_words_for')) {
    /**
     * What to call one institution of a type: a school, a health facility, or
     * (for a mix, or an unknown type) an institution. "a_one" carries the right
     * article, so ":a_one" reads "a school" or "an institution".
     *
     * @return array{one: string, many: string, a_one: string}
     */
    function institution_words_for(?string $type): array
    {
        return match (true) {
            $type === 'school' || ($type !== null && \App\Support\InstitutionType::isSchool($type)) => ['one' => __('school'), 'many' => __('schools'), 'a_one' => __('a school')],
            $type === \EdutrustPay\Contract\Capability::HEALTH_TYPE => ['one' => __('health facility'), 'many' => __('health facilities'), 'a_one' => __('a health facility')],
            // A business body's institutions are one owner's shops: branches.
            $type === \App\Support\InstitutionType::BUSINESS => ['one' => __('branch'), 'many' => __('branches'), 'a_one' => __('a branch')],
            default => ['one' => __('institution'), 'many' => __('institutions'), 'a_one' => __('an institution')],
        };
    }
}

if (! function_exists('institution_words_of')) {
    /**
     * The same words beside a number: ":count of :total :many" of a body with
     * one school reads "0 of 1 school". Give the number the word stands behind.
     *
     * @param  array<string, string>|null  $words  those of the panel when left out
     * @return array<string, string>
     */
    function institution_words_of(int $number, ?array $words = null): array
    {
        $words ??= institution_words();

        return $number === 1 ? ['many' => $words['one']] + $words : $words;
    }
}

if (! function_exists('statistics_words')) {
    /**
     * The words of the statistics pages, which both panels share. Health keeps
     * its own ("facility", "dataset", "indicator", as DHIS2 says them); a
     * secretary reads "school", "form" and "line". For __('…', statistics_words()).
     *
     * @return array<string, string>
     */
    function statistics_words(): array
    {
        return \App\Support\Sector::isHealth()
            ? ['one' => __('facility'), 'many' => __('facilities'), 'a_one' => __('a facility'), 'form' => __('dataset'), 'forms' => __('datasets'), 'line' => __('indicator'), 'lines' => __('indicators')]
            : institution_words() + ['form' => __('form'), 'forms' => __('forms'), 'line' => __('line'), 'lines' => __('lines')];
    }
}

if (! function_exists('count_text')) {
    /**
     * A count written the same way as amounts: "3 005", not "3,005".
     */
    function count_text(?int $value): string
    {
        return $value === null ? '—' : number_format($value, 0, '.', ' ');
    }
}

if (! function_exists('class_label')) {
    /**
     * An OHADA account group as a reader sees it: "Class 71 · Scolarites" when
     * the school has named it, "Class 71" when it has not. The name is always
     * the school's own; the console never supplies one.
     */
    function class_label(string $group, ?string $name = null): string
    {
        $name = $name !== null ? trim($name) : '';

        return $name === ''
            ? __('Class :code', ['code' => $group])
            : __('Class :code · :name', ['code' => $group, 'name' => $name]);
    }
}

if (! function_exists('period_text')) {
    /**
     * A reporting month in words: "2026-10" becomes "October 2026".
     *
     * Something that is not a month is given back as it stands: an old record
     * can hold a mistyped one, and a page listing it must not fail for that.
     */
    function period_text(string $period): string
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return $period;
        }

        return \Carbon\Carbon::createFromFormat('!Y-m', $period)->translatedFormat('F Y');
    }
}

if (! function_exists('local_time')) {
    /**
     * A moment by the clock on the reader's wall: "25 December 2026, 07:18".
     *
     * The database keeps UTC, an hour behind Cameroon, so a time printed as it
     * is stored reads an hour early. Null gives an empty string.
     */
    function local_time(?\DateTimeInterface $at, string $format = 'j F Y, H:i'): string
    {
        return $at === null ? '' : \Carbon\Carbon::instance($at)->setTimezone(config('platform.timezone'))->translatedFormat($format);
    }
}

if (! function_exists('local_today')) {
    /**
     * Today's date for the reader. today() is the server's: from midnight to
     * one in Cameroon it still says yesterday, and on the 1st last month.
     *
     * The date in Cameroon, kept as a date column is read (midnight on the
     * application's clock), so the two can be compared.
     */
    function local_today(): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', \Illuminate\Support\Carbon::now(config('platform.timezone'))->format('Y-m-d'));
    }
}

if (! function_exists('manage_route')) {
    /**
     * A management route on whichever side the current page is on.
     *
     * The operator and a body's administrators use the same screens for schools
     * and people. The operator's are under admin.*, a body's under body.manage.*,
     * and a form must post back to the side it came from.
     *
     * @param  mixed  $parameters
     */
    function manage_route(string $name, $parameters = []): string
    {
        if (request()->routeIs('admin.*')) {
            return route('admin.'.$name, $parameters);
        }

        // A body has one list of its institutions, the one it already reads.
        if ($name === 'institutions.index') {
            return route('body.institutions.index');
        }

        return route('body.manage.'.$name, $parameters);
    }
}
