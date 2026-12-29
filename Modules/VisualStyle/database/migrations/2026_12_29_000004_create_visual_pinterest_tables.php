<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo 2 bảng phục vụ Kết nối Tài khoản Pinterest cá nhân
 * qua Pinterest API v5 OAuth2 & Ánh xạ Board → Ngăn Chất liệu Thiết kế:
 * - `visual_pinterest_connections`: lưu token OAuth2 mã hóa & trạng thái.
 * - `visual_pinterest_boards`     : lưu danh sách Board (cả Secret Board)
 *   và cấu hình ánh xạ sang 5 ngăn chất liệu (`mapped_category`).
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('visual_pinterest_connections')) {
            Schema::create('visual_pinterest_connections', function (Blueprint $table): void {
                $table->id();
                $table->string('pinterest_user_id', 100)->unique('vs_pin_conn_user_uidx');
                $table->string('username', 120)->nullable()->index('vs_pin_conn_username_idx');
                $table->string('account_name', 180)->nullable();
                $table->string('avatar_url', 1000)->nullable();
                $table->text('access_token_encrypted');
                $table->text('refresh_token_encrypted')->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->timestamp('refresh_token_expires_at')->nullable();
                $table->json('scopes_json')->nullable();
                $table->string('status', 24)->default('active')->index('vs_pin_conn_status_idx');
                $table->unsignedBigInteger('connected_by')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('visual_pinterest_boards')) {
            Schema::create('visual_pinterest_boards', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('connection_id')
                    ->constrained('visual_pinterest_connections')
                    ->cascadeOnDelete();
                $table->string('external_board_id', 100);
                $table->string('name', 180);
                $table->text('description')->nullable();
                $table->string('privacy', 24)->default('PUBLIC');
                $table->unsignedInteger('pin_count')->default(0);
                $table->string('cover_image_url', 1000)->nullable();
                $table->string('mapped_category', 32)->default('decoration_motif')->index('vs_pin_board_cat_idx');
                $table->string('default_role', 32)->default('decoration_only');
                $table->boolean('auto_sync')->default(false);
                $table->string('last_sync_cursor', 500)->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'external_board_id'], 'vs_pin_board_conn_ext_uidx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('visual_pinterest_boards');
        Schema::dropIfExists('visual_pinterest_connections');
    }
};
