<?php

declare(strict_types=1);

namespace App\Positioning;

use App\Models\Asset;
use App\Models\AssetDeviceAssignment;
use App\Models\DeviceInstallation;
use App\Models\FloorPlan;
use App\Models\PositionEstimate;
use App\Models\SignalObservation;
use App\Models\StaticAssetPosition;
use App\Models\TelemetryEvent;
use Illuminate\Support\Collection;

class TelemetryPositioningService
{
    private int $repositionEventsChecked = 0;

    private int $repositionBestAnchorCount = 0;

    private ?string $repositionFailureOverride = null;

    public function __construct(
        private readonly RssiFloorPositioning $positioning,
        private readonly KalmanPositionFilter $kalman,
        private readonly ZoneClassifier $zones,
    ) {}

    public function positionEvent(TelemetryEvent $event): void
    {
        $event->loadMissing(['device', 'signalObservations']);
        if (! $event->device || $event->signalObservations->isEmpty()) {
            return;
        }

        $this->positionMobileTracker($event);
        $this->positionMobileBeacons($event);
    }

    public function repositionLatestForAsset(Asset $asset): bool
    {
        $this->repositionEventsChecked = 0;
        $this->repositionBestAnchorCount = 0;
        $this->repositionFailureOverride = null;
        $assignment = AssetDeviceAssignment::query()
            ->where('asset_id', $asset->id)
            ->where('tracking_strategy', 'fixed_beacons_mobile_tracker')
            ->whereNull('ended_at')
            ->first();
        if (! $assignment) {
            $this->repositionFailureOverride = 'El activo no tiene un tracker LoRaWAN activo asignado.';

            return false;
        }

        $events = TelemetryEvent::query()
            ->where('device_id', $assignment->device_id)
            ->has('signalObservations', '>=', 2)
            ->latest('received_at')
            ->lazy(100);
        foreach ($events as $event) {
            if ($this->tryPositionEvent($asset, $assignment, $event)) {
                return true;
            }
        }

        $assignment->loadMissing('device');
        $identifier = $assignment->device->identifier;
        $fallbackEvents = TelemetryEvent::query()
            ->where(fn ($query) => $query->whereNull('device_id')->orWhere('device_id', '!=', $assignment->device_id))
            ->has('signalObservations', '>=', 2)
            ->latest('received_at')
            ->lazy(100);
        foreach ($fallbackEvents as $event) {
            if ($this->eventMatchesDevice($event, $identifier) && $this->tryPositionEvent($asset, $assignment, $event)) {
                return true;
            }
        }

        return false;
    }

    public function repositionFailureReason(): string
    {
        if ($this->repositionFailureOverride) {
            return $this->repositionFailureOverride;
        }
        if ($this->repositionEventsChecked === 0) {
            return 'No se encontraron uplinks históricos del tracker con al menos 2 observaciones BLE.';
        }

        return "Se revisaron {$this->repositionEventsChecked} uplinks; el máximo fue {$this->repositionBestAnchorCount} MAC coincidentes con beacons instalados en un mismo plano (se requieren 2).";
    }

    private function tryPositionEvent(Asset $asset, AssetDeviceAssignment $assignment, TelemetryEvent $event): bool
    {
        $this->repositionEventsChecked++;
        $this->repositionBestAnchorCount = max(
            $this->repositionBestAnchorCount,
            $this->positionMobileTrackerForAssignment($event, $assignment),
        );

        return PositionEstimate::query()
            ->where('asset_id', $asset->id)
            ->where('telemetry_event_id', $event->id)
            ->exists();
    }

    private function eventMatchesDevice(TelemetryEvent $event, string $identifier): bool
    {
        $candidates = array_filter([
            $event->device?->identifier,
            data_get($event->normalized_payload, 'device_identifier'),
            data_get($event->raw_payload, 'end_device_ids.dev_eui'),
            data_get($event->raw_payload, 'end_device_ids.device_id'),
        ], 'is_string');
        $plain = mb_strtoupper(trim($identifier));
        $hex = BleObservationExtractor::normalizeMac($identifier);

        foreach ($candidates as $candidate) {
            if (mb_strtoupper(trim($candidate)) === $plain) {
                return true;
            }
            if ($hex !== '' && BleObservationExtractor::normalizeMac($candidate) === $hex) {
                return true;
            }
        }

        return false;
    }

