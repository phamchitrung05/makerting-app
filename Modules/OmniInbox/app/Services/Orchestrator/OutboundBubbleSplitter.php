<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Illuminate\Support\Collection;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Services\DnaBlueprintService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tách câu trả lời AI thành nhiều bong bóng ngắn tự
 * nhiên theo DNA WritingProfile và gắn `@mention` khách trong Nhóm Zalo
 * (`OutboundBubbleSplitter`).
 * =====================================================================
 */
class OutboundBubbleSplitter
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * @return array{enabled: bool, strategy: string, max_bubbles: int, min_total_chars: int, min_bubble_chars: int}
     */
    public function resolvePolicy(
        InboxChannel $channel,
        ?WritingProfileSnapshotDto $writingSnapshot,
    ): array {
        if (! $this->config->aiSplitBubblesEnabled($channel)) {
            return [
                'enabled'          => false,
                'strategy'         => 'single_message',
                'max_bubbles'      => 1,
                'min_total_chars'  => PHP_INT_MAX,
                'min_bubble_chars' => 0,
            ];
        }

        $strategy = $this->extractStrategy($writingSnapshot);
        if ($strategy === 'single_message') {
            return [
                'enabled'          => false,
                'strategy'         => 'single_message',
                'max_bubbles'      => 1,
                'min_total_chars'  => PHP_INT_MAX,
                'min_bubble_chars' => 0,
            ];
        }

        $maxBubbles = $this->config->aiMaxBubbles($channel);

        if ($strategy === 'quick_chat_bubbles') {
            return [
                'enabled'          => true,
                'strategy'         => 'quick_chat_bubbles',
                'max_bubbles'      => $maxBubbles,
                'min_total_chars'  => 65,
                'min_bubble_chars' => 16,
            ];
        }

        return [
            'enabled'          => true,
            'strategy'         => 'natural_by_intent',
            'max_bubbles'      => $maxBubbles,
            'min_total_chars'  => 120,
            'min_bubble_chars' => 28,
        ];
    }

    public function extractStrategy(?WritingProfileSnapshotDto $writingSnapshot): string
    {
        if ($writingSnapshot === null) {
            return 'natural_by_intent';
        }

        $raw = $writingSnapshot->dnaJson['syntax_cadence']['bubble_split_strategy'] ?? null;
        if (is_array($raw)) {
            $state = strtolower(trim((string) ($raw['state'] ?? '')));
            if ($state === DnaBlueprintService::STATE_UNKNOWN) {
                return 'natural_by_intent';
            }
            $value = trim((string) ($raw['value'] ?? ''));
        } else {
            $value = trim((string) $raw);
        }

        return in_array($value, ['single_message', 'natural_by_intent', 'quick_chat_bubbles'], true)
            ? $value
            : 'natural_by_intent';
    }

    /**
     * @return list<string>
     */
    public function split(
        string $replyText,
        int $maxBubbles = 3,
        int $minTotalChars = 120,
        int $minBubbleChars = 28,
    ): array {
        $trimmed = trim($replyText);
        if ($trimmed === '' || $maxBubbles <= 1) {
            return $trimmed === '' ? [] : [$trimmed];
        }

        if ($minTotalChars > 0 && mb_strlen($trimmed, 'UTF-8') < $minTotalChars) {
            return [$trimmed];
        }

        $rawBlocks = preg_split('/\R{2,}/u', $trimmed) ?: [];
        $rawBlocks = array_values(array_filter(
            array_map(static fn (string $b): string => trim($b), $rawBlocks),
            static fn (string $b): bool => $b !== '',
        ));

        if (count($rawBlocks) <= 1) {
            return [$trimmed];
        }

        $merged = [];
        foreach ($rawBlocks as $block) {
            $lastIndex = count($merged) - 1;
            $startsWithBullet = preg_match('/^(?:[-*•–—]|\d+[.)])\s+/u', $block) === 1;
            $isTinyFragment = mb_strlen($block, 'UTF-8') < $minBubbleChars && ! str_contains($block, '?');

            if ($lastIndex >= 0 && $startsWithBullet && str_ends_with(rtrim($merged[$lastIndex]), ':')) {
                $merged[$lastIndex] .= "\n" . $block;
                continue;
            }

            if ($lastIndex >= 0 && $isTinyFragment) {
                $merged[$lastIndex] .= "\n" . $block;
                continue;
            }

            $merged[] = $block;
        }

        if (
            count($merged) >= 2
            && mb_strlen($merged[0], 'UTF-8') < $minBubbleChars
            && ! str_contains($merged[0], '?')
        ) {
            $first = array_shift($merged);
            $merged[0] = $first . "\n" . $merged[0];
        }

        while (count($merged) > $maxBubbles) {
            $tail = array_pop($merged);
            $merged[count($merged) - 1] .= "\n\n" . $tail;
        }

        return array_values($merged);
    }

    /**
     * @param  array<string, mixed>  $windowBundle
     * @return array{reply_text: string, mentions: list<array<string, mixed>>}
     */
    public function resolveGroupMention(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        string $replyText,
    ): array {
        if (
            $channel->platform !== InboxPlatform::ZaloPersonal->value
            || $conversation->thread_type !== 'group'
            || trim($replyText) === ''
        ) {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        $tagMode = $this->config->groupTagCustomerMode($channel);
        if ($tagMode === 'off') {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        $ownUid = trim((string) ($channel->external_channel_id ?? ''));
        $ownerUids = array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            (array) $channel->setting('owner_zalo_uids', [])
        ), static fn (string $v): bool => $v !== ''));

        /** @var Collection<int, InboxMessage> $allMessages */
        $allMessages = $windowBundle['all'] instanceof Collection
            ? $windowBundle['all']
            : collect();

        $targetUid = null;
        $targetName = null;
        $customerTaggedBot = false;

        foreach ($allMessages->reverse() as $msg) {
            if (! $msg instanceof InboxMessage) {
                continue;
            }
            if ($msg->direction === MessageDirection::Outbound->value && $msg->sender_type === MessageSenderType::AiAuto->value) {
                break;
            }
            if ($msg->direction !== MessageDirection::Inbound->value || $msg->sender_type !== MessageSenderType::Customer->value) {
                continue;
            }

            $payload = is_array($msg->platform_payload_json) ? $msg->platform_payload_json : [];
            $uid = trim((string) ($payload['sender_uid'] ?? ''));
            $name = ltrim(trim((string) ($payload['sender_name'] ?? '')), '@ ');

            if ($uid === '' || $name === '' || ($ownUid !== '' && $uid === $ownUid) || in_array($uid, $ownerUids, true)) {
                continue;
            }

            if ($targetUid === null) {
                $targetUid = $uid;
                $targetName = $name;
            }

            if ($uid === $targetUid && $this->config->messageMentionsBot($channel, $msg)) {
                $customerTaggedBot = true;
            }
        }

        if ($targetUid === null || $targetName === null) {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        if ($tagMode === 'when_mentioned' && ! $customerTaggedBot) {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        $mentionText = "@{$targetName}";
        $trimmedReply = ltrim($replyText);
        if (str_starts_with(mb_strtolower($trimmedReply, 'UTF-8'), mb_strtolower($mentionText, 'UTF-8'))) {
            $mentionLen = mb_strlen($mentionText, 'UTF-8');
            $actualMentionText = mb_substr($trimmedReply, 0, $mentionLen, 'UTF-8');
            $finalText = $trimmedReply;
        } else {
            $actualMentionText = $mentionText;
            $mentionLen = mb_strlen($mentionText, 'UTF-8');
            $finalText = "{$mentionText} {$trimmedReply}";
        }

        return [
            'reply_text' => $finalText,
            'mentions'   => [[
                'uid'          => $targetUid,
                'pos'          => 0,
                'len'          => $mentionLen,
                'mention_text' => $actualMentionText,
            ]],
        ];
    }
}
