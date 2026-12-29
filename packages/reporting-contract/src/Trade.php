<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * POST /api/v1/trade: how a shop's days went (contract 1.11).
 *
 * One post carries up to 31 days, oldest first, each a local date in the
 * shop's timezone, up to 500 days back. The same date sent again replaces
 * what the console holds when generated_at is newer: "today" is sent many
 * times a day, so there is no sequence and no restatement.
 *
 * A day:
 *   sales      completed sales of that day: count, amount (with tax), cost of
 *              the goods sold less goods returned, discounts given, returns
 *              recorded that day, units. Profit = amount - returns - cost.
 *   received   all the money customers handed over that day, by method
 *              (cash, mobile_money, bank, cheque, card, other); debts_collected
 *              and deposits_taken say how much of it was old debts and
 *              deposits on orders.
 *   on_credit  sold that day and not paid.  expenses  paid out of the shop.
 *   categories {name, amount, cost, units} per product category.
 *   sellers    {staff_number, name?, count, amount} per person who sold. The
 *              name is a person's: the owner chose to see sales by name. A
 *              sale by somebody outside the staff list counts in the totals
 *              only. Never pay, never a customer's name.
 *   checks     voided, below_cost, big_discounts, till_short, stock_losses,
 *              each {count, amount}.
 *
 * `now` (optional) is the shop's position at as_of: cash in the tills, what
 * customers owe (and over 60 days), what is owed to suppliers, deposits held,
 * open orders, deliveries, tills open.
 *
 * `role` (optional, 1.12): "shop" or "warehouse"; left out is a shop. A
 * warehouse never sells: its days carry no sale, and `now` what it owes.
 */
final class Trade
{
    public const DOCUMENT = 'trade';

    public const VERSION = 1;

    public const MAX_DAYS = 31;

    public const DAYS_BACK = 500;

    public const METHODS = ['cash', 'mobile_money', 'bank', 'cheque', 'card', 'other'];

    public const RECEIVED = ['cash', 'mobile_money', 'bank', 'cheque', 'card', 'other', 'debts_collected', 'deposits_taken'];

    public const SALES_MONEY = ['amount', 'cost', 'discounts', 'returns'];

    public const CHECKS = ['voided', 'below_cost', 'big_discounts', 'till_short', 'stock_losses'];

    public const NOW_MONEY = ['cash_in_tills', 'customers_owe', 'customers_owe_over_60', 'suppliers_owed', 'deposits_held'];

    public const SELLER_FIELDS = ['staff_number', 'name', 'count', 'amount'];

