<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imposition_projects', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('title', 180);
            // Liên kết lỏng tới Order (không khóa ngoại cứng sang module khác để giữ ranh giới 4 tầng)
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->foreignId('sheet_preset_id')
                ->constrained('imposition_sheet_presets')
                ->restrictOnDelete();
            $table->string('shape', 32)->default('rectangle');
            $table->decimal('width_mm', 8, 2);
            $table->decimal('height_mm', 8, 2);
            $table->decimal('offset_mm', 6, 2)->default(0.00);
            $table->decimal('bleed_mm', 6, 2)->default(1.50);
            $table->decimal('gap_x_mm', 6, 2)->default(2.00);
            $table->decimal('gap_y_mm', 6, 2)->default(2.00);
            $table->string('layout_mode', 40)->default('auto');
            $table->string('multi_item_policy', 32)->default('separate_sheets');
            $table->json('layout_result_json')->nullable();
            $table->string('export_pdf_path', 500)->nullable();
            $table->string('export_plt_path', 500)->nullable();
            $table->string('export_svg_path', 500)->nullable();
            $table->string('status', 32)->default('draft')->index();
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imposition_projects');
    }
};
