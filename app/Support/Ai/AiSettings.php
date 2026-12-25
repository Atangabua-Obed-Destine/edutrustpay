<?php

namespace App\Support\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The AI assistant's settings for the whole platform (Operator > AI assistant),
 * as PosInnova's: on or off, the services in the order they are tried (Gemini,
 * then Grok), their models and keys (stored encrypted with the app key), and
 * the daily limits. A body can still have it switched off (bodies.ai_off).
 */
final class AiSettings
{
    public const PROVIDERS = [
        'gemini' => ['label' => 'Google Gemini', 'model' => 'gemini-flash-latest'],
        'grok' => ['label' => 'xAI Grok', 'model' => 'grok-3-mini'],
    ];

    public const PER_USER_DAILY = 30;

    public const PER_BODY_DAILY = 300;

    private const CACHE = 'etp_ai_settings';

    /** @return array<string, string> */
    private static function stored(): array
    {
        return Cache::remember(self::CACHE, 300, function () {
            try {
                return Schema::hasTable('platform_settings')
                    ? DB::table('platform_settings')->where('key', 'like', 'ai_%')->pluck('value', 'key')->map(fn ($v) => (string) $v)->all()
                    : [];
            } catch (\Throwable) {
                return [];
            }
        });
    }

    private static function get(string $key, ?string $default = null): ?string
    {
        $v = self::stored()['ai_'.$key] ?? null;

        return ($v === null || $v === '') ? $default : $v;
    }

    /**
     * @return array{enabled: bool, per_user_daily: int, per_body_daily: int, providers: list<array{name: string, label: string, enabled: bool, model: string, key: string, key_hint: string}>}
     */
    public static function all(): array
    {
        $order = array_values(array_filter(explode(',', (string) self::get('order', 'gemini,grok')), fn ($p) => isset(self::PROVIDERS[$p])));
        foreach (array_keys(self::PROVIDERS) as $name) {
            if (! in_array($name, $order, true)) {
                $order[] = $name;
            }
        }
        $providers = [];
        foreach ($order as $name) {
            $key = self::decrypt((string) self::get($name.'_key', ''));
            $providers[] = [
                'name' => $name,
                'label' => self::PROVIDERS[$name]['label'],
                'enabled' => (bool) (int) self::get($name.'_enabled', '1'),
                'model' => trim((string) self::get($name.'_model', '')) ?: self::PROVIDERS[$name]['model'],
                'key' => $key,
                'key_hint' => $key === '' ? '' : '••••'.mb_substr($key, -4),
            ];
        }

        return [
            'enabled' => (bool) (int) self::get('enabled', '1'),
            'per_user_daily' => min(500, max(1, (int) self::get('per_user_daily', (string) self::PER_USER_DAILY))),
            'per_body_daily' => min(10000, max(5, (int) self::get('per_body_daily', (string) self::PER_BODY_DAILY))),
            'providers' => $providers,
        ];
    }

    /** On, and at least one service has a key. */
    public static function ready(): bool
    {
        $s = self::all();
        if (! $s['enabled']) {
            return false;
        }
        foreach ($s['providers'] as $p) {
            if ($p['enabled'] && $p['key'] !== '') {
                return true;
            }
        }

        return false;
    }

    public static function set(string $key, string|int $value): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => 'ai_'.$key], ['value' => (string) $value, 'updated_at' => now(), 'created_at' => now()]);
        Cache::forget(self::CACHE);
    }

    public static function setKey(string $provider, string $key): void
    {
        self::set($provider.'_key', $key === '' ? '' : Crypt::encryptString($key));
    }

    private static function decrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return '';
        }
    }

    public static function client(string $name): ChatProvider
    {
        return $name === 'grok' ? new GrokClient : new GeminiClient;
    }
}
