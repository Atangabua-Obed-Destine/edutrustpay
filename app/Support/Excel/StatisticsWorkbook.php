<?php

namespace App\Support\Excel;

use App\Http\Controllers\Body\IndicatorController;
use App\Models\Body;
use App\Models\Indicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorSubmission;
use App\Models\IndicatorValue;
use App\Services\IndicatorService;
use App\Support\FormCalendar;
use App\Support\FormPeriods;
use App\Support\Sector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A data set's figures as an Excel workbook, the same figures as the Data set
 * report page: what the file is and how to read it, the report itself, the
 * sex and age tables, each facility's own figures, month by month, and who
 * sent their report when. In the schools panel it speaks of schools and leaves
 * the DHIS2 codes out.
 */
final class StatisticsWorkbook
{
    public function __construct(private IndicatorService $indicators) {}

    /** @param  Collection<int, \App\Models\Institution>  $institutions */
    public function build(IndicatorDataset $dataset, FormPeriods $range, string $unitName, Collection $institutions): Workbook
    {
        $w = statistics_words();
        $dhis2 = ! Sector::isSchools();
        $of = ['of' => FormCalendar::one($range->frequency)];
        $months = $range->months();
        $several = count($months) > 1;
        $ids = $institutions->pluck('id');
        $lines = $dataset->indicators()->where('is_active', true)->get();
        $totals = $this->indicators->totalsOver($dataset, $months, $ids);

        $submissions = IndicatorSubmission::withoutGlobalScopes()->with('values')
            ->where('indicator_dataset_id', $dataset->id)->whereIn('period', $months)->where('is_current', true)
            ->whereIn('institution_id', $ids->all() ?: [0])->get()
            ->keyBy(fn ($s) => $s->institution_id.'|'.$s->period);
        $firstSent = IndicatorSubmission::withoutGlobalScopes()
            ->where('indicator_dataset_id', $dataset->id)->whereIn('period', $months)->whereIn('institution_id', $ids->all() ?: [0])
            ->groupBy('institution_id', 'period')->selectRaw('institution_id, period, MIN(submitted_at) as first_at')->get()
            ->mapWithKeys(fn ($r) => [$r->institution_id.'|'.$r->period => Carbon::parse($r->first_at)]);
        $bodies = Body::withoutGlobalScopes()->whereIn('id', $institutions->pluck('body_id')->unique()->all() ?: [0])->pluck('name', 'id');

        // One still being set up is not waited for, until it has given one of these months.
        $asked = $institutions->filter(fn ($i) => $i->counts($submissions->contains('institution_id', $i->id)))->count();
        $settingUp = \App\Support\FigureAggregate::settingUpText($ids->count() - $asked);
        $expected = $asked * count($months);
        $sent = $submissions->count();
        $rate = $expected ? share_number($sent / $expected) : 0;

        $book = new Workbook($dataset->name().' · '.$unitName.' · '.$range->span(), __('Data set report'));
        $sheets = [
            __('Report') => __('Each line of the form, part by part, with its total for :unit over :months.', ['unit' => $unitName, 'months' => $range->span()]),
            __('Sex and age') => __('The lines asked by sex and age, laid out as on the paper form.'),
            __('By :one', $w) => $several
                ? __('One row for each :one and :of: what each one sent. Use the filter arrows to pick a :one or a :of.', $w + $of)
                : __('One row for each :one: what each one sent.', $w),
        ];
        if ($several) {
            $sheets[__('By :of', $of)] = __('The total of each line :of by :of, to see it rise or fall.', $of);
        }
        $sheets[__('Who reported')] = __('Which :one sent which :of, and the day it first arrived.', $w + $of);

        $book->about(
            $dataset->name(),
            $dhis2 ? __('The figures the facilities sent for this form, added up the way the console\'s Data set report adds them.') : __('The figures the :many gave for this form, added up the way the console adds them.', $w),
            [
                __('Form') => $dataset->name().' ('.$dataset->code.')'.($dhis2 && $dataset->dhis2_code ? ' · DHIS2 '.$dataset->dhis2_code : ''),
                __('For') => $unitName.' · '.$asked.' '.($asked === 1 ? $w['one'] : $w['many']).($settingUp ? '. '.$settingUp : ''),
                ($range->frequency === FormCalendar::MONTHLY ? __('Months') : __('When')) => $range->span(),
                __('Reports received') => $several
                    ? ($range->frequency === FormCalendar::MONTHLY
                        ? __(':sent of the :expected monthly reports expected (:rate%).', ['sent' => $sent, 'expected' => $expected, 'rate' => $rate])
                        : __(':sent of the :expected expected (:rate%).', ['sent' => $sent, 'expected' => $expected, 'rate' => $rate]))
                    : __(':sent of :expected :many (:rate%).', institution_words_of((int) $expected, $w) + ['sent' => $sent, 'expected' => $expected, 'rate' => $rate]),
            ],
            array_values(array_filter([
                __('Totals add up the :many that sent the line. :A_one that did not send its report is left out, never counted as zero, so compare "Reports received" above before comparing two totals.', $w),
                __('"not recorded" means the :one sent its report but left that line empty. "does not apply" means the line is not part of that :one\'s work. Neither is a zero.', $w),
                FormCalendar::rule($range->frequency) ?: null,
                $several && ! $dhis2 ? __('Over several of them each line is read as it counts: a head count (pupils, teachers) is the last one given, because the same people are counted again each time; what happened is added up. "How it is counted" on "Report" says which.') : null,
                $several && $dhis2 ? __('Over several months each line is read as it counts: what happened (patients seen, deliveries, money) is added up month by month; opening stock is taken from the first month; closing stock, beds and staff in post from the last month; average monthly consumption is averaged.') : null,
                $dhis2
                    ? __('A rate a facility works out itself (bed occupancy, a percentage) is never added up: read each facility\'s own figure on "By facility".')
                    : __('A number with decimals (an average, a percentage) is never added up: read each :one\'s own figure on "By :one".', $w),
                __('On "By :one", the + above a line\'s column opens its breakdown by sex and age.', $w),
                __('Every figure is the latest one given: when :a_one corrects its figures, the correction replaces them here.', $w),
                ! $dhis2 ? null : __('The DHIS2 code column shows the code agreed with the district or national DHIS2 team, where one has been entered. An empty one has not been agreed yet; it is never guessed.'),
            ])),
            $sheets,
        );

        $this->report($book, $dataset, $lines, $totals, $months, $unitName, $range);
        $this->breakdowns($book, $lines, $totals, $unitName, $range);
        $this->byFacility($book, $dataset, $lines, $institutions, $months, $submissions, $bodies, $several);
        if ($several) {
            $this->byMonth($book, $dataset, $lines, $months, $ids);
        }
        $this->whoReported($book, $dataset, $institutions, $asked, $months, $submissions, $firstSent, $bodies);

        return $book;
    }

