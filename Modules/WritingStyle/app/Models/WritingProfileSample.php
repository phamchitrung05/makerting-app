<?php

namespace Modules\WritingStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model bài mẫu nguồn (`WritingProfileSample`).
 * =====================================================================
 *
 * Lưu từng văn bản mẫu đã nạp & chuẩn hóa (`paste` | `url` | `file`) gắn với
 * một `WritingProfile` nhằm phục vụ truy vết bằng chứng và phân tích lại.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : thuộc tính bài mẫu nguồn.
 * - OUTPUT: Eloquent model + quan hệ profile().
 * =====================================================================
 */
class WritingProfileSample extends Model
{
    protected $fillable = [
        'writing_profile_id',
        'source_type',
        'source_label',
        'source_url',
        'raw_content',
        'word_count',
        'metrics_json',
        'sort_order',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu tự động số từ, sort_order và metrics_json.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'word_count'   => 'integer',
            'metrics_json' => 'array',
            'sort_order'   => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ về hồ sơ WritingProfile sở hữu bài mẫu này.
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(WritingProfile::class, 'writing_profile_id');
    }
}
