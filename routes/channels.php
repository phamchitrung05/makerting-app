<?php

use Illuminate\Support\Facades\Broadcast;
use Modules\OmniInbox\Models\InboxConversation;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo quyền truy cập Private/Presence Broadcast Channels.
 * =====================================================================
 *
 * Bảo vệ các kênh WebSocket real-time của OmniInbox bằng `auth:sanctum`
 * (đăng ký tại `bootstrap/app.php` dưới prefix `/api/broadcasting/auth`).
 * Chỉ nhân sự có vai trò `super-admin` hoặc quyền `omni_inbox.view` /
 * `omni_inbox.manage` trên guard `admin` mới được subscribe.
 * =====================================================================
 */

$canAccessOmniInbox = static function ($user): bool {
    if ($user === null) {
        return false;
    }

    if (method_exists($user, 'hasRole') && $user->hasRole('super-admin', 'admin')) {
        return true;
    }

    if (method_exists($user, 'hasPermissionTo')) {
        try {
            return $user->hasPermissionTo('omni_inbox.view', 'admin')
                || $user->hasPermissionTo('omni_inbox.manage', 'admin');
        } catch (\Throwable) {
            return false;
        }
    }

    return false;
};

Broadcast::channel(
    'omni-inbox.inbox',
    static fn ($user): bool => $canAccessOmniInbox($user),
    ['guards' => ['sanctum']],
);

Broadcast::channel(
    'omni-inbox.conversation.{conversationId}',
    static function ($user, int $conversationId) use ($canAccessOmniInbox): bool {
        if (! $canAccessOmniInbox($user)) {
            return false;
        }

        return InboxConversation::query()->whereKey($conversationId)->exists();
    },
    ['guards' => ['sanctum']],
);

$canAccessAiWorkflow = static function ($user): bool {
    if ($user === null) {
        return false;
    }

    if (method_exists($user, 'hasRole') && $user->hasRole('super-admin', 'admin')) {
        return true;
    }

    if (method_exists($user, 'hasPermissionTo')) {
        try {
            return $user->hasPermissionTo('workflow.view', 'admin')
                || $user->hasPermissionTo('workflow.update', 'admin')
                || $user->hasPermissionTo('workflow.manage', 'admin');
        } catch (\Throwable) {
            return false;
        }
    }

    return false;
};

Broadcast::channel(
    'ai-workflow.workflow.{workflowId}',
    static fn ($user, int $workflowId): bool => $canAccessAiWorkflow($user) && $workflowId > 0,
    ['guards' => ['sanctum']],
);

Broadcast::channel(
    'ai-workflow.run.{runId}',
    static fn ($user, int $runId): bool => $canAccessAiWorkflow($user) && $runId > 0,
    ['guards' => ['sanctum']],
);
