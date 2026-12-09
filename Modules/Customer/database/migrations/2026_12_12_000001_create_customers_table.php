<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `customers` lưu hồ sơ khách hàng CRM.
 * =====================================================================
 *
 * Lưu thông tin định danh khách hàng (mã KH, loại cá nhân/doanh nghiệp),
 * thông tin liên hệ (SĐT, email, địa chỉ, tỉnh/thành), nguồn khách, trạng
 * thái CRM, nhân viên/nhóm kênh phụ trách, ảnh đại diện MediaAsset và
 * hỗ trợ xóa mềm (`softDeletes`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): khởi tạo bảng `customers` và các chỉ mục tìm kiếm/lọc.
 * - down(): xóa bảng `customers` khi rollback migration.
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
     * CHỨC NĂNG: Khởi tạo bảng `customers` và các index tra cứu nhanh.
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
            $table->string('code', 32)->unique();
            $table->string('customer_type', 24)->default('individual');
            $table->string('name', 160);
            $table->string('company_name', 200)->nullable();
            $table->string('tax_code', 32)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email', 160)->nullable();
            $table->text('address')->nullable();
            $table->string('city', 120)->nullable();
            $table->string('source', 32)->default('direct');
            $table->string('status', 24)->default('lead');
            $table->string('gender', 16)->nullable();
            $table->date('birthday')->nullable();
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->unsignedBigInteger('channel_group_id')->nullable();
            $table->unsignedBigInteger('avatar_media_id')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata_json')->nullable();
            $table->timestamp('last_contacted_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('phone', 'customers_phone_index');
            $table->index('email', 'customers_email_index');
            $table->index(['status', 'customer_type'], 'customers_status_type_index');
            $table->index('source', 'customers_source_index');
            $table->index('assigned_user_id', 'customers_assigned_user_index');
            $table->index('channel_group_id', 'customers_channel_group_index');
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
