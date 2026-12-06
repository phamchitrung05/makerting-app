<?php

use Illuminate\Support\Facades\Route;
use Modules\OmniInbox\Http\Controllers\AiAssistController;
use Modules\OmniInbox\Http\Controllers\ConversationController;
use Modules\OmniInbox\Http\Controllers\InboxChannelController;
use Modules\OmniInbox\Http\Controllers\WebhookController;

/*
 * =====================================================================
 * Route API module OmniInbox
 * =====================================================================
 * 1. Public Webhooks:
 *    - GET  /api/v1/webhooks/omni-inbox/{platform}/{channelCode}
 *    - POST /api/v1/webhooks/omni-inbox/{platform}/{channelCode}
 *
 * 2. Admin API (/api/v1/admin/omni-inbox, tạm gắn auth:sanctum; sẽ bổ sung
 *    permission middleware đồng bộ toàn hệ thống ở bước sau):
 *    - GET    /options
 *    - CRUD   /channels + POST /channels/{channel}/test
 *    - GET    /conversations, GET /conversations/{id}, PATCH /conversations/{id}
 *    - POST   /conversations/{id}/messages
 *    - POST   /conversations/{id}/messages/{message}/retry
 * =====================================================================
 */

Route::prefix('v1/webhooks/omni-inbox')->name('omni-inbox.webhooks.')->group(function () {
    Route::get('{platform}/{channelCode}', [WebhookController::class, 'verify'])->name('verify');
    Route::post('{platform}/{channelCode}', [WebhookController::class, 'receive'])->name('receive');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/omni-inbox')->name('omni-inbox.')->group(function () {
    Route::get('options', [InboxChannelController::class, 'options'])->name('options');

    Route::post('channels/{channel}/test', [InboxChannelController::class, 'testConnection'])
        ->name('channels.test');
    Route::apiResource('channels', InboxChannelController::class);

    Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
    Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
    Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->name('conversations.update');
    Route::post('conversations/{conversation}/messages', [ConversationController::class, 'sendMessage'])
        ->name('conversations.messages.store');
    Route::post('conversations/{conversation}/messages/{message}/retry', [ConversationController::class, 'retryMessage'])
        ->name('conversations.messages.retry');

    Route::post('conversations/{conversation}/ai-draft/generate', [AiAssistController::class, 'generateDraft'])
        ->name('conversations.ai-draft.generate');
    Route::post('conversations/{conversation}/ai-draft/approve', [AiAssistController::class, 'approveDraft'])
        ->name('conversations.ai-draft.approve');
    Route::delete('conversations/{conversation}/ai-draft', [AiAssistController::class, 'discardDraft'])
        ->name('conversations.ai-draft.discard');
});
