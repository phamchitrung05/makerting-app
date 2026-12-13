<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum nguồn phát sinh đơn hàng trong hệ thống.
 * =====================================================================
 */
enum OrderSource: string
{
    case Admin = 'admin';
    case OmniInbox = 'omni_inbox';
    case AiAgent = 'ai_agent';
    case Website = 'website';

    /**
     * CHỨC NĂNG: Nhãn hiển thị nguồn đơn hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin     => 'Tạo tại Admin',
            self::OmniInbox => 'Từ hộp thư OmniInbox',
            self::AiAgent   => 'Trợ lý AI chốt đơn',
            self::Website   => 'Website đặt hàng',
        };
    }

    /**
     * CHỨC NĂNG: Màu badge đại diện nguồn đơn.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Admin     => 'secondary',
            self::OmniInbox => 'primary',
            self::AiAgent   => 'info',
            self::Website   => 'success',
        };
    }

    /**
     * CHỨC NĂNG: Xuất danh sách nguồn đơn cho API/UI.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string, color: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $source): array => [
                'value' => $source->value,
                'label' => $source->label(),
                'color' => $source->color(),
            ],
            self::cases(),
        );
    }
}
