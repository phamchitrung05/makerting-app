<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thêm các cột liên kết bảng `customers` (CRM) vào `inbox_contacts`.
 * =====================================================================
 *
 * - `customer_id`: khóa ngoại nullable trỏ về `customers.id` (`nullOnDelete`).
 * - `customer_linked_at`: mốc thời gian gắn liên kết.
 * - `customer_link_source`: nguồn gắn (`auto_phone`, `manual`, `created_from_chat`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột & khóa ngoại an toàn (kiểm tra `hasColumn`).
 * - down(): gỡ khóa ngoại & xóa 3 cột khi rollback.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder.
 * - OUTPUT: Schema bảng `inbox_contacts` đã bổ sung liên kết CRM.
 * =====================================================================
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_contacts', function (Blueprint $table) {
            if (! Schema::hasColumn('inbox_contacts', 'customer_id')) {
                $table->foreignId('customer_id')
                    ->nullable()
                    ->after('notes')
                    ->constrained('customers')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('inbox_contacts', 'customer_linked_at')) {
                $table->timestamp('customer_linked_at')
                    ->nullable()
                    ->after('customer_id');
            }

            if (! Schema::hasColumn('inbox_contacts', 'customer_link_source')) {
                $table->string('customer_link_source', 24)
                    ->nullable()
                    ->after('customer_linked_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('inbox_contacts', function (Blueprint $table) {
            if (Schema::hasColumn('inbox_contacts', 'customer_id')) {
                $table->dropConstrainedForeignId('customer_id');
            }

            $columns = array_values(array_filter([
                Schema::hasColumn('inbox_contacts', 'customer_linked_at') ? 'customer_linked_at' : null,
                Schema::hasColumn('inbox_contacts', 'customer_link_source') ? 'customer_link_source' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
