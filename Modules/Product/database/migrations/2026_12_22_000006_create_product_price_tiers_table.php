<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `product_price_tiers` lưu nhiều mốc giá theo
 * số lượng cho từng SKU biến thể (hoặc sản phẩm đơn lẻ không biến thể).
 * =====================================================================
 *
 * Dùng để gợi ý đơn giá ưu tiên khi lên đơn hàng (vẫn cho sửa tay) và
 * cung cấp bảng giá tham khảo đầy đủ cho AI tư vấn — không tác động tới
 * tồn kho (`Inventory`) hay kho ký gửi (`CustomerStock`).
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_price_tiers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')
                ->constrained('products')
                ->cascadeOnDelete();
            $table->foreignId('product_variant_id')
                ->nullable()
                ->constrained('product_variants')
                ->cascadeOnDelete();
            $table->unsignedInteger('min_qty')->comment('Mốc số lượng tối thiểu áp dụng giá này');
            $table->decimal('price', 15, 2)->default(0)->comment('Đơn giá / 1 đơn vị tại mốc số lượng');
            $table->string('note', 191)->nullable()->comment('Ghi chú ngắn cho nhân viên / AI');
            $table->timestamps();

            $table->index(['product_id', 'product_variant_id', 'min_qty'], 'product_price_tiers_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_tiers');
    }
};
