<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ApiAccessToken;
use App\Models\Asset;
use App\Models\FloorPlan;
use App\Models\Location;
use App\Models\Organization;
use App\Models\PositionEstimate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonalApiTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_token_once_and_can_revoke_its_limited_api_access(): void
    {
        [$user, $organization] = $this->account();
        $this->actingAs($user)->get(route('profile.api-tokens.index'))
            ->assertOk()->assertSee('Generar token');
        $result = $this->post(route('profile.api-tokens.store'), [
            'name' => 'Inventario',
            'permissions' => ['assets.view'],
        ])->assertCreated();
        $secret = $result->viewData('secret');
        $this->assertMatchesRegularExpression('/^ltp_[a-f0-9]{64}$/', $secret);
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $token = ApiAccessToken::query()->sole();
        $this->assertSame(hash('sha256', $secret), $token->token_hash);
        $this->assertSame($organization->id, $token->organization_id);
        $this->assertNull($token->expires_at);

        $this->get(route('profile.api-tokens.index'))->assertOk()->assertSee('Inventario')
            ->assertDontSee($secret)->assertDontSee($token->token_hash);
        $result->assertSessionMissing('secret');

        // No session is available to the API client.
        auth()->guard('web')->forgetUser();
        $header = ['Authorization' => 'Bearer '.$secret];
        $this->get(route('api.inventory.assets'), $header)->assertOk();
        $this->get(route('api.positions.index'), $header)->assertForbidden();
        $this->get(route('profile.api-tokens.index'), $header)->assertRedirect(route('login'));

        $this->actingAs($user)->delete(route('profile.api-tokens.destroy', $token->id))->assertRedirect();
        $this->assertNotNull($token->fresh()->revoked_at);
        $this->get(route('api.inventory.assets'), $header)->assertUnauthorized();
        $this->get(route('api.inventory.assets'))->assertOk();
    }

    public function test_token_uses_its_original_organization_even_with_a_session_for_another(): void
    {
        [$user, $home] = $this->account();
        $other = Organization::query()->create(['name' => 'Otra empresa', 'slug' => 'otra']);
        $other->memberships()->create(['user_id' => $user->id, 'role' => UserRole::Admin]);
        [$homeAsset, $homePlan] = $this->inventory($home, 'Local');
        [$otherAsset, $otherPlan] = $this->inventory($other, 'Ajena');
        PositionEstimate::query()->create([
            'organization_id' => $home->id, 'asset_id' => $homeAsset->id, 'floor_plan_id' => $homePlan->id,
            'algorithm' => 'assigned_position', 'algorithm_version' => '1.0', 'x' => 1, 'y' => 2, 'calculated_at' => now(),
        ]);
        $secret = $this->actingAs($user)->withSession(['organization_id' => $home->id])
            ->post(route('profile.api-tokens.store'), [
                'name' => 'Solo mi empresa',
                'permissions' => ['assets.view', 'maps.view'],
                'expires_at' => now()->addDay()->toDateString(),
            ])->assertCreated()->viewData('secret');
        $header = ['Authorization' => 'Bearer '.$secret];
        $this->withSession(['organization_id' => $other->id]);
        $this->get(route('api.inventory.assets'), $header)->assertOk()->assertJsonPath('data.0.id', $homeAsset->id)
            ->assertJsonCount(1, 'data');
        $this->get(route('api.assets.track', $otherAsset), $header)->assertNotFound();
        $this->get(route('api.map.snapshot', $otherPlan), $header)->assertNotFound();
        $this->get(route('api.map.snapshot', $homePlan), $header)->assertOk();
        $csv = $this->get(route('api.positions.index', ['format' => 'csv']), $header)->assertOk()->streamedContent();
        $this->assertStringContainsString($homeAsset->id, $csv);
        $this->get(route('api.inventory.assets'))->assertOk()->assertJsonPath('data.0.id', $otherAsset->id);
        $this->get(route('profile.api-tokens.index'))->assertOk()->assertDontSee('Solo mi empresa');
    }

    public function test_tokens_expire_and_losing_the_membership_blocks_access(): void
    {
        $this->freezeTime();
        [$user, $organization] = $this->account();
        $this->actingAs($user);
        $expired = $this->post(route('profile.api-tokens.store'), [
            'name' => 'Temporal', 'permissions' => ['assets.view'], 'expires_at' => now()->toDateString(),
        ])->assertCreated()->viewData('secret');
        $valid = $this->post(route('profile.api-tokens.store'), [
            'name' => 'Permanente', 'permissions' => ['assets.view'],
        ])->assertCreated()->viewData('secret');
        $this->travel(1)->days();

        $this->get(route('api.inventory.assets'), ['Authorization' => 'Bearer '.$expired])->assertUnauthorized();
        $this->get(route('api.inventory.assets'), ['Authorization' => 'Bearer '.$valid])->assertOk();
        $organization->memberships()->where('user_id', $user->id)->update(['expires_at' => now()]);
        $this->get(route('api.inventory.assets'), ['Authorization' => 'Bearer '.$valid])->assertUnauthorized();
    }

    public function test_other_member_cannot_revoke_a_token_or_create_one_with_non_api_permissions(): void
    {
        [$user, $organization] = $this->account();
        $other = User::factory()->create();
        $organization->memberships()->create(['user_id' => $other->id, 'role' => UserRole::Viewer]);
        $this->actingAs($user)->post(route('profile.api-tokens.store'), [
            'name' => 'De otro usuario', 'permissions' => ['maps.view'],
        ])->assertCreated();
        $token = ApiAccessToken::query()->sole();
        $this->actingAs($other)->get(route('profile.api-tokens.index'))->assertOk()->assertDontSee('De otro usuario');
        $this->delete(route('profile.api-tokens.destroy', $token->id))->assertNotFound();
        $this->post(route('profile.api-tokens.store'), ['name' => 'Inválido', 'permissions' => ['assets.manage']])
            ->assertSessionHasErrors('permissions.0');
        $this->assertNull($token->fresh()->revoked_at);
        $this->assertDatabaseCount('api_access_tokens', 1);
    }

    private function account(): array
    {
        $organization = Organization::query()->create(['name' => 'Mi empresa', 'slug' => 'mi-empresa']);
        $user = User::factory()->create();
        $organization->memberships()->create(['user_id' => $user->id, 'role' => UserRole::Viewer]);

        return [$user, $organization];
    }

    private function inventory(Organization $organization, string $label): array
    {
        $tenant = ['organization_id' => $organization->id];
        $asset = Asset::query()->create($tenant + ['asset_tag' => $label, 'name' => $label, 'mobility' => 'mobile']);
        $location = Location::query()->create($tenant + ['name' => $label, 'type' => 'floor']);
        $plan = FloorPlan::query()->create($tenant + [
            'location_id' => $location->id, 'name' => $label, 'file_path' => 'test.png',
            'original_name' => 'test.png', 'mime_type' => 'image/png', 'width_meters' => 20, 'height_meters' => 20,
        ]);

        return [$asset, $plan];
    }
}
