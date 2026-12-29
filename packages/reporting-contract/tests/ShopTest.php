<?php

declare(strict_types=1);

namespace EdutrustPay\Contract\Tests;

use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\MoveCode;
use EdutrustPay\Contract\Shop;
use EdutrustPay\Contract\StockList;
use EdutrustPay\Contract\Trade;
use PHPUnit\Framework\TestCase;

/**
 * Contract 1.11: a business body's shops. Trade, stock and move documents, and
 * who may move a move forward.
 */
final class ShopTest extends TestCase
{
    private const DOUALA = '8d2f6a1e-1c2b-4c1d-9a51-3e7f0b6a2c11';

    private const YAOUNDE = '4b0c7f52-77a1-4e0e-8f5e-2d9c3a1b6e22';

    /** @return array<string, mixed> */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../fixtures/shops/'.$name.'.json'), true);
    }

    public function test_the_version_that_brings_the_shops(): void
    {
        $this->assertSame('1.12', ContractVersion::CURRENT);
        $this->assertSame('1.11', ContractVersion::TRADE_FROM);
        $this->assertSame('1.12', ContractVersion::WAREHOUSE_FROM);
        $this->assertTrue(ContractVersion::supports('1.11'));
    }

    public function test_the_fixtures_are_valid_and_survive_being_sent(): void
    {
        $this->assertSame([], Trade::errors($this->fixture('trade'), '2026-12-24'));
        $this->assertSame([], StockList::errors($this->fixture('stock')));
        $this->assertSame([], Move::errors($this->fixture('move-ask')));
        $this->assertSame([], Move::errors($this->fixture('move-received')));

        $sent = Canonical::decode(Canonical::encode($this->fixture('trade')));
        $this->assertSame([], Trade::errors($sent, '2026-12-24'));
    }

    public function test_profit_is_worked_out_from_amount_returns_and_cost(): void
    {
        $this->assertSame('660000.00', Trade::profit($this->fixture('trade')['days'][0]['sales']));
    }

    public function test_a_trade_post_is_refused_when_its_days_cannot_be(): void
    {
        $doc = $this->fixture('trade');
        $doc['days'][1]['date'] = '2026-12-27';
        $this->assertStringContainsString('future', implode(' ', Trade::errors($doc, '2026-12-24')));

        $doc = $this->fixture('trade');
        $doc['days'][0]['date'] = '2025-01-01';
        $this->assertStringContainsString('500 days', implode(' ', Trade::errors($doc, '2026-12-24')));

        $doc = $this->fixture('trade');
        $doc['days'][1]['date'] = $doc['days'][0]['date'];
        $this->assertStringContainsString('twice', implode(' ', Trade::errors($doc, '2026-12-24')));

        $doc = $this->fixture('trade');
        $doc['days'] = array_fill(0, 32, $doc['days'][0]);
        $this->assertStringContainsString('At most 31', implode(' ', Trade::errors($doc, '2026-12-24')));

        $doc = $this->fixture('trade');
        $doc['timezone'] = 'Douala';
        $this->assertNotSame([], Trade::errors($doc, '2026-12-24'));
    }

    public function test_amounts_and_quantities_are_strings_written_one_way(): void
    {
        foreach (['1850000', '1850000.0', 1850000, '1,850,000.00'] as $bad) {
            $doc = $this->fixture('trade');
            $doc['days'][0]['sales']['amount'] = $bad;
            $this->assertNotSame([], Trade::errors($doc, '2026-12-24'), var_export($bad, true));
        }

        $doc = $this->fixture('trade');
        $doc['days'][0]['sales']['units'] = '9.1234';
        $this->assertNotSame([], Trade::errors($doc, '2026-12-24'));
    }

    public function test_a_seller_line_carries_four_fields_and_nothing_more(): void
    {
        $doc = $this->fixture('trade');
        $doc['days'][0]['sellers'][0]['salary'] = '150000.00';
        $this->assertStringContainsString('only staff_number, name, count and amount', implode(' ', Trade::errors($doc, '2026-12-24')));

        $doc = $this->fixture('trade');
        $doc['days'][0]['sellers'][0]['name'] = str_repeat('a', 121);
        $this->assertNotSame([], Trade::errors($doc, '2026-12-24'));
    }

    public function test_a_stock_list_needs_one_line_per_product_code(): void
    {
        $doc = $this->fixture('stock');
        $doc['items'][1]['sku'] = 'sofa-bg';
        $this->assertStringContainsString('repeats', implode(' ', StockList::errors($doc)));

        $doc = $this->fixture('stock');
        $doc['items'][0]['sku'] = 'SOFA BG';
        $this->assertNotSame([], StockList::errors($doc));

        $doc = $this->fixture('stock');
        unset($doc['skipped']);
        $this->assertNotSame([], StockList::errors($doc));

        $doc = $this->fixture('stock');
        $doc['items'] = [];
        $this->assertSame([], StockList::errors($doc), 'an empty shop is a real answer');
    }

    public function test_received_quantities_come_with_received_and_only_then(): void
    {
        $doc = $this->fixture('move-received');
        unset($doc['lines'][0]['received_qty']);
        $this->assertNotSame([], Move::errors($doc));

        $doc = $this->fixture('move-ask');
        $doc['lines'][0]['received_qty'] = '2';
        $this->assertNotSame([], Move::errors($doc));

        $doc = $this->fixture('move-ask');
        $doc['lines'][0]['qty'] = '0';
        $this->assertNotSame([], Move::errors($doc));

        $doc = $this->fixture('move-ask');
        $doc['by']['phone'] = '677000000';
        $this->assertNotSame([], Move::errors($doc));
    }

    public function test_who_may_move_a_move_forward(): void
    {
        $ask = $this->fixture('move-ask');
        $at = fn (string $state) => ['kind' => 'ask', 'state' => $state];
        $say = fn (string $state) => ['state' => $state] + $ask;

        // An ask starts with the shop that wants the goods.
        $this->assertSame(Move::NEW, Move::decide(null, $ask, self::YAOUNDE));
        $this->assertSame(Move::INVALID, Move::decide(null, $ask, self::DOUALA));
        $this->assertSame(Move::INVALID, Move::decide(null, $say('sent'), self::YAOUNDE));

        // The shop asked sends or refuses; the one that asked may cancel first.
        $this->assertSame(Move::STEP, Move::decide($at('asked'), $say('sent'), self::DOUALA));
        $this->assertSame(Move::STEP, Move::decide($at('asked'), $say('refused'), self::DOUALA));
        $this->assertSame(Move::CONFLICT, Move::decide($at('asked'), $say('sent'), self::YAOUNDE));
        $this->assertSame(Move::STEP, Move::decide($at('asked'), $say('cancelled'), self::YAOUNDE));
        $this->assertSame(Move::CONFLICT, Move::decide($at('asked'), $say('cancelled'), self::DOUALA));

        // Only the shop the goods go to says they arrived; once acted on, no cancelling.
        $this->assertSame(Move::STEP, Move::decide($at('sent'), $say('received'), self::YAOUNDE));
        $this->assertSame(Move::CONFLICT, Move::decide($at('sent'), $say('received'), self::DOUALA));
        $this->assertSame(Move::CONFLICT, Move::decide($at('sent'), $say('cancelled'), self::YAOUNDE));

        // Closed is closed; the same state again changes nothing.
        $this->assertSame(Move::CONFLICT, Move::decide($at('received'), $say('cancelled'), self::YAOUNDE));
        $this->assertSame(Move::REPEAT, Move::decide($at('sent'), $say('sent'), self::DOUALA));

        // A send starts with the shop the goods leave, which may cancel it until received.
        $send = ['kind' => 'send', 'state' => 'sent'] + $ask;
        $this->assertSame(Move::NEW, Move::decide(null, $send, self::DOUALA));
        $this->assertSame(Move::INVALID, Move::decide(null, $send, self::YAOUNDE));
        $this->assertSame(Move::STEP, Move::decide(['kind' => 'send', 'state' => 'sent'], ['state' => 'cancelled'] + $send, self::DOUALA));
    }

    public function test_a_shop_says_where_in_the_shop_its_goods_stand(): void
    {
        $doc = $this->fixture('stock-with-places');
        $this->assertSame([], StockList::errors($doc));
        $this->assertSame([], StockList::errors(Canonical::decode(Canonical::encode($doc))));

        $wrong = [
            ['places' => 'Akwa'],
            ['places' => [['id' => '1']]],
            ['places' => [['id' => 1, 'name' => 'Akwa']]],
            ['places' => [['id' => '1', 'name' => 'Akwa'], ['id' => '1', 'name' => 'Bonaberi']]],
            ['taken' => ['LIT OLD']],
            ['taken' => array_fill(0, 5001, 'A')],
        ];
        foreach ($wrong as $w) {
            $this->assertNotSame([], StockList::errors($w + $doc), json_encode($w, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
        }

        foreach ([['id' => 311], ['id' => ''], ['at' => 'Akwa'], ['at' => [['place' => '1']]], ['at' => [['place' => '1', 'qty' => 3]]]] as $w) {
            $bad = $doc;
            $bad['items'][0] = $w + $bad['items'][0];
            $this->assertNotSame([], StockList::errors($bad), json_encode($w) ?: '');
        }

        // The locations may add up to something else for a moment: qty is what counts.
        $doc['items'][0]['at'][1]['qty'] = '7';
        $this->assertSame([], StockList::errors($doc));
    }

    public function test_goods_go_to_a_location_and_a_product_not_known_there_is_matched_on_receipt(): void
    {
        $doc = $this->fixture('move-received-matched');
        $this->assertSame([], Move::errors($doc));

        $this->assertNotSame([], Move::errors(['to_place' => 'Akwa'] + $doc));
        $this->assertNotSame([], Move::errors(['from_place' => ['name' => 'Akwa']] + $doc));
        $this->assertSame([], Move::errors(['to_place' => null] + $doc));

        $bad = $doc;
        $bad['lines'][1]['matched_sku'] = 'CHEVET 03';
        $this->assertStringContainsString('matched_sku', implode(' ', Move::errors($bad)));

        $bad = $doc;
        $bad['state'] = 'sent';
        unset($bad['lines'][0]['received_qty'], $bad['lines'][1]['received_qty']);
        $this->assertStringContainsString('before the goods are received', implode(' ', Move::errors($bad)));
    }

    public function test_goods_that_arrive_after_they_were_taken_back_are_received_all_the_same(): void
    {
        $send = ['kind' => 'send', 'state' => 'received'] + $this->fixture('move-ask');
        $back = ['kind' => 'send', 'state' => 'cancelled', 'origin' => null];

        $this->assertSame(Move::CONFLICT, Move::decide($back, $send, self::YAOUNDE), 'A sender of before 1.12 would never take them off its stock.');
        $this->assertSame(Move::STEP, Move::decide($back + ['late_ok' => true], $send, self::YAOUNDE));
        $this->assertSame(Move::CONFLICT, Move::decide($back + ['late_ok' => true], $send, self::DOUALA), 'Only who received them can say so.');
        $this->assertSame(Move::CONFLICT, Move::decide(['kind' => 'ask'] + $back, ['kind' => 'ask'] + $send, self::YAOUNDE), 'Nothing had left for an ask that was withdrawn.');
        $this->assertSame(Move::STEP, Move::decide(['kind' => 'ask'] + $back + ['late_ok' => true], ['kind' => 'ask'] + $send, self::YAOUNDE), 'The warehouse had answered it, and taken the goods back.');
        $this->assertSame(Move::CONFLICT, Move::decide($back + ['late_ok' => true], ['state' => 'sent'] + $send, self::DOUALA));
    }

    public function test_a_move_started_and_taken_back_without_internet_is_kept_as_closed(): void
    {
        $say = fn (string $kind) => ['kind' => $kind, 'state' => 'cancelled'] + $this->fixture('move-ask');

        $this->assertSame(Move::NEW, Move::decide(null, $say('send'), self::DOUALA));
        $this->assertSame(Move::INVALID, Move::decide(null, $say('send'), self::YAOUNDE));
        $this->assertSame(Move::NEW, Move::decide(null, $say('ask'), self::YAOUNDE));
        $this->assertSame(Move::INVALID, Move::decide(null, $say('ask'), self::DOUALA));
    }

    public function test_both_sides_print_the_same_number_on_a_delivery_note(): void
    {
        foreach ($this->fixture('move-codes') as $c) {
            $this->assertSame($c['code'], MoveCode::of($c['id'], $c['from_ref'], $c['to_ref']));
            $this->assertTrue(MoveCode::fits($c['code'], $c['from_ref'], $c['to_ref']));
            $this->assertTrue(MoveCode::fits(' '.strtolower(str_replace('-', '', $c['code'])), $c['from_ref'], $c['to_ref']));
            $this->assertFalse(MoveCode::fits($c['code'], $c['to_ref'], $c['from_ref']), 'The paper of a move the other way round.');
        }

        // One wrong character is always seen.
        $good = 'MACQ65';
        for ($i = 0; $i < 6; $i++) {
            foreach (str_split(MoveCode::ALPHABET) as $other) {
                if ($other !== $good[$i]) {
                    $this->assertFalse(MoveCode::fits(substr_replace($good, $other, $i, 1), 'mbrd-warehouse', 'mbrd-douala'));
                }
            }
        }
        foreach (['', 'MAC-Q6', 'MAC-Q655', 'MAC-Q0O'] as $typed) {
            $this->assertFalse(MoveCode::fits($typed, 'mbrd-warehouse', 'mbrd-douala'));
        }
    }

    public function test_what_the_console_answers_is_written_as_the_contract_says(): void
    {
        foreach (['sister-stock', 'sister-stock-not-shared'] as $name) {
            foreach ($this->fixture($name)['branches'] as $b) {
                $this->assertContains($b['role'], Shop::ROLES);
                $this->assertTrue(Shop::isCount($b['unmatched']));
                $this->assertTrue(Shop::isMoment($b['as_of']));
                foreach ($b['items'] as $i) {
                    $this->assertSame(['sku', 'name', 'qty'], array_keys($i));
                }
            }
        }
        foreach (['moves-owner-order', 'moves-from-the-warehouse'] as $name) {
            foreach ($this->fixture($name)['moves'] as $m) {
                $this->assertSame([], Move::errors($m + ['document' => 'move', 'version' => 1, 'institution_ref' => $m['to_ref'], 'generated_at' => $m['at']]));
            }
        }
    }

    public function test_an_order_of_the_owner_is_withdrawn_by_the_owner_alone(): void
    {
        $ask = $this->fixture('move-ask');
        $say = fn (string $state) => ['state' => $state] + $ask;
        $order = fn (string $state) => ['kind' => 'ask', 'state' => $state, 'origin' => Move::OWNER];

        $this->assertSame(Move::CONFLICT, Move::decide($order('asked'), $say('cancelled'), self::YAOUNDE));
        $this->assertSame(Move::STEP, Move::decide(['origin' => null] + $order('asked'), $say('cancelled'), self::YAOUNDE));
        $this->assertSame(Move::STEP, Move::decide($order('asked'), $say('sent'), self::DOUALA));
        $this->assertSame(Move::STEP, Move::decide($order('asked'), $say('refused'), self::DOUALA));
        $this->assertSame(Move::STEP, Move::decide($order('sent'), $say('received'), self::YAOUNDE));

        $this->assertTrue(Move::ownerMayWithdraw($order('asked')));
        foreach (['sent', 'refused', 'received', 'cancelled'] as $state) {
            $this->assertFalse(Move::ownerMayWithdraw($order($state)), $state);
        }
        $this->assertFalse(Move::ownerMayWithdraw(['kind' => 'ask', 'state' => 'asked', 'origin' => null]));
        $this->assertFalse(Move::ownerMayWithdraw(['kind' => 'ask', 'state' => 'asked']));
    }

    public function test_goods_that_left_before_the_order_was_withdrawn_are_on_their_way(): void
    {
        $ask = $this->fixture('move-ask');
        $say = fn (string $state, string $kind = 'ask') => ['state' => $state, 'kind' => $kind] + $ask;

        foreach ([null, Move::OWNER] as $origin) {
            $cancelled = ['kind' => 'ask', 'state' => 'cancelled', 'origin' => $origin];
            $this->assertSame(Move::STEP, Move::decide($cancelled, $say('sent'), self::DOUALA));
            $this->assertSame(Move::CONFLICT, Move::decide($cancelled, $say('sent'), self::YAOUNDE), 'Only the shop they leave can say so.');
            $this->assertSame(Move::CONFLICT, Move::decide($cancelled, $say('refused'), self::DOUALA));
            $this->assertSame(Move::CONFLICT, Move::decide($cancelled, $say('received'), self::YAOUNDE));
        }

        // A late repeat of "sent" must not bring back goods its sender took back.
        $this->assertSame(Move::CONFLICT, Move::decide(['kind' => 'send', 'state' => 'cancelled'], $say('sent', 'send'), self::DOUALA));
    }
}
