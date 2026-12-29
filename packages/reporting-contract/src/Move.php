<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * POST /api/v1/moves: goods asked of, or sent to, another shop of the same
 * owner (contract 1.11). The console keeps each move and passes it on; it
 * never changes either shop's stock: each shop records its own stock when it
 * sends or receives. GET /api/v1/moves gives a shop every move touching it
 * that is open (asked, sent) or closed in the last 30 days.
 *
 * The id is a UUID made by the side that starts the move. Who may say what:
 *   a new "ask"   starts as asked, by the shop that wants the goods (to_ref)
 *   a new "send"  starts as sent, by the shop the goods leave (from_ref)
 *   asked    -> sent or refused, by from_ref (the lines may change: only
 *               what really leaves is sent)
 *   asked    -> cancelled, by to_ref (it asked, the other side has not acted)
 *   sent     -> received, by to_ref, with received_qty on every line (less
 *               than qty is a difference to look into)
 *   sent     -> cancelled, by from_ref, for a "send" not yet received
 *   cancelled -> sent, by from_ref, for an "ask": the goods had already left
 *               when it was withdrawn, and are on their way all the same (1.12)
 *   cancelled -> received, by to_ref: it was sent and taken back, and the
 *               goods arrived all the same (1.12). Only when the sender can
 *               take them off its stock again: the owner's warehouse in the
 *               console, or, for a "send", a shop whose last trade, stock or
 *               move document says 1.12 or higher.
 *   nothing  -> cancelled, by the side that would have started it: it was
 *               started and taken back without Internet, and the first word
 *               of it here is that it is over (1.12). It is kept, closed.
 * Anything else is refused with 409 and the move as it stands. The same
 * state posted again changes nothing and is accepted.
 *
 * The owner's warehouse is run by people in the console (1.12), so its steps
 * do not come as documents. Being on the spot, it may also take back goods it
 * sent as the answer to an "ask", as long as they are not received: that ask
 * is then cancelled, and is never sent again.
 *
 * An order of the owner (1.12) is an "ask" the console starts itself, as if
 * the shop the goods go to had asked: started_by is that shop, "origin" is
 * "owner", and "by" names who ordered. Only the owner may withdraw it, on the
 * console, while it is still asked: the shop's own "cancelled" gets 409. A
 * move started by a shop has "origin" null. Shops never send "origin".
 *
 * Locations (1.12): "to_place" and "from_place" {id, name} name the business
 * location of the shop the goods go to, or leave. Left out on a later step,
 * they stay as they were.
 *
 * Codes (1.12): when the owner has a product list in the console, each side
 * reads and writes the move in its own product codes; the console translates.
 * A line whose product is not known at the receiving side comes with
 * "to_match": true, and "name" is then the sender's: the receiver says which of
 * its own products it is, or makes a new one, and answers in "matched_sku"
 * beside the "sku" it was given. That "sku" is a code nothing has at the side
 * that reads it, nor another line of the same move: the sender's own when it is
 * free there, else one made from it ("0040-2"), so a new product can be made
 * under it. A line of an "ask" that its sender does not have reads the same
 * way there, without "to_match": nothing is found under its code.
 * Only the console writes "to_match"; "matched_sku" comes with "received" and
 * never before, and may stand on any line.
 *
 * A "cost" that is absent, zero or below is not known, and never a cost of 0.
 */
final class Move
{
    public const DOCUMENT = 'move';

    public const VERSION = 1;

    public const ASK = 'ask';

    public const SEND = 'send';

    public const ASKED = 'asked';

    public const REFUSED = 'refused';

    public const SENT = 'sent';

    public const RECEIVED = 'received';

    public const CANCELLED = 'cancelled';

    public const STATES = [self::ASKED, self::REFUSED, self::SENT, self::RECEIVED, self::CANCELLED];

    public const OPEN = [self::ASKED, self::SENT];

    /** Who started it: the owner, on the console. Null is one of the two shops. */
    public const OWNER = 'owner';

    public const MAX_LINES = 200;

    public const NOTE_MAX = 500;

    /** decide(): a new move, a step forward, the same state again, a step not allowed, or a start that cannot be. */
    public const NEW = 'new';

    public const STEP = 'step';

    public const REPEAT = 'repeat';

    public const CONFLICT = 'conflict';

    public const INVALID = 'invalid';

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

