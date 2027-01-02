<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Support\Carbon;

/**
 * The backups of every school that runs EduTrust, as their check-ins say
 * (2027-01-02). Red first: a school whose backups stopped is found here
 * before it needs them.
 */
class BackupController extends Controller
{
    /** Days after which a backup, or a backup in the cloud, is late. */
    public const LATE_DAYS = 1;

    public const CLOUD_LATE_DAYS = 2;

    public function index()
    {
        $rows = Institution::withoutBodyScope()->with('body')
            ->where(fn ($q) => $q->where('system', 'edutrustshsm')->orWhereNotNull('backup'))
            ->where('is_active', true)
            ->orderBy('name')->get()
            ->map(fn (Institution $i) => ['institution' => $i] + self::standing($i))
            ->sortBy(fn ($r) => ['error' => 0, 'warn' => 1, 'ok' => 2][$r['level']])
            ->values();

        return view('admin.backups.index', ['rows' => $rows]);
    }

    /**
     * How one school's backups stand, in one word and one line.
     *
     * @return array{level: 'ok'|'warn'|'error', says: string}
     */
    public static function standing(Institution $i): array
    {
        $b = (array) ($i->backup ?? []);
        $at = fn (?string $v) => $v ? Carbon::parse($v) : null;
        $made = $at($b['made_at'] ?? null);
        $cloud = $at($b['cloud_at'] ?? null);

        return match (true) {
            $i->backup === null => ['level' => 'warn', 'says' => __('Has not said how its backups stand: its EduTrust is older, or it has not checked in since.')],
            $i->last_heartbeat_at === null || $i->last_heartbeat_at->lt(now()->subDays(2)) => ['level' => 'error', 'says' => __('Not heard from for more than two days: the computer may be off or without internet.')],
            $made === null => ['level' => 'error', 'says' => __('No backup has been made.')],
            $made->lt(now()->subDays(self::LATE_DAYS)) => ['level' => 'error', 'says' => __('No backup for more than a day.').(isset($b['error']) ? ' '.$b['error'] : '')],
            ! ($b['cloud'] ?? false) => ['level' => 'warn', 'says' => __('The cloud is not set up: the backups stay on the school\'s computer.')],
            $cloud === null || $cloud->lt(now()->subDays(self::CLOUD_LATE_DAYS)) => ['level' => 'error', 'says' => __('The backups have not reached the cloud for more than two days.').(isset($b['error']) ? ' '.$b['error'] : '')],
            isset($b['error']) => ['level' => 'warn', 'says' => $b['error']],
            ($b['files_left'] ?? 0) > 0 => ['level' => 'ok', 'says' => __(':count files still going up.', ['count' => $b['files_left']])],
            default => ['level' => 'ok', 'says' => __('Backed up, with a copy in the cloud.')],
        };
    }
}
