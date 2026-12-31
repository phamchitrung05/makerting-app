<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột ngăn chất liệu (`ingredient_category`) và
 * DNA riêng của chất liệu (`ingredient_dna_json`) cho bảng
 * `visual_reference_analyses`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up()  : thêm cột `ingredient_category` và `ingredient_dna_json` sau
 *           `schema_version` (kiểm tra tồn tại cột trước khi thêm).
 * - down(): xóa 2 cột vừa thêm tương thích cả SQLite và MySQL.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Thêm cột `ingredient_category` và `ingredient_dna_json`
     *            vào bảng `visual_reference_analyses`.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: void.
     * SIDE EFFECT: thay đổi cấu trúc bảng `visual_reference_analyses`.
     * =====================================================================
     */
    public function up(): void
    {
        if (! Schema::hasTable('visual_reference_analyses')) {
            return;
        }

        $hasIngredientCategory = Schema::hasColumn('visual_reference_analyses', 'ingredient_category');
        $hasIngredientDnaJson = Schema::hasColumn('visual_reference_analyses', 'ingredient_dna_json');

        if (! $hasIngredientCategory || ! $hasIngredientDnaJson) {
            Schema::table('visual_reference_analyses', static function (Blueprint $table) use ($hasIngredientCategory, $hasIngredientDnaJson): void {
                if (! $hasIngredientCategory) {
                    $table->string('ingredient_category', 40)->nullable()->after('schema_version');
                }
                if (! $hasIngredientDnaJson) {
                    $table->json('ingredient_dna_json')->nullable()->after('ingredient_category');
                }
            });
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa cột `ingredient_category` và `ingredient_dna_json`
     *            khỏi bảng `visual_reference_analyses`.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: void.
     * SIDE EFFECT: thay đổi cấu trúc bảng `visual_reference_analyses`.
     * =====================================================================
     */
    public function down(): void
    {
        if (! Schema::hasTable('visual_reference_analyses')) {
            return;
        }

        $hasIngredientCategory = Schema::hasColumn('visual_reference_analyses', 'ingredient_category');
        $hasIngredientDnaJson = Schema::hasColumn('visual_reference_analyses', 'ingredient_dna_json');

        if ($hasIngredientCategory || $hasIngredientDnaJson) {
            Schema::table('visual_reference_analyses', static function (Blueprint $table) use ($hasIngredientCategory, $hasIngredientDnaJson): void {
                $columns = [];
                if ($hasIngredientCategory) {
                    $columns[] = 'ingredient_category';
                }
                if ($hasIngredientDnaJson) {
                    $columns[] = 'ingredient_dna_json';
                }
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
