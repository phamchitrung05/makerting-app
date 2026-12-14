<?php

namespace Modules\OmniInbox\Drivers\ZaloPersonal;

use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý vòng đời phiên QR Zalo Cá nhân (`startQrLogin`,
 * `pollQrStatus`, `restoreSession`, `disconnectSession`) tách khỏi
 * `ZaloPersonalDriver` (`ZaloPersonalSessionManager`).
 * =====================================================================
 */
class ZaloPersonalSessionManager
{
    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly ZaloPersonalBridgeClient $bridge,
    ) {}

    /** @return array<string, mixed> */
    public function startQrLogin(InboxChannel $channel): array
    {
        $channel->forceFill([
            'auth_type' => ChannelAuthType::QrSession->value,
        ])->save();

        return $this->bridge->startQrLogin($channel);
    }

    /** @return array<string, mixed> */
    public function pollQrStatus(InboxChannel $channel): array
    {
        $status = $this->bridge->getSessionStatus($channel, consumeCredentials: true);
        $credentials = is_array($status['credentials'] ?? null) ? $status['credentials'] : null;

        if (($status['state'] ?? '') === 'connected' && $credentials !== null) {
            $ownUid = trim((string) ($status['own_uid'] ?? $channel->external_channel_id ?? ''));

            $this->tokens->writeCredentials($channel, array_filter([
                'cookie'           => $credentials['cookie'] ?? null,
                'imei'             => $credentials['imei'] ?? null,
                'user_agent'       => $credentials['user_agent'] ?? null,
                'own_uid'          => $ownUid !== '' ? $ownUid : null,
                'session_saved_at' => now()->toIso8601String(),
            ], static fn ($v): bool => $v !== null && $v !== ''), merge: true);

            $updates = [
                'auth_type'     => ChannelAuthType::QrSession->value,
                'status'        => ChannelStatus::Active->value,
                'settings_json' => $this->buildCleanedAutoRestoreSettings($channel, false),
            ];
            if ($ownUid !== '') {
                $this->releaseArchivedExternalChannelId((string) $channel->platform, $ownUid);
                $updates['external_channel_id'] = $ownUid;
            }
            if (! empty($status['avatar_url'])) {
                $updates['avatar_url'] = (string) $status['avatar_url'];
            }
            if (trim((string) $channel->name) === '' && ! empty($status['display_name'])) {
                $updates['name'] = (string) $status['display_name'];
            }
            $channel->forceFill($updates)->save();

            unset($status['credentials']);
        }

        return $status;
    }

    /** @return array<string, mixed> */
    public function restoreSession(InboxChannel $channel): array
    {
        $creds = $this->tokens->readCredentials($channel);
        $cookie = $creds['cookie'] ?? null;
        $imei = trim((string) ($creds['imei'] ?? ''));
        $userAgent = trim((string) ($creds['user_agent'] ?? ''));

        if (empty($cookie) || $imei === '' || $userAgent === '') {
            throw new RuntimeException('Kênh Zalo Cá nhân chưa có dữ liệu phiên QR đã lưu. Vui lòng quét lại mã QR.');
        }

        $res = $this->bridge->restoreSession($channel, [
            'cookie'     => $cookie,
            'imei'       => $imei,
            'user_agent' => $userAgent,
        ]);

        if (($res['state'] ?? '') === 'connected') {
            $updates = [
                'status'        => ChannelStatus::Active->value,
                'settings_json' => $this->buildCleanedAutoRestoreSettings($channel, false),
            ];
            if (! empty($res['own_uid']) && ! $channel->external_channel_id) {
                $updates['external_channel_id'] = (string) $res['own_uid'];
            }
            if (! empty($res['avatar_url'])) {
                $updates['avatar_url'] = (string) $res['avatar_url'];
            }
            $channel->forceFill($updates)->save();
        }

        return $res;
    }

    /** @return array<string, mixed> */
    public function disconnectSession(InboxChannel $channel): array
    {
        $res = $this->bridge->disconnectSession($channel);

        $channel->forceFill([
            'settings_json' => $this->buildCleanedAutoRestoreSettings($channel, true),
        ])->save();

        return $res;
    }

    private function releaseArchivedExternalChannelId(string $platform, string $externalChannelId): void
    {
        InboxChannel::onlyTrashed()
            ->where('platform', $platform)
            ->where('external_channel_id', $externalChannelId)
            ->get()
            ->each(static function (InboxChannel $trashed): void {
                $settings = $trashed->settings_json ?? [];
                $settings['archived_external_channel_id'] = $trashed->external_channel_id;
                $trashed->forceFill([
                    'external_channel_id' => null,
                    'settings_json'       => $settings,
                ])->save();
            });
    }

    /** @return array<string, mixed> */
    private function buildCleanedAutoRestoreSettings(InboxChannel $channel, bool $manualDisconnect): array
    {
        $settings = is_array($channel->settings_json) ? $channel->settings_json : [];
        unset(
            $settings['zca_manual_disconnect'],
            $settings['zca_auto_restore_attempts'],
            $settings['zca_auto_restore_stopped'],
            $settings['zca_auto_restore_last_attempt_at'],
            $settings['zca_auto_restore_last_error'],
        );

        if ($manualDisconnect) {
            $settings['zca_manual_disconnect'] = true;
        }

        return $settings;
    }
}
