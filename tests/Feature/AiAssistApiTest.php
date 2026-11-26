<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiAssistApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_assist_status_reports_configuration(): void
    {
        config(['xai.api_key' => '']);

        $user = User::factory()->create(['is_admin' => true]);
        $org = Organization::factory()->create();
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->getJson('/api/v1/ai/assist/status')
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.provider', 'xai');
    }

    public function test_finding_assist_requires_api_key(): void
    {
        config(['xai.api_key' => '']);

        $user = User::factory()->create(['is_admin' => true]);
        $org = Organization::factory()->create();
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->postJson('/api/v1/ai/assist/finding', [
                'source' => 'security-audit',
                'title' => 'Missing security headers',
                'status' => 'fail',
                'severity' => 'S1',
                'explanation' => 'CSP is missing.',
                'suggestion' => 'Add CSP.',
            ])
            ->assertStatus(422);
    }
}