    private function positionMobileTracker(TelemetryEvent $event): void
    {
        $assignment = AssetDeviceAssignment::query()
            ->where('device_id', $event->device_id)
            ->where('tracking_strategy', 'fixed_beacons_mobile_tracker')
            ->whereNull('ended_at')
            ->first();
        if (! $assignment) {
            return;
        }

        $this->positionMobileTrackerForAssignment($event, $assignment);
    }

    private function positionMobileTrackerForAssignment(TelemetryEvent $event, AssetDeviceAssignment $assignment): int
    {
        $event->loadMissing('signalObservations');

        $signals = $event->signalObservations->keyBy('transmitter_mac');
        $installations = $this->activeInstallations('beacon')->filter(
            fn (DeviceInstallation $installation): bool => $signals->has(
                BleObservationExtractor::normalizeMac($installation->device->identifier),
            ),
        );
        $bestAnchorCount = (int) ($installations->groupBy('floor_plan_id')->map->count()->max() ?? 0);

        $this->calculateAndPersist($assignment->asset, $event, $installations, function (DeviceInstallation $installation) use ($signals): SignalObservation {
            return $signals[BleObservationExtractor::normalizeMac($installation->device->identifier)];
        });

        return $bestAnchorCount;
    }

    private function positionMobileBeacons(TelemetryEvent $event): void
    {
        $assignments = AssetDeviceAssignment::query()
            ->with(['asset', 'device'])
            ->where('tracking_strategy', 'mobile_beacon_fixed_scanners')
            ->whereNull('ended_at')
            ->get()
            ->keyBy(fn (AssetDeviceAssignment $assignment): string => BleObservationExtractor::normalizeMac($assignment->device->identifier));

        foreach ($event->signalObservations as $currentSignal) {
            $assignment = $assignments->get($currentSignal->transmitter_mac);
            if (! $assignment) {
                continue;
            }

            $stockAssignment = $assignment->asset->mobility === 'static' ? $assignment : null;
            if ($stockAssignment && $currentSignal->observed_at->lt($stockAssignment->started_at)) {
                continue;
            }

            $seenAt = $currentSignal->observed_at;
            $window = (int) config('positioning.scanner_window_seconds');
            $signals = SignalObservation::query()
                ->select(['id', 'transmitter_mac', 'receiver_identifier', 'rssi', 'observed_at'])
                ->where('transmitter_mac', $currentSignal->transmitter_mac)
                ->whereBetween('observed_at', [$seenAt->copy()->subSeconds($window), $seenAt->copy()->addSeconds($window)])
                ->latest('observed_at')
                ->get();
            $latestSeenAt = $signals->first()?->observed_at ?? $seenAt;
            $from = $latestSeenAt->copy()->subSeconds($window);
            if ($stockAssignment && $from->lt($stockAssignment->started_at)) {
                $from = $stockAssignment->started_at;
            }
            $signals = $signals->filter(fn (SignalObservation $signal): bool => $signal->observed_at->gte($from))
                ->unique('receiver_identifier')->keyBy('receiver_identifier');
            $installations = $this->activeInstallations('scanner')->filter(
                fn (DeviceInstallation $installation): bool => $signals->has(
                    BleObservationExtractor::normalizeMac($installation->device->identifier),
                ),
            );

            $this->calculateAndPersist($assignment->asset, $event, $installations, function (DeviceInstallation $installation) use ($signals): SignalObservation {
                return $signals[BleObservationExtractor::normalizeMac($installation->device->identifier)];
            }, $stockAssignment);
        }
    }

    /** @return Collection<int, DeviceInstallation> */
    private function activeInstallations(string $deviceType): Collection
    {
        return DeviceInstallation::query()
            ->with('device')
            ->whereHas('device', fn ($query) => $query->where('type', $deviceType)->where('status', 'active'))
            ->whereNull('ended_at')
            ->whereNotNull('x')
            ->whereNotNull('y')
            ->get();
    }

