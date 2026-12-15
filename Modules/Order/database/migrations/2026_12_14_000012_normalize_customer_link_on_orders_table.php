<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa bảng `orders` chỉ liên kết qua `customer_id`,
 * loại bỏ các cột dư thừa `customer_name`, `customer_phone`, `customer_address`.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        // Bảo đảm mọi đơn hàng cũ chưa gắn `customer_id` đều được tạo/liên kết tới bản ghi `customers`.
        if (
            Schema::hasTable('customers')
            && Schema::hasColumn('orders', 'customer_name')
        ) {
            $orphanOrders = DB::table('orders')
                ->whereNull('customer_id')
                ->get(['id', 'customer_name', 'customer_phone', 'customer_address', 'created_at']);

            foreach ($orphanOrders as $row) {
                $name = trim((string) ($row->customer_name ?? ''));
                $phone = trim((string) ($row->customer_phone ?? ''));

                $existingCustomerId = null;
                if ($phone !== '') {
                    $existingCustomerId = DB::table('customers')
                        ->where('phone', $phone)
                        ->value('id');
                }

                if ($existingCustomerId === null) {
                    $existingCustomerId = DB::table('customers')->insertGetId([
                        'name'       => $name !== '' ? $name : 'Khách hàng #' . $row->id,
                        'phone'      => $phone,
                        'address'    => $row->customer_address,
                        'is_active'  => true,
                        'last_order' => $row->created_at ?? now(),
                        'created_at' => $row->created_at ?? now(),
                    ]);
                }

                DB::table('orders')
                    ->where('id', $row->id)
                    ->update(['customer_id' => $existingCustomerId]);
            }
        }

        $columnsToDrop = array_values(array_filter([
            Schema::hasColumn('orders', 'customer_name') ? 'customer_name' : null,
            Schema::hasColumn('orders', 'customer_phone') ? 'customer_phone' : null,
            Schema::hasColumn('orders', 'customer_address') ? 'customer_address' : null,
        ]));

        if ($columnsToDrop !== []) {
            if (Schema::hasColumn('orders', 'customer_phone')) {
                try {
                    Schema::table('orders', function (Blueprint $table): void {
                        $table->dropIndex('orders_customer_phone_index');
                    });
                } catch (\Throwable) {
                    // Bỏ qua nếu index không tồn tại trên driver hiện tại.
                }
            }

            Schema::table('orders', function (Blueprint $table) use ($columnsToDrop): void {
                $table->dropColumn($columnsToDrop);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'customer_name')) {
                $table->string('customer_name', 191)->default('')->after('conversation_id');
            }
            if (! Schema::hasColumn('orders', 'customer_phone')) {
                $table->string('customer_phone', 40)->nullable()->after('customer_name');
                $table->index('customer_phone', 'orders_customer_phone_index');
            }
            if (! Schema::hasColumn('orders', 'customer_address')) {
                $table->text('customer_address')->nullable()->after('customer_phone');
            }
        });
    }
};
