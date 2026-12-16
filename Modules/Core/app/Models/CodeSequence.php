<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `code_sequences`.
 * =====================================================================
 *
 * Lưu bộ đếm số thứ tự hiện tại (`last_number`) cho mỗi `(scope, sequence_key)`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu `last_number` về `integer`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính bảng `code_sequences`.
 * - OUTPUT: Model `CodeSequence`.
 * =====================================================================
 */
class CodeSequence extends Model
{
    protected $table = 'code_sequences';

    protected $fillable = [
        'scope',
        'sequence_key',
        'last_number',
    ];

    /**
     * CHỨC NĂNG: Khai báo kiểu cast cho cột bộ đếm `last_number`.
     * INPUT: Không có. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'last_number' => 'integer',
        ];
    }
}
