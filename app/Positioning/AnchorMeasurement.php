<?php

declare(strict_types=1);

namespace App\Positioning;

final readonly class AnchorMeasurement
{
    public function __construct(
        public string $identifier,
        public float $x,
        public float $y,
        public int $rssi,
        public int $referenceRssi = -59,
        public float $pathLossExponent = 2.0,
        public ?string $observationId = null,
    ) {}

    public function estimatedDistance(): float
    {
        $exponent = max(0.5, $this->pathLossExponent);

        return 10 ** (($this->referenceRssi - $this->rssi) / (10 * $exponent));
    }

    /** @return array<string, int|float|string> */
    public function evidence(): array
    {
        return [
            'anchor' => $this->identifier,
            'rssi' => $this->rssi,
            'estimated_distance' => round($this->estimatedDistance(), 3),
            'x' => $this->x,
            'y' => $this->y,
            ...($this->observationId === null ? [] : ['observation_id' => $this->observationId]),
        ];
    }
}
