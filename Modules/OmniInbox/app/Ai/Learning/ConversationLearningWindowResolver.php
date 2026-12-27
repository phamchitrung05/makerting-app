<?php

namespace Modules\OmniInbox\Ai\Learning;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải cửa sổ tin nhắn học, trích xuất JSON Q&A
 * và kiểm tra trùng lặp cho `ConversationLearningService`
 * (`ConversationLearningWindowResolver`).
 * =====================================================================
 */
class ConversationLearningWindowResolver
{
    /**
     * CHỨC NĂNG: Tải tập tin nhắn mục tiêu theo nguồn học (sửa nháp / đoạn chưa học / toàn phiên).
     *
     * @return Collection<int, InboxMessage>
     */
    public function resolveTargetMessages(
        InboxConversation $conversation,
        string $sourceType,
        ?int $sourceMessageId,
        ?int $fromMessageId,
        ?int $toMessageId,
    ): Collection {
        $maxMessages = max(10, (int) config('omniinbox.learning.max_messages_per_run', 40));

        if ($sourceType === QaExampleSourceType::DraftEdit->value && $sourceMessageId !== null) {
            return $conversation->messages()
                ->reorder()
                ->where('id', '<=', $sourceMessageId)
                ->orderByDesc('id')
                ->limit(12)
                ->get()
                ->reverse()
                ->values();
        }

        $query = $conversation->messages()->reorder();
        if ($fromMessageId !== null && $fromMessageId > 0) {
            $query->where('id', '>', $fromMessageId);
        } elseif ($sourceType !== QaExampleSourceType::Manual->value && $conversation->last_learned_message_id !== null) {
            $query->where('id', '>', (int) $conversation->last_learned_message_id);
        }

        if ($toMessageId !== null && $toMessageId > 0) {
            $query->where('id', '<=', $toMessageId);
        }

        return $query
            ->orderByDesc('id')
            ->limit($maxMessages)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * CHỨC NĂNG: Kiểm tra đoạn tin nhắn có đủ nội dung chữ từ khách & shop để gọi LLM không.
     *
     * @param  Collection<int, InboxMessage>  $messages
     */
    public function hasLearnableTextContent(Collection $messages, ?InboxMessage $editedMessage): bool
    {
        if ($editedMessage !== null && trim((string) ($editedMessage->content ?? '')) !== '') {
            return true;
        }

        $hasCustomerText = false;
        $hasStaffOrOwnerText = false;

        foreach ($messages as $m) {
            $content = trim((string) ($m->content ?? ''));
            if ($content === '' || in_array(mb_strtolower($content, 'UTF-8'), ['/ai on', '/ai off'], true)) {
                continue;
            }

            if ($m->direction === MessageDirection::Inbound->value) {
                $hasCustomerText = true;
            } elseif (
                $m->direction === MessageDirection::Outbound->value
                && $m->sender_type === MessageSenderType::Staff->value
            ) {
                // Chỉ tính câu trả lời do Nhân viên / Chủ shop xác nhận — không dùng phản hồi AiAuto làm bằng chứng độc lập
                $hasStaffOrOwnerText = true;
            }
        }

        return $hasCustomerText && $hasStaffOrOwnerText;
    }

    /**
     * CHỨC NĂNG: Trích xuất danh sách `examples` từ dữ liệu structured hoặc chuỗi JSON fallback.
     *
     * @param  ?array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public function extractExamplesFromResponse(?array $data, string $text): array
    {
        $payload = $data;
        if (! is_array($payload)) {
            $trimmed = trim($text);
            if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m) === 1) {
                $trimmed = trim($m[1]);
            }
            $decoded = json_decode($trimmed, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        if (array_key_exists('has_valuable_qa', $payload) && ! $payload['has_valuable_qa']) {
            return [];
        }

        $rawExamples = $payload['examples'] ?? [];
        if (! is_array($rawExamples)) {
            return [];
        }

        return array_values(array_filter($rawExamples, static fn ($item): bool => is_array($item)));
    }

    /**
     * CHỨC NĂNG: Trích xuất danh sách mảnh tình huống `episodes` từ dữ liệu structured hoặc JSON fallback.
     *
     * @param  ?array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public function extractEpisodesFromResponse(?array $data, string $text): array
    {
        $payload = $data;
        if (! is_array($payload)) {
            $trimmed = trim($text);
            if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m) === 1) {
                $trimmed = trim($m[1]);
            }
            $decoded = json_decode($trimmed, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        $rawEpisodes = $payload['episodes'] ?? [];
        if (! is_array($rawEpisodes)) {
            return [];
        }

        return array_values(array_filter($rawEpisodes, static fn ($item): bool => is_array($item)));
    }

    /**
     * CHỨC NĂNG: Chống tạo trùng mẫu Q&A trong cùng hội thoại (theo câu hỏi chuẩn hóa tương đồng >= 88%).
     */
    public function isDuplicateExample(int $conversationId, string $question): bool
    {
        $normalizedNew = Str::ascii(mb_strtolower(trim($question), 'UTF-8'));
        $existingQuestions = AiAgentKnowledgeItem::query()
            ->forSourceRef(ApprovedQaRepository::SOURCE_MODULE, 'inbox_conversation', $conversationId)
            ->orderByDesc('id')
            ->limit(25)
            ->pluck('title_or_question');

        foreach ($existingQuestions as $existing) {
            $normalizedExisting = Str::ascii(mb_strtolower(trim((string) $existing), 'UTF-8'));
            if ($normalizedExisting === $normalizedNew) {
                return true;
            }

            $pct = 0.0;
            similar_text($normalizedExisting, $normalizedNew, $pct);
            if ($pct >= 88.0) {
                return true;
            }
        }

        return false;
    }
}
