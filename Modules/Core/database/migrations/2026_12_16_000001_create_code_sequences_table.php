<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `code_sequences` cấp phát số thứ tự O(1) dùng chung toàn hệ thống.
 * =====================================================================
 *
 * Lưu bộ đếm tăng dần theo từng cặp `(scope, sequence_key)` (vd:
 * `scope = 'order_code'`, `sequence_key = 'ODR-161226-'`) giúp sinh mã
 * chứng từ nhanh ổn định O(1) và chống race-condition bằng khóa dòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `code_sequences` với unique `(scope, sequence_key)`.
 * - down(): xóa bảng `code_sequences`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Khởi tạo bảng `code_sequences`.
     */
    public function up(): void
    {
        if (Schema::hasTable('code_sequences')) {
            return;
        }

        Schema::create('code_sequences', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 60);
            $table->string('sequence_key', 100);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['scope', 'sequence_key'], 'code_sequences_scope_key_unique');
        });
    }

    /**
     * CHỨC NĂNG: Gỡ bảng `code_sequences` khi rollback.
     */
    public function down(): void
    {
        Schema::dropIfExists('code_sequences');
    }
};
