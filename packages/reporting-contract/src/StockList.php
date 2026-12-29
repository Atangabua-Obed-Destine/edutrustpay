<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * POST /api/v1/stock: a shop's whole stock list (contract 1.11), replacing
 * the last one it sent when generated_at is newer. At most 5000 lines.
 *
 * Each line: sku (the same code in every shop of the owner: the key between
 * shops), name, category, unit, qty, cost and price per unit, alert level,
 * sold in the last 30 and 90 days, last sold, in stock since, on order.
 * A product whose code does not fit the pattern is left out by the shop and
 * counted in `skipped`, so the console can say the list is not complete.
 *
 * `role` (optional, 1.12): "shop" or "warehouse"; left out is a shop.
 *
 * GET /api/v1/sister-stock gives a shop what the other places of its owner
 * hold: per branch ref, name, role (1.12), as_of and items {sku, name, qty}.
 * When the one that asks is a warehouse in the console, each item also has
 * sold_30, sold_90, on_order and alert, so that it knows what to send where.
 * Never a cost, a price or a profit. 403 when the owner does not share stock.
 */
final class StockList
{
    public const DOCUMENT = 'stock';

    public const VERSION = 1;

    public const MAX_ITEMS = 5000;

    /**
     * @param  array<string, mixed>  $document
     * @return array<int, string>
     */
    public static function errors(array $document): array
    {
        $errors = Shop::headErrors($document, self::DOCUMENT, self::VERSION);
        if ($errors !== [] && (($document['document'] ?? null) !== self::DOCUMENT || ($document['version'] ?? null) !== self::VERSION)) {
            return $errors;
        }

        if (array_key_exists('currency', $document) && (! is_string($document['currency']) || preg_match('/^[A-Z]{3}$/', $document['currency']) !== 1)) {
            $errors[] = 'currency must be a three-letter code.';
        }

        if (! Shop::isCount($document['skipped'] ?? null)) {
            $errors[] = 'skipped must be a whole number (0 when nothing was left out).';
        }

        $items = $document['items'] ?? null;
        if (! is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
            return array_merge($errors, ['items must be a list.']);
        }

        if (count($items) > self::MAX_ITEMS) {
            return array_merge($errors, [sprintf('At most %d lines in one stock list.', self::MAX_ITEMS)]);
        }

        $seen = [];
        foreach ($items as $i => $item) {
            $problem = is_array($item) ? self::itemProblem($item) : 'is not an object';
            if ($problem !== null) {
                $errors[] = sprintf('Line %d%s %s.', $i + 1, is_array($item) && is_string($item['sku'] ?? null) ? ' ('.$item['sku'].')' : '', $problem);

                continue;
            }
            $key = strtolower($item['sku']);
            if (isset($seen[$key])) {
                $errors[] = sprintf('Line %d (%s) repeats a product code.', $i + 1, $item['sku']);
            }
            $seen[$key] = true;
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function itemProblem(array $item): ?string
    {
        if (! Shop::isSku($item['sku'] ?? null)) {
            return 'needs a product code of letters, digits, dot, dash or underscore (at most 64)';
        }
        if (! Shop::isText($item['name'] ?? null, Shop::NAME_MAX)) {
            return 'needs a name';
        }
        foreach (['category', 'unit'] as $f) {
            if (! Shop::isTextOrNull($item[$f] ?? null, Shop::NAME_MAX)) {
                return 'has a '.$f.' that is too long';
            }
        }
        foreach (['qty', 'sold_30', 'sold_90'] as $f) {
            if (! Shop::isQty($item[$f] ?? null)) {
                return 'needs '.$f.' as a quantity';
            }
        }
        foreach (['alert', 'on_order'] as $f) {
            if (array_key_exists($f, $item) && $item[$f] !== null && ! Shop::isQty($item[$f])) {
                return 'has '.$f.' that is not a quantity';
            }
        }
        foreach (['cost', 'price'] as $f) {
            if (! Shop::isMoney($item[$f] ?? null)) {
                return 'needs '.$f.' as an amount';
            }
        }
        foreach (['last_sold', 'in_stock_since'] as $f) {
            if (($item[$f] ?? null) !== null && ! Shop::isDate($item[$f])) {
                return 'has '.$f.' that is not a date';
            }
        }

        return null;
    }
}
