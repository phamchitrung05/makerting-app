<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ hậu xử lý đầu ra AI Agent (`parseAgentOutput`, trích
 * xuất ảnh mockup từ tool trace và trích xuất `reply_to_message_id` từ
 * tool `omni_inbox.reply_quote`) tách khỏi `ConversationAiOrchestrator`.
 * =====================================================================
 */
class AiReplyPostProcessor
{
    /**
     * @return array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool}
     */
    public function parseAgentOutput(AgentRunResultDto $result, bool $analysisOnly): array
    {
        $data = is_array($result->structuredData) && $result->structuredData !== []
            ? $result->structuredData
            : $this->tryDecodeJsonText($result->text);

        if (! is_array($data)) {
            return [
                'reply_text'    => $analysisOnly ? '' : trim($result->text),
                'summary'       => $analysisOnly ? trim($result->text) : '',
                'stage_updates' => [],
                'next_actions'  => [],
                'structured'    => false,
            ];
        }

        $replyText = trim((string) ($data['reply_text'] ?? ''));
        if (! $analysisOnly && $replyText === '' && ! array_key_exists('reply_text', $data)) {
            $replyText = trim($result->text);
        }

        $summary = trim((string) ($data['summary'] ?? ''));

        $stageUpdates = [];
        if (is_array($data['stage_updates'] ?? null)) {
            foreach (ConversationWorkChecklistService::stageKeys() as $key) {
                if (array_key_exists($key, $data['stage_updates'])) {
                    $stageUpdates[$key] = (bool) $data['stage_updates'][$key];
                }
            }
        }

        $nextActions = [];
        $validStages = ConversationWorkChecklistService::stageKeys();
        if (is_array($data['next_actions'] ?? null)) {
            foreach ($data['next_actions'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $nextActions[] = [
                        'title'     => Str::limit(trim($item), 240, ''),
                        'stage_key' => ConversationWorkChecklistService::STAGE_CONSULT_CLOSE,
                        'category'  => 'sales',
                        'priority'  => 'normal',
                    ];
                    continue;
                }

                if (! is_array($item)) {
                    continue;
                }

                $title = trim((string) ($item['title'] ?? ''));
                if ($title === '') {
                    continue;
                }

                $stageKey = (string) ($item['stage_key'] ?? ConversationWorkChecklistService::STAGE_CONSULT_CLOSE);
                if (! in_array($stageKey, $validStages, true)) {
                    $stageKey = ConversationWorkChecklistService::STAGE_CONSULT_CLOSE;
                }

                $category = (string) ($item['category'] ?? 'sales');
                if (! in_array($category, ['sales', 'crm', 'ops'], true)) {
                    $category = 'sales';
                }

                $priority = (string) ($item['priority'] ?? 'normal');
                if (! in_array($priority, ['high', 'normal'], true)) {
                    $priority = 'normal';
                }

                $nextActions[] = [
                    'title'     => Str::limit($title, 240, ''),
                    'stage_key' => $stageKey,
                    'category'  => $category,
                    'priority'  => $priority,
                ];

                if (count($nextActions) >= 4) {
                    break;
                }
            }
        }

        return [
            'reply_text'    => $analysisOnly ? '' : $replyText,
            'summary'       => $summary,
            'stage_updates' => $stageUpdates,
            'next_actions'  => $nextActions,
            'structured'    => true,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function tryDecodeJsonText(string $text): ?array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        if (! str_starts_with($trimmed, '{')) {
            return null;
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    public function extractGeneratedAttachments(array $toolTraces): array
    {
        $attachments = [];
        $seenAssetIds = [];
        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== 'media.generate_image' || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            $mediaAssetId = is_array($decoded) && isset($decoded['media_asset_id'])
                ? (int) $decoded['media_asset_id']
                : null;
            if ($mediaAssetId === null && preg_match('/"media_asset_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $mediaAssetId = (int) $m[1];
            }

            $url = is_array($decoded) && isset($decoded['url']) ? trim((string) $decoded['url']) : '';

            if ($mediaAssetId) {
                if (isset($seenAssetIds[$mediaAssetId])) {
                    continue;
                }
                $seenAssetIds[$mediaAssetId] = true;

                if (class_exists(MediaAsset::class)) {
                    $asset = MediaAsset::query()->find($mediaAssetId);
                    if ($asset !== null) {
                        $dto = MediaItemDto::fromModel($asset);
                        $attachments[] = [
                            'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
                            'media_asset_id' => $dto->id,
                            'url'            => $dto->url,
                            'name'           => $dto->title,
                            'mime'           => $dto->mime,
                        ];
                        continue;
                    }
                }
            }

            if ($url !== '') {
                $attachments[] = [
                    'type' => 'image',
                    'url'  => $url,
                ];
            }
        }

        return $attachments;
    }

    /**
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array<int, int>
     */
    public function extractReplyQuotes(array $toolTraces, int $conversationId): array
    {
        $rawQuotes = [];
        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== ReplyQuoteTool::KEY || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            if (is_array($decoded) && array_key_exists('ok', $decoded) && ! $decoded['ok']) {
                continue;
            }

            $replyToId = is_array($decoded) && isset($decoded['reply_to_message_id']) && is_numeric($decoded['reply_to_message_id'])
                ? (int) $decoded['reply_to_message_id']
                : null;
            if ($replyToId === null && preg_match('/"reply_to_message_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $replyToId = (int) $m[1];
            }
            if ($replyToId === null || $replyToId <= 0) {
                continue;
            }

            $bubbleIndex = is_array($decoded) && isset($decoded['bubble_index']) && is_numeric($decoded['bubble_index'])
                ? max(1, min(3, (int) $decoded['bubble_index']))
                : 1;
            if (! is_array($decoded) && preg_match('/"bubble_index"\s*:\s*(\d+)/', $rawPreview, $bm)) {
                $bubbleIndex = max(1, min(3, (int) $bm[1]));
            }

            $rawQuotes[$bubbleIndex - 1] = $replyToId;
        }

        if ($rawQuotes === []) {
            return [];
        }

        $validIds = InboxMessage::query()
            ->where('conversation_id', $conversationId)
            ->whereIn('id', array_values(array_unique($rawQuotes)))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $validMap = array_flip($validIds);
        $verified = [];
        foreach ($rawQuotes as $bubbleIdx => $msgId) {
            if (isset($validMap[$msgId])) {
                $verified[$bubbleIdx] = $msgId;
            }
        }

        return $verified;
    }
}
