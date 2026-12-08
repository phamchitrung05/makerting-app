<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các slot Media đa hình của `InboxConversation`
 * vào `MediaSlotRegistry` để dùng chung bảng `media_asset_usages`.
 * =====================================================================
 *
 * Khai báo 3 vai trò ảnh/tệp gắn trực tiếp với từng cuộc hội thoại:
 * - `inbox_conversation.ai_design`: ảnh AI thiết kế/vẽ mockup cho khách.
 * - `inbox_conversation.sent`     : ảnh/tệp nhân viên chọn từ Media gửi khách.
 * - `inbox_conversation.customer` : ảnh khách gửi qua chat được lưu về Media.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký an toàn các slot nếu `MediaSlotRegistry` có mặt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (cập nhật `MediaSlotRegistry`).
 * =====================================================================
 */
class RegisterMedia implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký 3 slot media cho hội thoại OmniInbox vào `MediaSlotRegistry`.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: ghi vào singleton `MediaSlotRegistry` nếu module Media đang bật.
     */
    public function register(Container $app): void
    {
        if (! class_exists(MediaSlotRegistry::class) || ! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $mediaSlots */
        $mediaSlots = $app->make(MediaSlotRegistry::class);

        $mediaSlots->register('inbox_conversation.ai_design', [
            'allowedKinds' => [MediaAsset::KIND_IMAGE],
            'maxItems'     => 0,
            'visibility'   => null,
            'label'        => 'Ảnh AI thiết kế trong hội thoại',
        ]);

        $mediaSlots->register('inbox_conversation.sent', [
            'allowedKinds' => [],
            'maxItems'     => 0,
            'visibility'   => null,
            'label'        => 'Media nhân viên gửi trong hội thoại',
        ]);

        $mediaSlots->register('inbox_conversation.customer', [
            'allowedKinds' => [],
            'maxItems'     => 0,
            'visibility'   => null,
            'label'        => 'Media khách hàng gửi đã lưu về thư viện',
        ]);
    }
}
