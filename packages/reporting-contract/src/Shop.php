<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * What the three shop documents of contract 1.11 (trade, stock, move) share:
 * how an amount, a quantity, a product code, a date and a moment are written.
 *
 * A business body is one owner's group of shops (branches), each its own
 * install with its own database, sometimes offline. Each shop says how its
 * days went (Trade), what it holds (StockList), and what goods it asks of or
 * sends to another shop of the same owner (Move). The console holds them,
 * compares the shops, and passes moves on; it never changes a shop's stock.
 */
final class Shop
{
    /** An amount: a decimal string with exactly two decimals, "4200000.00". */
    public const MONEY = '/^-?(0|[1-9][0-9]*)\.[0-9]{2}$/';

    /** A quantity: a decimal string with up to three decimals, "4", "2.5". */
    public const QTY = '/^-?(0|[1-9][0-9]*)(\.[0-9]{1,3})?$/';

    /** A product code, the same in every shop of one owner: the key between shops. */
    public const SKU = '/^[A-Za-z0-9._-]{1,64}$/';

    public const DATE = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/';

    /** A moment, in UTC: "2026-12-24T14:20:00Z" (fractions of a second allowed). */
    public const MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/';

    public const NAME_MAX = 200;

    /** The id a shop gives one of its business locations, or a product of its own (contract 1.12). */
    public const ID_MAX = 64;

    public const PERSON_MAX = 120;

    /** What a place in sister-stock is: a shop, or the owner's warehouse in the console (contract 1.12). */
    public const SHOP = 'shop';

    public const WAREHOUSE = 'warehouse';

    public const ROLES = [self::SHOP, self::WAREHOUSE];

    public static function isMoney($v): bool
    {
        return is_string($v) && preg_match(self::MONEY, $v) === 1;
    }

    public static function isQty($v): bool
    {
        return is_string($v) && preg_match(self::QTY, $v) === 1 && $v !== '-0';
    }

    public static function isSku($v): bool
    {
        return is_string($v) && preg_match(self::SKU, $v) === 1;
    }

    public static function isDate($v): bool
    {
        if (! is_string($v) || preg_match(self::DATE, $v) !== 1) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));

        return checkdate($m, $d, $y);
    }

    public static function isMoment($v): bool
    {
        return is_string($v) && preg_match(self::MOMENT, $v) === 1
            && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))
            && (int) substr($v, 11, 2) < 24 && (int) substr($v, 14, 2) < 60 && (int) substr($v, 17, 2) < 60;
    }

    public static function isText($v, int $max): bool
    {
        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= $max;
    }

    public static function isTextOrNull($v, int $max): bool
    {
        return $v === null || (is_string($v) && mb_strlen($v) <= $max);
    }

    /** A business location of a shop: its own id for it, and the name people read (contract 1.12). */
    public static function isPlace($v): bool
    {
        return is_array($v) && self::isText($v['id'] ?? null, self::ID_MAX) && self::isText($v['name'] ?? null, self::NAME_MAX);
    }

    public static function isCount($v): bool
    {
        return is_int($v) && $v >= 0;
    }

    public static function isTimezone($v): bool
    {
        return is_string($v) && in_array($v, \DateTimeZone::listIdentifiers(), true);
    }

    /**
     * The head every shop document carries.
     *
     * @param  array<string, mixed>  $document
     * @return array<int, string>
     */
    public static function headErrors(array $document, string $name, int $version): array
    {
        if (($document['document'] ?? null) !== $name) {
            return [sprintf('This is not a %s document.', $name)];
        }

        if (($document['version'] ?? null) !== $version) {
            return [sprintf('%s version %d is the only one understood here.', ucfirst($name), $version)];
        }

        $errors = [];

        if (! self::isText($document['institution_ref'] ?? null, 64)) {
            $errors[] = 'institution_ref is required.';
        }

        if (! self::isMoment($document['generated_at'] ?? null)) {
            $errors[] = 'generated_at must be a UTC moment, e.g. 2026-12-24T14:20:00Z.';
        }

        if (array_key_exists('contract_version', $document)
            && (! is_string($document['contract_version']) || ! ContractVersion::supports($document['contract_version']))) {
            $errors[] = 'contract_version is not one this console reads.';
        }

        return $errors;
    }
}
