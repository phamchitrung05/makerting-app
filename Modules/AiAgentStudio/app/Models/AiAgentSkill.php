<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Skills\Skill as SdkSkill;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model AiAgentSkill — kho kiến thức dùng chung cho AI Agent.
 * =====================================================================
 *
 * Lưu nội dung kiến thức chuyên sâu (trường phái ảnh, văn phong, quy chuẩn SEO...)
 * có thể gắn cho một hoặc nhiều `AiAgent` thông qua `enabled_skills_json`.
 * Khi thực thi, `toSdkSkill()` chuyển đổi bản ghi thành `\Laravel\Ai\Skills\Skill`
 * (dùng `code` làm định danh để `LoadSkill` của `laravel/ai` nạp đúng theo nhu cầu).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts()       : ép kiểu JSON, boolean, integer.
 * - scopeActive() : lọc Skill đang kích hoạt (`is_active = true`).
 * - scopeForModule(): lọc Skill theo `module_scope`.
 * - toSdkSkill()  : chuyển thành `\Laravel\Ai\Skills\Skill`.
 * =====================================================================
 */
class AiAgentSkill extends Model
{
    protected $table = 'ai_agent_skills';

    protected $fillable = [
        'code',
        'name',
        'module_scope',
        'description',
        'instructions',
        'files_json',
        'is_system',
        'is_active',
        'version',
        'created_by',
        'updated_by',
    ];

    /**
     * CHỨC NĂNG: Khai báo ép kiểu thuộc tính Eloquent.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'files_json' => 'array',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Lọc các Skill đang bật.
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * CHỨC NĂNG: Lọc Skill theo `module_scope`.
     * INPUT: Builder $query, string $scope. OUTPUT: Builder.
     */
    public function scopeForModule(Builder $query, string $scope): Builder
    {
        return $query->where('module_scope', $scope);
    }

    /**
     * CHỨC NĂNG: Chuyển bản ghi Skill sang instance `Laravel\Ai\Skills\Skill`.
     * INPUT: không. OUTPUT: SdkSkill.
     */
    public function toSdkSkill(): SdkSkill
    {
        $files = [];
        if (is_array($this->files_json)) {
            foreach ($this->files_json as $path => $content) {
                if (is_string($path) && $path !== '' && is_string($content)) {
                    $files[$path] = $content;
                }
            }
        }

        return new SdkSkill(
            name: (string) $this->code,
            description: (string) $this->description,
            instructions: (string) $this->instructions,
            files: $files,
        );
    }
}
