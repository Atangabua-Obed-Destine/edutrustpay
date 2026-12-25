<?php

namespace App\Support\Excel;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An Excel workbook in the console's house style, for every download: an
 * "About this file" sheet first (what it is, for whom, when, how to read it),
 * then sheets with a title, a coloured header row that stays in view, totals
 * in bold, numbers as numbers, and pages that print across one sheet wide.
 *
 * Every text goes in as text, never as a formula: a name or a description
 * that starts with "=" cannot run anything in the reader's Excel.
 */
final class Workbook
{
    private Spreadsheet $book;

    private bool $fresh = true;

    public function __construct(string $title, ?string $subject = null)
    {
        $this->book = new Spreadsheet;
        $this->book->getProperties()
            ->setCreator(platform_name())
            ->setLastModifiedBy(platform_name())
            ->setTitle(mb_substr($title, 0, 250))
            ->setSubject((string) $subject)
            ->setCompany((string) \App\Support\BodyContext::currentBody()?->name);
        $this->book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
    }

    /** A new sheet; Excel allows 31 characters and none of : \ / ? * [ ]. */
    public function sheet(string $name): Sheet
    {
        $ws = $this->fresh ? $this->book->getActiveSheet() : $this->book->createSheet();
        $this->fresh = false;
        $ws->setTitle(mb_substr(trim(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $name)), 0, 31) ?: 'Sheet');

        return new Sheet($ws);
    }

    /**
     * The first sheet: what the file is, the facts about it, how to read it.
     *
     * @param  array<string, string|int|null>  $facts  label => value
     * @param  list<string>  $howToRead
     * @param  array<string, string>  $sheets  sheet name => what it holds
     */
    public function about(string $title, string $intro, array $facts, array $howToRead, array $sheets = []): self
    {
        $s = $this->sheet(__('About this file'));
        $s->widths([30, 95]);
        $s->heading($title, $intro, 2);

        foreach ($facts + [__('Downloaded') => local_time(now()).' · '.(auth()->user()?->name ?? ''), __('From') => platform_name().' · '.url('/')] as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $s->row([$label, (string) $value], 'label');
        }

        if ($sheets) {
            $s->gap()->row([__('In this file')], 'section', span: 2);
            foreach ($sheets as $name => $what) {
                $s->row([$name, $what], 'label');
            }
        }

        if ($howToRead) {
            $s->gap()->row([__('How to read it')], 'section', span: 2);
            foreach ($howToRead as $line) {
                $s->row(['•', $line], 'wrap');
            }
        }

        $s->ws()->getSheetView()->setZoomScale(110);
        $s->printSetup(portrait: true);

        return $this;
    }

    public function download(string $filename): StreamedResponse
    {
        $this->book->setActiveSheetIndex(0);
        $writer = new Xlsx($this->book);

        return response()->streamDownload(fn () => $writer->save('php://output'), $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** For tests: the workbook itself. */
    public function spreadsheet(): Spreadsheet
    {
        return $this->book;
    }

    /** A share (0.996) as a cell in percent, whole unless that would say 0% or 100% of what is not (as share_number() does). */
    public static function share(float|int $share): array
    {
        $decimals = 0;

        while ($decimals < 4 && in_array(round($share * 100, $decimals), [0.0, 100.0], true) && ! in_array(round($share * 100, 8), [0.0, 100.0], true)) {
            $decimals++;
        }

        return ['v' => $share, 'fmt' => '0'.($decimals ? '.'.str_repeat('0', $decimals) : '').'%'];
    }

    /** A figure as a number Excel can add up: "12.000000" → 12, "72.40" → 72.4, empty → null. */
    public static function num(mixed $value): int|float|null
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;

        return floor($f) === $f && abs($f) < PHP_INT_MAX ? (int) $f : $f;
    }

    /** A safe file name: the words of the title, no spaces or accents. */
    public static function filename(string ...$parts): string
    {
        return implode('-', array_filter(array_map(fn ($p) => \Illuminate\Support\Str::slug($p), $parts))).'.xlsx';
    }
}
