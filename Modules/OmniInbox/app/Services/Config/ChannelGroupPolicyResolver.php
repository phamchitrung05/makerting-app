<?php

namespace Modules\OmniInbox\Services\Config;

use Carbon\CarbonInterface;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải chính sách nhóm chat Zalo/Messenger
 * (`ChannelGroupPolicyResolver`) tách khỏi `OmniInboxConfigService`.
 * =====================================================================
 */
class ChannelGroupPolicyResolver
{
    public function groupGraceSeconds(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('group_grace_seconds');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(5, min(300, (int) $channelVal));
        }

        return max(5, min(300, (int) config('omniinbox.zca_bridge.group_grace_seconds', 35)));
    }

    public function ownerPauseMinutes(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('owner_pause_minutes');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(1, min(1440, (int) $channelVal));
        }

        return max(1, min(1440, (int) config('omniinbox.zca_bridge.owner_pause_minutes', 20)));
    }

    public function groupReplyMode(?InboxChannel $channel = null): string
    {
        $mode = strtolower(trim((string) ($channel?->setting('group_reply_mode', 'away_auto') ?? 'away_auto')));

        return in_array($mode, ['away_auto', 'mention_only', 'after_hours'], true) ? $mode : 'away_auto';
    }

    public function groupTagCustomerMode(?InboxChannel $channel = null): string
    {
        $mode = strtolower(trim((string) ($channel?->setting('group_tag_customer_mode', 'when_mentioned') ?? 'when_mentioned')));

        return in_array($mode, ['when_mentioned', 'always', 'off'], true) ? $mode : 'when_mentioned';
    }

    public function aiSplitBubblesEnabled(?InboxChannel $channel = null): bool
    {
        $val = $channel?->setting('ai_split_bubbles');

        return $val === null ? true : (bool) $val;
    }

    public function aiMaxBubbles(?InboxChannel $channel = null): int
    {
        $val = $channel?->setting('ai_max_bubbles');
        if ($val !== null && is_numeric($val)) {
            return max(1, min(3, (int) $val));
        }

        return 3;
    }

    public function allowsDirectOneOnOne(?InboxChannel $channel = null): bool
    {
        $val = $channel?->setting('allow_direct_1on1');

        return $val === null ? true : (bool) $val;
    }

    /**
     * @return list<string>
     */
    public function groupMentionKeywords(?InboxChannel $channel = null): array
    {
        $raw = $channel?->setting('mention_keywords');
        if (is_string($raw)) {
            $raw = array_map('trim', preg_split('/[,;\n]+/', $raw) ?: []);
        }
        if (! is_array($raw) || $raw === []) {
            return ['@Trợ lý', '@AI'];
        }

        $keywords = array_values(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $raw
        ), static fn (string $k): bool => $k !== ''));

        return $keywords !== [] ? $keywords : ['@Trợ lý', '@AI'];
    }

    public function isWithinAfterHours(?InboxChannel $channel, string $timezone, ?CarbonInterface $at = null): bool
    {
        $window = $channel?->setting('after_hours_window');
        $start = trim((string) (is_array($window) ? ($window['start'] ?? '21:00') : '21:00'));
        $end = trim((string) (is_array($window) ? ($window['end'] ?? '08:00') : '08:00'));

        if (! preg_match('/^\d{2}:\d{2}$/', $start) || ! preg_match('/^\d{2}:\d{2}$/', $end)) {
            $start = '21:00';
            $end = '08:00';
        }

        $current = ($at ?? now())->copy()->timezone($timezone)->format('H:i');

        if ($start === $end) {
            return true;
        }

        return $start < $end
            ? ($current >= $start && $current < $end)
            : ($current >= $start || $current < $end);
    }

    public function shouldGroupAiReply(
        InboxChannel $channel,
        InboxConversation $conversation,
        InboxMessage $message,
        string $timezone,
        ?string $personaName = null,
        ?CarbonInterface $at = null,
    ): bool {
        if ($conversation->thread_type !== 'group') {
            return $this->allowsDirectOneOnOne($channel);
        }

        if ($channel->setting('group_enabled') === false) {
            return false;
        }

        $mode = $this->groupReplyMode($channel);
        if ($mode === 'after_hours') {
            return $this->isWithinAfterHours($channel, $timezone, $at);
        }

        if ($mode === 'mention_only') {
            return $this->messageMentionsBot($channel, $message, $personaName);
        }

        return true;
    }

    /**
     * @param  InboxMessage|array{content?: ?string, payload?: array<string, mixed>}  $source
     */
    public function messageMentionsBot(InboxChannel $channel, InboxMessage|array $source, ?string $personaName = null): bool
    {
        $content = $source instanceof InboxMessage
            ? (string) ($source->content ?? '')
            : (string) ($source['content'] ?? '');
        $payload = $source instanceof InboxMessage
            ? (is_array($source->platform_payload_json) ? $source->platform_payload_json : [])
            : (is_array($source['payload'] ?? null) ? $source['payload'] : []);

        foreach ($this->groupMentionKeywords($channel) as $kw) {
            if ($kw !== '' && mb_stripos($content, $kw, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        $channelName = trim((string) ($channel->name ?? ''));
        if ($channelName !== '' && mb_stripos($content, '@' . $channelName, 0, 'UTF-8') !== false) {
            return true;
        }

        if ($personaName !== null && $personaName !== '' && mb_stripos($content, '@' . $personaName, 0, 'UTF-8') !== false) {
            return true;
        }

        $ownUid = trim((string) ($channel->external_channel_id ?? ''));
        if ($ownUid !== '') {
            $mentionedUids = array_map('strval', (array) data_get($payload, 'mentions.*.uid', []));
            if (in_array($ownUid, $mentionedUids, true)) {
                return true;
            }
        }

        return false;
    }
}
