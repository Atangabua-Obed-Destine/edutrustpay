<?php

namespace App\Support\Excel;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One sheet of a Workbook, written row by row.
 *
 * A cell is a value (text, number or null), or an array for a cell that needs
 * more: ['v' => value, 'muted' => true] for a grey note such as "not recorded",
 * ['v' => value, 'bad' => true] for something missing that should be noticed,
 * ['v' => value, 'fmt' => '0.0%'] for its own number format.
 */
final class Sheet
{
    public const INK = '101828';

    public const HEAD = '1E293B';

    public const SECTION = 'E8EEF6';

    public const TOTAL = 'F2F4F7';

    public const RULE = 'D0D5DD';

    public const MUTED = '667085';

    public const BAD = 'FEF3F2';

    private int $row = 1;

    private int $cols = 1;

    private ?int $headerRow = null;

    /**
     * What each kind of row looks like once it has been styled: its cells'
     * style numbers, by shape. PhpSpreadsheet compares every style with all it
     * has each time one is set, some milliseconds a row, so forty schools'
     * classes over a year took a quarter of a minute. A row of a shape already
     * seen takes the numbers over instead, and looks the same to the letter.
     *
     * @var array<string, array<int, int>>
     */
    private array $looks = [];

    public function __construct(private Worksheet $ws) {}

    public function ws(): Worksheet
    {
        return $this->ws;
    }

    public function currentRow(): int
    {
        return $this->row;
    }

    /** The title in large type, a line under it, and a blank row. */
    public function heading(string $title, ?string $sub, int $span): self
    {
        $this->cols = max($this->cols, $span);
        $this->write(1, $this->row, $title);
        $this->style($this->row, 1, $span)->getFont()->setBold(true)->setSize(15)->getColor()->setRGB(self::INK);
        $this->ws->getRowDimension($this->row)->setRowHeight(24);
        $this->row++;
        if ($sub) {
            $this->write(1, $this->row, $sub);
            $this->ws->mergeCells([1, $this->row, max(2, $span), $this->row]);
            $style = $this->style($this->row, 1, max(2, $span));
            $style->getFont()->setItalic(true)->getColor()->setRGB(self::MUTED);
            $style->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $this->ws->getRowDimension($this->row)->setRowHeight(max(16, 15 * (int) ceil(mb_strlen($sub) / 120)));
            $this->row++;
        }
        $this->row++;

        return $this;
    }

    /** The column names: white on dark, kept in view while scrolling and printed on every page. */
    public function header(array $labels, int $height = 30): self
    {
        $this->cols = max($this->cols, count($labels));
        foreach (array_values($labels) as $i => $label) {
            $this->write($i + 1, $this->row, (string) $label);
        }
        $style = $this->style($this->row, 1, count($labels));
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEAD);
        $style->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $style->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('475467');
        $this->ws->getRowDimension($this->row)->setRowHeight($height);
        $this->headerRow = $this->row;
        $this->row++;

