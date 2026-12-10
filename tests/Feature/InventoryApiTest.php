<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\Device;
use App\Models\FloorPlan;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sku;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_search_is_paged_and_scoped_to_the_active_organization(): void
    {
        $viewer = User::factory()->create();
        $local = Organization::query()->create(['name' => 'Local', 'slug' => 'local']);
        $other = Organization::query()->create(['name' => 'Otra', 'slug' => 'otra']);
        foreach ([$local, $other] as $organization) {
            $organization->memberships()->create(['user_id' => $viewer->id, 'role' => UserRole::Viewer]);
        }
        [$asset, $sku, $device, $plan] = $this->seedInventory($local);
        [$outsideAsset, , , $outsidePlan] = $this->seedInventory($other);
        Asset::query()->create(['organization_id' => $local->id, 'asset_tag' => 'P-02', 'name' => 'Pallet lateral', 'mobility' => 'static']);

        $this->get(route('api.inventory.assets'))->assertUnauthorized();
        $this->actingAs($viewer)->withSession(['organization_id' => $local->id]);
        $this->get(route('api.inventory.assets', ['q' => 'BOM-01']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $asset->id)
            ->assertJsonPath('data.0.sku', $sku->code);
        $this->get(route('api.inventory.assets', ['per_page' => 1]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_page', 2);
        $this->get(route('api.inventory.assets', ['per_page' => 1, 'page' => 2]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_page', null);
        $this->get(route('api.inventory.assets', ['q' => '%']))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->get(route('api.inventory.assets', ['per_page' => 101]))
            ->assertUnprocessable()->assertJsonValidationErrors('per_page');

        $this->get(route('api.inventory.skus', ['q' => 'Bomba']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sku->id);
        $this->get(route('api.inventory.devices', ['q' => 'EBE6DC']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $device->id)
            ->assertJsonMissingPath('data.0.metadata');
        $this->get(route('api.inventory.floor-plans', ['q' => 'Bodega']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $plan->id)
            ->assertJsonMissingPath('data.0.file_path');

        $this->get(route('api.assets.track', $asset))->assertOk()->assertJsonPath('asset.id', $asset->id);
        $this->get(route('api.map.snapshot', $plan))->assertOk()->assertJsonStructure(['anchors', 'positions', 'detections']);
        $this->get(route('api.assets.track', $outsideAsset))->assertNotFound();
        $this->get(route('api.map.snapshot', $outsidePlan))->assertNotFound();
    }

    private function seedInventory(Organization $organization): array
    {
        $tenant = ['organization_id' => $organization->id];
        $product = Product::query()->create($tenant + ['name' => 'Bomba hidráulica']);
        $sku = Sku::query()->create($tenant + ['product_id' => $product->id, 'code' => 'BOM-01', 'normalized_code' => 'BOM-01']);
        $asset = Asset::query()->create($tenant + ['sku_id' => $sku->id, 'asset_tag' => 'P-01', 'name' => 'Pallet principal', 'mobility' => 'static']);
        $device = Device::query()->create($tenant + ['identifier' => 'EBE6DC63A5F3', 'name' => 'Scanner norte', 'type' => 'scanner', 'metadata' => ['internal' => true]]);
        $location = Location::query()->create($tenant + ['name' => 'Bodega', 'type' => 'floor']);
        $plan = FloorPlan::query()->create($tenant + [
            'location_id' => $location->id, 'name' => 'Plano 1', 'file_path' => 'private/test.png',
            'original_name' => 'test.png', 'mime_type' => 'image/png', 'width_meters' => 20, 'height_meters' => 20,
        ]);

        return [$asset, $sku, $device, $plan];
    }
}
