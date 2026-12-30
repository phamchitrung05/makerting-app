<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_style_agent_policies` — Công tắc bật/tắt
 * tự chọn Visual Style độc lập theo từng `agent_code` và ngưỡng an toàn.
 * =====================================================================
 */
class VisualStyleAgentPolicy extends Model
{
    protected $table = 'visual_style_agent_policies';

    protected $fillable = [
        'agent_code',
        'agent_label',
        'auto_select_enabled',
        'min_top1_score',
        'min_score_gap',
        'require_zero_conflicts',
        'notes',
        'updated_by',
    ];

    protected $attributes = [
        'auto_select_enabled'    => false,
        'min_top1_score'         => 0.7500,
        'min_score_gap'          => 0.1500,
        'require_zero_conflicts' => true,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'auto_select_enabled'    => 'boolean',
            'min_top1_score'         => 'float',
            'min_score_gap'          => 'float',
            'require_zero_conflicts' => 'boolean',
            'updated_by'             => 'integer',
        ];
    }
}
