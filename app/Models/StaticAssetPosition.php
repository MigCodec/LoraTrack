<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaticAssetPosition extends Model
{
    use BelongsToOrganization;
    use HasUlids;

    protected $fillable = [
        'asset_device_assignment_id', 'telemetry_event_id', 'floor_plan_id', 'x', 'y', 'accuracy_meters',
        'confidence', 'algorithm', 'algorithm_version', 'observed_at', 'calculated_at', 'evidence',
    ];

    protected function casts(): array
    {
        return ['observed_at' => 'datetime', 'calculated_at' => 'datetime', 'evidence' => 'array'];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(AssetDeviceAssignment::class, 'asset_device_assignment_id');
    }

    public function telemetryEvent(): BelongsTo
    {
        return $this->belongsTo(TelemetryEvent::class);
    }

    public function floorPlan(): BelongsTo
    {
        return $this->belongsTo(FloorPlan::class);
    }
}
