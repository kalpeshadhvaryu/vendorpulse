<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_integration_settings(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $org = Organization::factory()->create();
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->putJson('/api/v1/settings/integrations', [
                'seo_provider' => 'serpapi',
                'serpapi_key' => 'test-serp-key',
                'xai_api_key' => 'test-xai-key',
                'xai_model' => 'grok-3-mini',
            ])
            ->assertOk()
            ->assertJsonPath('data.seo_provider', 'serpapi')
            ->assertJsonPath('data.has_serpapi_key', true)
            ->assertJsonPath('data.has_xai_api_key', true)
            ->assertJsonPath('data.serpapi_key_source', 'settings');

        $this->assertDatabaseHas('system_settings', [
            'key' => 'integration_api_settings',
        ]);
    }

    public function test_non_admin_cannot_manage_integration_settings(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $org = Organization::factory()->create();
        $user->organizations()->attach($org->id, ['role' => 'member']);

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->getJson('/api/v1/settings/integrations')
            ->assertForbidden();
    }
}
