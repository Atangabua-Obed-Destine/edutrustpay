<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BudgetSheet;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Services\BudgetDaybookCheck;
use App\Support\Excel\Workbook;
use EdutrustPay\Contract\Capability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A school's daybook, staff list or budget sheet for one month, as an Excel
 * workbook the finance office can work in: an "About this file" sheet first,
 * then the rows the page shows, with amounts as numbers, totals, and the
 * header kept in view. The same permissions as the page, and every download
 * recorded as an opening is.
 */
class ExportController extends Controller
{
    public function daybook(Request $request, Institution $institution): StreamedResponse
    {
        $period = $this->month($request);
        $filing = DaybookFiling::query()->where('institution_id', $institution->id)->where('period', $period)->where('is_current', true)->firstOrFail();

        $this->record('daybook.exported', $institution, $period);

        $lines = DaybookLine::query()->where('daybook_filing_id', $filing->id)->orderBy('line_date')->orderBy('id')->get();
        $in = $lines->where('direction', 'in')->sum(fn ($l) => (float) $l->amount);
        $out = $lines->where('direction', '!=', 'in')->sum(fn ($l) => (float) $l->amount);
        $currency = $filing->currency ?: '';

        $book = new Workbook(__(':name daybook', ['name' => $institution->name]).' · '.period_text($period), __('Daybook'));
        $book->about(
            __(':name daybook', ['name' => $institution->name]),
            __('Every line of money in and out that :name recorded for :month, as its own system sent it.', ['name' => $institution->name, 'month' => period_text($period)]),
            [
                __('Month') => period_text($period),
                __('Lines') => (string) $lines->count(),
                __('Money in') => money_text($in).' '.$currency,
                __('Money out') => money_text($out).' '.$currency,
                __('In less out') => money_text($in - $out).' '.$currency,
                __('Sent') => local_time($filing->received_at),
            ],
            [
                __('Money in and money out are in two columns, so each can be added up or filtered on its own.'),
                __('"Budget line" is the heading of the :one\'s budget the line was booked against; empty means none was given.', institution_words_for($institution->type)),
                __('Use the filter arrows in the header row to see one budget line, one type, or one way of paying.'),
                __('This is the latest version the :one sent for the month: when :a_one corrects its daybook, the correction replaces it here.', institution_words_for($institution->type)),
            ],
            [__('Daybook') => __('One row for each line, in date order, with the month\'s totals at the foot.')],
        );

        $s = $book->sheet(__('Daybook'));
        $s->heading(__(':name daybook', ['name' => $institution->name]).' — '.period_text($period), $currency ? __('Amounts in :currency.', ['currency' => $currency]) : null, 10);
        $s->header([__('Date'), __('Reference'), __('Description'), __('Party'), __('Budget line'), __('Type'), __('Money in'), __('Money out'), __('Paid by')]);
        $kinds = DaybookLine::kinds();
        foreach ($lines as $line) {
            $amount = Workbook::num($line->amount);
            $s->row([
                $line->line_date,
                $line->ref, $line->description, $line->party, $line->heading,
                $kinds[$line->kind] ?? (string) $line->kind,
                $line->direction === 'in' ? $amount : null,
                $line->direction === 'in' ? null : $amount,
                $line->method ? __(DaybookLine::METHODS[$line->method] ?? $line->method) : '',
            ]);
        }
        $s->row([__('Total'), '', '', '', '', '', Workbook::num($in), Workbook::num($out), ''], 'total');
        $s->widths([12, 14, 44, 24, 24, 16, 15, 15, 14]);
        $s->finish(1);

        return $book->download($this->filename($institution, 'daybook', $period));
    }