    private function report(Workbook $book, IndicatorDataset $dataset, Collection $lines, array $totals, array $months, string $unitName, FormPeriods $range): void
    {
        $w = statistics_words();
        $dhis2 = ! Sector::isSchools();
        $s = $book->sheet(__('Report'));
        $s->widths($dhis2 ? [52, 16, 30, 14, 12, 18] : [52, 16, 38, 14, 12]);
        $s->heading($dataset->name().' — '.$unitName, $range->span(), $dhis2 ? 6 : 5);
        $s->header(array_merge([__('Line'), __('Total'), __('How it is counted'), __(':Many that gave it', $w), __('Sent it empty')], $dhis2 ? [__('DHIS2 code')] : []));

        foreach ($lines->groupBy(fn ($i) => $i->section() ?? '') as $section => $group) {
            if ($section !== '') {
                $s->row([$section], 'section');
            }
            foreach ($group as $ind) {
                $t = $totals[$ind->id] ?? null;
                $due = collect($months)->contains(fn ($m) => $ind->isDue($m));
                $s->row(array_merge([
                    $ind->name(),
                    $this->totalCell($ind, $t, $due),
                    $this->howCounted($ind, $t, $range),
                    $t ? $t['reported'] : 0,
                    $t && $t['missing'] ? $t['missing'] : null,
                ], $dhis2 ? [$ind->dhis2_code ?: ['v' => __('not agreed yet'), 'muted' => true]] : []), indent: 1);
            }
        }

        $s->gap()->row([__('Totals add up the :many that gave the line; one that did not is left out, never counted as zero.', $w)], 'note');
        $s->finish(1, filter: false, portrait: true);
    }

