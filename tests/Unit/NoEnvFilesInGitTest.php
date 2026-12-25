<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The repository is public. A copy of .env made beside it (.env.bak was one,
 * with a key in it) must not be sent along: only the example is kept.
 */
class NoEnvFilesInGitTest extends TestCase
{
    private function git(string $arguments): array
    {
        $root = dirname(__DIR__, 2);
        if (! file_exists($root.'/.git')) {
            $this->markTestSkipped('Not a git checkout.');
        }
        exec('git -C '.escapeshellarg($root).' '.$arguments.' 2>&1', $lines, $code);

        // 1 is check-ignore saying "none of them".
        if ($code > 1) {
            $this->markTestSkipped('git does not answer here: '.implode(' ', $lines));
        }

        return $lines;
    }

    public function test_only_the_example_is_in_git(): void
    {
        $this->assertSame(['.env.example'], $this->git('ls-files -- ".env*"'));
    }

    public function test_every_other_copy_is_ignored(): void
    {
        $copies = ['.env', '.env.bak', '.env.backup', '.env.old', '.env.local', '.env.production', '.env.2026-12-25'];

        $this->assertSame($copies, $this->git('check-ignore --no-index '.implode(' ', [...$copies, '.env.example'])));
    }
}