    public function staff(Request $request, Institution $institution): StreamedResponse
    {
        $period = $this->month($request);
        $report = PeriodReport::query()->where('institution_id', $institution->id)->where('period', $period)->where('is_current', true)->firstOrFail();
        abort_unless($report->declares(Capability::STAFF), 404);

        $this->record('staff.exported', $institution, $period);

        $people = collect($report->decodedPayload()['operational']['staff']['people'] ?? [])->sortBy([['department', 'asc'], ['name', 'asc']])->values();

        $book = new Workbook(__(':name staff list', ['name' => $institution->name]).' · '.period_text($period), __('Staff list'));
        $book->about(
            __(':name staff list', ['name' => $institution->name]),
            __('The people :name had in post in :month, as its own system sent them.', ['name' => $institution->name, 'month' => period_text($period)]),
            [
                __('Month') => period_text($period),
                __('People') => (string) $people->count(),
                __('Departments') => (string) $people->pluck('department')->filter()->unique()->count(),
            ],
            [
                __('One row for each person, grouped by department. Use the filter arrows to see one department or one post.'),
                __('The list is as the :one sent it for that month: someone who joined or left later is not shown.', institution_words_for($institution->type)),
            ],
            [__('Staff') => __('Each person with their staff number, department and post.'), __('By department') => __('How many people each department has.')],
        );

        $s = $book->sheet(__('Staff'));
        $s->heading(__(':name staff list', ['name' => $institution->name]).' — '.period_text($period), null, 4);
        $s->header([__('Staff number'), __('Name'), __('Department'), __('Post')]);
        foreach ($people as $p) {
            $s->row([(string) ($p['number'] ?? ''), (string) ($p['name'] ?? ''), (string) ($p['department'] ?? ''), (string) ($p['designation'] ?? '')]);
        }
        $s->widths([16, 36, 26, 30]);
        $s->finish(2, portrait: true);

        $d = $book->sheet(__('By department'));
        $d->heading(__('People by department'), period_text($period), 2);
        $d->header([__('Department'), __('People')]);
        foreach ($people->groupBy(fn ($p) => ($p['department'] ?? '') ?: __('No department given')) as $department => $group) {
            $d->row([(string) $department, $group->count()]);
        }
        $d->row([__('Total'), $people->count()], 'total');
        $d->widths([36, 12]);
        $d->finish(1, filter: false, portrait: true);

        return $book->download($this->filename($institution, 'staff', $period));
    }

