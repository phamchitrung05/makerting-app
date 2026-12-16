<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `payments` lưu từng đợt thu/hoàn tiền của đơn hàng.
 * =====================================================================
 *
 * Lưu mã giao dịch `PAY-YYYYMMDD-XXXX`, liên kết `order_id`, `customer_id`,
 * tùy chọn `shipment_id` (số nguyên độc lập cho thu COD theo đợt giao), loại
 * giao dịch (`payment` | `refund`), phương thức, số tiền, trạng thái đối soát
 * và người tạo / xác nhận.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Tạo/xóa bảng `payments`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `payments` với đầy đủ chỉ mục tra cứu.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `payments` trong database.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('payment_code', 50)->unique();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->unsignedBigInteger('shipment_id')->nullable()->index();
            $table->string('transaction_type', 30)->default('payment')->index();
            $table->string('method', 40)->default('bank_transfer')->index();
            $table->decimal('amount', 15, 2);
            $table->string('status', 30)->default('confirmed')->index();
            $table->string('reference_code', 120)->nullable()->index();
            $table->timestamp('paid_at')->nullable()->index();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `payments` khi rollback migration.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Drop bảng `payments`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
