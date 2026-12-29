<?php

namespace Tests\Feature\Warehouse;

use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

class SmokeTest extends WarehouseCase
{
    public function test_goods_go_round(): void
    {
        $bed = $this->product('0040', 'Lit Palissandre 160');
        $this->buy($bed, 10, 120000);
        $this->assertHeld('10', '1200000.00', $bed);

        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Lit Palissandre 160', 'id' => '7', 'qty' => '1', 'price' => '185000.00']], ['taken' => [], 'places' => [['id' => '1', 'name' => 'Akwa'], ['id' => '2', 'name' => 'Bonabéri']]]);
        $here = $this->here();
        $here->catalogue->confirm($this->douala, $bed, 'LP-160');
        $move = $here->dispatch->send($this->warehouse, $this->douala, ['id' => '2', 'name' => 'Bonabéri'], [['product' => $bed, 'qty' => BigDecimal::of(4)]], 'For the week', (string) Str::uuid());
        $this->assertHeld('6', '720000.00', $bed);

        $seen = $this->getAs($this->douala, 'moves')->assertOk()->json('moves.0');
        $this->assertSame(['LP-160', '4', '120000.00'], [$seen['lines'][0]['sku'], $seen['lines'][0]['qty'], $seen['lines'][0]['cost']]);
        $this->assertSame('Bonabéri', $seen['to_place']['name']);

        $this->receiveAt($this->douala, $move, [0 => 3])->assertStatus(200);
        $move = $this->moveOf($move->uuid);
        $this->assertSame('received', $move->state);
        $this->assertCount(1, $move->shortLines());
    }
}
