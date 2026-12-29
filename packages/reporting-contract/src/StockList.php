<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * POST /api/v1/stock: a shop's whole stock list (contract 1.11), replacing
 * the last one it sent when generated_at is newer. At most 5000 lines.
 *
 * Each line: sku, name, category, unit, qty, cost and price per unit, alert
 * level, sold in the last 30 and 90 days, last sold, in stock since, on order.
 * A product whose code does not fit the pattern is left out by the shop and
 * counted in `skipped`, so the console can say the list is not complete.
 *
 * The key between shops is the sku, as long as the owner has no product list
 * in the console. With one (1.12), each shop keeps its own codes and the
 * console knows which of them is which product.
 *
 * Optional since 1.12:
 *   places  the shop's own business locations: {id, name, city}
 *   taken   codes in use in the shop that are not among the items (products
 *           not sold any more, kits...), so that a new product is never sent
 *           under one of them. At most 5000; with more, left out altogether.
 * and on a line:
 *   id      the shop's own number of the product, which stays when its code
 *           or its name is changed
 *   at      how much of qty stands at which location: [{place, qty}]. A
 *           location with none is left out; qty is what counts when the sum
 *           is another.
 *
 * GET /api/v1/sister-stock gives a shop what the other places of its owner
 * hold: per branch ref, name, role (1.12: "shop" or "warehouse"), as_of, items
 * {sku, name, qty} in the codes of the shop that asks, and unmatched (1.12):
 * how many products of that branch are left out because nobody has said yet
 * which of the asking shop's products they are. Never a cost, a price or a
 * profit. When the owner does not share stock: 403, but with a warehouse 200
 * with the warehouse alone and no items, so that goods can still go back to it.
 */
final class StockList
{
    public const DOCUMENT = 'stock';

    public const VERSION = 1;

    public const MAX_ITEMS = 5000;

    public const MAX_TAKEN = 5000;

    public const MAX_PLACES = 200;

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

        $errors = array_merge($errors, self::placesProblems($document['places'] ?? []), self::takenProblems($document['taken'] ?? []));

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
        if (($item['id'] ?? null) !== null && ! Shop::isText($item['id'], Shop::ID_MAX)) {
            return 'has an id that is not text of at most '.Shop::ID_MAX.' characters';
        }
        $at = $item['at'] ?? [];
        if (! is_array($at) || count($at) > self::MAX_PLACES) {
            return 'has "at" that is not a list of locations';
        }
        foreach ($at as $a) {
            if (! is_array($a) || ! Shop::isText($a['place'] ?? null, Shop::ID_MAX) || ! Shop::isQty($a['qty'] ?? null)) {
                return 'needs a place and a quantity in each part of "at"';
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private static function placesProblems($places): array
    {
        if (! is_array($places) || count($places) > self::MAX_PLACES) {
            return [sprintf('places must be a list of at most %d locations.', self::MAX_PLACES)];
        }

        $out = [];
        $seen = [];
        foreach (array_values($places) as $i => $p) {
            if (! Shop::isPlace($p) || ! Shop::isTextOrNull($p['city'] ?? null, Shop::NAME_MAX)) {
                $out[] = sprintf('Location %d needs an id and a name (and a city that is text, or none).', $i + 1);
            } elseif (isset($seen[$p['id']])) {
                $out[] = sprintf('Location %d repeats an id.', $i + 1);
            } else {
                $seen[$p['id']] = true;
            }
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private static function takenProblems($taken): array
    {
        if (! is_array($taken) || count($taken) > self::MAX_TAKEN) {
            return [sprintf('taken must be a list of at most %d product codes, or left out.', self::MAX_TAKEN)];
        }

        foreach (array_values($taken) as $i => $sku) {
            if (! Shop::isSku($sku)) {
                return [sprintf('Code %d in taken is not a product code.', $i + 1)];
            }
        }

        return [];
    }
}
