<?php

namespace Modules\Media\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo các media slot mặc định cho MediaSlotRegistry.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): Đăng ký thumbnail, gallery, video và slot dùng sẵn.
 * =====================================================================
 */
class RegisterMediaSlots implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Nạp danh sách slot mặc định toàn hệ thống vào MediaSlotRegistry.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: Cập nhật MediaSlotRegistry.
     */
    public function register(Container $app): void
    {
        if (! $app->bound(MediaSlotRegistry::class)) {
            return;
        }

        /** @var MediaSlotRegistry $slots */
        $slots = $app->make(MediaSlotRegistry::class);

        foreach ($this->defaultSlots() as $slotKey => $definition) {
            $slots->register($slotKey, $definition);
        }
    }

    /**
     * CHỨC NĂNG: Danh sách khai báo slot mặc định và slot dùng sẵn cho các module.
     * INPUT: không. OUTPUT: array<string, array<string, mixed>>.
     */
    private function defaultSlots(): array
    {
        return [
            'thumbnail' => [
                'allowedKinds' => [MediaAsset::KIND_IMAGE],
                'maxItems' => 1,
                'visibility' => MediaAsset::VISIBILITY_PUBLIC,
                'label' => 'Ảnh đại diện',
            ],
            'gallery' => [
                'allowedKinds' => [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO],
                'maxItems' => 0,
                'visibility' => MediaAsset::VISIBILITY_PUBLIC,
                'label' => 'Gallery',
            ],
            'video' => [
                'allowedKinds' => [MediaAsset::KIND_VIDEO],
                'maxItems' => 1,
                'visibility' => MediaAsset::VISIBILITY_PRIVATE,
                'label' => 'Video',
            ],
            'post.thumbnail' => [
                'allowedKinds' => [MediaAsset::KIND_IMAGE],
                'maxItems' => 1,
                'visibility' => MediaAsset::VISIBILITY_PUBLIC,
                'label' => 'Thumbnail bài viết',
            ],
            'post.gallery' => [
                'allowedKinds' => [MediaAsset::KIND_IMAGE],
                'maxItems' => 0,
                'visibility' => MediaAsset::VISIBILITY_PUBLIC,
                'label' => 'Gallery bài viết',
            ],
            'social_variant.media' => [
                'allowedKinds' => [MediaAsset::KIND_IMAGE, MediaAsset::KIND_VIDEO],
                'maxItems' => 0,
                'visibility' => MediaAsset::VISIBILITY_PUBLIC,
                'label' => 'Media biến thể mạng xã hội',
            ],
            'video_project.output' => [
                'allowedKinds' => [MediaAsset::KIND_VIDEO],
                'maxItems' => 1,
                'visibility' => MediaAsset::VISIBILITY_PRIVATE,
                'label' => 'Video kết xuất',
            ],
            'visual_style.reference' => [
                'allowedKinds' => [MediaAsset::KIND_IMAGE],
                'maxItems' => 0,
                'visibility' => MediaAsset::VISIBILITY_PRIVATE,
                'label' => 'Ảnh tham chiếu DNA',
            ],
        ];
    }
}
