<?php

declare(strict_types=1);

namespace App\Positioning;

use App\Models\FloorPlan;
use App\Models\PositionEstimate;
use InvalidArgumentException;

class RssiFloorPositioning
{
    public function __construct(
        private readonly RssiMultilateration $multilateration,
        private readonly RssiTwoAnchorPositioning $twoAnchors,
    ) {}

    /** @param list<AnchorMeasurement> $measurements */
    public function calculate(FloorPlan $plan, array $measurements, ?PositionEstimate $previous = null): ?PositionResult
    {
        if (count($measurements) >= 3) {
            try {
                return $this->multilateration->calculate($measurements);
            } catch (InvalidArgumentException) {
                // Collinear anchors still provide evidence along their baseline.
            }
        }

        $pair = null;
        $longestBaseline = 0.0;
        foreach ($measurements as $index => $first) {
            foreach (array_slice($measurements, $index + 1) as $second) {
                $baseline = hypot($second->x - $first->x, $second->y - $first->y);
                if ($first->identifier !== $second->identifier && $baseline > $longestBaseline) {
                    $pair = [$first, $second];
                    $longestBaseline = $baseline;
                }
            }
        }

        return $pair === null ? null : $this->twoAnchors->calculate(
            $pair[0],
            $pair[1],
            (float) $plan->width_meters,
            (float) $plan->height_meters,
            $previous?->x === null ? null : (float) $previous->x,
            $previous?->y === null ? null : (float) $previous->y,
        );
    }
}