        return $this;
    }

    /**
     * A row. $kind: data, section (a part's name across the table), total
     * (bold, shaded), sub (a breakdown under a line, indented), label (the
     * About sheet's facts), wrap (long text), note (grey italic).
     */
    public function row(array $cells, string $kind = 'data', int $indent = 0, ?int $span = null): self
    {
        $cells = array_map(fn ($cell) => is_array($cell) ? $cell : ['v' => $cell], array_values($cells));
        $width = $span ?? max($this->cols, count($cells));
        $r = $this->row;
        $shape = json_encode([$kind, $indent, $width, array_map(fn ($cell) => [
            self::format($cell['v'] ?? null, $cell['fmt'] ?? null), ...array_map(fn ($look) => ! empty($cell[$look]), ['muted', 'bad', 'bold', 'center']),
        ], $cells)]);

        if (isset($this->looks[$shape])) {
            foreach ($this->looks[$shape] as $col => $style) {
                $cell = $this->ws->getCell(Coordinate::stringFromColumnIndex($col).$r);
                if (($v = self::value($cells[$col - 1]['v'] ?? null)) !== null) {
                    $cell->setValueExplicit($v, is_string($v) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
                $cell->setXfIndex($style);
            }
        } else {
            foreach ($cells as $i => $cell) {
                $this->write($i + 1, $r, $cell['v'] ?? null);
            }
            $this->look($r, $cells, $kind, $indent, $width);
            foreach (range(1, max($width, count($cells))) as $col) {
                $this->looks[$shape][$col] = $this->ws->getCell([$col, $r])->getXfIndex();
            }
        }

        // What belongs to the row itself and not to the look of its cells.
        if ($kind === 'section') {
            $this->ws->getRowDimension($r)->setRowHeight(20);
            if ($width > 1) {
                $this->ws->mergeCells([1, $r, $width, $r]);
            }
        } elseif ($kind === 'wrap') {
            $this->ws->getRowDimension($r)->setRowHeight(max(15, 15 * (int) ceil(mb_strlen((string) ($cells[1]['v'] ?? '')) / 95)));
        }
        $this->row++;

        return $this;
    }

    /**
     * The colours, lines and letters of one row, the slow way: once for each shape of row.
     *
     * @param  list<array<string, mixed>>  $cells
     */
    private function look(int $r, array $cells, string $kind, int $indent, int $width): void
    {
        foreach ($cells as $i => $cell) {
            $this->cell($i + 1, $cell);
        }
        $all = $this->style($r, 1, $width);
        $all->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        match ($kind) {
            'section' => (function () use ($all) {
                $all->getFont()->setBold(true)->getColor()->setRGB(self::INK);
                $all->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SECTION);
            })(),
            'total' => (function () use ($all) {
                $all->getFont()->setBold(true);
                $all->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::TOTAL);
                $all->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('98A2B3');
            })(),
            'sub' => $all->getFont()->getColor()->setRGB('344054'),
            'label' => (function () use ($r) {
                $this->style($r, 1, 1)->getFont()->setBold(true);
                $this->style($r, 2, 1)->getAlignment()->setWrapText(true);
            })(),
            'wrap' => $this->style($r, 2, 1)->getAlignment()->setWrapText(true),
            'note' => $all->getFont()->setItalic(true)->getColor()->setRGB(self::MUTED),
            'colhead' => (function () use ($all) {
                $all->getFont()->setBold(true)->setSize(10)->getColor()->setRGB('344054');
                $all->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::TOTAL);
                $all->getAlignment()->setWrapText(true);
            })(),
            default => null,
        };

        if (in_array($kind, ['data', 'sub', 'total'], true)) {
            $all->getBorders()->getBottom()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB(self::RULE);
        }
        if ($indent > 0) {
            $this->style($r, 1, 1)->getAlignment()->setIndent($indent);
        }
    }

    /**
     * Many rows at once, each as row() makes it.
     *
     * @param  iterable<list<mixed>>  $rows
     */
    public function rows(iterable $rows): self
    {
        foreach ($rows as $cells) {
            $this->row($cells);
        }

        return $this;
    }

    /**
     * Columns folded away under the one before them, with a + above to open
     * them: a breakdown that is there when wanted, out of the way otherwise.
     */
    public function fold(int $from, int $to): self
    {
        if ($to < $from) {
            return $this;
        }
        $this->ws->setShowSummaryRight(false);
        for ($c = $from; $c <= $to; $c++) {
            $this->ws->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setOutlineLevel(1)->setVisible(false);
        }
        if ($from > 1) {
            $this->ws->getColumnDimension(Coordinate::stringFromColumnIndex($from - 1))->setCollapsed(true);
        }

        return $this;
    }

    public function gap(): self
    {
        $this->row++;

        return $this;
    }

    /** @param  list<int|float>  $widths  in characters, column A first */
    public function widths(array $widths): self
    {
        foreach (array_values($widths) as $i => $w) {
            $this->ws->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($w);
        }

        return $this;
    }

    /**
     * The finishing touches: the header row and the first $keepCols columns
     * stay in view, a filter on the header, and printing across one page wide
     * with the header on every page.
     */
    public function finish(int $keepCols = 1, bool $filter = true, bool $portrait = false): self
    {
        if ($this->headerRow) {
            $this->ws->freezePane([$keepCols + 1, $this->headerRow + 1]);
            if ($filter && $this->row - 1 > $this->headerRow) {
                $this->ws->setAutoFilter([1, $this->headerRow, $this->cols, $this->row - 1]);
            }
            $this->ws->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($this->headerRow, $this->headerRow);
        }

        return $this->printSetup($portrait);
    }

    public function printSetup(bool $portrait = false): self
    {
        $setup = $this->ws->getPageSetup();
        $setup->setOrientation($portrait ? PageSetup::ORIENTATION_PORTRAIT : PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0);
        $this->ws->getPageMargins()->setTop(0.5)->setBottom(0.6)->setLeft(0.4)->setRight(0.4);
        $this->ws->getHeaderFooter()->setOddFooter('&L&8'.str_replace('&', '&&', $this->ws->getTitle()).'&R&8'.__('Page').' &P / &N');

        return $this;
    }

    /** @param  array<string, mixed>  $opts */
    private function cell(int $col, array $opts): void
    {
        $style = $this->ws->getStyle([$col, $this->row]);
        if (($format = self::format($opts['v'] ?? null, $opts['fmt'] ?? null)) !== null) {
            $style->getNumberFormat()->setFormatCode($format);
        }
        if (! empty($opts['muted'])) {
            $style->getFont()->setItalic(true)->getColor()->setRGB(self::MUTED);
        }
        if (! empty($opts['bad'])) {
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::BAD);
            $style->getFont()->getColor()->setRGB('B42318');
        }
        if (! empty($opts['bold'])) {
            $style->getFont()->setBold(true);
        }
        if (! empty($opts['center'])) {
            $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
    }

    /** How a number or a date is written; null for text, which has no format. */
    private static function format(mixed $v, ?string $fmt): ?string
    {
        return match (true) {
            $v instanceof \DateTimeInterface => $fmt ?? 'dd/mm/yyyy',
            is_int($v) => $fmt ?? '#,##0',
            is_float($v) => $fmt ?? '#,##0.0#',
            default => null,
        };
    }

    private function write(int $col, int $row, mixed $v): void
    {
        if (($v = self::value($v)) !== null) {
            $this->ws->setCellValueExplicit([$col, $row], $v, is_string($v) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
        }
    }

    /** What goes in the cell: a number, text (never read as a formula or a date), or nothing. */
    private static function value(mixed $v): int|float|string|null
    {
        return match (true) {
            $v === null, $v === '' => null,
            $v instanceof \DateTimeInterface => \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($v) ?: null,
            is_int($v), is_float($v) => $v,
            default => (string) $v,
        };
    }

    private function style(int $row, int $col, int $span): \PhpOffice\PhpSpreadsheet\Style\Style
    {
        return $this->ws->getStyle([$col, $row, $col + max(1, $span) - 1, $row]);
    }
}
