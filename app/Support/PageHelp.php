<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;

/**
 * The "How to use this page" text of each console page: what the page is for,
 * how to read it, what can be done there, the words it uses, and a question
 * to put to the assistant. Written in app/Support/PageHelp/*.php, keyed by
 * route name; "route|health" or "route|schools" where the two panels of a
 * page differ, the plain route name where one text suits both. Neither panel
 * reads the other's words (tests/Feature/PanelWordsTest). A line that is only
 * for some owners is a pair, [condition, text]: see holds().
 *
 * The files call __() as they load, so they are read once per request, in
 * the reader's language.
 */
final class PageHelp
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $all = null;

    /** @return array{for: string, read: list<string>, do: list<string>, words: array<string, string>, ask: ?string}|null */
    public static function current(): ?array
    {
        if (! config('platform.page_help', true)) {
            return null;
        }
        $name = Route::currentRouteName();

        return $name ? self::for($name, Sector::isBusiness() ? 'business' : (Sector::isHealth() ? 'health' : 'schools')) : null;
    }

    /** @return array{for: string, read: list<string>, do: list<string>, words: array<string, string>, ask: ?string}|null */
    public static function for(string $route, string $sector): ?array
    {
        $all = self::all();
        $help = $all[$route.'|'.$sector] ?? $all[$route] ?? null;

        if (! is_array($help) || blank($help['for'] ?? null)) {
            return null;
        }

        $money = (bool) auth()->user()?->can('finance.view');
        $held = [];
        $fit = function ($text) use ($sector, $money, &$held) {
            if (is_array($text)) {
                [$when, $text] = $text;
                if (! ($held[$when] ??= self::holds($when))) {
                    return null;
                }
            }

            return self::fit((string) $text, $sector, $money);
        };
        $list = fn ($lines) => array_values(array_filter(array_map($fit, (array) $lines)));
        $words = [];
        foreach ((array) ($help['words'] ?? []) as $word => $meaning) {
            // DHIS2 is the health service's: on a page all consoles share, the others are spared the word.
            if ($sector !== 'health' && str_contains($word.$meaning, 'DHIS2')) {
                continue;
            }
            if (($word = $fit($word)) && ($meaning = $fit($meaning))) {
                $words[$word] = $meaning;
            }
        }

        return [
            'for' => $fit($help['for']) ?? (string) $help['for'],
            'read' => $list($help['read'] ?? []),
            'do' => $list($help['do'] ?? []),
            'words' => $words,
            'ask' => isset($help['ask']) ? $fit($help['ask']) : null,
        ];
    }

    /** Has this owner a warehouse, and may this reader order goods, or see what they cost? Each with its opposite: "no order". */
    private static function holds(string $when): bool
    {
        if (str_starts_with($when, 'no ')) {
            return ! self::holds(substr($when, 3));
        }

        return Sector::isBusiness() && match ($when) {
            'warehouse' => app(\App\Services\BusinessService::class)->warehouses()->isNotEmpty(),
            'costs' => (bool) auth()->user()?->can('warehouse.costs'),
            'order' => app(\App\Services\BusinessService::class)->mayOrder(auth()->user()),
        };
    }

    /**
     * A text as this reader should read it: in their panel's words (a text
     * shared by both panels says "facility or school"), and with what "if you
     * may see the money" introduces kept only for those who may: for them the
     * condition is dropped, for the others the whole sentence.
     */
    private static function fit(string $text, string $sector, bool $money): ?string
    {
        [$one, $many] = match ($sector) {
            'health' => ['facility', 'facilities'],
            'business' => ['branch', 'branches'],
            default => ['school', 'schools'],
        };
        $text = strtr($text, [
            "facilities' or schools'" => $many."'",
            "facility's or school's" => $one."'s",
            'facilities or schools' => $many,
            'facility or school' => $one,
            'Facilities or schools' => ucfirst($many),
            'Facility or school' => ucfirst($one),
        ] + match ($sector) {
            // A hospital has insurers and no school fees.
            'health' => [
                'cash, ledgers, fees, budgets and insurers' => 'cash, ledgers, budgets and insurers',
                'cash, fees, budgets and insurers' => 'cash, budgets and insurers',
                ', such as Deputy Education Secretary,' => ', such as Statistics Officer,',
                'a deputy education secretary' => 'a statistics officer',
            ],
            // What the money is to an owner: he has no fees and no insurers.
            'business' => [
                'cash, ledgers, fees, budgets and insurers' => 'sales, profit, cash, debts and accounts',
                'cash, fees, budgets and insurers' => 'sales, profit, cash, debts and accounts',
                ', such as Deputy Education Secretary,' => ', such as Shop Manager,',
                'a deputy education secretary' => 'a shop manager',
                ', such as deaneries,' => '',
                ', such as its own bursar' => ', such as its own manager',
                'new finance officer' => 'new shop manager',
            ],
            default => [],
        });

        $sentences = preg_split('/(?<=[.!?])\s+(?=\S)/u', trim($text)) ?: [];
        $kept = [];
        foreach ($sentences as $sentence) {
            if (preg_match('/^(only )?if you may see the money[:,]\s*(.*)$/isu', $sentence, $m)) {
                if (! $money) {
                    continue;
                }
                $sentence = $m[1] !== '' ? $sentence : mb_strtoupper(mb_substr($m[2], 0, 1)).mb_substr($m[2], 1);
            }
            $kept[] = $sentence;
        }

        return $kept ? implode(' ', $kept) : null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        if (self::$all !== null && self::$all['__locale'] === app()->getLocale()) {
            return self::$all['pages'];
        }

        $pages = [];
        foreach (glob(__DIR__.'/PageHelp/*.php') ?: [] as $file) {
            $pages += (array) require $file;
        }
        self::$all = ['__locale' => app()->getLocale(), 'pages' => $pages];

        return $pages;
    }
}
