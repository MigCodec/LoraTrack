<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Connector;
use App\Models\Device;
use App\Models\DeviceInstallation;
use App\Models\FloorPlan;
use App\Models\Location;
use App\Models\TelemetryEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FloorPlanZoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_upload_and_navigate_private_3d_floor_plan(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Edificio 3D', 'type' => 'building']);

        $response = $this->actingAs($admin)->post(route('floor-plans.store'), [
            'location_id' => $location->id,
            'name' => 'Gemelo digital',
            'view_mode' => '3d',
            'plan' => UploadedFile::fake()->createWithContent(
                'edificio.glb',
                file_get_contents(public_path('examples/bodega-demo.glb')),
            ),
            'width_meters' => 80,
            'height_meters' => 50,
            'depth_meters' => 12,
            'model_rotation_y' => 90,
        ]);

        $plan = FloorPlan::query()->firstOrFail();
        $response->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertSame('3d', $plan->view_mode);
        $this->assertSame('model/gltf-binary', $plan->mime_type);
        $this->assertEquals(90.0, $plan->model_transform['rotation_y_degrees']);
        Storage::disk('local')->assertExists($plan->file_path);

        $this->get(route('floor-plans.model', $plan))
            ->assertOk()
            ->assertHeader('Content-Type', 'model/gltf-binary');
        $this->get(route('floor-plans.file', $plan))->assertNotFound();

        $scanner = Device::query()->create([
            'identifier' => 'AP-3D-01',
            'name' => 'Scanner pasillo 3D',
            'type' => 'scanner',
        ]);
        DeviceInstallation::query()->create([
            'device_id' => $scanner->id,
            'location_id' => $location->id,
            'floor_plan_id' => $plan->id,
            'x' => 12,
            'y' => 8,
            'z' => 2.4,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
            'started_at' => now(),
        ]);

        $this->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('id="floor-plan-3d"', false)
            ->assertSee('data-model-url="'.route('floor-plans.model', $plan).'"', false)
            ->assertSee('floor-plan-3d.js', false)
            ->assertSee('"kind":"scanner"', false)
            ->assertSee('"identifier":"AP-3D-01"', false)
            ->assertSee('Scanner pasillo 3D')
            ->assertSee('id="anchor-form"', false)
            ->assertSee('name="x_meters"', false)
            ->assertSee('name="z_meters"', false)
            ->assertSee('Este modelo no tiene vista 2D para seleccionar con clic')
            ->assertSee('Vista superior')
            ->assertDontSee('id="zone-editor"', false);

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'reference_type' => 'scanner',
            'device_identifier' => 'AA:BB:CC:DD:EE:80',
            'device_name' => 'AP mezzanine',
            'x_meters' => 20,
            'y_meters' => 10,
            'z_meters' => 3.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect(route('floor-plans.index', ['plan' => $plan]));

        $installed3dScanner = Device::query()->where('identifier', 'AABBCCDDEE80')->firstOrFail();
        $this->assertSame('scanner', $installed3dScanner->type);
        $this->assertDatabaseHas('device_installations', [
            'device_id' => $installed3dScanner->id,
            'floor_plan_id' => $plan->id,
            'x' => 20,
            'y' => 10,
            'z' => 3.5,
        ]);

        $this->get(route('map.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('aria-label="Mapa operativo 3D de Gemelo digital"', false)
            ->assertSee('data-endpoint="'.route('map.data', $plan).'"', false)
            ->assertSee('Buscar producto en esta hoja')
            ->assertDontSee('El plano necesita una vista previa raster.');
    }

    public function test_gltf_with_external_resources_is_rejected(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Piso 3D', 'type' => 'floor']);
        $gltf = json_encode([
            'asset' => ['version' => '2.0'],
            'buffers' => [['uri' => 'scene.bin', 'byteLength' => 12]],
        ], JSON_THROW_ON_ERROR);

        $this->actingAs($admin)->post(route('floor-plans.store'), [
            'location_id' => $location->id,
            'name' => 'Modelo incompleto',
            'view_mode' => '3d',
            'plan' => UploadedFile::fake()->createWithContent('scene.gltf', $gltf),
            'width_meters' => 20,
            'height_meters' => 10,
            'depth_meters' => 4,
        ])->assertSessionHasErrors('plan');

        $this->assertDatabaseCount('floor_plans', 0);
    }

    public function test_3d_plan_uses_automatic_height_and_scale_when_advanced_values_are_empty(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Bodega automática', 'type' => 'floor']);

        $this->actingAs($admin)->post(route('floor-plans.store'), [
            'location_id' => $location->id,
            'name' => 'Bodega sin ajustes manuales',
            'view_mode' => '3d',
            'plan' => UploadedFile::fake()->createWithContent(
                'bodega.glb',
                file_get_contents(public_path('examples/bodega-demo.glb')),
            ),
            'width_meters' => 40,
            'height_meters' => 24,
        ])->assertRedirect();

        $plan = FloorPlan::query()->firstOrFail();
        $this->assertNull($plan->depth_meters);
        $this->assertNull($plan->model_transform['scale']);
    }

    public function test_admin_can_upload_plan_and_draw_normalized_rectangle(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Piso 1', 'type' => 'floor']);

        $response = $this->actingAs($admin)->post(route('floor-plans.store'), [
            'location_id' => $location->id,
            'name' => 'Planta principal',
            'plan' => UploadedFile::fake()->image('plano.png', 1200, 800),
            'width_meters' => 60,
            'height_meters' => 40,
        ]);

        $plan = FloorPlan::query()->firstOrFail();
        $response->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        Storage::disk('local')->assertExists($plan->file_path);
        $this->get(route('floor-plans.file', $plan))->assertOk();
        $this->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('id="zone-mode"', false)
            ->assertSee('data-floor-plan-upload-form', false)
            ->assertSee('type="radio" name="view_mode" value="3d"', false)
            ->assertSee('.dxf,.glb,.gltf,model/gltf-binary,model/gltf+json', false)
            ->assertSee('data-floor-plan-3d-fields hidden', false)
            ->assertSee('id="ribbon-anchor-mode"', false)
            ->assertSee('id="zone-command" class="ribbon-command"', false)
            ->assertSee('id="anchor-command" class="ribbon-command"', false)
            ->assertSee('id="zone-form"', false)
            ->assertSee('id="anchor-form"', false)
            ->assertSee('id="zone-draw-mode"', false)
            ->assertSee('Definir área en el plano')
            ->assertSeeInOrder(['id="zone-command"', 'id="zone-form"', 'id="anchor-command"', 'id="anchor-form"'], false)
            ->assertSee('class="plan-editor-overview"', false)
            ->assertDontSee('class="plan-editor-tools"', false)
            ->assertDontSee('data-editor-mode="explore"', false)
            ->assertSee('id="zone-geometry-metrics"', false)
            ->assertDontSee('floor-plan-editor.js', false)
            ->assertSee('Agregar punto de referencia fijo')
            ->assertSee('Beacon BLE fijo')
            ->assertSee('AP Meraki / scanner fijo')
            ->assertDontSee('Registrar dispositivo')
            ->assertSee('Zonas (0)')
            ->assertSee('Referencias (0)')
            ->assertSee('class="plan-sheet-tabs"', false)
            ->assertSee('id="plan-sheet-context-menu" class="plan-sheet-context-menu" role="menu" popover="manual" hidden', false)
            ->assertSee('id="plan-rename-dialog" class="plan-rename-dialog plan-sheet-dialog"', false)
            ->assertSee('id="plan-color-dialog" class="plan-rename-dialog plan-sheet-dialog"', false)
            ->assertSeeInOrder(['id="zone-editor"', 'class="plan-sheet-tabs"'], false)
            ->assertSee('Cambiar nombre…')
            ->assertSee('Color de pestaña…')
            ->assertSee('Eliminar hoja…')
            ->assertSee('Dimensiones')
            ->assertSee('class="plan-ruler plan-ruler-x"', false)
            ->assertSee('class="plan-ruler plan-ruler-y"', false)
            ->assertDontSee('Eliminar plano');

        $this->put(route('floor-plans.update', $plan), ['name' => 'Planta renombrada'])
            ->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertDatabaseHas('floor_plans', ['id' => $plan->id, 'name' => 'Planta renombrada']);

        $this->put(route('floor-plans.update', $plan), ['tab_color' => '#7C3AED'])
            ->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertDatabaseHas('floor_plans', ['id' => $plan->id, 'tab_color' => '#7C3AED']);
        $this->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('style="--sheet-color: #7C3AED"', false);

        $this->put(route('floor-plans.update', $plan), ['tab_color' => ''])
            ->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertDatabaseHas('floor_plans', ['id' => $plan->id, 'tab_color' => null]);

        $this->actingAs($admin)->post(route('zones.store', $plan), [
            'name' => 'Bodega Z',
            'code' => 'ZONE-Z',
            'color' => '#78A22F',
            'x_min' => 0.1,
            'y_min' => 0.2,
            'x_max' => 0.5,
            'y_max' => 0.7,
        ])->assertRedirect();

        $this->assertDatabaseHas('zones', ['floor_plan_id' => $plan->id, 'name' => 'Bodega Z']);
        $this->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('id="saved-zone-overlay"', false)
            ->assertSee('class="saved-zone"', false)
            ->assertSee('Bodega Z');
        $this->get(route('map.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('1 áreas definidas')
            ->assertSee('class="map-zone saved-zone"', false)
            ->assertSee('Bodega Z');

        $zone = $plan->zones()->firstOrFail();
        $this->actingAs($admin)->put(route('zones.update', $zone), [
            'name' => 'Bodega Norte', 'code' => 'NORTH', 'color' => '#005B82',
            'x_min' => .2, 'y_min' => .25, 'x_max' => .6, 'y_max' => .75,
        ])->assertRedirect();
        $this->assertDatabaseHas('zones', ['id' => $zone->id, 'name' => 'Bodega Norte', 'code' => 'NORTH', 'color' => '#005B82']);
        $this->assertEquals(.2, $zone->fresh()->x_min);
        $this->assertSame([[.2, .25], [.6, .75]], $zone->fresh()->geometry['coordinates']);

        $device = Device::query()->create([
            'identifier' => 'AABBCCDDEEFF',
            'name' => 'Beacon fijo 1',
            'type' => 'beacon',
        ]);
        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'device_id' => $device->id,
            'x_normalized' => 0.5,
            'y_normalized' => 0.25,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect();

        $this->assertDatabaseHas('device_installations', [
            'device_id' => $device->id,
            'x' => 30,
            'y' => 10,
        ]);
        $installation = DeviceInstallation::query()->where('device_id', $device->id)->firstOrFail();
        $this->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('id="saved-anchor-overlay"', false)
            ->assertSee('class="plan-anchor"', false)
            ->assertSee('data-anchor-details', false)
            ->assertDontSee('&quot;id&quot;', false)
            ->assertSee('type="application/json">[{"id"', false)
            ->assertSee('data-anchor-reposition', false)
            ->assertSee('name="x_meters"', false)
            ->assertSee('name="y_meters"', false)
            ->assertSee('action="'.route('installations.update', $installation).'"', false)
            ->assertSee('data-editor-layer="beacons"', false)
            ->assertSee('Beacon fijo 1');
        $this->get(route('map.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('data-map-layer="beacons"', false)
            ->assertSee('class="floor-plan-office-shell operational-map-shell"', false)
            ->assertSee('data-plan-zoom="reset"', false)
            ->assertSee('class="plan-sheet-tabs"', false)
            ->assertDontSee('id="zone-command"', false)
            ->assertDontSee('id="zone-form"', false)
            ->assertDontSee('data-zone-redefine', false);
        $this->getJson(route('map.data', $plan))
            ->assertOk()
            ->assertJsonPath('anchors.0.name', 'Beacon fijo 1')
            ->assertJsonPath('anchors.0.x', 0.5)
            ->assertJsonPath('anchors.0.y', 0.25);

        $this->put(route('installations.update', $installation), [
            'name' => 'Beacon calibrado',
            'x_meters' => 30,
            'y_meters' => 10,
            'reference_rssi' => -63,
            'path_loss_exponent' => 2.4,
        ])->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertSame('Beacon calibrado', $device->fresh()->name);
        $this->assertSame(-63, $installation->fresh()->reference_rssi);
        $this->assertSame(2.4, $installation->fresh()->path_loss_exponent);

        $this->put(route('installations.update', $installation), [
            'name' => 'Beacon reubicado',
            'x_meters' => 36,
            'y_meters' => 12,
            'reference_rssi' => -64,
            'path_loss_exponent' => 2.5,
        ])->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertNotNull($installation->fresh()->ended_at);
        $relocatedInstallation = DeviceInstallation::query()->where('device_id', $device->id)->whereNull('ended_at')->firstOrFail();
        $this->assertSame(36.0, $relocatedInstallation->x);
        $this->assertSame(12.0, $relocatedInstallation->y);
        $this->assertSame(-64, $relocatedInstallation->reference_rssi);

        $this->delete(route('installations.destroy', $relocatedInstallation))->assertRedirect();
        $this->assertNotNull($relocatedInstallation->fresh()->ended_at);

        $this->put(route('floor-plans.update', $plan), ['width_meters' => 25.5, 'height_meters' => 12.75])
            ->assertRedirect(route('floor-plans.index', ['plan' => $plan]));
        $this->assertDatabaseHas('floor_plans', ['id' => $plan->id, 'width_meters' => 25.5, 'height_meters' => 12.75]);
    }

    public function test_reported_sensecap_macs_can_be_selected_or_entered_when_placing_beacon(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Piso BLE', 'type' => 'floor']);
        $plan = FloorPlan::query()->create([
            'location_id' => $location->id,
            'name' => 'Plano BLE',
            'file_path' => 'floor-plans/ble.png',
            'original_name' => 'ble.png',
            'mime_type' => 'image/png',
            'width_meters' => 20,
            'height_meters' => 10,
        ]);
        $tracker = Device::query()->create([
            'identifier' => '2CF7F1C073100560', 'name' => 'sensecap-001', 'type' => 'lorawan_tracker', 'last_seen_at' => now(),
        ]);
        $connector = Connector::query()->create([
            'name' => 'TTI Bodega', 'kind' => 'telemetry', 'provider' => 'tti_webhook', 'status' => 'active',
        ]);
        TelemetryEvent::query()->create([
            'connector_id' => $connector->id,
            'device_id' => $tracker->id,
            'external_event_id' => hash('sha256', 'sensecap-floor-plan'),
            'event_type' => 'uplink',
            'received_at' => now(),
            'processing_status' => 'processed',
            'normalized_payload' => ['decoded' => ['messages' => [[
                ['measurementId' => '5002', 'measurementValue' => [
                    ['mac' => '58:BE:6F:65:9D:9D', 'rssi' => '-90'],
                ], 'type' => 'BLE Scan'],
            ]]]],
            'raw_payload' => ['end_device_ids' => ['device_id' => 'sensecap-001']],
        ]);

        $this->actingAs($admin)->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('js-observed-mac-select', false)
            ->assertDontSee('58:BE:6F:65:9D:9D');

        $this->actingAs($admin)->getJson(route('floor-plans.observed-mac-options', [
            'floorPlan' => $plan,
            'q' => '65:9D',
        ]))
            ->assertOk()
            ->assertJsonPath('results.0.id', '58:BE:6F:65:9D:9D')
            ->assertJsonPath('results.0.text', '58:BE:6F:65:9D:9D - sensecap-001 - RSSI -90 dBm - TTI Bodega');

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'device_identifier' => '58:BE:6F:65:9D:9D',
            'device_name' => 'Beacon acceso norte',
            'x_normalized' => 0.25,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect();

        $beacon = Device::query()->where('identifier', '58BE6F659D9D')->firstOrFail();
        $this->assertSame('Beacon acceso norte', $beacon->name);
        $this->assertDatabaseHas('device_installations', ['device_id' => $beacon->id, 'location_id' => $location->id, 'floor_plan_id' => $plan->id, 'x' => 5, 'y' => 5]);

        $this->actingAs($admin)->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertViewHas('reportedBeaconMacs', fn ($macs): bool => $macs->isEmpty())
            ->assertViewHas('devices', fn ($devices): bool => $devices->isEmpty());

        $this->actingAs($admin)->getJson(route('floor-plans.observed-mac-options', [
            'floorPlan' => $plan,
            'q' => '65:9D',
        ]))
            ->assertOk()
            ->assertJsonPath('results', []);

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'device_identifier' => '58:BE:6F:65:9D:9D',
            'x_normalized' => 0.5,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertSessionHasErrors('device_identifier');

        $secondPlan = FloorPlan::query()->create([
            'location_id' => $location->id,
            'name' => 'Plano BLE alternativo',
            'file_path' => 'floor-plans/ble-2.png',
            'original_name' => 'ble-2.png',
            'mime_type' => 'image/png',
            'width_meters' => 20,
            'height_meters' => 10,
        ]);
        $this->actingAs($admin)->get(route('floor-plans.index', ['plan' => $secondPlan]))
            ->assertOk()
            ->assertViewHas('reportedBeaconMacs', fn ($macs): bool => $macs->isEmpty())
            ->assertViewHas('devices', fn ($devices): bool => $devices->isEmpty());

        $this->actingAs($admin)->getJson(route('floor-plans.installation-device-options', [
            'floorPlan' => $secondPlan,
            'q' => 'Beacon acceso',
        ]))
            ->assertOk()
            ->assertJsonPath('results.0.id', $beacon->id)
            ->assertJsonPath('results.0.text', 'Beacon acceso norte - Beacon BLE - 58BE6F659D9D');

        $this->actingAs($admin)->post(route('installations.store', $secondPlan), [
            'device_id' => $beacon->id,
            'x_normalized' => 0.75,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect();
        $this->assertSame(2, DeviceInstallation::query()->where('device_id', $beacon->id)->whereNull('ended_at')->count());
    }

    public function test_moko_scanner_can_be_found_by_mac_and_installed_using_its_existing_device(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Piso MOKO', 'type' => 'floor']);
        $plan = FloorPlan::query()->create([
            'location_id' => $location->id,
            'name' => 'Plano MOKO',
            'file_path' => 'floor-plans/moko.png',
            'original_name' => 'moko.png',
            'mime_type' => 'image/png',
            'width_meters' => 30,
            'height_meters' => 20,
        ]);
        $scanner = Device::query()->create([
            'identifier' => 'EBE6DCFFFF63A5F3',
            'name' => 'lco-lw3-1',
            'type' => 'scanner',
            'status' => 'active',
        ]);

        $this->actingAs($admin)->getJson(route('floor-plans.installation-device-options', [
            'floorPlan' => $plan,
            'q' => 'EB:E6:DC:63',
            'type' => 'scanner',
        ]))->assertOk()->assertJsonPath('results.0.id', $scanner->id);

        $this->actingAs($admin)->getJson(route('floor-plans.observed-mac-options', [
            'floorPlan' => $plan,
            'q' => 'ebe6dc63a5f3',
            'type' => 'scanner',
        ]))->assertOk()
            ->assertJsonPath('results.0.id', $scanner->identifier)
            ->assertJsonPath('results.0.text', 'lco-lw3-1 - Scanner/AP - EBE6DCFFFF63A5F3 - EB:E6:DC:63:A5:F3');

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'reference_type' => 'scanner',
            'device_identifier' => $scanner->identifier,
            'x_normalized' => 0.25,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect(route('floor-plans.index', ['plan' => $plan]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('device_installations', ['floor_plan_id' => $plan->id, 'device_id' => $scanner->id]);
        $this->assertDatabaseMissing('devices', ['identifier' => 'EBE6DC63A5F3']);

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'reference_type' => 'scanner',
            'device_identifier' => 'EB:E6:DC:63:A5:F3',
            'x_normalized' => 0.25,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertSessionHasErrors('device_identifier');

        $this->actingAs($admin)->getJson(route('floor-plans.observed-mac-options', [
            'floorPlan' => $plan,
            'q' => 'ebe6dc63a5f3',
            'type' => 'scanner',
        ]))->assertOk()->assertJsonPath('results', []);
    }

    public function test_scanners_and_meraki_aps_can_be_selected_or_created_when_placing_anchor(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $location = Location::query()->create(['name' => 'Piso AP', 'type' => 'floor']);
        $plan = FloorPlan::query()->create([
            'location_id' => $location->id,
            'name' => 'Plano AP',
            'file_path' => 'floor-plans/ap.png',
            'original_name' => 'ap.png',
            'mime_type' => 'image/png',
            'width_meters' => 30,
            'height_meters' => 20,
        ]);
        $merakiAp = Device::query()->create([
            'identifier' => 'E455A815A238',
            'name' => 'AP-01',
            'type' => 'scanner',
            'model' => 'Cisco Meraki AP',
            'metadata' => ['meraki' => ['role' => 'access_point_scanner']],
        ]);

        $this->actingAs($admin)->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('js-installation-device-select', false)
            ->assertDontSee('AP-01 - Scanner/AP - E455A815A238')
            ->assertSee('name="reference_type"', false)
            ->assertSee('AP Meraki / scanner fijo');

        $this->actingAs($admin)->getJson(route('floor-plans.installation-device-options', [
            'floorPlan' => $plan,
            'q' => 'E455',
            'type' => 'beacon',
        ]))
            ->assertOk()
            ->assertJsonPath('results', []);

        $this->actingAs($admin)->getJson(route('floor-plans.installation-device-options', [
            'floorPlan' => $plan,
            'q' => 'E455',
            'type' => 'scanner',
        ]))
            ->assertOk()
            ->assertJsonPath('results.0.id', $merakiAp->id)
            ->assertJsonPath('results.0.text', 'AP-01 - Scanner/AP - E455A815A238 - Cisco Meraki AP');

        $this->actingAs($admin)->from(route('floor-plans.index', ['plan' => $plan]))->post(route('installations.store', $plan), [
            'reference_type' => 'beacon',
            'device_id' => $merakiAp->id,
            'x_normalized' => 0.25,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])
            ->assertRedirect(route('floor-plans.index', ['plan' => $plan]))
            ->assertSessionHasErrors('device_id');

        $this->actingAs($admin)->get(route('floor-plans.index', ['plan' => $plan]))
            ->assertOk()
            ->assertSee('class="toast-region"', false)
            ->assertSee('Revisa la información ingresada');

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'device_id' => $merakiAp->id,
            'x_normalized' => 0.25,
            'y_normalized' => 0.5,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect();

        $this->assertDatabaseHas('device_installations', [
            'device_id' => $merakiAp->id,
            'floor_plan_id' => $plan->id,
            'x' => 7.5,
            'y' => 10,
        ]);

        $this->actingAs($admin)->post(route('installations.store', $plan), [
            'reference_type' => 'scanner',
            'device_identifier' => 'AA:BB:CC:DD:EE:70',
            'device_name' => 'AP nuevo bodega',
            'x_normalized' => 0.5,
            'y_normalized' => 0.25,
            'reference_rssi' => -59,
            'path_loss_exponent' => 2,
        ])->assertRedirect();

        $newScanner = Device::query()->where('identifier', 'AABBCCDDEE70')->firstOrFail();
        $this->assertSame('scanner', $newScanner->type);
        $this->assertSame('AP nuevo bodega', $newScanner->name);
        $this->assertDatabaseHas('device_installations', [
            'device_id' => $newScanner->id,
            'floor_plan_id' => $plan->id,
            'x' => 15,
            'y' => 5,
        ]);
    }
}
