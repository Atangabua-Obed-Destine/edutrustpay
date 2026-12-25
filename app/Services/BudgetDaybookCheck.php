<?php

namespace App\Services;

use App\Models\BudgetSheet;
use App\Models\Institution;
use App\Support\InstitutionType;
use Illuminate\Support\Collection;

/**
 * A school's budget sheet against its own daybook, over the same months.
 *
 * A budget sheet adds up its lines, so money the school booked to none of them
 * is missing from it: 420 000 received by the sheet, 505 200 by the daybook.
 * Both figures are here, so the pages that show the first also say the second.
 *
 * When a school sends a row of its own for that money ("Not on a budget line"),
 * the two agree and there is nothing to say. Schools only: a health facility's
 * daybook is read another way.
 *
 * A school's system may also send a last part, "other": what is neither income
 * nor spending (a loan, a transfer), a bill or salary counted when it was due
 * and paid later, an entry the accounts hold in another month. Income less
 * expenditure, less capital, less that part is then all the money that moved in
 * the daybook, in less out. Such a sheet explains itself, so income and spending
 * are not held against the daybook one by one: only the whole is.
 */
class BudgetDaybookCheck
{
    /** The daybook gives the same money as the sheet. */
    public const AGREE = 'agree';

    public const DIFFER = 'differ';

    /** The part of a sheet that leads from its lines to the money that moved. */
    public const OTHER = 'other';

    /** A daybook of the same months did not arrive, or the year does not open on the 1st. */
    public const UNKNOWN = 'unknown';

    public function __construct(private DaybookAnalysisService $daybooks) {}

    /**
     * @param  Collection<int, Institution>  $institutions
     * @param  Collection<int, BudgetSheet>  $sheets  of one month, keyed by institution id
     * @return array<int, object{state: string, income: ?object, spending: ?object, whole: ?object, months: int, months_sent: int}>  by institution id; none where there is nothing to compare
     */
    public function of(Collection $institutions, Collection $sheets, string $period): array
    {
        $schools = $institutions->filter(fn (Institution $i) => $sheets->has($i->id) && InstitutionType::isSchool($i->type));

        if ($schools->isEmpty()) {
            return [];
        }

        $daybooks = $this->daybooks->since(
            $schools,
            $schools->mapWithKeys(fn (Institution $i) => [$i->id => $sheets[$i->id]->budget_starts->format('Y-m')])->all(),
            $period
        );

        return $schools->mapWithKeys(fn (Institution $i) => [$i->id => $this->compare($sheets[$i->id], $daybooks[$i->id])])->all();
    }

    public function one(Institution $institution, BudgetSheet $sheet): ?object
    {
        return $this->of(collect([$institution]), collect([$institution->id => $sheet]), $sheet->period)[$institution->id] ?? null;
    }

    /** What the part "other" of a sheet is called where it is shown. */
    public static function otherHeading(): string
    {
        return __('Why the daybook shows other amounts');
    }

    /** @return list<string> what that part is for, in pieces short enough for a line of the workbook */
    public static function otherExplained(): array
    {
        return [
            __('These rows are not part of the budget. They say why the money that moved is not the income and spending above:'),
            __('a loan, money put in by the owner or a transfer; a bill or a salary counted when it is due and paid later; an entry the accounts hold in another month.'),
            __('Money paid out is a plain amount. Money that came in, or that is counted above and not paid yet, has a minus.'),
            __('Income less expenditure, less capital, less these rows is the money in less money out of the daybook.'),
        ];
    }

    /** @return list<object> what there is to say: income and spending apart, or the whole of a sheet that explains the rest */
    public static function differences(?object $daybook): array
    {
        return array_values(array_filter([$daybook?->income, $daybook?->spending, $daybook?->whole], fn (?object $side) => (bool) $side?->differs));
    }

