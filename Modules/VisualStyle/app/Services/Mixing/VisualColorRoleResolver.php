<?php

namespace Modules\VisualStyle\Services\Mixing;

use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleAssigner;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quyết định màu cuối theo lớp, vai trò và số mực in.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ đo, gán vai trò và chuyển Lab.
 * - mergeLayer() / applyIntent(): ghép lớp tường minh và ý màu của khách.
 * - replaceRole(): giữ tỷ lệ khi thay mã.
 * - roles() / synchronize(): suy vai trò và đồng bộ lại mã màu.
 * - backgroundHex(): lấy màu nền mà chất liệu đóng góp.
 * - avoidedRows() / avoided(): tìm hàng bị tránh theo vai trò, tên màu và khoảng cách Lab.
 * - limitPaletteAccents(): giữ mỗi vai trò một lần, chọn nhấn đầu tiên khách không tránh.
 * - hexes() / refresh(): nhận diện thay đổi và cập nhật đặc tính màu.
 * - limitInks() / limitToSingleInk(): áp dụng giới hạn màu mực.
 * - roleHex() / sameHex(): đọc và so sánh mã màu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Nhóm color_mood, lớp ghi đè hoặc giới hạn in.
 * - OUTPUT: Nhóm màu nhất quán, không thay đổi dữ liệu nguồn.
 * =====================================================================
 */
class VisualColorRoleResolver
{
    /** CHỨC NĂNG: Khởi tạo bộ ghép. INPUT: Dịch vụ đo, gán vai trò, chuyển Lab. OUTPUT: Bộ ghép. */
    public function __construct(
        private readonly VisualColorMetrics $metrics,
        private readonly VisualPaletteRoleAssigner $assigner,
        private readonly VisualBriefSignalParser $signals,
    ) {}

    /** CHỨC NĂNG: Thay bảng màu hoặc chỉ nền. INPUT: Nhóm hiện tại và lớp mới. OUTPUT: Nhóm đã ghép. */
    public function mergeLayer(array $current, array $incoming): array
    {
        if (! $incoming) {
            return $current;
        }
        $before = $current;
        $hasPalette = ! empty($incoming['palette_hex']) && is_array($incoming['palette_hex']);
        $hasRoles = ! empty($incoming['color_roles']) && is_array($incoming['color_roles']);
        if ($hasPalette || $hasRoles) {
            if (! $hasPalette) {
                $incoming['palette_hex'] = array_values(array_unique(array_filter(array_column($incoming['color_roles'], 'hex'), 'is_string')));
            }
            if ($this->hexes($incoming) !== $this->hexes($current)) {
                unset($current['color_roles'], $current['background_color'], $current['palette_hex']);
            }
        } elseif ($this->metrics->normalizeHex($incoming['background_color'] ?? null)) {
            $intent = VisualColorIntentDto::fromArray(['roles' => [
                ['role' => 'background', 'hex' => $incoming['background_color']],
            ]], 'staff');

            return array_merge($this->applyIntent($current, $intent), $incoming);
        }

        return array_merge($this->refresh($before, array_merge($current, $incoming)), $incoming);
    }

    /**
     * CHỨC NĂNG: Thay đúng vai trò, loại màu cấm và giữ tỷ lệ theo vị trí cũ.
     * INPUT : Nhóm màu hiện tại, ý khách và các vai trò có màu đến từ bảng màu hoặc chất liệu đã chọn
     *         (khách đổi màu chủ đạo thì chỉ những vai trò này được giữ, màu còn lại của Style bị bỏ).
     * OUTPUT: Nhóm màu dùng trong DNA, không tự bù màu bị loại.
     *
     * @param  list<string>  $sourceRoles
     */
    public function applyIntent(array $current, VisualColorIntentDto $intent, array $sourceRoles = []): array
    {
        if ($intent->isEmpty()) {
            return $current;
        }
        $previous = $this->roles($current);
        $replaceAll = $intent->hex('primary') !== null && array_diff(VisualColorIntentDto::ROLES, $sourceRoles) !== [];
        if ($replaceAll) {
            // Các phương án khác Style vẫn dùng cùng thứ tự màu khách chọn.
            $byRole = [];
            foreach ($previous as $old) {
                $byRole[$old['role']][] = $old;
            }
            $roles = [];
            foreach ($intent->roles as $entry) {
                $old = empty($byRole[$entry['role']]) ? [] : array_shift($byRole[$entry['role']]);
                $roles[] = $this->replaceRole($old, $entry);
            }
            $keep = array_diff($sourceRoles, array_column($intent->roles, 'role'));
            $kept = array_values(array_filter($previous, fn ($old) => in_array($old['role'], $keep, true) && ! $this->avoided($old, $intent->avoid)));

            return $this->synchronize($current, [...$kept, ...$roles], true);
        }

        $selected = array_column($intent->roles, 'role');
        $pending = $intent->roles;
        $roles = [];
        foreach ($previous as $old) {
            $role = $old['role'];
            if (! in_array($role, $selected, true)) {
                if (! $this->avoided($old, $intent->avoid)) {
                    $roles[] = $old;
                }
                continue;
            }
            foreach ($pending as $index => $entry) {
                if ($entry['role'] === $role) {
                    $roles[] = $this->replaceRole($old, $entry);
                    unset($pending[$index]);
                    break;
                }
            }
        }
        foreach ($pending as $entry) {
            $roles[] = ['role' => $entry['role'], 'hex' => $entry['hex']];
        }

        return $this->synchronize($current, $roles, $intent->hex('background') !== null);
    }