    /**
     * @param  Collection<int, DeviceInstallation>  $installations
     * @param  callable(DeviceInstallation): SignalObservation  $signalFor
     */
    private function calculateAndPersist(
        Asset $asset,
        TelemetryEvent $event,
        Collection $installations,
        callable $signalFor,
        ?AssetDeviceAssignment $stockAssignment = null,
    ): void {
        $planGroup = $installations
            ->whereNotNull('floor_plan_id')
            ->groupBy('floor_plan_id')
            ->sortByDesc(fn (Collection $group): int => $group->count())
            ->first();
        if (! $planGroup instanceof Collection || $planGroup->count() < 2) {
            return;
        }

        $measurements = $planGroup->map(function (DeviceInstallation $installation) use ($signalFor): AnchorMeasurement {
            $signal = $signalFor($installation);

            return new AnchorMeasurement(
                identifier: $installation->device->identifier,
                x: (float) $installation->x,
                y: (float) $installation->y,
                rssi: (int) $signal->rssi,
                referenceRssi: (int) $installation->reference_rssi,
                pathLossExponent: (float) $installation->path_loss_exponent,
                observationId: $signal->id,
            );
        })->values()->all();

        $floorPlan = FloorPlan::query()->with('zones')->find($planGroup->first()->floor_plan_id);
        if (! $floorPlan) {
            return;
        }

        $observedAt = $event->observed_at ?? $event->received_at;
        $previousEstimate = $stockAssignment ? null : PositionEstimate::query()
            ->where('asset_id', $asset->id)
            ->where('floor_plan_id', $floorPlan?->id)
            ->where('telemetry_event_id', '!=', $event->id)
            ->latest('calculated_at')
            ->first();
        $previousEstimate?->loadMissing('telemetryEvent');
        $previousObservedAt = $previousEstimate?->telemetryEvent?->observed_at
            ?? $previousEstimate?->telemetryEvent?->received_at;
        $previousForAmbiguity = $previousEstimate?->algorithm !== PositionEstimate::TWO_ANCHOR_ALGORITHM
            && $previousObservedAt
            && $previousObservedAt->lte($observedAt)
            && $previousObservedAt->gte($observedAt->copy()->subMinutes(10))
            ? $previousEstimate : null;
        $result = $this->positioning->calculate($floorPlan, $measurements, $previousForAmbiguity);
        if (! $result) {
            return;
        }

        $filtered = $result->twoAnchor ? null : $this->kalman->filter(
            $result->x,
            $result->y,
            $result->accuracyMeters,
            $observedAt,
            $previousEstimate?->filter_state,
        );
        if ($stockAssignment) {
            StaticAssetPosition::query()->updateOrCreate(
                ['asset_device_assignment_id' => $stockAssignment->id, 'telemetry_event_id' => $event->id],
                [
                    'organization_id' => $stockAssignment->organization_id,
                    'floor_plan_id' => $floorPlan->id,
                    'x' => $result->x,
                    'y' => $result->y,
                    'accuracy_meters' => $result->accuracyMeters,
                    'confidence' => $result->confidence,
                    'algorithm' => $result->twoAnchor ? PositionEstimate::TWO_ANCHOR_ALGORITHM : 'rssi_multilateration',
                    'algorithm_version' => '1.0',
                    'observed_at' => $planGroup->map(fn (DeviceInstallation $installation) => $signalFor($installation)->observed_at)->max(),
                    'calculated_at' => now(),
                    'evidence' => $result->evidence,
                ],
            );
        }
        $x = $filtered?->x ?? $result->x;
        $y = $filtered?->y ?? $result->y;
        $zone = $result->twoAnchor ? null : $this->zones->classify($floorPlan, $x, $y);

        PositionEstimate::query()->updateOrCreate(
            ['asset_id' => $asset->id, 'telemetry_event_id' => $event->id],
            [
                'location_id' => $planGroup->first()->location_id,
                'floor_plan_id' => $floorPlan?->id,
                'zone_id' => $zone?->id,
                'algorithm' => $result->twoAnchor ? PositionEstimate::TWO_ANCHOR_ALGORITHM : 'rssi_multilateration_kalman',
                'algorithm_version' => '1.0',
                'x' => $x,
                'y' => $y,
                'raw_x' => $result->x,
                'raw_y' => $result->y,
                'confidence' => $result->confidence,
                'accuracy_meters' => $filtered?->accuracyMeters ?? $result->accuracyMeters,
                'calculated_at' => now(),
                'evidence' => $result->evidence,
                'filter_state' => $filtered?->state,
            ],
        );

        $asset->forceFill(['location_id' => $planGroup->first()->location_id])->save();
    }
}
