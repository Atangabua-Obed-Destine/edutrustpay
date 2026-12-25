<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * On a phone each row of a table is a small card: the name of the column on the
 * left, its amount on the right. The name is what gives way when both do not
 * fit. An amount cut off after "100 000" is read as another amount.
 *
 * What a browser makes of it was measured at 390 and 360 pixels with amounts of
 * 100 000 000; these hold the two things that measurement rests on.
 */
class PhoneTablesTest extends TestCase
{
    public function test_the_name_of_a_column_wraps_and_the_amount_stays_whole(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        // Amounts are kept on one line, and the name beside them would inherit that.
        $this->assertMatchesRegularExpression('/table\.stack td\[data-label\]::before \{[^}]*white-space: normal;/', $css);
        $this->assertMatchesRegularExpression('/table\.stack td\[data-label\]\.text-right::before \{\s*flex-shrink: [1-9]/', $css);
    }

    public function test_every_amount_in_such_a_table_is_a_cell_that_rule_reaches(): void
    {
        $missed = [];
        $found = 0;

        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $file) {
            foreach (file($file->getPathname()) as $n => $line) {
                if (! preg_match('/<td[^>]*data-label=/', $line) || ! preg_match('/<x-figure|money_text\(/', $line)) {
                    continue;
                }
                $found++;
                if (! str_contains($line, 'text-right')) {
                    $missed[] = $file->getFilename().':'.($n + 1);
                }
            }
        }

        $this->assertGreaterThan(20, $found);
        $this->assertSame([], $missed);
    }
}
