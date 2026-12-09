<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `customer_notes` lưu nhật ký chăm sóc khách hàng.
 * =====================================================================
 *
 * Lưu các ghi chú, cuộc gọi, lịch gặp hoặc nhắc hẹn chăm sóc gắn với từng
 * bản ghi `customers`, hỗ trợ ghim ghi chú quan trọng (`is_pinned`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): khởi tạo bảng `customer_notes` và khóa ngoại cascade.
 * - down(): xóa bảng `customer_notes` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `customer_notes`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo bảng `customer_notes` và index sắp xếp ghim.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: void.
     * SIDE EFFECT: DDL CREATE TABLE `customer_notes`.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('customer_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type', 24)->default('note');
            $table->text('content');
            $table->boolean('is_pinned')->default(false);
            $table->timestamps();

            $table->index(['customer_id', 'is_pinned', 'id'], 'customer_notes_customer_pinned_index');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `customer_notes` khi rollback migration.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: void.
     * SIDE EFFECT: DDL DROP TABLE `customer_notes`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_notes');
    }
};
