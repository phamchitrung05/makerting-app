<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `inbox_channels` lưu cấu hình từng kênh chat
 * (Facebook Page, Zalo OA, Website Chat Widget).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): tạo bảng `inbox_channels` kèm khóa ngoại, softDeletes và indexes.
 * - down(): xóa bảng `inbox_channels` khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `inbox_channels`.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Khởi tạo bảng `inbox_channels` cùng ràng buộc và chỉ mục.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL CREATE TABLE `inbox_channels`.
     */
    public function up(): void
    {
        Schema::create('inbox_channels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('platform', 32); // facebook_messenger | zalo_oa | web_widget
            $table->string('auth_type', 24)->default('token'); // token | oauth | widget_key
            $table->foreignId('oauth_client_app_id')
                ->nullable()
                ->constrained('oauth_client_apps')
                ->nullOnDelete();
            $table->foreignId('channel_group_id')
                ->nullable()
                ->constrained('channel_groups')
                ->nullOnDelete();
            $table->string('external_channel_id', 120)->nullable();
            $table->string('name', 160);
            $table->text('avatar_url')->nullable();
            $table->text('credentials_encrypted')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('refresh_token_expires_at')->nullable();
            $table->string('default_ai_mode', 24)->default('ai_draft');
            $table->unsignedBigInteger('default_writing_profile_id')->nullable();
            $table->unsignedBigInteger('default_visual_style_id')->nullable();
            $table->json('settings_json')->nullable();
            $table->string('status', 24)->default('active');
            $table->timestamp('last_webhook_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['platform', 'external_channel_id'], 'inbox_channels_platform_external_unique');
            $table->index(['platform', 'status'], 'inbox_channels_platform_status_index');
            $table->index('channel_group_id', 'inbox_channels_group_index');
        });
    }

    /**
     * CHỨC NĂNG: Xóa bảng `inbox_channels` khi rollback migration.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: DDL DROP TABLE `inbox_channels`.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbox_channels');
    }
};
