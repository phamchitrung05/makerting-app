<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khởi tạo bảng `customer_stocks` và sổ cái `customer_stock_movements`.
 * =====================================================================
 *
 * Bảng `customer_stocks` lưu từng lô hàng ký gửi của khách phát sinh từ mỗi
 * dòng `order_items` khi `Order` (`order_type = consignment`) hoàn thành sản xuất.
 * Ràng buộc UNIQUE trên `order_item_id` đóng vai trò khóa idempotent tuyệt đối
 * ngăn nhập kho trùng lặp 2 lần. Bảng `customer_stock_movements` ghi lại đầy đủ
 * sổ cái tăng/giảm tồn kho (`stock_in`, `stock_out`, `return_in`, `adjustment`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `customer_stocks` và `customer_stock_movements` kèm đầy đủ index.
 * - down(): xóa `customer_stock_movements` trước rồi xóa `customer_stocks`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Schema CSDL của module CustomerStock.
 * - OUTPUT: 2 bảng quản lý tồn kho ký gửi & sổ cái biến động.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `customer_stocks` và `customer_stock_movements`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo 2 bảng mới trong database kèm khóa duy nhất `order_item_id`.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('customer_stocks', function (Blueprint $table): void {
            $table->id();
            $table->string('stock_code', 40)->unique('customer_stocks_stock_code_unique');
            $table->unsignedBigInteger('customer_id')->nullable()->index('customer_stocks_customer_id_index');
            $table->unsignedBigInteger('order_id')->index('customer_stocks_order_id_index');
            $table->unsignedBigInteger('order_item_id')->unique('customer_stocks_order_item_id_unique');
            $table->unsignedBigInteger('product_id')->nullable()->index('customer_stocks_product_id_index');
            $table->unsignedBigInteger('product_variant_id')->nullable()->index('customer_stocks_variant_id_index');
            $table->string('product_name', 191);
            $table->string('variant_name', 191)->nullable();
            $table->string('sku', 80)->nullable()->index('customer_stocks_sku_index');
            $table->string('unit', 50)->default('cái');
            $table->unsignedInteger('initial_qty')->default(0);
            $table->unsignedInteger('delivered_qty')->default(0);
            $table->unsignedInteger('remaining_qty')->default(0);
            $table->string('status', 30)->default('in_stock')->index('customer_stocks_status_index');
            $table->timestamp('stocked_at')->nullable();
            $table->timestamp('last_dispatched_at')->nullable();
            $table->timestamp('depleted_at')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['customer_id', 'status'], 'customer_stocks_customer_status_index');
        });

        Schema::create('customer_stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_stock_id')
                ->constrained('customer_stocks')
                ->cascadeOnDelete();
            $table->string('type', 30)->index('customer_stock_movements_type_index');
            $table->integer('qty_delta');
            $table->unsignedInteger('balance_after');
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['customer_stock_id', 'id'], 'customer_stock_movements_stock_id_index');
            $table->index(['reference_type', 'reference_id'], 'customer_stock_movements_ref_index');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `customer_stock_movements` và `customer_stocks` khi rollback.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Xóa toàn bộ dữ liệu và bảng tồn kho ký gửi.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_stock_movements');
        Schema::dropIfExists('customer_stocks');
    }
};