    private function totalCell(Indicator $ind, ?array $t, bool $due): mixed
    {
        if (! $due) {
            return ['v' => __('not due'), 'muted' => true];
        }
        if (! $t) {
            return ['v' => __('nothing sent'), 'muted' => true];
        }
        if ($ind->value_type === 'option') {
            return $t['options']
                ? implode(' · ', array_map(fn ($code, $n) => $ind->optionName((string) $code).' '.$n, array_keys($t['options']), $t['options']))
                : $this->noFigure($t);
        }
        if (($t['over'] ?? null) === 'rate') {
            return ['v' => __('see By :one', statistics_words()), 'muted' => true];
        }

        return Workbook::num($t['total']) ?? $this->noFigure($t);
    }

    /** Nobody gave a figure: left empty, or not part of the work of any that answered. */
    private function noFigure(array $t): array
    {
        return ['v' => $t['missing'] || ! $t['not_applicable'] ? __('not recorded') : __('does not apply'), 'muted' => true];
    }

    private function howCounted(Indicator $ind, ?array $t, FormPeriods $range): string
    {
        $w = statistics_words();
        if ($ind->value_type === 'option') {
            return __(':many per answer', $w);
        }
        $several = $range->several();
        $of = ['of' => FormCalendar::one($range->frequency)];
        $words = match ($t['over'] ?? $ind->overTime()) {
            'rate' => __('each :one\'s own rate', $w),
            'first' => $several ? __('first :of, added up', $of) : __('added up'),
            // Said for a school in so many words: added up over the schools, not over the months.
            'last' => ! $several ? __('added up') : (Sector::isSchools() ? __('the last :of of each :one, added up', $of + $w) : __('last :of, added up', $of)),
            'average' => $several ? __('monthly average, added up') : __('added up'),
            default => $several ? __('added up over the :ofs', $of) : __('added up'),
        };
        $often = FormCalendar::word($ind->frequency ?? FormCalendar::MONTHLY);

        return $often ? $words.' · '.$often : $words;
    }

    private function breakdowns(Workbook $book, Collection $lines, array $totals, string $unitName, FormPeriods $range): void
    {
        $s = $book->sheet(__('Sex and age'));
        $s->heading(__('By sex and age').' — '.$unitName, $range->span(), 10);
        $widest = 2;
        $any = false;

        foreach ($lines as $ind) {
            $grid = $ind->grid();
            if (! $grid['cols'] || $ind->value_type !== 'integer') {
                continue;
            }
            $any = true;
            $by = $totals[$ind->id]['by'] ?? null;
            $cols = array_keys($grid['cols']);
            $many = count($grid['rows']) > 1;
            $span = count($cols) + 1 + ($many ? 1 : 0);
            $widest = max($widest, $span);

            $s->row([$ind->name().($ind->section() ? '  ·  '.$ind->section() : '')], 'section', span: $span);
            if ($by === null) {
                $s->row([__('Nothing sent for this line.')], 'note')->gap();

                continue;
            }
            $s->row(array_merge([''], array_values($grid['cols']), $many ? [__('Total')] : []), 'colhead', span: $span);

            $colTotals = array_fill_keys($cols, 0);
            foreach ($grid['rows'] as $row => $rowLabel) {
                $cells = [];
                $sum = 0;
                foreach ($cols as $col) {
                    $v = $by === null ? null : Workbook::num($by[($grid['key'])((string) $row, (string) $col)] ?? 0);
                    $cells[] = $v;
                    $sum += $v ?? 0;
                    $colTotals[$col] += $v ?? 0;
                }
                $s->row(array_merge([$many ? $rowLabel : __('Number')], $cells, $many ? [$sum] : []), $many ? 'data' : 'total');
            }
            if ($many) {
                $s->row(array_merge([__('Total')], array_values($colTotals), [array_sum($colTotals)]), 'total');
            }
            $s->gap();
        }

        if (! $any) {
            $s->row([__('No line of this form is asked by sex or age.')], 'note');
        }
        $s->widths(array_merge([30], array_fill(0, max(1, $widest - 1), 11)));
        $s->printSetup();
    }

