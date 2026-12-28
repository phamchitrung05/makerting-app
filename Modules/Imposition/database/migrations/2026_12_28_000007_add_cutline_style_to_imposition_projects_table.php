<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imposition_projects', function (Blueprint $table): void {
            $table->string('cutline_style', 24)->default('per_item')->after('multi_item_policy');
            $table->decimal('cutline_overcut_mm', 4, 2)->default(0.00)->after('cutline_style');
        });
    }

    public function down(): void
    {
        Schema::table('imposition_projects', function (Blueprint $table): void {
            $table->dropColumn([
                'cutline_style',
                'cutline_overcut_mm',
            ]);
        });
    }
};
