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
 */
class BudgetDaybookCheck
{
    /** The daybook gives the same money as the sheet. */
    public const AGREE = 'agree';

    public const DIFFER = 'differ';

    /** A daybook of the same months did not arrive, or the year does not open on the 1st. */
    public const UNKNOWN = 'unknown';

    public function __construct(private DaybookAnalysisService $daybooks) {}

    /**
     * @param  Collection<int, Institution>  $institutions
     * @param  Collection<int, BudgetSheet>  $sheets  of one month, keyed by institution id
     * @return array<int, object{state: string, income: ?object, spending: ?object, months: int, months_sent: int}>  by institution id; none where there is nothing to compare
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

    /** What the sheet and the daybook say, in a sentence: for the page and for its workbook. */
    public static function sentence(object $side, string $name): string
    {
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

    /** @return object{state: string, income: ?object, spending: ?object, months: int, months_sent: int} */
    private function compare(BudgetSheet $sheet, object $daybook): object
    {
        $found = ['months' => $daybook->months_total, 'months_sent' => $daybook->months_sent];

        if ($daybook->months_sent < $daybook->months_total || $sheet->budget_starts->day !== 1) {
            return (object) ($found + ['state' => self::UNKNOWN, 'income' => null, 'spending' => null]);
        }

        $document = $sheet->document();
        $ownRow = fn (array $sections) => collect($document['lines'] ?? [])->contains(fn ($line) => in_array($line['section'] ?? '', $sections, true)
            && self::isMoneyOnNoLine((string) ($line['name'] ?? '')));

        $income = $this->side('income', (float) $sheet->income_to_date, (float) $daybook->in->value(), $ownRow(['income']));
        $spending = $this->side('spending', (float) $sheet->expenditure_to_date + (float) ($document['totals']['capital']['to_date'] ?? 0), (float) $daybook->out->value(), $ownRow(['expenditure', 'capital']));

        return (object) ($found + ['state' => $income->differs || $spending->differs ? self::DIFFER : self::AGREE, 'income' => $income, 'spending' => $spending]);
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
