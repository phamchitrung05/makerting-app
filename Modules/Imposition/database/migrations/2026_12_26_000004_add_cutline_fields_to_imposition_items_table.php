<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imposition_items', function (Blueprint $table): void {
            $table->string('mask_path', 500)->nullable()->after('processed_path');
            $table->string('cut_mode', 32)->default('single_outer')->after('remove_inner_holes');
            $table->decimal('close_gap_mm', 6, 2)->default(0.00)->after('cut_mode');
            $table->decimal('bezier_error_mm', 5, 3)->default(0.180)->after('close_gap_mm');
            $table->json('cutline_validation_json')->nullable()->after('detected_shape');
        });
    }

    public function down(): void
    {
        Schema::table('imposition_items', function (Blueprint $table): void {
            $table->dropColumn([
                'mask_path',
                'cut_mode',
                'close_gap_mm',
                'bezier_error_mm',
                'cutline_validation_json',
            ]);
        });
    }
};
