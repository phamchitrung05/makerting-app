<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `order_debt_alerts` lưu lịch sử các đơn hàng
 * quá hạn thanh toán đã được báo nợ cho chủ shop vào phòng Điều hành.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `order_debt_alerts` với khóa duy nhất theo `order_id`.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `order_debt_alerts` tương thích cả SQLite và MySQL.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('order_debt_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();
            $table->decimal('remaining_amount', 15, 2);
            $table->dateTime('delivered_at')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->dateTime('alerted_at');
            $table->timestamps();

            $table->unique('order_id', 'oda_order_uk');
            $table->index('alerted_at', 'oda_alerted_idx');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `order_debt_alerts` khi rollback migration.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Drop bảng `order_debt_alerts`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('order_debt_alerts');
    }
};
