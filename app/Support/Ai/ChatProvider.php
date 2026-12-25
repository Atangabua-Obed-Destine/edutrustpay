<?php

namespace App\Support\Ai;

/** One AI service the assistant can ask. Returns the model's text (JSON asked for in the prompt). */
interface ChatProvider
{
    /**
     * @throws ProviderUnavailable when it cannot answer now (quota, credits, outage, bad key)
     */
    public function complete(string $system, string $user, string $key, string $model): string;
}
