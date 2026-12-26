<?php

namespace App\Jobs;

use App\Models\Institution;
use App\Services\DaybookCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The daybook of a month came again. After the answer to the school, which may
 * have seconds of a connection. Safe to retry: the same money asks nothing twice.
 */
class LookAtDaybook implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $institutionId, public string $period) {}

    public function handle(DaybookCheck $check): void
    {
        $institution = Institution::withoutBodyScope()->find($this->institutionId);

        if ($institution) {
            $check->look($institution, $this->period);
        }
    }
}
