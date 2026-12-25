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
        $this->put(1, $this->row, $title);
        $this->style($this->row, 1, $span)->getFont()->setBold(true)->setSize(15)->getColor()->setRGB(self::INK);
        $this->ws->getRowDimension($this->row)->setRowHeight(24);
        $this->row++;
        if ($sub) {
            $this->put(1, $this->row, $sub);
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
            $this->put($i + 1, $this->row, (string) $label);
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
        $cells = array_values($cells);
        $width = $span ?? max($this->cols, count($cells));
        foreach ($cells as $i => $cell) {
            $this->cell($i + 1, $cell);
        }
        $r = $this->row;
        $all = $this->style($r, 1, $width);
        $all->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        match ($kind) {
            'section' => (function () use ($all, $r, $width) {
                $all->getFont()->setBold(true)->getColor()->setRGB(self::INK);
                $all->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SECTION);
                $this->ws->getRowDimension($r)->setRowHeight(20);
                if ($width > 1) {
                    $this->ws->mergeCells([1, $r, $width, $r]);
                }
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
            'wrap' => (function () use ($r, $cells) {
                $this->style($r, 2, 1)->getAlignment()->setWrapText(true);
                $this->ws->getRowDimension($r)->setRowHeight(max(15, 15 * (int) ceil(mb_strlen((string) ($cells[1] ?? '')) / 95)));
            })(),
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
        $this->row++;

        return $this;
    }

    /**
     * Many plain rows at once (text, number or null), looking as row() makes
     * them. For a list of thousands: styling each row by itself takes minutes.
     *
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    public function rows(iterable $rows): self
    {
        $first = $this->row;
        foreach ($rows as $cells) {
            foreach (array_values($cells) as $i => $value) {
                $this->put($i + 1, $this->row, $value);
            }
            $this->row++;
        }
        if ($this->row > $first) {
            $this->ws->getStyle([1, $first, $this->cols, $this->row - 1])->applyFromArray([
                'alignment' => ['vertical' => Alignment::VERTICAL_TOP],
                'borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::RULE]]],
            ], false);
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

    private function cell(int $col, mixed $cell): void
    {
        $opts = is_array($cell) ? $cell : ['v' => $cell];
        $v = $opts['v'] ?? null;
        $this->put($col, $this->row, $v, $opts['fmt'] ?? null);

        $style = $this->ws->getStyle([$col, $this->row]);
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

    private function put(int $col, int $row, mixed $v, ?string $fmt = null): void
    {
        if ($v === null || $v === '') {
            return;
        }
        if ($v instanceof \DateTimeInterface) {
            $this->ws->setCellValue([$col, $row], \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($v));
            $this->ws->getStyle([$col, $row])->getNumberFormat()->setFormatCode($fmt ?? 'dd/mm/yyyy');

            return;
        }
        if (is_int($v) || is_float($v)) {
            $this->ws->setCellValue([$col, $row], $v);
            $this->ws->getStyle([$col, $row])->getNumberFormat()->setFormatCode($fmt ?? (is_int($v) ? '#,##0' : '#,##0.0#'));

            return;
        }
        // Text stays text: never read as a formula or a date.
        $this->ws->setCellValueExplicit([$col, $row], (string) $v, DataType::TYPE_STRING);
    }

    private function style(int $row, int $col, int $span): \PhpOffice\PhpSpreadsheet\Style\Style
    {
        return $this->ws->getStyle([$col, $row, $col + max(1, $span) - 1, $row]);
    }
}
