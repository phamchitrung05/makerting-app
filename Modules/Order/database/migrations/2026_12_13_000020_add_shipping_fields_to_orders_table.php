<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung thông tin hình thức giao hàng và mã vận đơn vào `orders`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'delivery_type')) {
                $table->string('delivery_type', 40)->default('one_time')->after('source');
            }
            if (! Schema::hasColumn('orders', 'shipping_method')) {
                $table->string('shipping_method', 40)->default('express')->after('delivery_type');
            }
            if (! Schema::hasColumn('orders', 'shipping_tracking_code')) {
                $table->string('shipping_tracking_code', 100)->nullable()->after('shipping_method');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['shipping_tracking_code', 'shipping_method', 'delivery_type'],
                static fn (string $col): bool => Schema::hasColumn('orders', $col),
            ));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