    private function byFacility(Workbook $book, IndicatorDataset $dataset, Collection $lines, Collection $institutions, array $months, Collection $submissions, Collection $bodies, bool $several): void
    {
        $w = statistics_words();
        $s = $book->sheet(__('By :one', $w));
        $labels = array_merge($several ? [$dataset->frequency() === FormCalendar::MONTHLY ? __('Month') : __('When')] : [], [__(':One', $w), __('Under'), __('Report')]);
        $first = count($labels);
        $folds = [];
        $col = $first;
        foreach ($lines as $ind) {
            $labels[] = $ind->name();
            $col++;
            $cells = $ind->value_type === 'option' ? [] : $ind->cells();
            if ($cells) {
                $folds[] = [$col + 1, $col + count($cells)];
                foreach ($this->cellNames($ind) as $name) {
                    $labels[] = $ind->name().' · '.$name;
                }
                $col += count($cells);
            }
        }

        $s->heading(__('Each :one\'s figures', $w), __('Empty: the :one sent nothing for that :of. Grey words: sent, but left empty or not part of its work. The + above a column opens its sex and age breakdown.', $w + ['of' => FormCalendar::one($dataset->frequency())]), min(count($labels), 8));
        $s->header($labels, 64);

        foreach ($months as $month) {
            foreach ($institutions as $institution) {
                $sub = $submissions->get($institution->id.'|'.$month);
                $values = $sub ? $sub->values->keyBy('indicator_id') : collect();
                $row = array_merge(
                    $several ? [$dataset->periodName($month)] : [],
                    [$institution->name, $bodies[$institution->body_id] ?? '', $sub ? ($sub->status === 'complete' ? __('complete') : __('partly filled')) : ['v' => __('not sent'), 'bad' => true]],
                );
                foreach ($lines as $ind) {
                    $v = $values->get($ind->id);
                    $row[] = $sub && $ind->isDue($month) ? $this->valueCell($ind, $v) : null;
                    if ($ind->value_type !== 'option') {
                        foreach ($ind->cells() as $cell) {
                            $row[] = $v && $v->by !== null ? Workbook::num($v->by[$cell] ?? null) : null;
                        }
                    }
                }
                $s->row($row);
            }
        }

        $s->widths(array_merge($several ? [$dataset->frequency() === FormCalendar::MONTHLY ? 14 : 28] : [], [30, 20, 13], array_fill(0, max(0, count($labels) - $first), 13)));
        foreach ($folds as [$from, $to]) {
            $s->fold($from, $to);
        }
        $s->finish($first);
    }

    private function valueCell(Indicator $ind, ?IndicatorValue $v): mixed
    {
        if (! $v) {
            return ['v' => __('not recorded'), 'muted' => true];
        }
        if ($v->option !== null) {
            return $ind->optionName($v->option);
        }
        if ($v->value === null) {
            return ['v' => $v->reason === 'not_applicable' ? __('does not apply') : __('not recorded'), 'muted' => true];
        }

        return Workbook::num(IndicatorController::plain((string) $v->value));
    }

