<?php

namespace App\Support;

use App\Models\Body;

/**
 * What the sign-in page says and shows, by what the body manages.
 *
 * On a body's own page: its crest, name, colour and line, and the words of
 * its sector (schools, health facilities, or both). On the main address,
 * with no body: the platform, in words that fit both sectors.
 */
final class LoginLook
{
    /**
     * @return array{body: ?Body, sector: string, headline: string, highlight: string, intro: string, subtitle: string, glyph: string, points: list<array{0: string, 1: string, 2: string}>, accent: string, crest: ?string, name: string}
     */
    public static function for(?Body $body): array
    {
        $sector = $body ? Sector::ofBody($body) : 'platform';

        $shield = 'M12 3l7 2.6v5.3c0 4.4-2.9 7.9-7 9.5-4.1-1.6-7-5.1-7-9.5V5.6L12 3z M9 12l2 2 4-4';
        $list = 'M5 6h14 M5 12h14 M5 18h9 M17 16l2 2 3-4';
        $gap = 'M4.5 5.5h15v13h-15z M9 12h6';
        $bell = 'M6 16V11a6 6 0 1112 0v5l1.5 2h-15L6 16z M10 20.5a2 2 0 004 0';

        $look = match ($sector) {
            Sector::HEALTH => [
                'headline' => __('Every facility\'s figures.'),
                'highlight' => __('One honest picture.'),
                'intro' => __('The oversight console for the health service. Each hospital\'s and health centre\'s own system reports here, day by day and month by month, and you see them all together.'),
                'subtitle' => __('For the people who oversee the hospitals and health centres.'),
                'glyph' => 'health',
                'points' => [
                    [$shield, __('Signed at the source'), __('Figures come straight from each facility\'s own system. Nobody fills in the monthly report by hand.')],
                    [$bell, __('Alerts the next day'), __('Notifiable diseases, maternal deaths and medicines out of stock show the morning after, not at the end of the month.')],
                    [$gap, __('Missing is never zero'), __('A figure a facility did not send says so, and every total says whose figures it holds.')],
                ],
            ],
            Sector::BUSINESS => [
                'headline' => __('Every branch, today.'),
                'highlight' => __('One honest picture.'),
                'intro' => __('The owner\'s console. Each branch\'s till reports here within minutes, and you see your shops side by side: sales, profit, money, stock and goods on the way.'),
                'subtitle' => __('For the owner and the people who run the branches.'),
                'glyph' => 'shop',
                'points' => [
                    [$shield, __('Straight from the tills'), __('Sales, money and stock come signed from each branch\'s own system. Nobody types them in again.')],
                    [$list, __('Advice on the stock'), __('What to move from one branch to another, what to order, what is asleep on the shelves.')],
                    [$bell, __('What needs a look'), __('Tills short, sales below cost, big discounts, goods that never arrived: set out plainly.')],
                ],
            ],
            Sector::BOTH => [
                'headline' => __('Every school and facility.'),
                'highlight' => __('One honest picture.'),
                'intro' => __('The oversight console for the schools and the health service. Each institution\'s own system reports here, and you see each sector in its own panel.'),
                'subtitle' => __('For the people who oversee the schools and the health facilities.'),
                'glyph' => 'both',
                'points' => [
                    [$shield, __('Signed at the source'), __('Reports come straight from each institution\'s own system. Nobody types them in again.')],
                    [$list, __('Your rules, checked'), __('Fees, rules and health alerts checked as figures arrive, with what is worth asking about set out plainly.')],
                    [$gap, __('Missing is never zero'), __('A figure an institution did not send says so, and every total says whose figures it holds.')],
                ],
            ],
            Sector::SCHOOLS => [
                'headline' => __('Every school\'s figures.'),
                'highlight' => __('One honest picture.'),
                'intro' => __('The oversight console for dioceses and the organisations that run schools. Each school\'s own system reports here every month, and you see them all together.'),
                'subtitle' => __('For the people who oversee the schools.'),
                'glyph' => 'school',
                'points' => [
                    [$shield, __('Signed at the source'), __('Reports come straight from each school\'s accounting system. Nobody types them in again.')],
                    [$list, __('Your rules, checked'), __('Fees and rules compared every month, with what is worth asking about set out plainly.')],
                    [$gap, __('Missing is never zero'), __('A figure a school did not send says so, and every total says whose figures it holds.')],
                ],
            ],
            default => [
                'headline' => __('Every institution\'s figures.'),
                'highlight' => __('One honest picture.'),
                'intro' => __('The oversight console for the bodies that run schools and health facilities. Each institution\'s own system reports here, and its body sees them all together.'),
                'subtitle' => __('For the people who oversee schools and health facilities, and those who run the platform.'),
                'glyph' => 'both',
                'points' => [
                    [$shield, __('Signed at the source'), __('Reports come straight from each institution\'s own system. Nobody types them in again.')],
                    [$list, __('Rules and alerts, checked'), __('Fees, rules and health alerts checked as figures arrive, with what is worth asking about set out plainly.')],
                    [$gap, __('Missing is never zero'), __('A figure an institution did not send says so, and every total says whose figures it holds.')],
                ],
            ],
        };

        if ($body && filled($body->login_tagline)) {
            $look['subtitle'] = $body->login_tagline;
        }

        return $look + [
            'body' => $body,
            'sector' => $sector,
            'accent' => $body ? self::safeColour($body->accent()) : (string) config('platform.accent', '#1f3a5f'),
            'crest' => $body ? self::crest($body) : null,
            'name' => $body ? $body->name : platform_name(),
        ];
    }

    /** The body's crest, or the nearest one above it. */
    private static function crest(Body $body): ?string
    {
        for ($b = $body, $i = 0; $b && $i < 10; $b = $b->parent, $i++) {
            if ($b->logo_path) {
                return $b->logoUrl();
            }
        }

        return null;
    }

    private static function safeColour(string $colour): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1 ? $colour : (string) config('platform.accent', '#1f3a5f');
    }
}
