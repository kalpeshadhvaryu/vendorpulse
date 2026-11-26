<?php

namespace Tests\Feature;

use App\Models\MonitoringCheck;
use App\Models\MonitoringLog;
use App\Models\Organization;
use App\Models\User;
use App\SiteMonitoring\Enums\MonitoringLogStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitoringLogFlushApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_and_flush_for_single_check(): void
    {
        [$user, $org, $check] = $this->seedCheckWithLogs();

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->getJson("/api/v1/monitoring-checks/{$check->id}/logs/flush-preview?older_than_days=30")
            ->assertOk()
            ->assertJsonPath('data.total_logs', 2)
            ->assertJsonPath('data.will_delete', 1)
            ->assertJsonPath('data.will_keep', 1)
            ->assertJsonPath('data.scope', 'check');

        $this->withHeader('X-Organization-Id', $org->id)
            ->postJson("/api/v1/monitoring-checks/{$check->id}/logs/flush", [
                'older_than_days' => 30,
                'confirm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);

        $this->assertDatabaseCount('monitoring_logs', 1);
    }

    public function test_organization_flush_requires_org_context(): void
    {
        [$user, $org, $check] = $this->seedCheckWithLogs();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/monitoring/logs/flush-preview')
            ->assertStatus(422);

        $this->withHeader('X-Organization-Id', $org->id)
            ->getJson('/api/v1/monitoring/logs/flush-preview')
            ->assertOk()
            ->assertJsonPath('data.scope', 'organization')
            ->assertJsonPath('data.total_logs', 2)
            ->assertJsonPath('data.will_delete', 2);

        $this->withHeader('X-Organization-Id', $org->id)
            ->postJson('/api/v1/monitoring/logs/flush', [
                'confirm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.deleted', 2);

        $this->assertDatabaseMissing('monitoring_logs', [
            'monitoring_check_id' => $check->id,
        ]);
    }

    /**
     * @return array{0: User, 1: Organization, 2: MonitoringCheck}
     */
    private function seedCheckWithLogs(): array
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create([
            'default_organization_id' => $org->id,
        ]);
        $user->organizations()->attach($org->id, ['role' => 'admin']);

        $check = MonitoringCheck::factory()->create([
            'organization_id' => $org->id,
        ]);

        $old = MonitoringLog::create([
            'monitoring_check_id' => $check->id,
            'organization_id' => $org->id,
            'status' => MonitoringLogStatus::Ok,
            'message' => 'old',
            'meta' => null,
        ]);
        DB::table('monitoring_logs')->where('id', $old->id)->update([
            'created_at' => Carbon::now()->subDays(45),
            'updated_at' => Carbon::now()->subDays(45),
        ]);

        MonitoringLog::create([
            'monitoring_check_id' => $check->id,
            'organization_id' => $org->id,
            'status' => MonitoringLogStatus::Ok,
            'message' => 'recent',
            'meta' => null,
        ]);

        return [$user, $org, $check];
    }
}