        if (! is_string($document['id'] ?? null)
            || preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $document['id']) !== 1) {
            $errors[] = 'id must be a UUID made by the side that starts the move.';
        }

        if (! in_array($document['kind'] ?? null, [self::ASK, self::SEND], true)) {
            $errors[] = 'kind must be ask or send.';
        }

        $state = $document['state'] ?? null;
        if (! in_array($state, self::STATES, true)) {
            $errors[] = 'state must be one of '.implode(', ', self::STATES).'.';
        }

        foreach (['from_ref', 'to_ref'] as $f) {
            if (! Shop::isText($document[$f] ?? null, 64)) {
                $errors[] = $f.' is required.';
            }
        }
        if (($document['from_ref'] ?? 1) === ($document['to_ref'] ?? 2)) {
            $errors[] = 'from_ref and to_ref must be two different shops.';
        }

        if (! Shop::isMoment($document['at'] ?? null)) {
            $errors[] = 'at must be a UTC moment.';
        }

        $by = $document['by'] ?? null;
        if (! is_array($by) || array_diff(array_keys($by), ['staff_number', 'name']) !== []
            || ! Shop::isTextOrNull($by['staff_number'] ?? null, Shop::PERSON_MAX) || ! Shop::isTextOrNull($by['name'] ?? null, Shop::PERSON_MAX)) {
            $errors[] = 'by may carry only staff_number and name.';
        }

        foreach (['from_place', 'to_place'] as $f) {
            if (($document[$f] ?? null) !== null && ! Shop::isPlace($document[$f])) {
                $errors[] = $f.' needs the id and the name of a location, or is left out.';
            }
        }

        if (! Shop::isTextOrNull($document['note'] ?? null, self::NOTE_MAX)) {
            $errors[] = sprintf('note must be text of at most %d characters, or null.', self::NOTE_MAX);
        }

        $lines = $document['lines'] ?? null;
        if (! is_array($lines) || $lines === [] || count($lines) > self::MAX_LINES || array_keys($lines) !== range(0, count($lines) - 1)) {
            return array_merge($errors, [sprintf('lines must be a list of 1 to %d lines.', self::MAX_LINES)]);
        }

        foreach ($lines as $i => $line) {
            $problem = is_array($line) ? self::lineProblem($line, $state === self::RECEIVED) : 'is not an object';
            if ($problem !== null) {
                $errors[] = sprintf('Line %d %s.', $i + 1, $problem);
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private static function lineProblem(array $line, bool $received): ?string
    {
        if (! Shop::isSku($line['sku'] ?? null)) {
            return 'needs a product code';
        }
        if (! Shop::isText($line['name'] ?? null, Shop::NAME_MAX)) {
            return 'needs a name';
        }
        if (! Shop::isQty($line['qty'] ?? null) || str_starts_with($line['qty'], '-') || preg_match('/^0(\.0+)?$/', $line['qty']) === 1) {
            return 'needs a quantity above zero';
        }
        foreach (['cost', 'price'] as $f) {
            if (($line[$f] ?? null) !== null && ! Shop::isMoney($line[$f])) {
                return 'has '.$f.' that is not an amount';
            }
        }
        foreach (['category', 'unit'] as $f) {
            if (! Shop::isTextOrNull($line[$f] ?? null, Shop::NAME_MAX)) {
                return 'has a '.$f.' that is too long';
            }
        }
        $got = $line['received_qty'] ?? null;
        if ($received && (! Shop::isQty($got) || str_starts_with($got, '-'))) {
            return 'needs received_qty when the goods are received (0 or more)';
        }
        if (! $received && $got !== null) {
            return 'carries received_qty before the goods are received';
        }
        $matched = $line['matched_sku'] ?? null;
        if ($matched !== null && (! $received || ! Shop::isSku($matched))) {
            return $received ? 'has a matched_sku that is not a product code' : 'carries matched_sku before the goods are received';
        }

        return null;
    }

    /**
     * May this shop say this now?
     *
     * @param  array{kind: string, state: string, origin?: ?string, late_ok?: bool}|null  $current  the move as the console holds it, null when new;
     *                                                                                            late_ok: it had been sent, and its sender can take the goods off its stock again
     * @param  array<string, mixed>  $document  a valid move document
     * @param  string  $caller  the institution_ref of the shop that signed it
     */
    public static function decide(?array $current, array $document, string $caller): string
    {
        $byFrom = $caller === $document['from_ref'];
        $state = $document['state'];

        if ($current === null) {
            return ($document['kind'] === self::ASK && $state === self::ASKED && ! $byFrom)
                || ($document['kind'] === self::SEND && $state === self::SENT && $byFrom)
                // Started and taken back before the first word of it could be said.
                || ($state === self::CANCELLED && $byFrom === ($document['kind'] === self::SEND))
                ? self::NEW : self::INVALID;
        }

        if ($current['kind'] !== $document['kind']) {
            return self::CONFLICT;
        }

        if ($current['state'] === $state) {
            return self::REPEAT;
        }

        $ok = match ($current['state']) {
            self::ASKED => ($byFrom && in_array($state, [self::SENT, self::REFUSED], true))
                || (! $byFrom && $state === self::CANCELLED && $current['kind'] === self::ASK && ($current['origin'] ?? null) !== self::OWNER),
            // A shop's ask is only ever cancelled before it is answered: what left meanwhile really left. A late
            // repeat of a cancelled "send" brings nothing back; that its goods arrived, the receiver alone knows.
            self::CANCELLED => ($byFrom && $state === self::SENT && $current['kind'] === self::ASK)
                || (! $byFrom && $state === self::RECEIVED && ($current['late_ok'] ?? false)),
            self::SENT => (! $byFrom && $state === self::RECEIVED)
                || ($byFrom && $state === self::CANCELLED && $current['kind'] === self::SEND),
            default => false,
        };

        return $ok ? self::STEP : self::CONFLICT;
    }

    /**
     * May the owner still withdraw this order? Only his own, and only until it is answered.
     *
     * @param  array{state: string, origin?: ?string}  $current
     */
    public static function ownerMayWithdraw(array $current): bool
    {
        return ($current['origin'] ?? null) === self::OWNER && $current['state'] === self::ASKED;
    }
}
