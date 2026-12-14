<?php

namespace Modules\OmniInbox\Drivers\ZaloPersonal;

use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ChannelTokenService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tra cứu danh bạ, hồ sơ người gửi và thành viên nhóm
 * Zalo Cá nhân qua `zca-bridge` (`ZaloPersonalDirectoryClient`).
 * =====================================================================
 */
class ZaloPersonalDirectoryClient
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly ZaloPersonalBridgeClient $bridge,
    ) {}

    /** @return array<string, mixed> */
    public function findUserByPhone(InboxChannel $channel, string $phone): array
    {
        return $this->bridge->findUser($channel, $phone);
    }

    /** @return array{name?: ?string, avatar_url?: ?string}|null */
    public function fetchSenderProfile(InboxChannel $channel, string $externalUserId): ?array
    {
        $threadId = trim($externalUserId);
        if ($threadId === '') {
            return null;
        }

        $threadType = InboxConversation::query()
            ->where('inbox_channel_id', $channel->id)
            ->whereHas('contact', static fn ($q) => $q->where('external_user_id', $threadId))
            ->value('thread_type');

        try {
            $res = $this->bridge->getProfile(
                $channel,
                $threadId,
                is_string($threadType) && $threadType !== '' ? $threadType : null,
            );
            $profile = is_array($res['profile'] ?? null) ? $res['profile'] : null;
            if ($profile === null) {
                return null;
            }

            $name = isset($profile['name']) && is_string($profile['name']) ? trim($profile['name']) : null;
            $avatarUrl = isset($profile['avatar_url']) && is_string($profile['avatar_url']) ? trim($profile['avatar_url']) : null;

            if (($name === null || $name === '') && ($avatarUrl === null || $avatarUrl === '')) {
                return null;
            }

            return array_filter([
                'name'       => $name !== '' ? $name : null,
                'avatar_url' => $avatarUrl !== '' ? $avatarUrl : null,
            ], static fn ($v): bool => $v !== null);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{group: array<string, mixed>, members: list<array<string, mixed>>, source: string} */
    public function fetchGroupMembers(InboxChannel $channel, InboxConversation $conversation): array
    {
        $conversation->loadMissing('contact');
        $groupId = trim((string) ($conversation->contact?->external_user_id ?? ''));
        $ownUid = trim((string) ($this->tokens->getCredential($channel, 'own_uid') ?? $channel->external_channel_id ?? ''));
        $ownerUids = $this->resolveOwnerUids($channel);

        $groupMeta = [
            'id'           => $groupId,
            'name'         => $conversation->contact?->display_name,
            'avatar_url'   => $conversation->contact?->avatar_url,
            'total_member' => 0,
        ];
        $members = [];
        $source = 'history_fallback';

        if ($groupId !== '') {
            try {
                $res = $this->bridge->getGroupMembers($channel, $groupId);
                if (is_array($res['group'] ?? null)) {
                    $groupMeta = array_merge($groupMeta, array_filter([
                        'name'         => $res['group']['name'] ?? null,
                        'avatar_url'   => $res['group']['avatar_url'] ?? null,
                        'total_member' => isset($res['group']['total_member']) ? (int) $res['group']['total_member'] : null,
                    ], static fn ($v): bool => $v !== null));
                }

                foreach ((array) ($res['members'] ?? []) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $uid = trim((string) ($item['uid'] ?? ''));
                    if ($uid === '') {
                        continue;
                    }
                    $isSelf = ! empty($item['is_self']) || ($ownUid !== '' && $uid === $ownUid);
                    $isOwner = ! $isSelf && in_array($uid, $ownerUids, true);

                    $members[] = [
                        'uid'          => $uid,
                        'display_name' => trim((string) ($item['display_name'] ?? '')) ?: ('Thành viên ' . substr($uid, -6)),
                        'avatar_url'   => ! empty($item['avatar_url']) ? (string) $item['avatar_url'] : null,
                        'group_role'   => (string) ($item['group_role'] ?? 'member'),
                        'is_assistant' => $isSelf,
                        'is_owner'     => $isOwner,
                        'role_label'   => $isSelf ? 'Trợ lý AI' : ($isOwner ? 'Chủ shop' : 'Khách hàng'),
                    ];
                }
                $source = 'live';
            } catch (Throwable) {
                $members = [];
            }
        }

        if ($members === []) {
            $seen = [];
            $msgs = $conversation->messages()->orderByDesc('id')->limit(120)->get(['platform_payload_json']);
            foreach ($msgs as $msg) {
                $payload = is_array($msg->platform_payload_json) ? $msg->platform_payload_json : [];
                $uid = trim((string) ($payload['sender_uid'] ?? ''));
                if ($uid === '' || isset($seen[$uid])) {
                    continue;
                }
                $seen[$uid] = true;
                $isSelf = ! empty($payload['is_self']) || ($ownUid !== '' && $uid === $ownUid) || ($payload['sender_role'] ?? null) === 'assistant';
                $isOwner = ! $isSelf && (in_array($uid, $ownerUids, true) || ($payload['sender_role'] ?? null) === 'owner');
                $members[] = [
                    'uid'          => $uid,
                    'display_name' => trim((string) ($payload['sender_name'] ?? '')) ?: ('Thành viên ' . substr($uid, -6)),
                    'avatar_url'   => ! empty($payload['sender_avatar']) ? (string) $payload['sender_avatar'] : null,
                    'group_role'   => 'member',
                    'is_assistant' => $isSelf,
                    'is_owner'     => $isOwner,
                    'role_label'   => $isSelf ? 'Trợ lý AI' : ($isOwner ? 'Chủ shop' : 'Khách hàng'),
                ];
            }
        }

        usort($members, static function (array $a, array $b): int {
            $rank = static fn (array $m): int => $m['is_assistant']
                ? 0
                : ($m['is_owner'] ? 1 : ($m['group_role'] === 'creator' ? 2 : ($m['group_role'] === 'admin' ? 3 : 4)));

            $cmp = $rank($a) <=> $rank($b);

            return $cmp !== 0 ? $cmp : strcmp((string) $a['display_name'], (string) $b['display_name']);
        });

        $groupMeta['total_member'] = max((int) ($groupMeta['total_member'] ?? 0), count($members));

        return [
            'group'   => $groupMeta,
            'members' => $members,
            'source'  => $source,
        ];
    }

    /** @return list<string> */
    private function resolveOwnerUids(InboxChannel $channel): array
    {
        $raw = data_get($channel->settings_json, 'owner_zalo_uids', []);
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($uid): string => trim((string) $uid), $raw),
            static fn (string $uid): bool => $uid !== '',
        )));
    }
}
