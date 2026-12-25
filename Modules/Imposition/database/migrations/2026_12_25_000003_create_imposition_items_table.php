<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imposition_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')
                ->constrained('imposition_projects')
                ->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('label', 150);
            $table->unsignedInteger('quantity')->default(100);
            $table->string('original_path', 500)->nullable();
            $table->string('processed_path', 500)->nullable();
            $table->string('bg_removal_mode', 32)->default('flood_fill');
            $table->unsignedTinyInteger('bg_tolerance')->default(15);
            $table->boolean('remove_inner_holes')->default(false);
            $table->unsignedInteger('trim_width_px')->nullable();
            $table->unsignedInteger('trim_height_px')->nullable();
            $table->decimal('effective_dpi', 8, 2)->nullable();
            $table->longText('contour_svg_path')->nullable();
            $table->string('detected_shape', 32)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imposition_items');
    }
};
