<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung liên kết & snapshot loại hình dịch vụ lên bảng `order_items`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_items')) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('order_items', 'product_service_id')) {
                $table->unsignedBigInteger('product_service_id')->nullable()->after('specifications_note')->index();
            }
            if (! Schema::hasColumn('order_items', 'service_name')) {
                $table->string('service_name', 191)->nullable()->after('product_service_id');
            }
            if (! Schema::hasColumn('order_items', 'service_unit_price')) {
                $table->decimal('service_unit_price', 15, 2)->default(0)->after('service_name');
            }
            if (! Schema::hasColumn('order_items', 'service_total')) {
                $table->decimal('service_total', 15, 2)->default(0)->after('service_unit_price');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('order_items')) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table): void {
            foreach (['service_total', 'service_unit_price', 'service_name', 'product_service_id'] as $col) {
                if (Schema::hasColumn('order_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
