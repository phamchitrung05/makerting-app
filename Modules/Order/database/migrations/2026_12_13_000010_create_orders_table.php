<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `orders` và `order_items` cho module Order.
 * =====================================================================
 *
 * - `orders`: lưu mã đơn (`order_code`), liên kết mềm `customer_id` /
 *   `conversation_id`, snapshot thông tin giao hàng, trạng thái xử lý,
 *   thanh toán, tổng tiền, ngày giao dự kiến và ghi chú nội bộ/khách hàng.
 * - `order_items`: chi tiết từng hạng mục sản phẩm/biến thể, số lượng,
 *   đơn giá, thành tiền và ghi chú quy cách đặt hàng/in ấn.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): khởi tạo `orders` và `order_items`.
 * - down(): xóa lần lượt `order_items`, `orders`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng `orders` và `order_items` kèm chỉ mục tìm kiếm/lọc.
     * INPUT: không. OUTPUT: void.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_code', 40)->unique('orders_code_unique');
            $table->unsignedBigInteger('customer_id')->nullable()->index('orders_customer_id_index');
            $table->unsignedBigInteger('conversation_id')->nullable()->index('orders_conversation_id_index');
            $table->string('customer_name', 191);
            $table->string('customer_phone', 40)->nullable()->index('orders_customer_phone_index');
            $table->text('customer_address')->nullable();
            $table->string('status', 30)->default('pending')->index('orders_status_index');
            $table->string('payment_status', 30)->default('unpaid')->index('orders_payment_status_index');
            $table->string('payment_method', 40)->nullable();
            $table->string('source', 40)->default('admin')->index('orders_source_index');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_fee', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->timestamp('expected_delivery_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->text('note')->nullable();
            $table->text('internal_note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('created_at', 'orders_created_at_index');
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable()->index('order_items_product_id_index');
            $table->unsignedBigInteger('product_variant_id')->nullable()->index('order_items_variant_id_index');
            $table->string('product_name', 191);
            $table->string('variant_name', 191)->nullable();
            $table->string('sku', 80)->nullable();
            $table->string('unit', 50)->default('cái');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('line_total', 15, 2)->default(0);
            $table->text('specifications_note')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['order_id', 'sort_order'], 'order_items_order_sort_index');
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `order_items` và `orders` khi rollback.
     * INPUT: không. OUTPUT: void.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
