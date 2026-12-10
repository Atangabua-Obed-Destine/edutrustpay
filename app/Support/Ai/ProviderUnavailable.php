<?php

namespace App\Support\Ai;

use RuntimeException;

/** An AI service cannot answer now: skip it for $retryAfter seconds and try the next one (as PosInnova's assistant). */
class ProviderUnavailable extends RuntimeException
{
    /** Overloaded or slow rather than refused: another model of the same service may answer. */
    public bool $busy = false;

    public function __construct(string $message, public int $retryAfter = 120)
    {
        parent::__construct($message);
    }

    /** Free quotas and credits come back the next day. */
    public static function untilTomorrow(string $message): self
    {
        return new self($message, (int) max(600, now()->diffInSeconds(now()->addDay()->startOfDay(), false)));
    }

    public static function busy(string $message, int $retryAfter): self
    {
        $e = new self($message, $retryAfter);
        $e->busy = true;

        return $e;
    }
}
