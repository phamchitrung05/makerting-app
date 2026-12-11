<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `media_folders` quản lý thư mục thật của
 * Thư viện Media và ánh xạ Google Drive Folder ID theo từng thư mục.
 * =====================================================================
 *
 * Hỗ trợ:
 * - Lưu thư mục rỗng ngay sau khi tạo (không cần có file mới hiển thị).
 * - Lưu `google_drive_folder_id` riêng do người dùng gắn hoặc ID tự tạo
 *   bên trong thư mục mặc định trên Google Drive.
 * - Phân biệt `is_custom_drive_folder` (ID riêng vs tự tạo dưới folder gốc).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `media_folders` cùng unique index theo `path`.
 * - down(): xóa bảng `media_folders` khi rollback.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_folders', function (Blueprint $table) {
            $table->id();
            $table->string('path', 120)->unique();
            $table->string('name', 60);
            $table->string('google_drive_folder_id', 191)->nullable()->index();
            $table->string('google_drive_folder_name', 191)->nullable();
            $table->boolean('is_custom_drive_folder')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_folders');
    }
};