    public function budget(Request $request, Institution $institution, BudgetDaybookCheck $check): StreamedResponse
    {
        $period = $this->month($request);
        $sheet = BudgetSheet::query()->where('institution_id', $institution->id)->where('period', $period)->where('is_current', true)->firstOrFail();

        $this->record('budget.exported', $institution, $period);

        $sections = ['income' => __('Income'), 'expenditure' => __('Expenditure'), 'capital' => __('Capital'), BudgetDaybookCheck::OTHER => BudgetDaybookCheck::otherHeading()];
        $document = $sheet->document();
        $daybook = $check->one($institution, $sheet);
        // Under the total it belongs to: the sheet adds up its lines, and money booked to none of them is not in it.
        $sectionsSent = collect($document['lines'] ?? [])->pluck('section')->unique();
        $said = collect(BudgetDaybookCheck::differences($daybook))->keyBy('part');
        $under = ['income' => 'income', BudgetDaybookCheck::OTHER => 'whole', $sectionsSent->last(fn ($section) => ! in_array($section, ['income', BudgetDaybookCheck::OTHER], true)) ?? 'none' => 'spending'];

        $book = new Workbook(__(':name budget sheet', ['name' => $institution->name]).' · '.period_text($period), __('Budget sheet'));
        $book->about(
            __(':name budget sheet', ['name' => $institution->name]),
            __('The :one\'s own budget for the year, line by line, against what came in and went out up to the end of :month.', ['month' => period_text($period)] + institution_words_for($institution->type)),
            [
                __('Budget year') => $sheet->budget_title.' · '.$sheet->budget_starts?->translatedFormat('j F Y').' – '.$sheet->budget_ends?->translatedFormat('j F Y'),
                __('Up to') => __('the end of :month', ['month' => period_text($period)]),
                __('Year gone') => $sheet->yearGoneShare().'%',
                __('Spending budget used') => $sheet->spentShare() !== null ? $sheet->spentShare().'%' : __('nothing budgeted'),
                __('Budgeted income received') => $sheet->receivedShare() !== null ? $sheet->receivedShare().'%' : __('nothing budgeted'),
                __('Currency') => (string) $sheet->currency,
                __('Sent') => local_time($sheet->received_at),
            ],
            [
                __('Compare "Used" with "Year gone": 60% used is fine with 70% of the year gone, worrying with 30% gone.'),
                __('"Left" is the budget less what was spent so far. A negative figure, in red, is spending over budget; "spent with no budget" marks spending on a line that had nothing allocated.'),
                __('For income, "Left" is what is still to come, and "Used" is the share of the budgeted income received.'),
                __('A heading (in bold) adds up the lines under it: do not add headings and their lines together.'),
                ...($daybook?->state === BudgetDaybookCheck::UNKNOWN && $daybook->months_sent < $daybook->months
                    ? [__('This sheet cannot be checked against the daybook: the daybook arrived for :sent of the :months months since the budget year began.', ['sent' => $daybook->months_sent, 'months' => $daybook->months])] : []),
            ],
            [__('Budget') => $sectionsSent->contains(BudgetDaybookCheck::OTHER)
                ? __('Each part (income, expenditure, capital) with its lines and total, and what explains the difference from the daybook.')
                : __('Each part (income, expenditure, capital) with its lines and total.')],
        );

        $s = $book->sheet(__('Budget'));
        $s->heading(__(':name budget sheet', ['name' => $institution->name]), __('Up to the end of :month', ['month' => period_text($period)]).($sheet->currency ? ' · '.__('Amounts in :currency.', ['currency' => $sheet->currency]) : ''), 8);
        $s->header([__('Code'), __('Line'), __('Budget'), __('This month'), __('So far'), __('Left'), __('Used'), __('Note')]);

        foreach (collect($document['lines'] ?? [])->groupBy('section') as $section => $lines) {
            $s->row([$sections[$section] ?? ucfirst((string) $section)], 'section');
            // Not budget lines: what each amounts to, and no budget to hold it against.
            $explains = $section === BudgetDaybookCheck::OTHER;
            foreach ($explains ? BudgetDaybookCheck::otherExplained() : [] as $sentence) {
                $s->row(['', $sentence], 'note');
            }
            foreach ($lines as $l) {
                if ($explains) {
                    $s->row(['', (string) $l['name'], null, Workbook::num($l['month']), Workbook::num($l['to_date'])], indent: 1);

                    continue;
                }
                $budget = (float) $l['budget'];
                $soFar = (float) $l['to_date'];
                $over = $section !== 'income' && $budget > 0 && $soFar > $budget;
                $unplanned = $section !== 'income' && $budget == 0.0 && $soFar > 0;
                $s->row([
                    (string) ($l['code'] ?? ''),
                    $l['heading'] ? ['v' => (string) $l['name'], 'bold' => true] : (string) $l['name'],
                    Workbook::num($l['budget']), Workbook::num($l['month']), Workbook::num($l['to_date']),
                    $budget > 0 ? ['v' => Workbook::num($budget - $soFar), 'bad' => $over] : null,
                    $budget > 0 ? Workbook::share($soFar / $budget) : null,
                    $over ? ['v' => __('over budget'), 'bad' => true] : ($unplanned ? ['v' => __('spent with no budget'), 'bad' => true] : null),
                ], indent: $l['heading'] ? 0 : 1);
            }
            if ($t = $document['totals'][$section] ?? null) {
                $s->row([
                    '', __('Total').' · '.($sections[$section] ?? $section),
                    $explains ? null : Workbook::num($t['budget']), Workbook::num($t['month']), Workbook::num($t['to_date']),
                    (float) $t['budget'] > 0 ? Workbook::num((float) $t['budget'] - (float) $t['to_date']) : null,
                    (float) $t['budget'] > 0 ? Workbook::share((float) $t['to_date'] / (float) $t['budget']) : null,
                    '',
                ], 'total');
            }
            if ($side = $said->get($under[$section] ?? '')) {
                $s->row(['', BudgetDaybookCheck::sentence($side, $institution->name)], 'note');
            }
            $s->gap();
        }
        $s->widths([10, 44, 16, 16, 16, 16, 9, 22]);
        $s->finish(2, filter: false);

        return $book->download($this->filename($institution, 'budget', $period));
    }

    private function month(Request $request): string
    {
        $period = (string) $request->query('period', '');
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1, 404);

        return $period;
    }

    private function record(string $action, Institution $institution, string $period): void
    {
        AuditLog::log($action, Institution::class, $institution->id, null, ['period' => $period]);
    }

    private function filename(Institution $institution, string $what, string $period): string
    {
        return Workbook::filename($institution->name, $what, $period);
    }
}
