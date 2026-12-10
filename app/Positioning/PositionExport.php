<?php

declare(strict_types=1);

namespace App\Positioning;

use App\Models\PositionEstimate;
use App\Models\StaticAssetPosition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class PositionExport
{
    /** The order is also the CSV column order. */
    public const COLUMNS = [
        'id', 'scope', 'asset_id', 'asset_tag', 'asset_name', 'sku', 'device_id', 'floor_plan_id',
        'location_id', 'zone_id', 'local_crs', 'x_m', 'y_m', 'z_m', 'raw_x_m', 'raw_y_m',
        'gps_crs', 'latitude', 'longitude', 'accuracy_m', 'confidence', 'algorithm', 'algorithm_version',
        'observed_at', 'received_at', 'calculated_at',
    ];

    public function query(string $organizationId, array $filters): Builder
    {
        $query = $filters['scope'] === 'static_unit'
            ? StaticAssetPosition::query()->with(['assignment.asset.sku', 'floorPlan', 'telemetryEvent'])
            : PositionEstimate::query()->with(['asset.sku', 'telemetryEvent']);

        $storageTimezone = config('app.timezone');

        return $query->where('organization_id', $organizationId)
            ->where('calculated_at', '>=', Carbon::parse($filters['from'], 'UTC')->setTimezone($storageTimezone))
            ->where('calculated_at', '<', Carbon::parse($filters['to'], 'UTC')->addDay()->setTimezone($storageTimezone))
            ->when(isset($filters['floor_plan_id']), fn (Builder $query) => $query->where('floor_plan_id', $filters['floor_plan_id']))
            ->when(isset($filters['asset_id']), function (Builder $query) use ($filters): void {
                if ($filters['scope'] === 'static_unit') {
                    $query->whereHas('assignment', fn (Builder $assignment) => $assignment->where('asset_id', $filters['asset_id']));
                } else {
                    $query->where('asset_id', $filters['asset_id']);
                }
            });
    }

    public function row(PositionEstimate|StaticAssetPosition $position): array
    {
        $unit = $position instanceof StaticAssetPosition;
        $asset = $unit ? $position->assignment?->asset : $position->asset;
        $x = $this->number($position->x);
        $y = $this->number($position->y);
        $latitude = $unit ? null : $this->number($position->latitude);
        $longitude = $unit ? null : $this->number($position->longitude);

        return [
            'id' => $position->id,
            'scope' => $unit ? 'static_unit' : 'asset',
            'asset_id' => $unit ? $position->assignment?->asset_id : $position->asset_id,
            'asset_tag' => $asset?->asset_tag,
            'asset_name' => $asset?->name,
            'sku' => $asset?->sku?->code,
            'device_id' => $unit ? $position->assignment?->device_id : null,
            'floor_plan_id' => $position->floor_plan_id,
            'location_id' => $unit ? $position->floorPlan?->location_id : $position->location_id,
            'zone_id' => $unit ? null : $position->zone_id,
            'local_crs' => $position->floor_plan_id && $x !== null && $y !== null ? 'floor_plan_meters' : null,
            'x_m' => $x,
            'y_m' => $y,
            'z_m' => $unit ? null : $this->number($position->z),
            'raw_x_m' => $unit ? $x : $this->number($position->raw_x),
            'raw_y_m' => $unit ? $y : $this->number($position->raw_y),
            'gps_crs' => $latitude !== null && $longitude !== null ? 'EPSG:4326' : null,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy_m' => $this->number($position->accuracy_meters),
            'confidence' => $this->number($position->confidence),
            'algorithm' => $position->algorithm,
            'algorithm_version' => $position->algorithm_version,
            'observed_at' => ($unit ? $position->observed_at : $position->telemetryEvent?->observed_at)?->toImmutable()->utc()->toIso8601String(),
            'received_at' => $position->telemetryEvent?->received_at?->toImmutable()->utc()->toIso8601String(),
            'calculated_at' => $position->calculated_at->toImmutable()->utc()->toIso8601String(),
        ];
    }

    private function number(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
