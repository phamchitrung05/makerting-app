<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imposition_projects', function (Blueprint $table): void {
            $table->boolean('is_saved')->default(false)->index()->after('status');
            $table->timestamp('saved_at')->nullable()->after('is_saved');
        });

        // Các phiên đã tạo trước nâng cấp giữ nguyên trong danh sách đã lưu
        DB::table('imposition_projects')->update([
            'is_saved' => true,
            'saved_at' => DB::raw('updated_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('imposition_projects', function (Blueprint $table): void {
            $table->dropIndex(['is_saved']);
            $table->dropColumn(['is_saved', 'saved_at']);
        });
    }
};