    /** @return list<string> the breakdown's cells in words, "Male · under 1" */
    private function cellNames(Indicator $ind): array
    {
        $dimensions = $ind->dimensions();

        return array_map(function ($cell) use ($dimensions) {
            $parts = explode('.', (string) $cell);
            $words = [];
            foreach (array_values($dimensions) as $i => $values) {
                $words[] = $values[$parts[$i] ?? ''] ?? ($parts[$i] ?? '');
            }

            return implode(' · ', $words) ?: (string) $cell;
        }, $ind->cells());
    }

    private function byMonth(Workbook $book, IndicatorDataset $dataset, Collection $lines, array $months, Collection $ids): void
    {
        $of = ['of' => FormCalendar::one($dataset->frequency())];
        $s = $book->sheet(__('By :of', $of));
        $s->heading(__(':Of by :of', $of), __('Each :of\'s total across the :many that sent it. A rate is not added up: see By :one.', $of + statistics_words()), count($months) + 2);
        $s->header(array_merge([__('Line')], array_map(fn ($m) => $dataset->periodName($m), $months)));
        $each = collect($months)->mapWithKeys(fn ($m) => [$m => $this->indicators->totalsOver($dataset, [$m], $ids)]);

        foreach ($lines->groupBy(fn ($i) => $i->section() ?? '') as $section => $group) {
            if ($section !== '') {
                $s->row([$section], 'section');
            }
            foreach ($group as $ind) {
                $row = [$ind->name()];
                foreach ($months as $m) {
                    $row[] = $ind->isDue($m) ? $this->totalCell($ind, $each[$m][$ind->id] ?? null, true) : ['v' => '—', 'muted' => true];
                }
                $s->row($row, indent: 1);
            }
        }

        $s->widths(array_merge([52], array_fill(0, count($months), 13)));
        $s->finish(1, filter: false);
    }

    private function whoReported(Workbook $book, IndicatorDataset $dataset, Collection $institutions, int $asked, array $months, Collection $submissions, Collection $firstSent, Collection $bodies): void
    {
        $s = $book->sheet(__('Who reported'));
        $w = statistics_words() + ['of' => FormCalendar::one($dataset->frequency())];
        $s->heading(__('Who reported'), __('The day each :of\'s report first arrived. A correction sent later does not change it. "late" means after the form\'s deadline; "not sent" is in red.', $w), count($months) + 3);
        $s->header(array_merge([__(':One', $w), __('Under')], array_map(fn ($m) => $dataset->periodName($m), $months), [$dataset->frequency() === FormCalendar::MONTHLY ? __('Months sent') : __('Sent')]));
        $deadlines = collect($months)->mapWithKeys(fn ($m) => [$m => $dataset->deadline($m)]);
        $perMonth = array_fill_keys($months, 0);

        foreach ($institutions as $institution) {
            $row = [$institution->name, $bodies[$institution->body_id] ?? ''];
            $count = 0;
            foreach ($months as $m) {
                $key = $institution->id.'|'.$m;
                $at = $firstSent->get($key);
                if (! $submissions->has($key) || ! $at) {
                    $row[] = $institution->isLive() ? ['v' => __('not sent'), 'bad' => true, 'center' => true] : ['v' => __('still being set up'), 'muted' => true, 'center' => true];

                    continue;
                }
                $count++;
                $perMonth[$m]++;
                $late = $deadlines[$m] && $at->gt($deadlines[$m]);
                $row[] = ['v' => local_time($at, 'j M Y').($late ? ' · '.__('late') : ''), 'center' => true, 'muted' => $late];
            }
            $row[] = __(':n of :total', ['n' => $count, 'total' => count($months)]);
            $s->row($row);
        }
        $s->row(array_merge([__(':Many that sent', $w), ''], array_map(fn ($n) => ['v' => __(':n of :total', ['n' => $n, 'total' => $asked]), 'center' => true], array_values($perMonth)), ['']), 'total');

        $s->widths(array_merge([32, 22], array_fill(0, count($months), 15), [13]));
        $s->finish(1);
    }
}
