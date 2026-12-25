<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The Windows set-up script cannot be run here, but what it must not lose can
 * be read: the month in progress only where the school's system knows it, and
 * another try later the same day.
 */
class InstallTasksScriptTest extends TestCase
{
    private function file(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
    }

    public function test_the_month_in_progress_is_asked_for_only_where_the_command_has_the_option(): void
    {
        $script = $this->file('scripts/windows/install-tasks.ps1');

        $this->assertStringContainsString("if (Test-Option \$App \$Command '--to-date')", $script);
        foreach (['report', 'daybook', 'budget-sheet'] as $command) {
            $this->assertStringContainsString("(Months \$school 'edutrustpay:$command')", $script);
        }
    }

    public function test_a_failed_daily_task_is_tried_again_the_same_day(): void
    {
        $script = $this->file('scripts/windows/install-tasks.ps1');
        $this->assertStringContainsString('-RestartCount 3', $script);
        $this->assertMatchesRegularExpression("/'edutrustpay:report'\\) \\(Daily '03:00', '12:30'\\) 4/", $script);
        $this->assertStringContainsString('Do While code <> 0 And tries > 1', $this->file('scripts/windows/run-hidden.vbs'));
    }

    public function test_the_guide_names_a_check_that_each_school_system_has(): void
    {
        $guide = $this->file('docs/operations.md');
        $this->assertMatchesRegularExpression('/\*\*edutrustshsm:\*\*.*Test connection.*Send reports now/s', $guide);
        $this->assertMatchesRegularExpression('/\*\*paxhitestbed:\*\* `php artisan edutrustpay:doctor`/', $guide);
    }
}
