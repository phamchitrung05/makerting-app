<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `customers` cho module Customer (8 cột chuẩn hóa).
 * =====================================================================
 *
 * Thiết kế theo cấu trúc bảng `customers` tối giản gồm đúng 8 cột:
 * `id`, `name`, `phone`, `address`, `note`, `is_active`, `last_order`,
 * `created_at` (không dùng `uuid`, `updated_at`, `deleted_at`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): khởi tạo bảng `customers` và các index phục vụ tìm kiếm/lọc.
 * - down(): xóa bảng `customers` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `customers`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `customers` và các index tối ưu truy vấn.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: void.
     * SIDE EFFECT: DDL CREATE TABLE `customers`.
     * =====================================================================
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('phone', 30)->default('');
            $table->text('address')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_order')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();

            $table->index('phone', 'customers_phone_index');
            $table->index('is_active', 'customers_is_active_index');
            $table->index('last_order', 'customers_last_order_index');
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `customers` khi rollback migration.
     * =====================================================================
     *
     * INPUT: không.
     * OUTPUT: void.
     * SIDE EFFECT: DDL DROP TABLE `customers`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
