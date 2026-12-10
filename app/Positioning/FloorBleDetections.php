<?php

declare(strict_types=1);

namespace App\Positioning;

use App\Models\AssetDeviceAssignment;
use App\Models\DeviceInstallation;
use App\Models\FloorPlan;
use App\Models\PositionEstimate;
use App\Models\SignalObservation;
use Illuminate\Support\Collection;

class FloorBleDetections
{
    public function __construct(private readonly RssiFloorPositioning $positioning) {}

    public function forPlan(FloorPlan $plan, Collection $installations, Collection $assetPositions): Collection
    {
        $scanners = $installations
            ->filter(fn (DeviceInstallation $installation): bool => $installation->device->type === 'scanner'
                && $installation->device->status === 'active' && $installation->x !== null && $installation->y !== null)
            ->keyBy(fn (DeviceInstallation $installation): string => BleObservationExtractor::normalizeMac($installation->device->identifier));
        if ($scanners->count() < 2) {
            return collect();
        }

        $now = now();
        $from = $now->copy()->subMinutes((int) config('positioning.detection_visibility_minutes'));
        $ranked = SignalObservation::query()
            ->select(['id', 'transmitter_mac', 'receiver_identifier', 'rssi', 'observed_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY transmitter_mac, receiver_identifier ORDER BY observed_at DESC, id DESC) AS recent_rank')
            ->whereIn('receiver_identifier', $scanners->keys())
            ->whereBetween('observed_at', [$from, $now]);
        $signalsByMac = SignalObservation::query()
            ->withoutGlobalScope('organization')
            ->fromSub($ranked, 'recent_signals')
            ->where('recent_rank', 1)
            ->latest('observed_at')
            ->get()
            ->toBase()
            ->groupBy('transmitter_mac');

        $positionedMacs = AssetDeviceAssignment::query()
            ->with('device')
            ->whereIn('asset_id', $assetPositions->pluck('asset_id'))
            ->where('tracking_strategy', 'mobile_beacon_fixed_scanners')
            ->whereNull('ended_at')
            ->get()
            ->mapWithKeys(fn (AssetDeviceAssignment $assignment): array => [
                BleObservationExtractor::normalizeMac($assignment->device->identifier) => true,
            ]);

        $window = (int) config('positioning.scanner_window_seconds');

        return $signalsByMac->except($positionedMacs->keys()->all())
            ->map(function (Collection $signals, string|int $mac) use ($plan, $scanners, $window): ?array {
                $latest = $signals->first()->observed_at;
                $from = $latest->copy()->subSeconds($window);
                $measurements = $signals->filter(fn (SignalObservation $signal): bool => $signal->observed_at->gte($from))
                    ->map(function (SignalObservation $signal) use ($scanners): AnchorMeasurement {
                        $scanner = $scanners->get($signal->receiver_identifier);

                        return new AnchorMeasurement(
                            identifier: $scanner->device->identifier,
                            x: (float) $scanner->x,
                            y: (float) $scanner->y,
                            rssi: (int) $signal->rssi,
                            referenceRssi: (int) $scanner->reference_rssi,
                            pathLossExponent: (float) $scanner->path_loss_exponent,
                            observationId: $signal->id,
                        );
                    })->values()->all();
                $result = $this->positioning->calculate($plan, $measurements);
                if (! $result) {
                    return null;
                }

                return [
                    'mac' => (string) $mac,
                    'name' => 'Detección BLE · '.implode(':', str_split((string) $mac, 2)),
                    'observed_at' => $latest->toIso8601String(),
                    'x' => min(1, max(0, $result->x / (float) $plan->width_meters)),
                    'y' => min(1, max(0, $result->y / (float) $plan->height_meters)),
                    'x_meters' => $result->x,
                    'y_meters' => $result->y,
                    'confidence' => $result->confidence,
                    'accuracy_meters' => $result->accuracyMeters,
                    'algorithm' => $result->twoAnchor ? PositionEstimate::TWO_ANCHOR_ALGORITHM : 'rssi_multilateration',
                    'algorithm_version' => '1.0',
                    'evidence' => $result->evidence,
                ];
            })->filter()->values();
    }
}
