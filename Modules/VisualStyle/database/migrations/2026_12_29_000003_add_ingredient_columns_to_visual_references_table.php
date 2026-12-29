<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Mở rộng bảng `visual_references` phục vụ Kho Chất liệu
 * Thiết kế 5 Ngăn, Nạp mẫu khách đã chốt và Đồng bộ Pinterest cá nhân.
 * =====================================================================
 *
 * Bổ sung 6 cột không phá vỡ dữ liệu cũ:
 * - `title`               : tên gợi nhớ nhanh của chất liệu / Pin.
 * - `ingredient_category` : ngăn phân loại (`full_design` mặc định).
 * - `tags_json`           : mảng từ khóa tiếng Việt / tiếng Anh.
 * - `external_source_id`  : `pinterest_pin_id` chống đồng bộ trùng.
 * - `pinterest_board_id`  : liên kết về Board Pinterest đã đồng bộ.
 * - `order_id`            : liên kết lỏng (không FK chéo module) tới đơn hàng.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('visual_references')) {
            return;
        }

        Schema::table('visual_references', function (Blueprint $table): void {
            if (! Schema::hasColumn('visual_references', 'title')) {
                $table->string('title', 180)->nullable()->after('media_asset_id');
            }
            if (! Schema::hasColumn('visual_references', 'ingredient_category')) {
                $table->string('ingredient_category', 32)
                    ->default('full_design')
                    ->after('title')
                    ->index('vs_refs_ingredient_category_idx');
            }
            if (! Schema::hasColumn('visual_references', 'tags_json')) {
                $table->json('tags_json')->nullable()->after('source_note');
            }
            if (! Schema::hasColumn('visual_references', 'external_source_id')) {
                $table->string('external_source_id', 100)
                    ->nullable()
                    ->after('source_url')
                    ->index('vs_refs_external_source_idx');
            }
            if (! Schema::hasColumn('visual_references', 'pinterest_board_id')) {
                $table->unsignedBigInteger('pinterest_board_id')
                    ->nullable()
                    ->after('external_source_id')
                    ->index('vs_refs_pinterest_board_idx');
            }
            if (! Schema::hasColumn('visual_references', 'order_id')) {
                $table->unsignedBigInteger('order_id')
                    ->nullable()
                    ->after('pinterest_board_id')
                    ->index('vs_refs_order_id_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('visual_references')) {
            return;
        }

        Schema::table('visual_references', function (Blueprint $table): void {
            $indexedColumns = [
                'order_id'            => 'vs_refs_order_id_idx',
                'pinterest_board_id'  => 'vs_refs_pinterest_board_idx',
                'external_source_id'  => 'vs_refs_external_source_idx',
                'ingredient_category' => 'vs_refs_ingredient_category_idx',
            ];

            foreach ($indexedColumns as $col => $idx) {
                if (Schema::hasColumn('visual_references', $col)) {
                    $table->dropIndex($idx);
                }
            }

            $dropCols = array_values(array_filter(
                ['title', 'ingredient_category', 'tags_json', 'external_source_id', 'pinterest_board_id', 'order_id'],
                static fn (string $col): bool => Schema::hasColumn('visual_references', $col),
            ));

            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
