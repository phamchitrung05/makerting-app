<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imposition_sheet_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 80)->unique();
            $table->decimal('width_mm', 8, 2);
            $table->decimal('height_mm', 8, 2);
            $table->decimal('margin_top_mm', 6, 2)->default(2.50);
            $table->decimal('margin_right_mm', 6, 2)->default(12.00);
            $table->decimal('margin_bottom_mm', 6, 2)->default(2.50);
            $table->decimal('margin_left_mm', 6, 2)->default(12.00);
            $table->json('safe_box_json')->nullable();
            $table->decimal('default_gap_mm', 6, 2)->default(2.00);
            $table->string('template_pdf_path', 500)->nullable();
            $table->string('template_plt_path', 500)->nullable();
            $table->json('marks_json')->nullable();
            $table->json('plt_profile_json')->nullable();
            $table->json('cut_layer_config_json')->nullable();
            $table->boolean('is_default')->default(false)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imposition_sheet_presets');
    }
};
