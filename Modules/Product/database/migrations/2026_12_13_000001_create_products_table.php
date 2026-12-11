<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `products` cho module Product.
 * =====================================================================
 *
 * Lưu trữ thông tin sản phẩm/dịch vụ gồm tên, mã SKU, tóm tắt,
 * mô tả chi tiết (giới thiệu sản phẩm), ghi chú tư vấn cho AI/Sales,
 * thông số quy cách JSON, giá bán, đơn vị tính, MOQ, tồn kho và trạng thái.
 * Tích hợp đa hình `HasSlug`, `HasTaxonomy`, `HasThumbnail`, `HasGallery`,
 * `HasSeoMeta` qua các bảng nền của Core/Taxonomy/Media/Seo.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): khởi tạo bảng `products` và các index phục vụ tìm kiếm/lọc.
 * - down(): xóa bảng `products` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `products`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `products` và các index lọc/sắp xếp.
     * =====================================================================
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL CREATE TABLE `products`.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('sku', 80)->nullable()->unique('products_sku_unique');
            $table->text('short_description')->nullable();
            $table->longText('description')->nullable();
            $table->text('consultation_notes')->nullable();
            $table->json('specifications_json')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->decimal('compare_at_price', 15, 2)->nullable();
            $table->string('unit', 50)->default('cái');
            $table->unsignedInteger('min_order_qty')->default(1);
            $table->unsignedInteger('stock_qty')->nullable();
            $table->string('status', 30)->default('active');
            $table->boolean('is_featured')->default(false);
            $table->integer('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status', 'products_status_index');
            $table->index('is_featured', 'products_is_featured_index');
            $table->index('sort_order', 'products_sort_order_index');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `products` khi rollback migration.
     * =====================================================================
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL DROP TABLE `products`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