    /**
     * What is wrong with this document. Empty means it is acceptable.
     *
     * @param  array<string, mixed>  $document
     * @param  string|null  $today  the shop's local date today (defaults to today in its timezone)
     * @return array<int, string>
     */
    public static function errors(array $document, ?string $today = null): array
    {
        $errors = Shop::headErrors($document, self::DOCUMENT, self::VERSION);
        if ($errors !== [] && (($document['document'] ?? null) !== self::DOCUMENT || ($document['version'] ?? null) !== self::VERSION)) {
            return $errors;
        }

        if (! is_string($document['currency'] ?? null) || preg_match('/^[A-Z]{3}$/', $document['currency']) !== 1) {
            $errors[] = 'currency must be a three-letter code, e.g. XAF.';
        }

        $tz = $document['timezone'] ?? null;
        if (! Shop::isTimezone($tz)) {
            $errors[] = 'timezone must be a timezone name, e.g. Africa/Douala.';
            $tz = 'UTC';
        }

        $days = $document['days'] ?? null;
        if (! is_array($days) || $days === [] || array_keys($days) !== range(0, count($days) - 1)) {
            return array_merge($errors, ['days must be a list of at least one day.']);
        }

        if (count($days) > self::MAX_DAYS) {
            $errors[] = sprintf('At most %d days in one post.', self::MAX_DAYS);
        }

        $today ??= (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->format('Y-m-d');
        // A day ahead is tolerated: a shop's clock and the console's may sit either side of midnight.
        $latest = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        $earliest = (new \DateTimeImmutable($today))->modify('-'.self::DAYS_BACK.' days')->format('Y-m-d');

        $seen = [];
        foreach ($days as $i => $day) {
            $label = 'Day '.($i + 1);
            if (! is_array($day)) {
                $errors[] = $label.' is not an object.';

                continue;
            }

            $date = $day['date'] ?? null;
            if (! Shop::isDate($date)) {
                $errors[] = $label.' needs a date, YYYY-MM-DD.';

                continue;
            }
            $label = 'Day '.$date;

            if (isset($seen[$date])) {
                $errors[] = $label.' is sent twice.';
            }
            $seen[$date] = true;

            if ($date > $latest) {
                $errors[] = $label.' is in the future.';
            } elseif ($date < $earliest) {
                $errors[] = sprintf('%s is more than %d days back.', $label, self::DAYS_BACK);
            }

            foreach (self::dayProblems($day) as $problem) {
                $errors[] = $label.': '.$problem;
            }
        }

        if (array_key_exists('now', $document)) {
            foreach (self::nowProblems($document['now']) as $problem) {
                $errors[] = 'now: '.$problem;
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $day
     * @return array<int, string>
     */
    private static function dayProblems(array $day): array
    {
        $out = [];

        if (! is_bool($day['ended'] ?? null)) {
            $out[] = 'ended must be true or false.';
        }

        $sales = $day['sales'] ?? null;
        if (! is_array($sales)) {
            $out[] = 'sales is required.';
        } else {
            if (! Shop::isCount($sales['count'] ?? null)) {
                $out[] = 'sales.count must be a whole number.';
            }
            foreach (self::SALES_MONEY as $f) {
                if (! Shop::isMoney($sales[$f] ?? null)) {
                    $out[] = 'sales.'.$f.' must be an amount, e.g. "1850000.00".';
                }
            }
            if (! Shop::isQty($sales['units'] ?? null)) {
                $out[] = 'sales.units must be a quantity, e.g. "11".';
            }
        }

        $received = $day['received'] ?? null;
        if (! is_array($received)) {
            $out[] = 'received is required.';
        } else {
            foreach (self::RECEIVED as $f) {
                if (! Shop::isMoney($received[$f] ?? null)) {
                    $out[] = 'received.'.$f.' must be an amount.';
                }
            }
        }

        foreach (['on_credit', 'expenses'] as $f) {
            if (! Shop::isMoney($day[$f] ?? null)) {
                $out[] = $f.' must be an amount.';
            }
        }

        $categories = $day['categories'] ?? [];
        if (! is_array($categories) || count($categories) > 500) {
            $out[] = 'categories must be a list (at most 500).';
        } else {
            foreach ($categories as $j => $c) {
                if (! is_array($c) || ! Shop::isText($c['name'] ?? null, Shop::NAME_MAX)
                    || ! Shop::isMoney($c['amount'] ?? null) || ! Shop::isMoney($c['cost'] ?? null) || ! Shop::isQty($c['units'] ?? null)) {
                    $out[] = sprintf('category %d needs name, amount, cost and units.', $j + 1);
                }
            }
        }

        $sellers = $day['sellers'] ?? [];
        if (! is_array($sellers) || count($sellers) > 500) {
            $out[] = 'sellers must be a list (at most 500).';
        } else {
            foreach ($sellers as $j => $s) {
                if (! is_array($s) || array_diff(array_keys($s), self::SELLER_FIELDS) !== []) {
                    // A person's line carries these four and nothing more.
                    $out[] = sprintf('seller %d may carry only staff_number, name, count and amount.', $j + 1);

                    continue;
                }
                if (! Shop::isText($s['staff_number'] ?? null, Shop::PERSON_MAX) || ! Shop::isTextOrNull($s['name'] ?? null, Shop::PERSON_MAX)
                    || ! Shop::isCount($s['count'] ?? null) || ! Shop::isMoney($s['amount'] ?? null)) {
                    $out[] = sprintf('seller %d needs staff_number, count and amount (name up to %d characters).', $j + 1, Shop::PERSON_MAX);
                }
            }
        }

        $checks = $day['checks'] ?? null;
        if (! is_array($checks)) {
            $out[] = 'checks is required.';
        } else {
            foreach (self::CHECKS as $f) {
                if (! is_array($checks[$f] ?? null) || ! Shop::isCount($checks[$f]['count'] ?? null) || ! Shop::isMoney($checks[$f]['amount'] ?? null)) {
                    $out[] = 'checks.'.$f.' needs count and amount.';
                }
            }
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private static function nowProblems($now): array
    {
        if (! is_array($now)) {
            return ['must be an object.'];
        }

        $out = [];
        if (! Shop::isMoment($now['as_of'] ?? null)) {
            $out[] = 'as_of must be a UTC moment.';
        }
        foreach (self::NOW_MONEY as $f) {
            if (! Shop::isMoney($now[$f] ?? null)) {
                $out[] = $f.' must be an amount.';
            }
        }
        $orders = $now['orders_open'] ?? null;
        if (! is_array($orders) || ! Shop::isCount($orders['count'] ?? null) || ! Shop::isMoney($orders['amount'] ?? null)) {
            $out[] = 'orders_open needs count and amount.';
        }
        $deliveries = $now['deliveries'] ?? null;
        if (! is_array($deliveries)) {
            $out[] = 'deliveries needs today, late and next_7_days.';
        } else {
            foreach (['today', 'late', 'next_7_days'] as $f) {
                if (! Shop::isCount($deliveries[$f] ?? null)) {
                    $out[] = 'deliveries.'.$f.' must be a whole number.';
                }
            }
        }
        if (! Shop::isCount($now['tills_open'] ?? null)) {
            $out[] = 'tills_open must be a whole number.';
        }

        return $out;
    }

    /** Profit of a day: amount - returns - cost. */
    public static function profit(array $sales): string
    {
        return Money::of($sales['amount'])->subtract(Money::of($sales['returns']))->subtract(Money::of($sales['cost']))->value();
    }
}
