<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeoKeywordDiscoveryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_discover_requires_serpapi(): void
    {
        config([
            'seo-keywords.provider' => 'none',
            'seo-keywords.serpapi.key' => '',
        ]);

        $user = User::factory()->create(['is_admin' => true]);
        $org = Organization::factory()->create();
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->postJson('/api/v1/marketing-seo/keywords/discover', [
                'target' => 'https://example.com',
                'country' => 'in',
            ])
            ->assertStatus(422);
    }

    public function test_import_creates_selected_keywords(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $org = Organization::factory()->create();
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        Sanctum::actingAs($user);

        $this->withHeader('X-Organization-Id', $org->id)
            ->postJson('/api/v1/marketing-seo/keywords/import', [
                'phrases' => ['veraval news', 'veraval online'],
                'target_url' => 'https://veravalonline.com',
                'country' => 'in',
                'device' => 'desktop',
                'priority' => 'high',
            ])
            ->assertOk()
            ->assertJsonPath('data.created_count', 2);

        $this->assertDatabaseCount('seo_keywords', 2);
    }
}