    /** CHỨC NĂNG: Giữ tỷ lệ của vai trò đã thay. INPUT: Hàng cũ, màu mới. OUTPUT: Hàng DNA. */
    private function replaceRole(array $old, array $entry): array
    {
        return ($old['hex'] ?? null) === $entry['hex'] ? $old
            : ['role' => $entry['role'], 'hex' => $entry['hex']] + array_intersect_key($old, ['ratio' => true]);
    }

    /** CHỨC NĂNG: Đọc vai trò hoặc suy từ bảng cũ. INPUT: Nhóm màu. OUTPUT: Vai trò có mã hợp lệ. */
    public function roles(array $color): array
    {
        $roles = [];
        foreach ((array) ($color['color_roles'] ?? []) as $row) {
            $hex = $this->metrics->normalizeHex($row['hex'] ?? null);
            if ($hex && in_array($row['role'] ?? null, VisualColorIntentDto::ROLES, true)) {
                $row['hex'] = $hex;
                $roles[] = $row;
            }
        }
        $background = $this->metrics->normalizeHex($color['background_color'] ?? null);
        if (! $roles) {
            $palette = (array) ($color['palette_hex'] ?? []);
            if ($background && ! in_array($background, array_map($this->metrics->normalizeHex(...), $palette), true)) {
                array_unshift($palette, $background);
            }
            $roles = $this->assigner->assign(array_map(static fn ($hex) => ['hex' => $hex], $palette), $background);
            if (count($roles) === 1 && $background) {
                $roles[0]['role'] = 'background';
            }
        }
        if ($background && ! in_array('background', array_column($roles, 'role'), true)) {
            array_unshift($roles, ['role' => 'background', 'hex' => $background]);
        }

        return $roles;
    }

    /** CHỨC NĂNG: Lấy màu nền một chất liệu đóng góp. INPUT: Nhóm màu. OUTPUT: Nền đã ghi, hoặc màu đứng đầu bảng (màu trội), hoặc null. */
    public function backgroundHex(array $color): ?string
    {
        return $this->metrics->normalizeHex($color['background_color'] ?? null)
            ?? $this->metrics->normalizeHex($this->roleHex($color, 'background'))
            ?? $this->metrics->normalizeHex(((array) ($color['palette_hex'] ?? []))[0] ?? null);
    }

    /** INPUT: Các hàng đã chuẩn hóa bằng roles() và danh sách tránh. OUTPUT: Các hàng bị tránh, giữ nguyên tỷ lệ. */
    public function avoidedRows(array $roles, array $avoid): array
    {
        return array_values(array_filter($roles, fn (array $row) => $this->avoided($row, $avoid)));
    }

