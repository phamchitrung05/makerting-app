<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Enums\EpisodeStatus;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Services\StudioPiiAnonymizer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ nạp & vector hóa Mảnh Tình huống (`Episode`)
 * (`EpisodeIngestionService`).
 * =====================================================================
 *
 * Nguyên tắc chống rò rỉ dữ liệu tương lai (Zero Data Leakage):
 * - Vector nhận diện (`entity_type = 'episode'`) CHỈ được tạo từ
 *   `context_before` + `signals_json` (thông tin đã biết TRƯỚC khi shop
 *   ra quyết định trả lời). Tuyệt đối KHÔNG đưa `observed_action`,
 *   `staff_response_excerpt` hay `outcome` vào vector nhận diện!
 * - Chống cộng lặp qua cửa sổ cuốn chiếu chồng lấn nhờ khóa duy nhất
 *   `(conversation_id, episode_hash)`.
 * =====================================================================
 */
class EpisodeIngestionService
{
    public const EXTRACTOR_VERSION = 'v1';

    public function __construct(
        private readonly StudioPiiAnonymizer $anonymizer,
        private readonly VectorIndexContract $vectorIndex,
        private readonly KnowledgeVectorSyncService $vectorSync,
    ) {}

    /**
     * CHỨC NĂNG: Lưu 1 mảnh tình huống ẩn danh PII và tạo vector từ bối cảnh trước quyết định.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $piiContext
     * @return array{action: string, episode: ?AiLearningEpisode}
     */
    public function ingestEpisode(array $payload, array $piiContext = []): array
    {
        if (! Schema::hasTable('ai_learning_episodes')) {
            return ['action' => 'skipped_no_table', 'episode' => null];
        }

        $contextBefore = $this->anonymizer->anonymize(trim((string) ($payload['context_before'] ?? '')), $piiContext);
        if (mb_strlen($contextBefore, 'UTF-8') < 10) {
            return ['action' => 'skipped_short', 'episode' => null];
        }

        $observedAction = $this->anonymizer->anonymize(trim((string) ($payload['observed_action'] ?? '')), $piiContext);
        $staffExcerpt = $this->anonymizer->anonymize(trim((string) ($payload['staff_response_excerpt'] ?? '')), $piiContext);
        $signals = $this->normalizeSignals($payload['signals'] ?? []);
        $domain = trim((string) ($payload['knowledge_domain'] ?? 'chuyen_mon_tu_van')) ?: 'chuyen_mon_tu_van';
        $channelScopeId = isset($payload['channel_scope_id']) && is_numeric($payload['channel_scope_id'])
            ? (int) $payload['channel_scope_id']
            : null;
        $conversationId = isset($payload['conversation_id']) && is_numeric($payload['conversation_id'])
            ? (int) $payload['conversation_id']
            : null;
        $decisionMessageId = isset($payload['decision_message_id']) && is_numeric($payload['decision_message_id'])
            ? (int) $payload['decision_message_id']
            : null;
        $caseKey = isset($payload['case_key']) && trim((string) $payload['case_key']) !== ''
            ? Str::limit(trim((string) $payload['case_key']), 120, '')
            : ($conversationId !== null ? "conv-{$conversationId}" : null);

        $messageIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, is_array($payload['source_message_ids'] ?? null) ? $payload['source_message_ids'] : []),
            static fn (int $id): bool => $id > 0,
        )));

        $normHashBase = mb_strtolower(preg_replace('/\s+/u', ' ', $contextBefore) ?? $contextBefore, 'UTF-8');
        $episodeHash = hash('sha256', implode('|', [
            (string) ($conversationId ?? 0),
            (string) ($caseKey ?? ''),
            $normHashBase,
        ]));

        $existing = AiLearningEpisode::query()
            ->where('conversation_id', $conversationId)
            ->where('episode_hash', $episodeHash)
            ->first();

        if ($existing !== null) {
            // Nếu cùng episode kéo dài qua nhiều lượt học -> cập nhật diễn biến / outcome mới nhất, không nhân bản!
            $mergedMsgIds = array_values(array_unique(array_merge(
                is_array($existing->source_message_ids_json) ? $existing->source_message_ids_json : [],
                $messageIds,
            )));
            $existing->update([
                'source_message_ids_json' => $mergedMsgIds,
                'outcome'                 => ($payload['outcome'] ?? 'unknown') !== 'unknown' ? (string) $payload['outcome'] : $existing->outcome,
                'was_staff_corrected'     => $existing->was_staff_corrected || (bool) ($payload['was_staff_corrected'] ?? false),
            ]);

            return ['action' => 'updated_existing', 'episode' => $existing->fresh()];
        }

        $episode = AiLearningEpisode::query()->create([
            'knowledge_domain'        => $domain,
            'channel_scope_id'        => $channelScopeId,
            'source_module'           => (string) ($payload['source_module'] ?? 'omni_inbox'),
            'conversation_id'         => $conversationId,
            'case_key'                => $caseKey,
            'decision_message_id'     => $decisionMessageId,
            'source_message_ids_json' => $messageIds,
            'episode_hash'            => $episodeHash,
            'context_before'          => $contextBefore,
            'signals_json'            => $signals,
            'observed_action'         => $observedAction !== '' ? Str::limit($observedAction, 250, '') : null,
            'staff_response_excerpt'  => $staffExcerpt !== '' ? Str::limit($staffExcerpt, 1000, '') : null,
            'outcome'                 => $this->normalizeOutcome((string) ($payload['outcome'] ?? 'unknown')),
            'actor_type'              => strtolower(trim((string) ($payload['actor_type'] ?? 'staff'))) ?: 'staff',
            'was_staff_corrected'     => (bool) ($payload['was_staff_corrected'] ?? false),
            'status'                  => EpisodeStatus::Unassigned->value,
            'extractor_version'       => self::EXTRACTOR_VERSION,
        ]);

        // Vector nhận diện CHỈ tạo từ bối cảnh TRƯỚC quyết định (`context_before` + `signals`)!
        $embedText = $this->buildRecognitionText($contextBefore, $signals);
        $embedded = $this->vectorSync->embedText($embedText, 'CLUSTERING');
        if ($embedded !== null) {
            $this->vectorIndex->upsert(
                entityType: AiLearningVector::TYPE_EPISODE,
                entityId: (int) $episode->id,
                vector: $embedded['vector'],
                contentHash: hash('sha256', $embedText),
                knowledgeDomain: $domain,
                channelScopeId: $channelScopeId,
                profileKey: $embedded['profile_key'],
            );
        }

        return ['action' => 'created_episode', 'episode' => $episode];
    }

    /**
     * CHỨC NĂNG: Dựng văn bản nhận diện thuần bối cảnh trước quyết định (không chứa câu trả lời & kết quả).
     *
     * @param  list<string>  $signals
     */
    public function buildRecognitionText(string $contextBefore, array $signals): string
    {
        $parts = [trim($contextBefore)];
        if ($signals !== []) {
            $parts[] = 'Tín hiệu: ' . implode(', ', $signals);
        }

        return trim(implode("\n", array_filter($parts)));
    }

    /** @return list<string> */
    private function normalizeSignals(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $sig) {
            $s = trim((string) $sig);
            if ($s !== '') {
                $clean[] = Str::limit($s, 80, '');
            }
        }

        return array_values(array_unique(array_slice($clean, 0, 10)));
    }

    private function normalizeOutcome(string $raw): string
    {
        $norm = strtolower(trim($raw));

        return in_array($norm, ['won', 'lost', 'pending', 'escalated', 'resolved', 'unknown'], true)
            ? $norm
            : 'unknown';
    }
}
