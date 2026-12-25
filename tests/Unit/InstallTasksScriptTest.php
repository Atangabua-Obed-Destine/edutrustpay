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
        // Which of them can send the month in progress.
        $this->assertMatchesRegularExpression('/^edutrustshsm has it\. paxhitestbed has it from its next version on/m', $guide);
        $this->assertStringNotContainsString('Only edutrustshsm has it', $guide);
    }

    /**
     * A folder mistyped here left a school that never sent, with tasks that
     * Windows showed as a success. Only the script's functions are run, taken
     * out of it by PowerShell's own parser: the script itself is never started.
     */
    public function test_a_folder_without_a_school_system_is_refused_before_any_task_is_made(): void
    {
        $script = $this->file('scripts/windows/install-tasks.ps1');
        $this->assertLessThan(strpos($script, "if (\$Console) {\n    Write-Output"), strpos(str_replace("\r\n", "\n", $script), 'ForEach-Object { Resolve-School $_.Trim() }'));
        $this->assertStringContainsString('foreach ($school in $found)', $script);

        $folder = $this->folder();
        mkdir($folder.'/empty');
        mkdir($folder.'/other app');
        file_put_contents($folder.'/other app/artisan', '');
        mkdir($folder.'/st jerome/app/Console/Commands', recursive: true);
        file_put_contents($folder.'/st jerome/artisan', '');
        file_put_contents($folder.'/st jerome/app/Console/Commands/Report.php', "<?php class Report { protected \$signature = 'edutrustpay:report\n {--months=3 : How many}\n {--to-date : And this one}'; }");

        $said = $this->powershell(<<<'PS'
            foreach ($path in 'missing', 'empty', 'other app', 'st jerome') {
                try { "$path = " + (Resolve-School (Join-Path $folder $path)) } catch { "$path ! " + $_.Exception.Message }
            }
            Months (Join-Path $folder 'st jerome') 'edutrustpay:report'
            PS, $folder);

        $this->assertMatchesRegularExpression('/^missing ! No school system in .*missing\. .*Nothing was changed\.$/m', $said);
        $this->assertMatchesRegularExpression('/^empty ! No school system in .*Nothing was changed\.$/m', $said);
        $this->assertMatchesRegularExpression('/^other app ! The system in .* does not have the EdutrustPay commands\. Nothing was changed\.$/m', $said);
        $this->assertMatchesRegularExpression('/^st jerome = .*st jerome$/m', $said);
        $this->assertStringContainsString('edutrustpay:report --months=3 --to-date', $said);
    }

    public function test_a_task_whose_folder_is_gone_does_not_end_as_a_success(): void
    {
        $folder = $this->folder();
        $run = function (string $app) use ($folder): int {
            // A command that ends with 0 whatever it is given, in place of PHP.
            exec('cscript //Nologo //B '.escapeshellarg(str_replace('/', '\\', dirname(__DIR__, 2).'/scripts/windows/run-hidden.vbs')).' '.escapeshellarg($app).' '.escapeshellarg($folder.'\\ends-well.cmd').' "edutrustpay:report" 1 0', $out, $code);

            return $code;
        };
        file_put_contents($folder.'/ends-well.cmd', "@exit /b 0\r\n");
        mkdir($folder.'/school/storage/logs', recursive: true);

        $this->assertSame(3, $run($folder.'\\gone'));
        $this->assertSame(0, $run($folder.'\\school'));
    }

    /** An empty folder of this test's own, on Windows only. */
    private function folder(): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows scripts, run on Windows only.');
        }
        $folder = sys_get_temp_dir().'\\etp-tasks-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $this->folders[] = $folder;

        return $folder;
    }

    /** @var list<string> */
    private array $folders = [];

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($all as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            unset($all);
            rmdir($folder);
        }
        parent::tearDown();
    }

    /** The lines given, run with the functions of install-tasks.ps1 and nothing else of it. */
    private function powershell(string $lines, string $folder): string
    {
        $script = str_replace('/', '\\', dirname(__DIR__, 2).'/scripts/windows/install-tasks.ps1');
        $file = $folder.'\\functions-only.ps1';
        file_put_contents($file, <<<PS
            \$ErrorActionPreference = 'Stop'
            \$folder = '$folder'
            \$errors = \$null
            \$read = [System.Management.Automation.Language.Parser]::ParseFile('$script', [ref]\$null, [ref]\$errors)
            if (\$errors.Count) { throw \$errors[0].Message }
            \$read.FindAll({ \$args[0] -is [System.Management.Automation.Language.FunctionDefinitionAst] }, \$false) |
                Where-Object { \$_.Name -ne 'Add-Task' } | ForEach-Object { . ([scriptblock]::Create(\$_.Extent.Text)) }
            $lines
            PS);
        exec('powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File '.escapeshellarg($file).' 2>&1', $out);

        return implode("\n", $out);
    }
}
