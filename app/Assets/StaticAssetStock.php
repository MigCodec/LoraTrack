<?php

declare(strict_types=1);

namespace App\Assets;

use App\Models\Asset;
use App\Models\AssetDeviceAssignment;
use App\Positioning\BleObservationExtractor;
use App\Positioning\ZoneClassifier;

class StaticAssetStock
{
    public function __construct(private readonly ZoneClassifier $zones) {}

    /** @return array{total: int, locations: list<array{label: string, plan: ?string, count: int, estimated: bool}>} */
    public function summarize(Asset $asset): array
    {
        $units = $asset->deviceAssignments
            ->filter(fn (AssetDeviceAssignment $assignment): bool => $assignment->device?->type === 'beacon')
            ->unique(function (AssetDeviceAssignment $assignment): string {
                $mac = BleObservationExtractor::normalizeMac($assignment->device->identifier);

                return strlen($mac) === 12 ? $mac : $assignment->device_id;
            });
        $locations = [];
        foreach ($units as $assignment) {
            $installation = $assignment->device->activeInstallation;
            $position = $assignment->latestStaticPosition;
            // Older telemetry was stored only at asset level, so it can identify a location for a single linked unit.
            if ($asset->device_assignments_count === 1 && ! $position && $asset->latestPosition?->calculated_at->gte($assignment->started_at)) {
                $position = $asset->latestPosition;
            }

            $point = $installation?->floorPlan && $installation->x !== null && $installation->y !== null
                ? $installation : $position;
            $plan = $point?->floorPlan;
            $zone = $plan && $point->x !== null && $point->y !== null
                ? $this->zones->classify($plan, (float) $point->x, (float) $point->y)
                : null;
            $key = $zone?->id ?? $plan?->id ?? 'unknown';
            $locations[$key] ??= [
                'label' => $plan ? ($zone?->name ?? 'Fuera de un área').' · '.$plan->name : 'Sin ubicación',
                'plan' => $plan?->id,
                'count' => 0,
                'estimated' => false,
            ];
            $locations[$key]['count']++;
            $locations[$key]['estimated'] = $locations[$key]['estimated'] || ($plan && $point !== $installation);
        }

        return ['total' => $units->count(), 'locations' => array_values($locations)];
    }
}
