<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The share of fees taken as cash is of everything a school had collected up
 * to the end of the month, and the questions already on file said it was of
 * that month. Only the sentence the console wrote itself is put right; the
 * share, the figures, the answers and the dates stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->reword(
            ['/^(\d+)% of collections are physical cash$/u', '$1% of the fees collected so far came as physical cash'],
            ['/^(.+?) collected (\d+)% of its fees for (.+?) as physical cash(, up \d+ points on earlier months)?\. /us', 'Of all the fees $1 had collected up to the end of $3, $2% came as physical cash$4. '],
        );
    }

    public function down(): void
    {
        $this->reword(
            ['/^(\d+)% of the fees collected so far came as physical cash$/u', '$1% of collections are physical cash'],
            ['/^Of all the fees (.+?) had collected up to the end of (.+?), (\d+)% came as physical cash(, up \d+ points on earlier months)?\. /us', '$1 collected $3% of its fees for $2 as physical cash$4. '],
        );
    }

    /**
     * @param  array{0: string, 1: string}  $title  pattern and replacement
     * @param  array{0: string, 1: string}  $explanation
     */
    private function reword(array $title, array $explanation): void
    {
        DB::table('findings')->where('rule', 'cash_share_high')->orderBy('id')
            ->chunkById(500, function ($findings) use ($title, $explanation) {
                foreach ($findings as $finding) {
                    $new = [
                        'title' => preg_replace($title[0], $title[1], $finding->title) ?? $finding->title,
                        'explanation' => preg_replace($explanation[0], $explanation[1], $finding->explanation, 1) ?? $finding->explanation,
                    ];

                    if ($new['title'] !== $finding->title || $new['explanation'] !== $finding->explanation) {
                        DB::table('findings')->where('id', $finding->id)->update($new);
                    }
                }
            });
    }
};
