<?php

namespace Ingenius\Influencers\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Tests\Support\TestUser;
use Ingenius\Influencers\Tests\TestCase;

/** REQ-002 · CONTRATOS §1 (admin) */
class InfluencerApiTest extends TestCase
{
    private function actingWith(array $permissions): static
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = $permissions;

        return $this->actingAs($user, 'sanctum');
    }

    private function allPermissions(): array
    {
        return ['influencers.view', 'influencers.create', 'influencers.edit', 'influencers.delete'];
    }

    public function test_crud_forbidden_without_permission(): void
    {
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->actingWith([]);

        $this->getJson('/api/influencers')->assertStatus(403);
        $this->postJson('/api/influencers', ['name' => 'B', 'alias' => 'b'])->assertStatus(403);
        $this->getJson("/api/influencers/{$influencer->id}")->assertStatus(403);
        $this->putJson("/api/influencers/{$influencer->id}", ['name' => 'X'])->assertStatus(403);
        $this->deleteJson("/api/influencers/{$influencer->id}")->assertStatus(403);
        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => 1, 'code' => 'ANANAV'])->assertStatus(403);
    }

    /** Search ignores case (LOWER(col) LIKE LOWER(?), portable to PostgreSQL). */
    public function test_index_search_is_case_insensitive(): void
    {
        Influencer::create(['name' => 'Ana López', 'alias' => 'AnaLo', 'status' => 'active']);
        Influencer::create(['name' => 'Bea', 'alias' => 'bea', 'status' => 'active']);
        $this->actingWith($this->allPermissions());
        \Illuminate\Support\Facades\DB::enableQueryLog();

        $this->getJson('/api/influencers?search=ANALO')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.alias', 'AnaLo');
        $this->getJson('/api/influencers?search=ana l')->assertOk()->assertJsonCount(1, 'data.data');

        // SQLite's LIKE already ignores ASCII case; PostgreSQL's does not, so the SQL must lower both sides.
        $sql = strtolower(collect(\Illuminate\Support\Facades\DB::getQueryLog())->pluck('query')->implode(' '));
        $this->assertStringContainsString('lower("name") like lower(?)', $sql);
        $this->assertStringContainsString('lower("alias") like lower(?)', $sql);
    }

    public function test_create_influencer_with_campaign_suggests_code_without_saving(): void
    {
        $campaign = $this->makeCampaign(['name' => 'Navidad']);
        $this->actingWith($this->allPermissions());

        $this->postJson('/api/influencers', ['name' => 'Ana', 'alias' => 'ana', 'campaign_id' => $campaign->id])
            ->assertStatus(201)
            ->assertJsonPath('data.alias', 'ana')
            ->assertJsonPath('suggested_code', 'ANANAV');

        $this->assertDatabaseCount('influencer_codes', 0);
    }

    public function test_store_code_422_on_deleted_campaign(): void
    {
        $campaign = $this->makeCampaign();
        $campaign->delete();
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->actingWith($this->allPermissions());

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $campaign->id, 'code' => 'ANANAV'])
            ->assertStatus(422)->assertJsonValidationErrors('campaign_id');
    }

    public function test_store_code_422_when_invalid(): void
    {
        $campaign = $this->makeCampaign();
        $this->insertProduct('Gorra', 'GOR1');
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->actingWith($this->allPermissions());

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $campaign->id, 'code' => 'AB'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $campaign->id, 'code' => 'gorra'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_store_code_201_and_one_code_per_campaign(): void
    {
        $campaign = $this->makeCampaign(['name' => 'Navidad']);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->actingWith($this->allPermissions());

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $campaign->id, 'code' => 'ananav'])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'ANANAV')
            ->assertJsonPath('data.campaign.id', $campaign->id)
            ->assertJsonPath('data.campaign.status', 'active');

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $campaign->id, 'code' => 'ANAV2'])
            ->assertStatus(422)->assertJsonValidationErrors('campaign_id');
    }

    public function test_update_code_revalidates_and_suggest_endpoint(): void
    {
        $campaign = $this->makeCampaign(['name' => 'Navidad']);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $code = $influencer->codes()->create(['campaign_id' => $campaign->id, 'code' => 'ANANAV']);
        $this->actingWith($this->allPermissions());

        $this->putJson("/api/influencers/{$influencer->id}/codes/{$code->id}", ['code' => 'x!'])->assertStatus(422);
        $this->putJson("/api/influencers/{$influencer->id}/codes/{$code->id}", ['code' => 'ANANAV'])->assertStatus(200);
        $this->putJson("/api/influencers/{$influencer->id}/codes/{$code->id}", ['code' => 'ana26'])
            ->assertStatus(200)->assertJsonPath('data.code', 'ANA26');

        $this->getJson("/api/influencers/codes/suggest?alias=ana&campaign_id={$campaign->id}")
            ->assertStatus(200)->assertJsonPath('data.code', 'ANANAV');
    }

    public function test_destroy_influencer_is_soft_delete_and_campaign_status(): void
    {
        $paused = $this->makeCampaign(['is_active' => false]);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $influencer->codes()->create(['campaign_id' => $paused->id, 'code' => 'ANAP1']);
        $this->actingWith($this->allPermissions());

        $this->getJson("/api/influencers/{$influencer->id}")
            ->assertStatus(200)->assertJsonPath('data.codes.0.campaign.status', 'paused');

        $this->deleteJson("/api/influencers/{$influencer->id}")->assertStatus(200);
        $this->assertSoftDeleted('influencers', ['id' => $influencer->id]);
    }

    public function test_code_endpoints_forbidden_without_permission(): void
    {
        $campaign = $this->makeCampaign();
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $code = $influencer->codes()->create(['campaign_id' => $campaign->id, 'code' => 'ANANAV']);
        $this->actingWith([]);

        $this->getJson("/api/influencers/codes/suggest?alias=ana&campaign_id={$campaign->id}")->assertStatus(403);
        $this->putJson("/api/influencers/{$influencer->id}/codes/{$code->id}", ['code' => 'ANA26'])->assertStatus(403);
        $this->deleteJson("/api/influencers/{$influencer->id}/codes/{$code->id}")->assertStatus(403);
        $this->assertDatabaseHas('influencer_codes', ['id' => $code->id, 'code' => 'ANANAV']);
    }

    public function test_patch_code_route_is_not_exposed(): void
    {
        $campaign = $this->makeCampaign();
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $code = $influencer->codes()->create(['campaign_id' => $campaign->id, 'code' => 'ANANAV']);
        $this->actingWith($this->allPermissions());

        $this->patchJson("/api/influencers/{$influencer->id}/codes/{$code->id}", ['code' => 'ANA26'])->assertStatus(405);
    }

    public function test_index_per_page_is_clamped(): void
    {
        $this->actingWith($this->allPermissions());

        $this->getJson('/api/influencers?per_page=1000')->assertStatus(200)->assertJsonPath('data.meta.per_page', 100);
        $this->getJson('/api/influencers?per_page=0')->assertStatus(200)->assertJsonPath('data.meta.per_page', 1);
    }

    public function test_store_code_unique_race_returns_422(): void
    {
        $campaign = $this->makeCampaign();
        $other = $this->makeCampaign(['name' => 'Otra']);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $rival = Influencer::create(['name' => 'Bea', 'alias' => 'bea', 'status' => 'active']);
        $this->actingWith($this->allPermissions());

        // Another request saves the same code after validation passed, right before our insert.
        InfluencerCode::creating(function (InfluencerCode $code) use ($rival, $other) {
            if ($code->influencer_id !== $rival->id) {
                DB::table('influencer_codes')->insert([
                    'influencer_id' => $rival->id, 'campaign_id' => $other->id, 'code' => $code->code,
                    'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $campaign->id, 'code' => 'ANANAV'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_update_code_unique_race_returns_422(): void
    {
        $campaign = $this->makeCampaign();
        $other = $this->makeCampaign(['name' => 'Otra']);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $rival = Influencer::create(['name' => 'Bea', 'alias' => 'bea', 'status' => 'active']);
        $code = $influencer->codes()->create(['campaign_id' => $campaign->id, 'code' => 'ANANAV']);
        $this->actingWith($this->allPermissions());

        InfluencerCode::updating(function (InfluencerCode $model) use ($rival, $other) {
            DB::table('influencer_codes')->insert([
                'influencer_id' => $rival->id, 'campaign_id' => $other->id, 'code' => $model->code,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->putJson("/api/influencers/{$influencer->id}/codes/{$code->id}", ['code' => 'ANA26'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_store_influencer_alias_race_returns_422(): void
    {
        $this->actingWith($this->allPermissions());

        Influencer::creating(function (Influencer $influencer) {
            DB::table('influencers')->insert([
                'name' => 'Rival', 'alias' => $influencer->alias, 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->postJson('/api/influencers', ['name' => 'Ana', 'alias' => 'ana'])
            ->assertStatus(422)->assertJsonValidationErrors('alias');
    }

    public function test_codes_only_for_influencer_campaigns(): void
    {
        $normal = $this->makeCampaign(['name' => 'Normal', 'requires_influencer_code' => false]);
        $influencerCampaign = $this->makeCampaign(['name' => 'Navidad']);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->actingWith($this->allPermissions());

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $normal->id, 'code' => 'ANANOR'])
            ->assertStatus(422)->assertJsonValidationErrors(['campaign_id' => __('influencers::messages.campaign.not_influencer')]);
        $this->getJson("/api/influencers/codes/suggest?alias=ana&campaign_id={$normal->id}")
            ->assertStatus(422)->assertJsonValidationErrors('campaign_id');
        $this->postJson('/api/influencers', ['name' => 'Bea', 'alias' => 'bea', 'campaign_id' => $normal->id])
            ->assertStatus(422)->assertJsonValidationErrors('campaign_id');

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $influencerCampaign->id, 'code' => 'ANANAV'])
            ->assertStatus(201);
    }

    public function test_code_resource_shows_scheduled_campaign(): void
    {
        $future = $this->makeCampaign(['start_date' => now()->addDay(), 'end_date' => now()->addDays(2)]);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->actingWith($this->allPermissions());

        $this->postJson("/api/influencers/{$influencer->id}/codes", ['campaign_id' => $future->id, 'code' => 'ANAFUT'])
            ->assertStatus(201)->assertJsonPath('data.campaign.status', 'scheduled');
    }
}
