<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `product_services` lưu các loại hình dịch vụ sản phẩm.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_services')) {
            return;
        }

        Schema::create('product_services', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->integer('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_services');
    }
};
