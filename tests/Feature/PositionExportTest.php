<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\AssetDeviceAssignment;
use App\Models\Device;
use App\Models\FloorPlan;
use App\Models\Location;
use App\Models\Organization;
use App\Models\PositionEstimate;
use App\Models\StaticAssetPosition;
use App\Models\User;
use App\Positioning\PositionExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PositionExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_json_exports_stored_coordinates_and_keeps_organization_and_utc_boundary(): void
    {
        [$organization, $viewer] = $this->viewer();
        [$asset, $plan] = $this->inventory($organization);
        $other = Organization::query()->create(['name' => 'Empresa ajena', 'slug' => 'ajena']);
        [$otherAsset, $otherPlan] = $this->inventory($other);
        $from = Carbon::parse('2026-12-09T00:00:00Z')->setTimezone(config('app.timezone'));

        $first = $this->record($organization, $asset, $plan, $from, [
            'x' => 0, 'y' => 7.25, 'z' => 1.8, 'raw_x' => 0.2, 'raw_y' => 7.8,
            'latitude' => -33.45, 'longitude' => -70.66, 'accuracy_meters' => 0.75,
        ]);
        $second = $this->record($organization, $asset, $plan, $from->copy()->addHour());
        $this->record($organization, $asset, $plan, $from->copy()->subSecond());
        $this->record($organization, $asset, $plan, $from->copy()->addDay());
        $this->record($other, $otherAsset, $otherPlan, $from);

        $filters = ['from' => '2026-12-09', 'to' => '2026-12-09', 'per_page' => 1];
        $firstResponse = $this->actingAs($viewer)->getJson(route('api.positions.index', $filters))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('next_page', 2)
            ->assertJsonPath('data.0.id', $first->id)->assertJsonPath('data.0.scope', 'asset')
            ->assertJsonPath('data.0.x_m', 0)->assertJsonPath('data.0.y_m', 7.25)
            ->assertJsonPath('data.0.z_m', 1.8)->assertJsonPath('data.0.raw_x_m', 0.2)
            ->assertJsonPath('data.0.local_crs', 'floor_plan_meters')
            ->assertJsonPath('data.0.gps_crs', 'EPSG:4326')
            ->assertJsonPath('data.0.latitude', -33.45)->assertJsonPath('data.0.longitude', -70.66)
            ->assertJsonPath('data.0.calculated_at', '2026-12-09T00:00:00+00:00');

        $this->assertSame(PositionExport::COLUMNS, array_keys($firstResponse->json('data.0')));
        $this->assertStringContainsString('no-store', $firstResponse->headers->get('Cache-Control'));
        $this->getJson(route('api.positions.index', $filters + ['page' => 2]))
            ->assertOk()->assertJsonPath('next_page', null)->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.0.latitude', null)->assertJsonPath('data.0.longitude', null);
        $this->getJson(route('api.positions.index', $filters + ['asset_id' => $otherAsset->id]))
            ->assertOk()->assertJsonPath('data', []);
    }

    public function test_csv_exports_a_static_unit_with_safe_spreadsheet_text_and_empty_gps(): void
    {
        [$organization, $viewer] = $this->viewer();
        [$asset, $plan] = $this->inventory($organization);
        $asset->update(['name' => '=TEST()']);
        $beacon = Device::query()->create(['organization_id' => $organization->id, 'identifier' => 'AABBCCDDEE19', 'name' => 'Tag 19', 'type' => 'beacon']);
        $assignment = AssetDeviceAssignment::query()->create([
            'organization_id' => $organization->id, 'asset_id' => $asset->id, 'device_id' => $beacon->id,
            'tracking_strategy' => 'mobile_beacon_fixed_scanners', 'started_at' => now(),
        ]);
        StaticAssetPosition::query()->create([
            'organization_id' => $organization->id, 'asset_device_assignment_id' => $assignment->id,
            'floor_plan_id' => $plan->id, 'x' => -2.5, 'y' => 10, 'algorithm' => 'rssi_two_anchor',
            'algorithm_version' => '1.0', 'accuracy_meters' => 2, 'confidence' => 0.3,
            'observed_at' => now(), 'calculated_at' => now(), 'evidence' => [],
        ]);

        $response = $this->actingAs($viewer)->get(route('api.positions.index', ['format' => 'csv', 'scope' => 'static_unit', 'floor_plan_id' => $plan->id]))
            ->assertOk()->assertDownload('loratrack-positions.csv')->assertHeader('content-type', 'text/csv; charset=UTF-8');
        [$header, $row] = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim($response->streamedContent())));
        $this->assertSame(PositionExport::COLUMNS, $header);
        $data = array_combine($header, $row);
        $this->assertSame($beacon->id, $data['device_id']);
        $this->assertSame("'=TEST()", $data['asset_name']);
        $this->assertSame('-2.5', $data['x_m']);
        $this->assertSame('', $data['latitude']);
        $this->assertSame('', $data['longitude']);
    }

    public function test_export_requires_a_session_and_validates_filters(): void
    {
        $this->get(route('api.positions.index', ['format' => 'csv']))->assertUnauthorized();
        [, $viewer] = $this->viewer();

        $this->actingAs($viewer)->get(route('api.positions.index', ['from' => '2026-10-01', 'to' => '2026-12-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->get(route('api.positions.index', ['format' => 'csv', 'page' => 2, 'floor_plan_id' => 'bad']))
            ->assertUnprocessable()->assertJsonValidationErrors(['page', 'floor_plan_id']);
    }

    private function viewer(): array
    {
        $organization = Organization::query()->create(['name' => 'Mi empresa', 'slug' => 'mi-empresa']);
        $viewer = User::factory()->create();
        $organization->memberships()->create(['user_id' => $viewer->id, 'role' => UserRole::Viewer]);

        return [$organization, $viewer];
    }

    private function inventory(Organization $organization): array
    {
        $tenant = ['organization_id' => $organization->id];
        $asset = Asset::query()->create($tenant + ['asset_tag' => 'A-1', 'name' => 'Transpaleta', 'mobility' => 'static']);
        $location = Location::query()->create($tenant + ['name' => 'Piso norte', 'type' => 'floor']);
        $plan = FloorPlan::query()->create($tenant + [
            'location_id' => $location->id, 'name' => 'Norte', 'file_path' => 'test.png',
            'original_name' => 'test.png', 'mime_type' => 'image/png', 'width_meters' => 20, 'height_meters' => 20,
        ]);

        return [$asset, $plan];
    }

    private function record(Organization $organization, Asset $asset, FloorPlan $plan, Carbon $time, array $coordinates = []): PositionEstimate
    {
        return PositionEstimate::query()->create($coordinates + [
            'organization_id' => $organization->id, 'asset_id' => $asset->id, 'floor_plan_id' => $plan->id,
            'algorithm' => 'test', 'algorithm_version' => '1.0', 'calculated_at' => $time,
        ]);
    }
}
