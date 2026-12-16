<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\CodeSequenceServiceContract;
use Modules\Core\Models\CodeSequence;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service cấp phát bộ đếm mã chứng từ O(1) qua bảng `code_sequences`.
 * =====================================================================
 *
 * Đảm bảo sinh số thứ tự an toàn trước truy cập đồng thời (concurrency-safe)
 * trên cả MySQL/MariaDB lẫn SQLite bằng `insertOrIgnore()` kết hợp `lockForUpdate()`
 * trên duy nhất 1 bản ghi `(scope, sequence_key)`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - nextNumber(string $scope, string $sequenceKey, ?callable $seedResolver): cấp phát số kế tiếp.
 * - nextFormatted(string $scope, string $prefix, int $padLength, ?callable $seedResolver): ghép mã hoàn chỉnh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `scope`, `sequenceKey` (hoặc `prefix`), độ dài pad số `0` và hàm seed tùy chọn.
 * - OUTPUT: Số thứ tự nguyên dương tiếp theo hoặc chuỗi mã đã định dạng.
 * =====================================================================
 */
class CodeSequenceService implements CodeSequenceServiceContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cấp phát số thứ tự tăng dần tiếp theo cho `(scope, sequenceKey)`.
     * =====================================================================
     *
     * INPUT:
     * - $scope (string): phạm vi nghiệp vụ (vd `'order_code'`).
     * - $sequenceKey (string): khóa định danh dãy số (vd `'ODR-161226-'`).
     * - $seedResolver (?callable): chỉ được gọi khi bản ghi sequence chưa từng tồn tại để backfill dữ liệu cũ.
     *
     * OUTPUT: int (>= 1).
     * SIDE EFFECT: Khởi tạo (nếu chưa có) và tăng `last_number` trên đúng 1 dòng của bảng `code_sequences`.
     * EXCEPTION/TRANSACTION: Chạy trong `DB::transaction()` (tự lồng savepoint nếu caller đang mở transaction)
     *                        với `lockForUpdate()` chống trùng lặp khi nhiều request cùng tạo đầu ngày.
     * =====================================================================
     */
    public function nextNumber(string $scope, string $sequenceKey, ?callable $seedResolver = null): int
    {
        return (int) DB::transaction(function () use ($scope, $sequenceKey, $seedResolver): int {
            $now = now();

            $row = CodeSequence::query()
                ->where('scope', $scope)
                ->where('sequence_key', $sequenceKey)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $initialSeed = $seedResolver !== null ? max(0, (int) $seedResolver()) : 0;

                DB::table('code_sequences')->insertOrIgnore([
                    'scope'        => $scope,
                    'sequence_key' => $sequenceKey,
                    'last_number'  => $initialSeed,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);

                $row = CodeSequence::query()
                    ->where('scope', $scope)
                    ->where('sequence_key', $sequenceKey)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $next = ((int) $row->last_number) + 1;

            DB::table('code_sequences')
                ->where('id', $row->id)
                ->update([
                    'last_number' => $next,
                    'updated_at'  => $now,
                ]);

            return $next;
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh mã chứng từ đã ghép tiền tố và đệm `0` bên trái.
     * =====================================================================
     *
     * INPUT:
     * - $scope (string): phạm vi sequence.
     * - $prefix (string): tiền tố mã (vd `'ODR-161226-'`).
     * - $padLength (int): số chữ số tối thiểu cho phần STT (mặc định `3` -> `001`).
     * - $seedResolver (?callable): hàm tính seed ban đầu nếu khóa mới chưa có trong `code_sequences`.
     *
     * OUTPUT: string (vd `'ODR-161226-001'`).
     * SIDE EFFECT: Ủy quyền sang `nextNumber()` tăng `code_sequences.last_number`.
     * EXCEPTION/TRANSACTION: Theo `nextNumber()`.
     * =====================================================================
     */
    public function nextFormatted(string $scope, string $prefix, int $padLength = 3, ?callable $seedResolver = null): string
    {
        $next = $this->nextNumber($scope, $prefix, $seedResolver);

        return $prefix . str_pad((string) $next, max(1, $padLength), '0', STR_PAD_LEFT);
    }
}
