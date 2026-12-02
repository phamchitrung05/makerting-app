<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `writing_profiles` lưu hồ sơ DNA văn phong.
 * =====================================================================
 *
 * Lưu trữ hồ sơ văn phong theo kiến trúc Blueprint-Driven 7 DNA:
 * - `dna_json`               : dữ liệu 7 trục DNA + extra_fields + evidence.
 * - `metrics_json`           : chỉ số định lượng tổng hợp do PHP đo.
 * - `overrides_json`         : phần quản trị viên chỉnh sửa thủ công.
 * - `compiled_system_prompt` : System Prompt biên dịch sẵn từ `dna_blueprint`.
 * - Slug quản lý qua bảng `slugs` dùng chung (`HasSlug` + `SlugRegistry`).
 * - Danh mục/thẻ quản lý qua `HasTaxonomy` (`scope = 'writing_profile'`).
 *
 * SIDE EFFECT: Tạo bảng `writing_profiles` kèm index lọc & softDeletes.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng writing_profiles.
     * SIDE EFFECT: DDL CREATE TABLE writing_profiles.
     */
    public function up(): void
    {
        Schema::create('writing_profiles', function (Blueprint $table) {
            $table->id();

            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('content_type', 40)->default('general')->index();
            $table->string('objective', 120)->nullable();
            $table->string('language', 12)->default('vi');

            $table->string('status', 24)
                ->default('draft')
                ->index()
                ->comment('draft|analyzing|analyzed|active|archived|failed');

            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_default')->default(false)->index();

            $table->unsignedSmallInteger('dna_schema_version')->default(1);
            $table->json('dna_json')->nullable();
            $table->json('metrics_json')->nullable();
            $table->json('overrides_json')->nullable();
            $table->longText('compiled_system_prompt')->nullable();
            $table->json('analysis_meta_json')->nullable();

            $table->unsignedInteger('version')->default(1);
            $table->string('last_error_code', 80)->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestamp('analyzed_at')->nullable();

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * CHỨC NĂNG: Gỡ bảng writing_profiles khi rollback.
     * SIDE EFFECT: DDL DROP TABLE IF EXISTS writing_profiles.
     */
    public function down(): void
    {
        Schema::dropIfExists('writing_profiles');
    }
};
