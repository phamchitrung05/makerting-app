<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `inbox_contacts` lưu hồ sơ khách hàng theo kênh.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbox_channel_id')
                ->constrained('inbox_channels')
                ->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('external_user_id', 160);
            $table->string('display_name', 160)->nullable();
            $table->text('avatar_url')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email', 160)->nullable();
            $table->text('address')->nullable();
            $table->json('profile_meta_json')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['inbox_channel_id', 'external_user_id'], 'inbox_contacts_channel_user_unique');
            $table->index('phone', 'inbox_contacts_phone_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_contacts');
    }
};
