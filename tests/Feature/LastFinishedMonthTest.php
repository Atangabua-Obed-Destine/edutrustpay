<?php

namespace Tests\Feature;

use App\Support\ReportingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * The pages open on the month that finished last. On the 29th to the 31st "one
 * month back from today" is a day that does not exist, and lands in the month
 * still running: on 31 December the Overview opened on December.
 */
class LastFinishedMonthTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    /** @return array<string, array{0: string, 1: string}> */
    public static function days(): array
    {
        return [
            'the 1st' => ['2026-12-01 09:00:00', '2026-11'],
            '29 March' => ['2027-03-29 09:00:00', '2027-02'],
            '30 March' => ['2027-03-30 09:00:00', '2027-02'],
            '31 March' => ['2027-03-31 09:00:00', '2027-02'],
            '31 December' => ['2026-12-31 09:00:00', '2026-11'],
            // Already January in Cameroon.
            'the last hour of the year' => ['2026-12-31 23:30:00', '2026-12'],
        ];
    }

    #[DataProvider('days')]
    public function test_every_page_opens_on_the_month_that_finished_last(string $now, string $month): void
    {
        $this->startSchoolsConsole();
        $this->travelTo($now);
        $body = $this->makeBody('Archdiocese of Bamenda');
        $school = $this->makeSchool($body, 'St Bede');
        $this->as($this->person('Mr Tabi', 'bursary_head', $body));

        $this->assertSame($month, ReportingState::lastFinishedMonth());

        foreach ([
            route('body.dashboard'), route('body.consolidation'), route('body.budgets.compare'), route('body.owed'),
            route('body.institutions.show', $school), route('body.institutions.annual', $school), route('body.institutions.budget', $school),
            route('body.institutions.daybook', $school), route('body.institutions.staff', $school),
        ] as $url) {
            $this->assertSame($month, $this->get($url)->assertOk()->viewData('period'), $url);
        }
    }

    /** Its ready ranges change month with the server's clock, an hour after midnight in Cameroon. */
    public static function daysButTheLastHour(): array
    {
        return array_slice(self::days(), 0, 5);
    }

    #[DataProvider('daysButTheLastHour')]
    public function test_the_health_pages_do_too(string $now, string $month): void
    {
        $this->startSchoolsConsole();
        $this->travelTo($now);
        $body = $this->makeBody('Health Services', null, ['sector' => 'health']);
        $this->makeSchool($body, 'St Luke Hospital', ['type' => 'health']);
        $this->as($this->person('Sister Ngozi', 'health_coordinator', $body));

        foreach ([route('body.dashboard'), route('body.health.dashboard'), route('body.health.diseases'), route('body.health.pharmacy')] as $url) {
            $this->assertSame($month, $this->get($url)->assertOk()->viewData('period'), $url);
        }
    }

    public function test_no_page_counts_months_back_from_today(): void
    {
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in([app_path(), resource_path('views'), base_path('routes')]) as $file) {
            if (preg_match('/(now|today)\([^)]*\)->(sub|add)Months?\(/', $file->getContents())) {
                $found[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $found, 'Start from the first of the month: ReportingState::lastFinishedMonth(), or startOfMonth() first.');
    }
}