    /** What the sheet and the daybook say, in a sentence: for the page and for its workbook. */
    public static function sentence(object $side, string $name): string
    {
        if ($side->part === 'whole') {
            return __($side->difference > 0
                ? 'Income less everything else on this sheet comes to :lines. In its daybook for the same months, money in less money out comes to :daybook, which is :difference more. Ask :name why.'
                : 'Income less everything else on this sheet comes to :lines. In its daybook for the same months, money in less money out comes to :daybook, which is :difference less. Ask :name why.',
                ['lines' => money_text($side->lines), 'daybook' => money_text($side->daybook), 'difference' => money_text(abs($side->difference)), 'name' => $name]);
        }

        $key = match (true) {
            $side->part === 'income' && $side->difference > 0 => __('Its daybook for the same months shows :daybook received, :difference more than the lines of this budget add up to.'),
            $side->part === 'income' => __('Its daybook for the same months shows :daybook received, :difference less than the lines of this budget add up to.'),
            $side->difference > 0 => __('Its daybook for the same months shows :daybook spent, :difference more than the spending and capital lines of this budget add up to.'),
            default => __('Its daybook for the same months shows :daybook spent, :difference less than the spending and capital lines of this budget add up to.'),
        };

        $why = match (true) {
            // The money on no line has its own row already: something else is behind it.
            $side->has_own_row || $side->difference < 0 => __('Ask :name why.'),
            $side->part === 'income' => __('Most often this is money received that was booked to no line of the budget. Ask :name which receipts these are.'),
            default => __('Most often this is money spent that was booked to no line of the budget. Ask :name which payments these are.'),
        };

        return strtr($key.' '.$why, [':daybook' => money_text($side->daybook), ':difference' => money_text(abs($side->difference)), ':name' => $name]);
    }

    /** @return object{state: string, income: ?object, spending: ?object, whole: ?object, months: int, months_sent: int} */
    private function compare(BudgetSheet $sheet, object $daybook): object
    {
        $found = ['months' => $daybook->months_total, 'months_sent' => $daybook->months_sent, 'income' => null, 'spending' => null, 'whole' => null];

        if ($daybook->months_sent < $daybook->months_total || $sheet->budget_starts->day !== 1) {
            return (object) ($found + ['state' => self::UNKNOWN]);
        }

        $document = $sheet->document();
        $soFar = fn (string $section) => (float) ($document['totals'][$section]['to_date'] ?? 0);

        if (collect($document['lines'] ?? [])->contains('section', self::OTHER)) {
            $lines = round($soFar('income') - $soFar('expenditure') - $soFar('capital') - $soFar(self::OTHER), 2);
            $moved = (float) $daybook->net->value();
            $whole = (object) ['part' => 'whole', 'lines' => $lines, 'daybook' => $moved, 'difference' => round($moved - $lines, 2)];
            // Several rows, each rounded: a franc is still rounding.
            $whole->differs = abs($whole->difference) > 1;

            return (object) (['whole' => $whole, 'state' => $whole->differs ? self::DIFFER : self::AGREE] + $found);
        }

        $ownRow = fn (array $sections) => collect($document['lines'] ?? [])->contains(fn ($line) => in_array($line['section'] ?? '', $sections, true)
            && self::isMoneyOnNoLine((string) ($line['name'] ?? '')));

        $income = $this->side('income', (float) $sheet->income_to_date, (float) $daybook->in->value(), $ownRow(['income']));
        $spending = $this->side('spending', (float) $sheet->expenditure_to_date + $soFar('capital'), (float) $daybook->out->value(), $ownRow(['expenditure', 'capital']));

        return (object) (['state' => $income->differs || $spending->differs ? self::DIFFER : self::AGREE, 'income' => $income, 'spending' => $spending] + $found);
    }

    private function side(string $part, float $lines, float $daybook, bool $hasOwnRow): object
    {
        $difference = $daybook - $lines;

        return (object) [
            'part' => $part,
            'lines' => $lines,
            'daybook' => $daybook,
            'difference' => $difference,
            // Under one franc is rounding, not money.
            'differs' => abs($difference) >= 1,
            'has_own_row' => $hasOwnRow,
        ];
    }

    /** The row a school's system sends for money it booked to no line of its budget. */
    public static function isMoneyOnNoLine(string $name): bool
    {
        return in_array(mb_strtolower(trim($name)), [mb_strtolower(__('Not on a budget line')), 'not on a budget line'], true);
    }
}
