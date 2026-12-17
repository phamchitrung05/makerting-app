<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Shipping\Enums\ShippingMethod;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo bảng `shipping_methods` và seed sẵn 4 phương thức nền.
 * =====================================================================
 *
 * Lưu danh mục phương thức vận chuyển động (`express`, `local_courier`,
 * `freight`, `pickup` hoặc phương thức bổ sung do xưởng cấu hình).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Lệnh migrate của Laravel.
 * - OUTPUT: Tạo/xóa bảng `shipping_methods` và dữ liệu nền mặc định.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo bảng `shipping_methods` và seed 4 phương thức từ Enum `ShippingMethod`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo bảng `shipping_methods` và thêm 4 dòng cấu hình mặc định.
     * =====================================================================
     */
    public function up(): void
    {
        if (! Schema::hasTable('shipping_methods')) {
            Schema::create('shipping_methods', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('name', 120);
                $table->string('group_type', 30)->default(ShippingMethod::LocalCourier->value)->index();
                $table->decimal('default_fee', 15, 2)->default(0);
                $table->boolean('requires_driver')->default(true);
                $table->text('note')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->integer('sort_order')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        $now = now();

        foreach (array_values(ShippingMethod::cases()) as $index => $case) {
            if (DB::table('shipping_methods')->where('code', $case->value)->exists()) {
                continue;
            }

            DB::table('shipping_methods')->insert([
                'code'            => $case->value,
                'name'            => $case->label(),
                'group_type'      => $case->value,
                'default_fee'     => 0,
                'requires_driver' => $case !== ShippingMethod::Pickup,
                'note'            => null,
                'is_active'       => true,
                'sort_order'      => $index + 1,
                'created_by'      => null,
                'updated_by'      => null,
                'created_at'      => $now,
                'updated_at'      => $now,
                'deleted_at'      => null,
            ]);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa bảng `shipping_methods` khi rollback migration.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Drop bảng `shipping_methods`.
     * =====================================================================
     */
    public function down(): void
    {
        Schema::dropIfExists('shipping_methods');
    }
};
