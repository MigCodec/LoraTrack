<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('static_asset_positions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('asset_device_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('telemetry_event_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('floor_plan_id')->constrained()->cascadeOnDelete();
            $table->decimal('x', 12, 4);
            $table->decimal('y', 12, 4);
            $table->decimal('accuracy_meters', 10, 3);
            $table->decimal('confidence', 5, 4);
            $table->string('algorithm', 64);
            $table->string('algorithm_version', 32);
            $table->timestamp('observed_at');
            $table->timestamp('calculated_at');
            $table->json('evidence');
            $table->timestamps();
            $table->unique(['asset_device_assignment_id', 'telemetry_event_id'], 'static_assignment_event_unique');
            $table->index(['organization_id', 'asset_device_assignment_id', 'observed_at'], 'static_assignment_observed_index');
            $table->index(['organization_id', 'calculated_at', 'id'], 'static_position_retention_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('static_asset_positions');
    }
};
