<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ConnectorKind;
use App\Enums\ConnectorProvider;
use App\Enums\UserRole;
use App\Jobs\ProcessTtiUplink;
use App\Models\Asset;
use App\Models\Connector;
use App\Models\Device;
use App\Models\DeviceInstallation;
use App\Models\FloorPlan;
use App\Models\Location;
use App\Models\Organization;
use App\Models\StaticAssetPosition;
use App\Models\TelemetryEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaticAssetStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_distinct_beacons_remain_linked_and_are_counted_in_the_area(): void
    {
        $this->freezeTime();
        $organization = Organization::query()->create(['name' => 'Bodega', 'slug' => 'bodega']);
        $operator = User::factory()->create();
        $organization->memberships()->create(['user_id' => $operator->id, 'role' => UserRole::Operator]);
        $tenant = ['organization_id' => $organization->id];
        $asset = Asset::query()->create($tenant + ['asset_tag' => 'STOCK-1', 'name' => 'Cajas de repuestos', 'mobility' => 'static']);
        $location = Location::query()->create($tenant + ['name' => 'Bodega', 'type' => 'floor']);
        $plan = FloorPlan::query()->create($tenant + [
            'location_id' => $location->id, 'name' => 'Bodega 1', 'file_path' => 'stock.png',
            'original_name' => 'stock.png', 'mime_type' => 'image/png', 'width_meters' => 20, 'height_meters' => 20,
        ]);
        $plan->zones()->create($tenant + [
            'name' => 'Estante A', 'color' => '#123456', 'x_min' => 0.1, 'x_max' => 0.4, 'y_min' => 0.3, 'y_max' => 0.7,
        ]);

        $beacons = collect(['AABBCCDDEE01', 'AABBCCDDEE02'])->map(fn (string $mac) => Device::query()->create(
            $tenant + ['name' => $mac, 'identifier' => $mac, 'type' => 'beacon', 'status' => 'active'],
        ));
        $this->actingAs($operator);
        foreach ($beacons->concat([$beacons->first()]) as $beacon) {
            $this->post(route('asset-assignments.store', $asset), [
                'device_id' => $beacon->id,
                'tracking_strategy' => 'mobile_beacon_fixed_scanners',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(2, $asset->deviceAssignments()->whereNull('ended_at')->count());
        $this->get(route('assets.edit', $asset))->assertOk()->assertSee('AABBCCDDEE01')->assertSee('AABBCCDDEE02');
        $stockUrl = route('assets.index', ['mobility' => 'static']);
        $this->get($stockUrl)->assertOk()
            ->assertSee('Cajas de repuestos')->assertSee('2 existencias')->assertSee('Sin ubicación')
            ->assertSee(route('docs.index'), false);

        $connector = Connector::query()->create($tenant + [
            'name' => 'TTI', 'kind' => ConnectorKind::Telemetry, 'provider' => ConnectorProvider::TtiWebhook,
        ]);
        foreach ([0, 10] as $index => $x) {
            $identifier = 'EBE6DCFFFF63A5F'.($index + 1);
            $scanner = Device::query()->create($tenant + ['name' => $identifier, 'identifier' => $identifier, 'type' => 'scanner']);
            DeviceInstallation::query()->create($tenant + [
                'device_id' => $scanner->id, 'location_id' => $location->id, 'floor_plan_id' => $plan->id,
                'x' => $x, 'y' => 10, 'reference_rssi' => -59, 'path_loss_exponent' => 2, 'started_at' => now(),
            ]);
            $event = TelemetryEvent::query()->create($tenant + [
                'connector_id' => $connector->id, 'external_event_id' => 'stock-'.$index, 'received_at' => now(),
                'observed_at' => now(),
                'raw_payload' => [
                    'end_device_ids' => ['dev_eui' => $identifier],
                    'uplink_message' => ['decoded_payload' => [
                        'type' => 'beacon_scan',
                        'beacons' => $beacons->map(fn (Device $beacon): array => ['mac' => $beacon->identifier, 'rssi' => -76])->all(),
                    ]],
                ],
            ]);
            app()->call([(new ProcessTtiUplink($event->id)), 'handle']);
        }

        $this->assertSame(2, StaticAssetPosition::query()->count());
        $this->get($stockUrl)->assertOk()->assertSee('2 existencias')->assertSee('2 ×')
            ->assertSee('Estante A · Bodega 1')->assertSee('estimada')->assertDontSee('Sin ubicación');

        DeviceInstallation::query()->create($tenant + [
            'device_id' => $beacons->first()->id, 'location_id' => $location->id, 'floor_plan_id' => $plan->id,
            'x' => 16, 'y' => 10, 'reference_rssi' => -59, 'path_loss_exponent' => 2, 'started_at' => now(),
        ]);
        $this->get($stockUrl)->assertOk()
            ->assertSee('2 existencias')->assertSee('Estante A · Bodega 1')->assertSee('Fuera de un área · Bodega 1')
            ->assertDontSee('2 ×');

        $first = $asset->deviceAssignments()->where('device_id', $beacons->first()->id)->sole();
        $this->delete(route('asset-assignments.destroy', $first))->assertRedirect();
        $this->get($stockUrl)->assertOk()->assertSee('aria-label="1 existencia"', false)->assertSee('Estante A · Bodega 1');
    }
}
