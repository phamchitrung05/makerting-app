<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung hỗ trợ biến thể sản phẩm (`has_variants` và bảng
 * `product_variants`).
 * =====================================================================
 *
 * - Thêm cột `has_variants` vào bảng `products` để phân biệt sản phẩm đơn
 *   lẻ và sản phẩm nhiều biến thể (kích thước, chất liệu, gói số lượng...).
 * - Tạo bảng `product_variants` lưu từng biến thể gắn khóa ngoại `product_id`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm `products.has_variants` và tạo bảng `product_variants`.
 * - down(): xóa bảng `product_variants` và cột `products.has_variants`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Mở rộng `products` và tạo bảng `product_variants`.
     * INPUT: không. OUTPUT: void.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('has_variants')->default(false)->after('status');
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')
                ->constrained('products')
                ->cascadeOnDelete();
            $table->string('name', 191);
            $table->string('sku', 80)->nullable()->unique('product_variants_sku_unique');
            $table->decimal('price', 15, 2)->default(0);
            $table->decimal('compare_at_price', 15, 2)->nullable();
            $table->unsignedInteger('min_order_qty')->default(1);
            $table->unsignedInteger('stock_qty')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['product_id', 'sort_order'], 'product_variants_product_sort_index');
            $table->index(['product_id', 'is_active'], 'product_variants_product_active_index');
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `product_variants` và cột `has_variants` khi rollback.
     * INPUT: không. OUTPUT: void.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_variants');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('has_variants');
        });
    }
};
