<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Assets\StaticAssetStock;
use App\Models\Asset;
use App\Models\AssetDeviceAssignment;
use App\Models\Device;
use App\Models\Location;
use App\Models\Sku;
use App\Positioning\TelemetryPositioningService;
use App\Tenancy\OrganizationContext;
use App\Tenancy\TenantRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AssetController extends Controller
{
    public function index(Request $request, StaticAssetStock $stock): View
    {
        $mobility = in_array($request->query('mobility'), ['mobile', 'static'], true) ? $request->query('mobility') : 'mobile';
        $assets = Asset::query()
            ->with(['sku.product', 'location', 'latestPosition.zone', 'latestPosition.floorPlan', 'latestPosition.telemetryEvent', 'deviceAssignments' => fn ($query) => $query->whereNull('ended_at')->with('device')])
            ->where('mobility', $mobility)
            ->where('status', '!=', 'archived')
            ->latest()
            ->paginate(25)
            ->appends(['mobility' => $mobility]);
        $staticStock = collect();
        if ($mobility === 'static') {
            $assets->getCollection()->loadCount('deviceAssignments');
            $assets->getCollection()->load([
                'deviceAssignments' => fn ($query) => $query->whereNull('ended_at')->with([
                    'device.activeInstallation.floorPlan.zones', 'latestStaticPosition.floorPlan.zones',
                ]),
            ]);
            $assets->getCollection()->loadMissing('latestPosition.floorPlan.zones');
            $staticStock = $assets->getCollection()->mapWithKeys(fn (Asset $asset): array => [$asset->id => $stock->summarize($asset)]);
        }

        return view('assets.index', compact('assets', 'mobility', 'staticStock'));
    }

    public function create(Request $request): View
    {
        return $this->form(new Asset(['mobility' => $request->query('mobility', 'mobile')]));
    }

    public function deviceOptions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'type' => ['required', 'in:beacon,lorawan_tracker'],
        ]);

        $term = trim((string) ($validated['q'] ?? ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        $like = '%'.addcslashes($term, '\%_').'%';
        $normalized = mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $term) ?? '');
        $normalizedLike = '%'.addcslashes($normalized, '\%_').'%';

        $devices = Device::query()
            ->select(['id', 'name', 'identifier', 'model'])
            ->where('status', 'active')
            ->where('type', $validated['type'])
            ->whereDoesntHave('assignments', fn ($query) => $query->whereNull('ended_at'))
            ->where(function ($query) use ($like, $normalized, $normalizedLike): void {
                $query->where('name', 'like', $like)
                    ->orWhere('identifier', 'like', $like)
                    ->orWhere('model', 'like', $like);

                if ($normalized !== '') {
                    $query->orWhereRaw("UPPER(REPLACE(REPLACE(REPLACE(identifier, ':', ''), '-', ''), ' ', '')) LIKE ?", [$normalizedLike]);
                }
            })
            ->orderBy('name')
            ->limit(25)
            ->get()
            ->map(fn (Device $device): array => [
                'id' => $device->id,
                'text' => $this->deviceOptionLabel($device),
            ]);

        return response()->json(['results' => $devices]);
    }

    public function edit(Asset $asset): View
    {
        return $this->form($asset->load(['deviceAssignments' => fn ($q) => $q->whereNull('ended_at')->with('device')]));
    }

    public function store(Request $request, TelemetryPositioningService $positioning): RedirectResponse
    {
        $validated = $this->validated($request);
        $asset = DB::transaction(function () use ($request, $validated): Asset {
            $asset = Asset::query()->create($this->assetData($validated));
            $this->assignInitialTracker($asset, $validated['tracker_device_id'] ?? null);
            $this->assignInitialStaticBeacon($asset, $validated['static_beacon_device_id'] ?? null);
            $this->storePhoto($request, $asset);

            return $asset;
        });
        $positioning->repositionLatestForAsset($asset->fresh());

        return redirect()->route('assets.edit', $asset)->with('status', 'Activo creado.');
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $validated = $this->validated($request, $asset);
        DB::transaction(function () use ($asset, $validated): void {
            $current = Asset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            if ($current->mobility === 'static' && $validated['mobility'] === 'mobile'
                && $current->deviceAssignments()->whereNull('ended_at')->count() > 1) {
                throw ValidationException::withMessages(['mobility' => 'Deja una sola asignación activa antes de cambiar el activo a móvil.']);
            }
            $asset->update($this->assetData($validated));
        });
        $this->storePhoto($request, $asset);

        return back()->with('status', 'Activo actualizado.');
    }

    public function destroy(Asset $asset): RedirectResponse
    {
        $asset->deviceAssignments()->whereNull('ended_at')->update(['ended_at' => now()]);
        $asset->update(['status' => 'archived']);

        return redirect()->route('assets.index', ['mobility' => $asset->mobility])->with('status', 'Activo archivado.');
    }

    public function refreshPosition(Asset $asset, TelemetryPositioningService $positioning): RedirectResponse
    {
        if (! $positioning->repositionLatestForAsset($asset)) {
            return back()->withErrors(['position' => 'No fue posible triangular. '.$positioning->repositionFailureReason()]);
        }

        return back()->with('status', 'Ubicación recalculada con el último uplink BLE disponible.');
    }

    private function form(Asset $asset): View
    {
        return view('assets.form', [
            'asset' => $asset,
            'skus' => Sku::query()->with('product')->orderBy('code')->get(),
            'locations' => Location::query()->orderBy('name')->get(),
            'selectedInitialTracker' => $this->selectedAvailableDevice(old('tracker_device_id'), 'lorawan_tracker'),
            'selectedInitialBeacon' => $this->selectedAvailableDevice(old('static_beacon_device_id'), 'beacon'),
            'selectedAssignmentDevice' => $this->selectedAvailableDevice(old('device_id'), null),
        ]);
    }

    private function selectedAvailableDevice(mixed $deviceId, ?string $type): ?Device
    {
        if (! is_string($deviceId) || $deviceId === '') {
            return null;
        }

        return Device::query()
            ->select(['id', 'name', 'identifier', 'model', 'type'])
            ->whereKey($deviceId)
            ->when($type, fn ($query) => $query->where('type', $type))
            ->first();
    }

    private function deviceOptionLabel(Device $device): string
    {
        return collect([$device->name, $device->model ?: null, $device->identifier])
            ->filter()
            ->join(' · ');
    }

    /** @return array<string,mixed> */
    private function validated(Request $request, ?Asset $asset = null): array
    {
        return $request->validate([
            'sku_id' => ['nullable', TenantRule::exists('skus')],
            'location_id' => ['nullable', TenantRule::exists('locations')],
            'asset_tag' => ['required', 'string', 'max:255', TenantRule::unique('assets', 'asset_tag')->ignore($asset)],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'mobility' => ['required', 'in:mobile,static'],
            'status' => ['required', 'in:active,inactive,maintenance'],
            'tracker_device_id' => ['nullable', TenantRule::exists('devices')],
            'static_beacon_device_id' => ['nullable', TenantRule::exists('devices')],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'remove_photo' => ['nullable', 'boolean'],
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function assetData(array $validated): array
    {
        unset($validated['tracker_device_id'], $validated['static_beacon_device_id'], $validated['photo'], $validated['remove_photo']);

        return $validated;
    }

    private function storePhoto(Request $request, Asset $asset): void
    {
        if ($request->boolean('remove_photo') && $asset->photo_path) {
            Storage::disk('local')->delete($asset->photo_path);
            $asset->forceFill(['photo_path' => null])->save();
        }
        if (! $request->hasFile('photo')) {
            return;
        }

        Storage::disk('local')->delete(array_filter([$asset->photo_path]));
        $path = $request->file('photo')->store(
            'organizations/'.app(OrganizationContext::class)->id().'/assets/'.$asset->id,
            'local',
        );
        $asset->forceFill(['photo_path' => $path])->save();
    }

    private function assignInitialTracker(Asset $asset, ?string $deviceId): void
    {
        if (! $deviceId) {
            return;
        }
        $device = Device::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
        if ($asset->mobility !== 'mobile' || $device->type !== 'lorawan_tracker' || $device->status !== 'active') {
            throw ValidationException::withMessages(['tracker_device_id' => 'Selecciona un tracker LoRaWAN activo para un activo móvil.']);
        }
        if ($device->assignments()->whereNull('ended_at')->exists()) {
            throw ValidationException::withMessages(['tracker_device_id' => 'El tracker ya está asignado a otro activo.']);
        }
        AssetDeviceAssignment::query()->create([
            'asset_id' => $asset->id,
            'device_id' => $device->id,
            'tracking_strategy' => 'fixed_beacons_mobile_tracker',
            'started_at' => now(),
        ]);
    }

    private function assignInitialStaticBeacon(Asset $asset, ?string $deviceId): void
    {
        if (! $deviceId) {
            return;
        }
        $device = Device::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
        if ($asset->mobility !== 'static' || $device->type !== 'beacon' || $device->status !== 'active') {
            throw ValidationException::withMessages(['static_beacon_device_id' => 'Selecciona un beacon BLE activo para un activo estático.']);
        }
        if ($device->assignments()->whereNull('ended_at')->exists()) {
            throw ValidationException::withMessages(['static_beacon_device_id' => 'El beacon ya está asignado a otro activo.']);
        }
        AssetDeviceAssignment::query()->create([
            'asset_id' => $asset->id,
            'device_id' => $device->id,
            'tracking_strategy' => 'mobile_beacon_fixed_scanners',
            'started_at' => now(),
        ]);
    }
}
