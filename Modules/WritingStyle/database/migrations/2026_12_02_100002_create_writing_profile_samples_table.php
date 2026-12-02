<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `writing_profile_samples` lưu các bài mẫu nguồn.
 * =====================================================================
 *
 * Mỗi `WritingProfile` lưu 1–5 mẫu văn bản nguồn (dán nội dung, từ URL
 * hoặc tệp tải lên) kèm văn bản thuần đã chuẩn hóa, số từ và chỉ số định
 * lượng riêng của từng mẫu để truy vết bằng chứng và phân tích lại.
 *
 * SIDE EFFECT: Tạo bảng `writing_profile_samples` với FK cascadeOnDelete.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Tạo bảng writing_profile_samples.
     * SIDE EFFECT: DDL CREATE TABLE writing_profile_samples.
     */
    public function up(): void
    {
        Schema::create('writing_profile_samples', function (Blueprint $table) {
            $table->id();

            $table->foreignId('writing_profile_id')
                ->constrained('writing_profiles')
                ->cascadeOnDelete();

            $table->string('source_type', 20)
                ->default('paste')
                ->comment('paste|url|file');

            $table->string('source_label', 255)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->longText('raw_content');
            $table->unsignedInteger('word_count')->default(0);
            $table->json('metrics_json')->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['writing_profile_id', 'sort_order']);
        });
    }

    /**
     * CHỨC NĂNG: Gỡ bảng writing_profile_samples khi rollback.
     * SIDE EFFECT: DDL DROP TABLE IF EXISTS writing_profile_samples.
     */
    public function down(): void
    {
        Schema::dropIfExists('writing_profile_samples');
    }
};
