<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\OmniInbox\Services\ContactPhoneNormalizerService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bổ sung cột `phone_normalized` (có index) vào bảng
 * `inbox_contacts` và chuẩn hóa lại dữ liệu SĐT sẵn có về dạng `0909111222`.
 * =====================================================================
 *
 * Phục vụ gộp hội thoại đa nền tảng theo cùng số điện thoại đã chuẩn hóa
 * và tăng tốc tìm kiếm SĐT trên khung chat OmniInbox.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - up(): thêm cột `phone_normalized`, tạo index và backfill dữ liệu cũ theo chunk.
 * - down(): xóa index và cột `phone_normalized`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel Schema Builder & bảng `inbox_contacts`.
 * - OUTPUT: Cột `phone_normalized` sẵn sàng cho truy vấn gộp hội thoại.
 * =====================================================================
 */
return new class extends Migration
{
    /**
     * CHỨC NĂNG: Thêm cột `phone_normalized`, tạo index và chuẩn hóa SĐT hiện có.
     * INPUT: không. OUTPUT: void.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('inbox_contacts', 'phone_normalized')) {
            Schema::table('inbox_contacts', static function (Blueprint $table): void {
                $table->string('phone_normalized', 32)->nullable()->after('phone');
                $table->index('phone_normalized', 'inbox_contacts_phone_normalized_idx');
            });
        }

        DB::table('inbox_contacts')
            ->select(['id', 'phone'])
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->orderBy('id')
            ->chunkById(200, static function ($rows): void {
                foreach ($rows as $row) {
                    $normalized = ContactPhoneNormalizerService::normalize((string) $row->phone);
                    if ($normalized === null) {
                        continue;
                    }

                    DB::table('inbox_contacts')
                        ->where('id', $row->id)
                        ->update([
                            'phone'            => $normalized,
                            'phone_normalized' => $normalized,
                        ]);
                }
            });
    }

    /**
     * CHỨC NĂNG: Hoàn tác migration bằng cách xóa index và cột `phone_normalized`.
     * INPUT: không. OUTPUT: void.
     */
    public function down(): void
    {
        if (Schema::hasColumn('inbox_contacts', 'phone_normalized')) {
            Schema::table('inbox_contacts', static function (Blueprint $table): void {
                $table->dropIndex('inbox_contacts_phone_normalized_idx');
                $table->dropColumn('phone_normalized');
            });
        }
    }
};
