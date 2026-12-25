<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run against a cached configuration.
     *
     * A cached configuration overrides the <env> block
     * in phpunit.xml, where DB_CONNECTION=sqlite and DB_DATABASE=:memory: are
     * what keep the suite off the real database. With the cache in place those
     * are silently ignored, RefreshDatabase migrates fresh against MySQL, and
     * the first test run destroys every body, institution and report on the
     * development machine.
     *
     * So the suite stops, loudly, rather than discovering that afterwards. This
     * runs before parent::setUp(), which is where RefreshDatabase does its work.
     */
    protected function setUp(): void
    {
        $cached = __DIR__.'/../bootstrap/cache/config.php';

        if (file_exists($cached)) {
            $this->fail(
                "The configuration is cached, so phpunit.xml's sqlite settings are being ignored\n"
                ."and this suite would run against the real MySQL database — destroying it.\n\n"
                ."  php artisan config:clear     # then run the tests\n"
                ."See tests/TestCase.php."
            );
        }

        parent::setUp();
    }

    /**
     * A downloaded Excel workbook read back: each sheet's rows, as lists of
     * cell values, keyed by the sheet's name.
     *
     * @return array<string, list<list<mixed>>>
     */
    protected function workbook(string $bytes): array
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $bytes);

        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($file);
            $sheets = [];
            foreach ($book->getWorksheetIterator() as $sheet) {
                $sheets[$sheet->getTitle()] = array_map(fn ($row) => array_values(array_filter($row, fn ($v) => $v !== null)), $sheet->toArray(null, false, false, false));
            }

            return $sheets;
        } finally {
            @unlink($file);
        }
    }

    /** Whether some row of a sheet starts with these cells, in this order (empty cells skipped). */
    protected function assertWorkbookRow(array $sheet, array $cells, string $message = ''): void
    {
        foreach ($sheet as $row) {
            if (array_slice($row, 0, count($cells)) == $cells) {
                $this->assertTrue(true);

                return;
            }
        }
        $this->fail(($message ? $message."\n" : '').'No row starts with '.json_encode($cells).' in '.json_encode(array_slice($sheet, 0, 40)));
    }
}
