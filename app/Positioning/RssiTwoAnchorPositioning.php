<?php

declare(strict_types=1);

namespace App\Positioning;

class RssiTwoAnchorPositioning
{
    public function calculate(
        AnchorMeasurement $first,
        AnchorMeasurement $second,
        float $width,
        float $height,
        ?float $previousX = null,
        ?float $previousY = null,
    ): ?PositionResult {
        $dx = $second->x - $first->x;
        $dy = $second->y - $first->y;
        $baseline = hypot($dx, $dy);
        if ($baseline < 0.001 || $first->identifier === $second->identifier) {
            return null;
        }

        $firstRadius = $first->estimatedDistance();
        $secondRadius = $second->estimatedDistance();
        $along = ($firstRadius ** 2 - $secondRadius ** 2 + $baseline ** 2) / (2 * $baseline);
        $offsetSquared = $firstRadius ** 2 - $along ** 2;
        $candidates = [];
        if ($offsetSquared >= 0) {
            $offset = sqrt($offsetSquared);
            foreach (array_unique([$offset, -$offset]) as $side) {
                $x = $first->x + ($along * $dx - $side * $dy) / $baseline;
                $y = $first->y + ($along * $dy + $side * $dx) / $baseline;
                if ($x >= 0 && $x <= $width && $y >= 0 && $y <= $height) {
                    $candidates[] = [$x, $y];
                }
            }
        }

        if (count($candidates) === 2 && $previousX !== null && $previousY !== null) {
            usort($candidates, fn (array $a, array $b): int => hypot($a[0] - $previousX, $a[1] - $previousY)
                <=> hypot($b[0] - $previousX, $b[1] - $previousY));
            [$x, $y] = $candidates[0];
        } elseif ($candidates !== []) {
            $x = array_sum(array_column($candidates, 0)) / count($candidates);
            $y = array_sum(array_column($candidates, 1)) / count($candidates);
        } else {
            // RSSI radii can be incompatible. Use the best point along the segment.
            $along = max(0, min($baseline, ($baseline + $firstRadius - $secondRadius) / 2));
            $x = $first->x + $along * $dx / $baseline;
            $y = $first->y + $along * $dy / $baseline;
        }

        $uncertainty = max(
            $baseline / 2,
            abs(hypot($x - $first->x, $y - $first->y) - $firstRadius),
            abs(hypot($x - $second->x, $y - $second->y) - $secondRadius),
        );
        foreach ($candidates as [$candidateX, $candidateY]) {
            $uncertainty = max($uncertainty, hypot($x - $candidateX, $y - $candidateY));
        }
        if ($candidates === []) {
            $uncertainty = max($uncertainty, $firstRadius, $secondRadius);
        }

        $uncertainty = min($uncertainty, hypot($width, $height));

        return new PositionResult(
            $x,
            $y,
            min(0.35, 1 / (1 + $uncertainty)),
            $uncertainty,
            [$first->evidence(), $second->evidence()],
            twoAnchor: true,
        );
    }
}
