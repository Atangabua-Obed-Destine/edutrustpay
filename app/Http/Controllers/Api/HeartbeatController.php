<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstitutionSignature;
use App\Models\Institution;
use App\Models\SyncEvent;
use EdutrustPay\Contract\ContractVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/heartbeat
 *
 * Liveness, even when there is nothing to report.
 *
 * This endpoint matters as much as the report one (brief §8), and it is the
 * least obvious thing in the API. Without it there is no way to tell a quiet
 * month from a stopped bursary server: both look like silence. "Silence is an
 * alarm" (brief §4.5) only works if silence can be distinguished from "nothing
 * happened", and the only party who can tell you which is which is the
 * institution itself.
 */
class HeartbeatController extends Controller
{
    /**
     * How the school's backups stand, when it says (EduTrust since 2027-01-02).
     * Only the known facts are kept, each as a short value.
     *
     * @return array<string, mixed>
     */
    private static function backup(mixed $said): array
    {
        if (! is_array($said)) {
            return [];
        }
        $when = fn ($v) => is_string($v) && strtotime($v) !== false ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
        $kept = array_filter([
            'made_at' => $when($said['made_at'] ?? null),
            'cloud' => isset($said['cloud']) ? (bool) $said['cloud'] : null,
            'cloud_at' => $when($said['cloud_at'] ?? null),
            'files_left' => is_numeric($said['files_left'] ?? null) ? (int) $said['files_left'] : null,
            'waiting' => is_numeric($said['waiting'] ?? null) ? (int) $said['waiting'] : null,
            'level' => in_array($said['level'] ?? null, ['ok', 'warn', 'error'], true) ? $said['level'] : null,
            'error' => is_string($said['error'] ?? null) ? mb_substr($said['error'], 0, 300) : null,
        ], fn ($v) => $v !== null);

        return ['backup' => $kept, 'backup_reported_at' => now()];
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Institution $institution */
        $institution = $request->attributes->get(VerifyInstitutionSignature::INSTITUTION);

        // Whose key this is, so that "Test connection" can say it by name.
        $whose = ['name' => $institution->name, 'ref' => $institution->uuid];

        /*
         * A key pasted beside another school's reference passes the signature,
         * and every report sent with the two would then be refused. Said here,
         * it is found while somebody is still sitting at the settings page. No
         * check-in is recorded: the console has not heard from that school. A
         * check-in without the field is judged by its key alone, as before.
         */
        $ref = $request->input('institution_ref');

        if (filled($ref) && $ref !== $institution->uuid) {
            return response()->json([
                'error' => 'institution_mismatch',
                'message' => __('This key belongs to :name, but the reference sent with it is not the reference of that :one. Copy the key and the reference again, both from the same page of the console.', ['name' => $institution->name] + institution_words_for($institution->type)),
                'institution' => $whose,
                'contract_version' => ContractVersion::CURRENT,
            ], 422);
        }

        $institution->forceFill(['last_heartbeat_at' => now()] + self::backup($request->input('backup')))->saveQuietly();

        SyncEvent::record(
            $institution->id,
            SyncEvent::HEARTBEAT,
            $request->input('period'),
            \App\Support\EventText::heartbeat($request->input('note')),
            array_filter([
                'client_version' => $request->input('client_version'),
                'pending_reports' => $request->input('pending_reports'),
            ], fn ($v) => $v !== null)
        );

        return response()->json([
            'status' => 'ok',
            'acknowledged_at' => now()->toIso8601String(),
            'institution' => $whose,
            // So a client can notice it is out of date without a separate call.
            'contract_version' => ContractVersion::CURRENT,
        ]);
    }
}
