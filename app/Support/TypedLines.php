<?php

namespace App\Support;

use App\Services\Warehouse\Refused;
use Illuminate\Http\Request;

/**
 * The lines of a form with goods (components/goods, resources/js/goods.js):
 * one field with all of them, and beside it how many there are. A server cuts
 * a form of many fields and says nothing; here a part that is missing is seen.
 */
final class TypedLines
{
    /** More than any form here has, and far less than would hold a server up. */
    private const LONGEST = 2_000_000;

    /**
     * @return list<array<string, mixed>> each as it was typed: every value a string, a truth, or not there
     */
    public static function read(Request $request, int $max, bool $mayBeEmpty = false): array
    {
        $said = $request->input('lines');
        $lines = is_string($said) && strlen($said) <= self::LONGEST ? json_decode($said, true) : null;

        if (! is_array($lines) || ! array_is_list($lines) || count($lines) !== (int) $request->input('count') || array_filter($lines, fn ($l) => ! is_array($l))) {
            throw Refused::because('lines', __('The goods did not arrive whole. Nothing was saved: look at them again and press the button once more.'));
        }
        if ($lines === [] && ! $mayBeEmpty) {
            throw Refused::because('lines', __('Add at least one product.'));
        }
        if (count($lines) > $max) {
            throw Refused::because('lines', __('At most :max products on one form. Send the others on a second one.', ['max' => $max]));
        }

        return array_map(fn (array $l) => array_map(fn ($v) => is_bool($v) ? $v : (is_scalar($v) ? trim((string) $v) : null), $l), $lines);
    }

    /**
     * What was typed, for a form that comes back with a mistake in it: as the
     * component wants its lines. Null for a form opened anew.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function old(): ?array
    {
        $said = old('lines');
        $lines = is_string($said) ? json_decode($said, true) : null;
        if (! is_array($lines) || ! array_is_list($lines)) {
            return null;
        }

        return array_values(array_map(fn (array $l) => array_filter([
            'id' => (string) ($l['product'] ?? $l['line'] ?? ''),
            'values' => (object) array_map(fn ($v) => (string) $v, array_filter(array_diff_key($l, array_flip(['product', 'line', 'pick', 'as_new'])), 'is_scalar')),
            'pick' => is_scalar($l['pick'] ?? null) ? (string) $l['pick'] : null,
            'as_new' => ! empty($l['as_new']) ?: null,
        ], fn ($v) => $v !== null), array_filter($lines, 'is_array')));
    }
}
