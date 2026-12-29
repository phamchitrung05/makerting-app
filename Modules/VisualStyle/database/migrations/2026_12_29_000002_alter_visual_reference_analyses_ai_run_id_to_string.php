<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CHỨC NĂNG: Đổi cột `visual_reference_analyses.ai_run_id` từ `unsignedBigInteger`
     * sang `string(64)` để khớp kiểu UUID của bảng `ai_runs.id` trên MySQL strict mode.
     */
    public function up(): void
    {
        if (! Schema::hasTable('visual_reference_analyses') || ! Schema::hasColumn('visual_reference_analyses', 'ai_run_id')) {
            return;
        }

        Schema::table('visual_reference_analyses', function (Blueprint $table): void {
            $table->string('ai_run_id', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('visual_reference_analyses') || ! Schema::hasColumn('visual_reference_analyses', 'ai_run_id')) {
            return;
        }

        Schema::table('visual_reference_analyses', function (Blueprint $table): void {
            $table->unsignedBigInteger('ai_run_id')->nullable()->change();
        });
    }
};
