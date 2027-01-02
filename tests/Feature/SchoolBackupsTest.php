<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\User;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2027-01-02: each school's check-in says how its backups stand, and the operator sees them all. */
class SchoolBackupsTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private string $secret;

    private InstitutionCredential $credential;

    protected function setUp(): void
    {
        parent::setUp();
        $body = Body::create(['name' => 'Diocese of Test', 'type' => 'archdiocese']);
        $this->school = Institution::withoutBodyScope()->create([
            'body_id' => $body->id, 'name' => 'Sacred Test College', 'type' => 'school_secondary', 'system' => 'edutrustshsm',
        ]);
        $issued = InstitutionCredential::issue($this->school, 'Test');
        $this->credential = $issued['credential'];
        $this->secret = $issued['secret'];
    }

    private function checkIn(array $body): void
    {
        $json = json_encode($body);
        $at = now()->toIso8601String();
        $this->call('POST', '/api/v1/heartbeat', [], [], [], [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $this->credential->key_id,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $at,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($json, $at, $this->secret),
            'CONTENT_TYPE' => 'application/json',
        ], $json)->assertOk();
    }

    private function operator(): User
    {
        return User::create(['name' => 'Op', 'email' => 'op@example.test', 'password' => 'password', 'role' => 'super_admin']);
    }

    public function test_the_check_in_keeps_how_the_backups_stand(): void
    {
        $this->checkIn(['note' => 'ok', 'backup' => [
            'made_at' => now()->subHour()->toIso8601String(), 'cloud' => true, 'cloud_at' => now()->toIso8601String(),
            'level' => 'ok', 'junk' => 'dropped', 'error' => str_repeat('x', 500),
        ]]);
        $b = $this->school->fresh()->backup;
        $this->assertTrue($b['cloud']);
        $this->assertArrayNotHasKey('junk', $b);
        $this->assertSame(300, mb_strlen($b['error']));
        $this->assertNotNull($this->school->fresh()->backup_reported_at);

        // An older EduTrust says nothing about backups: nothing is changed.
        $this->checkIn(['note' => 'ok']);
        $this->assertTrue($this->school->fresh()->backup['cloud']);
    }

    public function test_the_operator_sees_the_late_ones_first(): void
    {
        $fine = Institution::withoutBodyScope()->create(['body_id' => $this->school->body_id, 'name' => 'Aaa Fine School', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
        $fine->forceFill(['last_heartbeat_at' => now(), 'backup' => ['made_at' => now()->toIso8601String(), 'cloud' => true, 'cloud_at' => now()->toIso8601String()]])->save();
        $this->school->forceFill(['last_heartbeat_at' => now(), 'backup' => ['made_at' => now()->toIso8601String(), 'cloud' => true, 'cloud_at' => now()->subDays(3)->toIso8601String()]])->save();

        $this->actingAs($this->operator())->get(route('admin.backups.index'))
            ->assertOk()
            ->assertSeeInOrder(['Sacred Test College', 'act now', 'Aaa Fine School', 'fine']);
    }

    public function test_only_the_operator_sees_the_list(): void
    {
        $this->actingAs(User::create(['name' => 'Bo', 'email' => 'bo@example.test', 'password' => 'password', 'role' => 'body_admin', 'body_id' => $this->school->body_id]))->get(route('admin.backups.index'))->assertForbidden();
    }
}
