<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('position_estimates', function (Blueprint $table): void {
            $table->index(['organization_id', 'calculated_at', 'id'], 'position_export_range_index');
        });
    }

    public function down(): void
    {
        Schema::table('position_estimates', fn (Blueprint $table) => $table->dropIndex('position_export_range_index'));
    }
};
