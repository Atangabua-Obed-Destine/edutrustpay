<?php

namespace App\Services\Warehouse;

use App\Models\Institution;

/**
 * The lines of a move, as both ends read them.
 *
 * A stored line keeps what the one who wrote it said (sku, name, qty, cost,
 * price, category, unit), which product of the list it is (product_id), and
 * the code and the name of each end (from_sku, from_name, to_sku, to_name).
 * They are fixed when the step is written: a match made or changed later never
 * touches goods on the road, and a shop reads the lines of a step once.
 *
 * `open` names the end that does not know the product ('from' or 'to'): its
 * code there is one nothing has. A line without these is read as it was
 * written: from before 1.12, or of an owner without a product list.
 */
final class Lines
{
    private const SAID = ['sku', 'name', 'qty', 'cost', 'price', 'category', 'unit'];

    public function __construct(private Owner $owner, private Codes $codes)
    {
    }

    /**
     * The lines one end wrote in its own codes, completed for the other.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $asked  the lines of the request they answer: the one that asked keeps its own codes
     * @return list<array<string, mixed>>
     */
    public function write(Institution $from, Institution $to, bool $byFrom, array $lines, array $asked = []): array
    {
        $lines = array_map(fn (array $l) => array_filter(array_intersect_key($l, array_flip(self::SAID)), fn ($v) => $v !== null), array_values($lines));
        if (! $this->owner->hasProducts() && ! $from->isWarehouse() && ! $to->isWarehouse() && ! array_filter($asked, fn ($l) => isset($l['from_sku']))) {
            return $lines;
        }

        [$mine, $theirs, $here, $there] = $byFrom ? ['from', 'to', $from, $to] : ['to', 'from', $to, $from];
        $answers = [];
        foreach ($asked as $a) {
            $answers[strtolower((string) ($a[$mine.'_sku'] ?? $a['sku']))][] = $a;
        }

        $out = [];
        $used = [];
        foreach ($lines as $i => $l) {
            $l['product_id'] = $this->codes->productOf($here, $l['sku']);
            $l[$mine.'_sku'] = $l['sku'];
            $l[$mine.'_name'] = $l['name'];
            $key = strtolower($l['sku']);
            $answered = isset($answers[$key]) ? array_shift($answers[$key]) : null;
            if ($answered) {
                $l['product_id'] ??= $answered['product_id'] ?? null;
                $other = ['sku' => $answered[$theirs.'_sku'] ?? $answered['sku'], 'name' => $answered[$theirs.'_name'] ?? $answered['name']];
                if (($answered['open'] ?? null) === $theirs) {
                    // Ordered for an end that did not know it: known by now, or still to be said there.
                    if ($known = $this->codes->translate($here, $l['sku'], $l['name'], $there)) {
                        $other = $known;
                    } else {
                        $l['open'] = $theirs;
                    }
                }
            } else {
                $other = $this->codes->translate($here, $l['sku'], $l['name'], $there);
            }
            if ($other) {
                $l[$theirs.'_sku'] = $other['sku'];
                $l[$theirs.'_name'] = $other['name'];
                $l['product_id'] ??= $this->codes->productOf($there, $other['sku']);
                $used[strtolower($other['sku'])] = true;
            }
            $out[$i] = $l;
        }
        // The codes of the others first: what is not known there must not take one of them.
        foreach ($out as $i => $l) {
            if (! isset($l[$theirs.'_sku'])) {
                $out[$i][$theirs.'_sku'] = $code = $this->codes->free($there, $l['sku'], $used, $l['product_id'] ?? null, $l['name']);
                $out[$i][$theirs.'_name'] = $l['name'];
                $out[$i]['open'] = $theirs;
                $used[strtolower($code)] = true;
            }
        }

        return array_values($out);
    }

    /**
     * What arrived, written beside what was sent. Quantity and cost stay the
     * sender's word. Read back by the code the receiver was given, then by the
     * order of the lines; a line it does not mention did not arrive.
     *
     * @param  list<array<string, mixed>>  $sent
     * @param  list<array<string, mixed>>  $arrived
     * @return list<array<string, mixed>>
     */
    public static function received(array $sent, array $arrived): array
    {
        $sent = array_values($sent);
        $waiting = [];
        foreach ($sent as $i => $l) {
            $waiting[strtolower((string) ($l['to_sku'] ?? $l['sku']))][] = $i;
        }
        $pairs = [];
        $strays = [];
        foreach (array_values($arrived) as $a) {
            $key = strtolower((string) $a['sku']);
            if (! empty($waiting[$key])) {
                $pairs[array_shift($waiting[$key])] = $a;
            } else {
                $strays[] = $a;
            }
        }
        $left = array_values(array_diff(array_keys($sent), array_keys($pairs)));
        if ($strays && count($strays) === count($left)) {
            foreach ($strays as $n => $a) {
                $pairs[$left[$n]] = $a;
            }
        }
        foreach ($sent as $i => $l) {
            $a = $pairs[$i] ?? null;
            $sent[$i]['received_qty'] = $a ? (string) $a['received_qty'] : '0';
            if ($a && ! empty($a['matched_sku'])) {
                $sent[$i]['matched_sku'] = $a['matched_sku'];
            }
        }

        return $sent;
    }

    /**
     * A stored line as the contract writes it for one end, in its own codes.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function forEnd(array $line, bool $forFrom): array
    {
        $end = $forFrom ? 'from' : 'to';
        $out = ['sku' => $line[$end.'_sku'] ?? $line['sku'], 'name' => $line[$end.'_name'] ?? $line['name']];
        foreach (['qty', 'cost', 'price', 'category', 'unit', 'received_qty'] as $f) {
            if (isset($line[$f])) {
                $out[$f] = $line[$f];
            }
        }
        if (! $forFrom && isset($line['matched_sku'])) {
            $out['matched_sku'] = $line['matched_sku'];
        }
        if (! $forFrom && ($line['open'] ?? null) === 'to') {
            $out['to_match'] = true;
        }

        return $out;
    }

    /** What is missing of a line: sent, not arrived, and not come back since. */
    public static function missing(array $line): float
    {
        return isset($line['received_qty']) ? round(max(0, (float) $line['qty'] - (float) $line['received_qty'] - (float) ($line['came_back'] ?? 0)), 3) : 0.0;
    }
}
