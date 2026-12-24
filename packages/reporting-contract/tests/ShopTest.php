<?php

declare(strict_types=1);

namespace EdutrustPay\Contract\Tests;

use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Move;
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
        $this->assertSame('1.11', ContractVersion::CURRENT);
        $this->assertSame('1.11', ContractVersion::TRADE_FROM);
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
}
