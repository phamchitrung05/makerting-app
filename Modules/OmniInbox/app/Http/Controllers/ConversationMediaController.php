<?php

namespace Modules\OmniInbox\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Http\Requests\AttachConversationMediaRequest;
use Modules\OmniInbox\Http\Requests\SaveInboundMediaRequest;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ConversationMediaService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản lý Tab Media và danh sách Thành viên
 * Nhóm của hội thoại (`ConversationMediaController`).
 * =====================================================================
 */
class ConversationMediaController extends Controller
{
    /**
     * CHỨC NĂNG: Lấy danh sách toàn bộ ảnh & media thuộc hội thoại (AI, nhân viên, khách hàng).
     */
    public function mediaIndex(
        InboxConversation $conversation,
        ConversationMediaService $mediaService,
    ): JsonResponse {
        return BaseResponse::success(
            $mediaService->listForConversation($conversation),
            'Lấy danh sách media hội thoại thành công',
        );
    }

    /**
     * CHỨC NĂNG: Gắn thủ công một MediaAsset vào hội thoại theo slot (`ai_design` | `sent` | `customer`).
     */
    public function attachMedia(
        AttachConversationMediaRequest $request,
        InboxConversation $conversation,
        ConversationMediaService $mediaService,
    ): JsonResponse {
        $validated = $request->validated();
        $slot = (string) ($validated['slot'] ?? 'sent');
        $attached = $mediaService->attachAsset($conversation, (int) $validated['media_asset_id'], $slot);
        if (! $attached) {
            return BaseResponse::error('Không thể gắn tài nguyên media này vào hội thoại.', 422);
        }

        return BaseResponse::success(
            $mediaService->listForConversation($conversation),
            'Đã gắn media vào hội thoại',
        );
    }

    /**
     * CHỨC NĂNG: Lưu ảnh khách hàng gửi qua nền tảng ngoài về thư viện `media_assets`.
     */
    public function saveInboundMedia(
        SaveInboundMediaRequest $request,
        InboxConversation $conversation,
        ConversationMediaService $mediaService,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $item = $mediaService->saveInboundAttachment(
                conversation: $conversation,
                messageId: (int) $validated['message_id'],
                url: (string) $validated['url'],
                userId: $request->user()?->id,
            );
        } catch (\Throwable $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        $listing = $mediaService->listForConversation($conversation);

        return BaseResponse::success([
            'item'   => $item,
            'items'  => $listing['items'],
            'counts' => $listing['counts'],
        ], 'Đã lưu ảnh khách gửi vào thư viện Media');
    }

    /**
     * CHỨC NĂNG: Lấy danh sách đầy đủ thành viên của cuộc hội thoại Nhóm (Group Chat).
     */
    public function members(
        InboxConversation $conversation,
        InboxDriverManager $drivers,
    ): JsonResponse {
        $conversation->loadMissing(['channel', 'contact']);
        if ($conversation->thread_type !== 'group' || $conversation->channel === null) {
            return BaseResponse::success([
                'group'   => null,
                'members' => [],
                'total'   => 0,
                'source'  => 'not_group',
            ], 'Hội thoại hiện tại không phải nhóm chat');
        }

        $channel = $conversation->channel;
        if ($drivers->supports((string) $channel->platform)) {
            $driver = $drivers->forChannel($channel);
            if (method_exists($driver, 'fetchGroupMembers')) {
                $bundle = $driver->fetchGroupMembers($channel, $conversation);

                return BaseResponse::success([
                    'group'   => $bundle['group'] ?? null,
                    'members' => $bundle['members'] ?? [],
                    'total'   => count($bundle['members'] ?? []),
                    'source'  => $bundle['source'] ?? 'live',
                ], 'Tải danh sách thành viên nhóm thành công');
            }
        }

        return BaseResponse::success([
            'group'   => [
                'id'           => $conversation->contact?->external_user_id,
                'name'         => $conversation->contact?->display_name,
                'avatar_url'   => $conversation->contact?->avatar_url,
                'total_member' => 0,
            ],
            'members' => [],
            'total'   => 0,
            'source'  => 'unsupported',
        ], 'Kênh chưa hỗ trợ lấy danh sách thành viên nhóm');
    }
}
