<?php

namespace Modules\VisualStyle\Services\Mixing;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giữ nhóm `color_mood` nhất quán khi phối DNA: lớp ưu tiên
 * cao hơn đổi màu thì mọi mã màu cũ (`palette_hex`, `color_roles`,
 * `background_color`) phải đổi theo, không để hai bộ màu cùng vào prompt.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - mergeLayer(): chồng màu của lớp ưu tiên cao hơn lên màu hiện có.
 * - limitToSingleInk(): rút bảng màu còn đúng một màu mực khi in 1 màu.
 * - swapBackground(): thay riêng màu nền trong bảng màu và vai trò màu.
 * - roleHex() / sameHex(): đọc mã màu theo vai trò và so sánh hai mã màu.
 * =====================================================================
 */
class VisualColorRoleResolver
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chồng màu của lớp ưu tiên cao hơn lên `color_mood` hiện có và
     *            bỏ các mã màu cũ đã bị thay.
     * =====================================================================
     * INPUT : array $current (màu đang có), array $incoming (màu của lớp cao hơn).
     * OUTPUT: array<string, mixed> `color_mood` sau khi chồng.
     * SIDE EFFECT: không.
     * - Có bảng màu mới: bỏ vai trò màu và màu nền cũ, trừ khi lớp mới tự khai báo.
     * - Chỉ có vai trò màu mới: bảng màu lấy theo các vai trò đó.
     * - Chỉ có màu nền mới: thay đúng màu nền, giữ các màu còn lại.
     * - Không đụng tới mã màu (vd chỉ đổi `contrast`): giữ nguyên màu cũ.
     * =====================================================================
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    public function mergeLayer(array $current, array $incoming): array
    {
        $hasPalette = ! empty($incoming['palette_hex']) && is_array($incoming['palette_hex']);
        $hasRoles = ! empty($incoming['color_roles']) && is_array($incoming['color_roles']);

        if ($hasPalette || $hasRoles) {
            unset($current['palette_hex'], $current['color_roles'], $current['background_color']);
            if (! $hasPalette) {
                $hexes = array_filter(array_column($incoming['color_roles'], 'hex'), 'is_string');
                $incoming['palette_hex'] = array_values(array_unique($hexes));
            }
        } elseif (is_string($incoming['background_color'] ?? null) && trim($incoming['background_color']) !== '') {
            $current = $this->swapBackground($current, $incoming['background_color']);
        }

        return array_merge($current, $incoming);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Rút bảng màu còn đúng 1 màu mực cho đơn in 1 màu.
     * =====================================================================
     * INPUT : array<string, mixed> $color (`color_mood` đã phối xong).
     * OUTPUT: array<string, mixed> chỉ còn 1 mã trong `palette_hex`, không còn `color_roles`.
     * SIDE EFFECT: không.
     * Màu mực ưu tiên màu chữ, rồi màu chủ đạo, rồi màu đầu tiên khác màu nền.
     * `background_color` (màu giấy/ly) được giữ, trừ khi trùng màu mực.
     * =====================================================================
     *
     * @param  array<string, mixed>  $color
     * @return array<string, mixed>
     */
    public function limitToSingleInk(array $color): array
    {
        $palette = array_values(array_filter(is_array($color['palette_hex'] ?? null) ? $color['palette_hex'] : [], 'is_string'));
        $background = is_string($color['background_color'] ?? null)
            ? $color['background_color']
            : $this->roleHex($color, 'background');

        $ink = $palette[0] ?? null;
        foreach ([$this->roleHex($color, 'text'), $this->roleHex($color, 'primary'), ...$palette] as $candidate) {
            if ($candidate !== null && ! $this->sameHex($candidate, $background)) {
                $ink = $candidate;
                break;
            }
        }

        unset($color['color_roles']);
        if ($ink !== null) {
            $color['palette_hex'] = [$ink];
            if ($this->sameHex($ink, $background)) {
                unset($color['background_color']);
            }
        }

        return $color;
    }

    /**
     * CHỨC NĂNG: Thay màu nền cũ bằng màu nền mới trong `palette_hex` và `color_roles`, giữ các màu khác.
     * INPUT : array<string, mixed> $color, string $newBackground. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $color
     * @return array<string, mixed>
     */
    private function swapBackground(array $color, string $newBackground): array
    {
        $oldBackground = is_string($color['background_color'] ?? null)
            ? $color['background_color']
            : $this->roleHex($color, 'background');

        if ($oldBackground !== null && is_array($color['palette_hex'] ?? null)) {
            $color['palette_hex'] = array_values(array_unique(array_map(
                fn (mixed $hex): mixed => is_string($hex) && $this->sameHex($hex, $oldBackground) ? $newBackground : $hex,
                $color['palette_hex'],
            )));
        }

        if (is_array($color['color_roles'] ?? null)) {
            $color['color_roles'] = array_map(
                static fn (mixed $role): mixed => is_array($role) && ($role['role'] ?? null) === 'background'
                    ? array_merge($role, ['hex' => $newBackground])
                    : $role,
                $color['color_roles'],
            );
        }

        return $color;
    }

    /**
     * CHỨC NĂNG: Đọc mã màu của một vai trò trong `color_roles`.
     * INPUT : array<string, mixed> $color, string $role. OUTPUT: ?string (null khi không có). SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $color
     */
    private function roleHex(array $color, string $role): ?string
    {
        foreach (is_array($color['color_roles'] ?? null) ? $color['color_roles'] : [] as $item) {
            if (is_array($item) && ($item['role'] ?? null) === $role && is_string($item['hex'] ?? null)) {
                return $item['hex'];
            }
        }

        return null;
    }

    /** CHỨC NĂNG: So sánh hai mã màu, bỏ qua hoa/thường. INPUT: ?string, ?string. OUTPUT: bool. */
    private function sameHex(?string $left, ?string $right): bool
    {
        return $left !== null && $right !== null && strcasecmp(trim($left), trim($right)) === 0;
    }
}
