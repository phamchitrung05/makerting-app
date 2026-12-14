<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Jobs\TypingHeartbeatJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối trạng thái `typing_on` / `typing_keepalive`
 * liên tục khi AI suy luận (`TypingIndicatorCoordinator`).
 * =====================================================================
 */
class TypingIndicatorCoordinator
{
    /**
     * @return array{active: bool, token: ?string}
     */
    public function start(
        InboxChannel $channel,
        InboxConversation $conversation,
        TypingIndicatorDriverContract $driver,
        int $aiTimeoutSeconds,
    ): array {
        if ($channel->platform === InboxPlatform::ZaloPersonal->value) {
            $driver->sendTypingIndicator($channel, $conversation, 'typing_keepalive');

            return ['active' => true, 'token' => null];
        }

        $driver->sendTypingIndicator($channel, $conversation, 'typing_on');

        $token = (string) Str::uuid();
        $ttlSeconds = max(20, $aiTimeoutSeconds + 15);
        Cache::put(TypingHeartbeatJob::cacheKey($conversation->id), $token, now()->addSeconds($ttlSeconds));

        $isAsyncQueue = config('queue.default') !== 'sync'
            || Queue::getFacadeRoot() instanceof QueueFake;

        if ($isAsyncQueue) {
            $intervalSeconds = 10;
            $maxBeats = max(1, (int) ceil($aiTimeoutSeconds / $intervalSeconds));
            TypingHeartbeatJob::dispatch(
                conversationId: $conversation->id,
                token: $token,
                intervalSeconds: $intervalSeconds,
                maxBeats: $maxBeats,
                beatIndex: 1,
            )->delay($intervalSeconds);
        }

        return ['active' => true, 'token' => $token];
    }

    /**
     * @param  array{active: bool, token: ?string}  $typingState
     */
    public function stop(
        InboxChannel $channel,
        InboxConversation $conversation,
        mixed $driver,
        array $typingState,
        bool $sendTypingOff = false,
    ): void {
        if (empty($typingState['active'])) {
            return;
        }

        $token = $typingState['token'] ?? null;
        if (is_string($token) && $token !== '') {
            $cacheKey = TypingHeartbeatJob::cacheKey($conversation->id);
            if (Cache::get($cacheKey) === $token) {
                Cache::forget($cacheKey);
            }
        }

        if ($sendTypingOff && $driver instanceof TypingIndicatorDriverContract) {
            try {
                $driver->sendTypingIndicator($channel, $conversation, 'typing_off');
            } catch (Throwable) {
                // Best-effort.
            }
        }
    }
}