    /** CHỨC NĂNG: Lọc màu cùng tên hoặc ΔE ≤ 25. INPUT: Vai trò kế thừa, danh sách tránh. OUTPUT: Có loại hay không. */
    private function avoided(array $row, array $avoid): bool
    {
        foreach ($avoid as $ban) {
            if (($ban['role'] ?? null) !== null && $ban['role'] !== $row['role']) {
                continue;
            }
            if ($this->metrics->colorName($row['hex']) === $this->metrics->colorName($ban['hex'])) {
                return true;
            }
            [$l, $a, $b] = $this->signals->hexToLab($row['hex']);
            [$ll, $aa, $bb] = $this->signals->hexToLab($ban['hex']);
            if (($l - $ll) ** 2 + ($a - $aa) ** 2 + ($b - $bb) ** 2 <= 25 ** 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Duyệt theo thứ tự lưu, bỏ nhấn bị tránh trước khi chọn. Các vai trò khác
     * được xét tránh ở lớp khách để vẫn cảnh báo khi mất nền hoặc chữ.
     * INPUT : Bảng màu có hoặc chưa có vai trò và danh sách tránh đã chuẩn hóa.
     * OUTPUT: Bảng dùng khi phối, đồng bộ mã và số đo khi thay đổi tập màu.
     */
    public function limitPaletteAccents(array $color, array $avoid): array
    {
        $kept = [];
        foreach ($this->roles($color) as $row) {
            $role = $row['role'];
            if (isset($kept[$role]) || ($role === 'accent' && $this->avoided($row, $avoid))) {
                continue;
            }
            $kept[$role] = $row;
        }

        // Bảng ngắn có thể lưu palette_hex theo thứ tự khác với color_roles.
        if (array_values($kept) === ($color['color_roles'] ?? [])
            && $this->hexes(['palette_hex' => $color['palette_hex'] ?? []]) === $this->hexes(['color_roles' => $kept])) {
            return $color;
        }

        return $this->synchronize($color, $kept);
    }

    /** CHỨC NĂNG: Đồng bộ bảng và nền. INPUT: Nhóm gốc, hàng cuối, có yêu cầu nền. OUTPUT: Nhóm màu. */
    private function synchronize(array $before, array $roles, bool $setBackground = false): array
    {
        $color = $before;
        $color['color_roles'] = array_values($roles);
        $color['palette_hex'] = array_values(array_unique(array_column($roles, 'hex')));
        if ($setBackground || array_key_exists('background_color', $color)) {
            $background = $this->roleHex($color, 'background');
            if ($background !== null) {
                $color['background_color'] = $background;
            } else {
                unset($color['background_color']);
            }
        }

        return $this->refresh($before, $color);
    }

    /** CHỨC NĂNG: Lấy tập mã để so sánh độc lập thứ tự. INPUT: Nhóm màu. OUTPUT: Mã chuẩn không trùng. */
    public function hexes(array $color): array
    {
        $raw = [
            ...(array) ($color['palette_hex'] ?? []),
            ...array_column((array) ($color['color_roles'] ?? []), 'hex'),
            $color['background_color'] ?? null,
        ];
        $hexes = array_unique(array_filter(array_map($this->metrics->normalizeHex(...), $raw)));
        sort($hexes);

        return $hexes;
    }

    /** CHỨC NĂNG: Xóa mô tả cũ và đo lại khi tập mã đổi. INPUT: Nhóm trước và sau. OUTPUT: Màu đã đo. */
    private function refresh(array $before, array $color): array
    {
        if ($this->hexes($before) === $this->hexes($color)) {
            return $color;
        }
        unset($color['mood_group'], $color['grade'], $color['color_aesthetic'], $color['tone_mapping']);
        $roles = $this->roles($color);
        if (! $roles) {
            unset($color['temperature'], $color['saturation'], $color['contrast']);
        } else {
            $color['temperature'] = $this->metrics->temperature($roles);
            $color['saturation'] = $this->metrics->saturation($roles);
            $color['contrast'] = $this->metrics->contrast($roles);
        }

        return $color;
    }

    /**
     * CHỨC NĂNG: Giữ nền vật liệu, ưu tiên mực chữ rồi chủ đạo, phụ và nhấn.
     * INPUT : Nhóm màu, giới hạn hai hoặc ba mực. OUTPUT: Nhóm cuối, mực giữ và mực bỏ.
     */
    public function limitInks(array $color, int $limit): array
    {
        $roles = $this->roles($color);
        $inks = [];
        foreach (['text', 'primary', 'secondary', 'accent'] as $role) {
            foreach ($roles as $row) {
                if ($row['role'] === $role) {
                    $inks[$row['hex']] = $row['hex'];
                }
            }
        }
        $kept = array_slice(array_values($inks), 0, $limit);
        $removed = array_slice(array_values($inks), $limit);
        if ($removed) {
            $roles = array_filter($roles, static fn ($row) => $row['role'] === 'background' || in_array($row['hex'], $kept, true));
            $priority = array_flip(VisualColorIntentDto::ROLES);
            usort($roles, static fn ($a, $b) => $priority[$a['role']] <=> $priority[$b['role']]);
            $color = $this->synchronize($color, $roles);
        }

        return [$color, $kept, $removed];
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
        $before = $color;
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

        return $this->refresh($before, $color);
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
