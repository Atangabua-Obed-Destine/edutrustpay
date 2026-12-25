<?php

namespace Tests\Feature;

use App\Support\BodyContext;
use App\Support\Excel\Workbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

/**
 * A sheet styles the first row of each shape and hands its look to the rows
 * like it. Setting every row's style by itself took a quarter of a minute for
 * a hundred schools; every row must still look as if it had been.
 */
class WorkbookLooksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
    }

    public function test_a_row_looks_the_same_the_first_time_and_every_time_after(): void
    {
        $rows = [
            ['data', ['St Mary', 12000, 0.5, null, new \DateTimeImmutable('2026-11-05')]],
            ['data', ['St Mary', ['v' => 'not sent', 'muted' => true], ['v' => 0.25, 'fmt' => '0%'], ['v' => -5, 'bad' => true], '']],
            ['data', [['v' => 'A heading', 'bold' => true], ['v' => 1, 'center' => true]]],
            ['sub', ['Of which', 3]],
            ['total', ['Total', 15000, 1.5]],
            ['note', ['How many it covers', '2 of 3']],
            ['section', ['Income']],
            ['label', ['Month', 'November 2026']],
            ['wrap', ['•', str_repeat('A long line. ', 30)]],
            ['colhead', ['One', 'Two']],
        ];
        $book = new Workbook('Test');
        $sheet = $book->sheet('One');
        $sheet->heading('Title', null, 5);
        $first = $sheet->currentRow();
        foreach (range(1, 3) as $time) {
            foreach ($rows as [$kind, $cells]) {
                $sheet->row($cells, $kind, $kind === 'sub' ? 1 : 0);
            }
        }

        $ws = $sheet->ws();
        foreach ($rows as $n => [$kind]) {
            foreach ([1, 2] as $time) {
                $then = $first + $n + $time * count($rows);
                $this->assertSame($ws->getRowDimension($first + $n)->getRowHeight(), $ws->getRowDimension($then)->getRowHeight(), $kind);
                foreach (range('A', 'E') as $col) {
                    $this->assertEquals($ws->getStyle($col.($first + $n))->exportArray(), $ws->getStyle($col.$then)->exportArray(), "$kind, column $col");
                    $this->assertSame($ws->getCell($col.($first + $n))->getValue(), $ws->getCell($col.$then)->getValue(), "$kind, column $col");
                }
            }
        }

        // And the first of them has the look it should.
        $this->assertSame('#,##0', $ws->getStyle('B'.$first)->getNumberFormat()->getFormatCode());
        $this->assertSame('dd/mm/yyyy', $ws->getStyle('E'.$first)->getNumberFormat()->getFormatCode());
        $this->assertSame('0%', $ws->getStyle('C'.($first + 1 + count($rows)))->getNumberFormat()->getFormatCode());
        $this->assertTrue($ws->getStyle('B'.($first + 1 + count($rows)))->getFont()->getItalic());
        $this->assertTrue($ws->getStyle('A'.($first + 4 + count($rows)))->getFont()->getBold());
        $this->assertCount(3, $ws->getMergeCells(), 'Each part heading runs across the table.');
    }

    public function test_text_stays_text_in_every_row(): void
    {
        $book = new Workbook('Test');
        $sheet = $book->sheet('One');
        $sheet->rows([['=1+1', '007'], ['=2+2', '008'], ['St Mary', 5]]);

        foreach (['A1' => '=1+1', 'A2' => '=2+2', 'B1' => '007', 'B2' => '008'] as $at => $text) {
            $this->assertSame(DataType::TYPE_STRING, $sheet->ws()->getCell($at)->getDataType(), $at);
            $this->assertSame($text, $sheet->ws()->getCell($at)->getValue());
        }
        $this->assertSame(5, $sheet->ws()->getCell('B3')->getValue());
        $this->assertSame('#,##0', $sheet->ws()->getStyle('B3')->getNumberFormat()->getFormatCode(), 'A number under text has the look of a number.');
    }
}
