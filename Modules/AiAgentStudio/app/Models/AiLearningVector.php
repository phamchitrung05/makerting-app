<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_learning_vectors` — Lưu vector embedding
 * dạng nhị phân IEEE-754 float32 (`pack('g*')`) gọn nhẹ trong DB hiện tại.
 * =====================================================================
 */
class AiLearningVector extends Model
{
    public const TYPE_KNOWLEDGE_Q = 'knowledge_q';
    public const TYPE_KNOWLEDGE_A = 'knowledge_a';
    public const TYPE_VARIANT = 'variant';
    public const TYPE_CANDIDATE_Q = 'candidate_q';
    public const TYPE_EPISODE = 'episode';
    public const TYPE_SCENARIO = 'scenario';

    protected $table = 'ai_learning_vectors';

    protected $fillable = [
        'entity_type',
        'entity_id',
        'knowledge_domain',
        'channel_scope_id',
        'profile_key',
        'dimensions',
        'content_hash',
        'vector_blob',
    ];

    protected function casts(): array
    {
        return [
            'entity_id'        => 'integer',
            'channel_scope_id' => 'integer',
            'dimensions'       => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Nén mảng float thành nhị phân little-endian float32 (4 byte / chiều).
     *
     * @param  list<float>  $vector
     */
    public static function packVector(array $vector): string
    {
        if ($vector === []) {
            return '';
        }

        return pack('g*', ...array_map(static fn ($v): float => (float) $v, $vector));
    }

    /**
     * CHỨC NĂNG: Giải nén nhị phân float32 thành mảng số thực.
     *
     * @return list<float>
     */
    public function unpackVector(): array
    {
        $raw = $this->vector_blob;
        if (is_resource($raw)) {
            $raw = stream_get_contents($raw) ?: '';
        }
        if (! is_string($raw) || $raw === '' || strlen($raw) % 4 !== 0) {
            return [];
        }

        $unpacked = unpack('g*', $raw);

        return is_array($unpacked) ? array_values(array_map('floatval', $unpacked)) : [];
    }
}
