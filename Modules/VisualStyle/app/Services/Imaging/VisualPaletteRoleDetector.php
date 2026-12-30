<?php

namespace Modules\VisualStyle\Services\Imaging;

use GdImage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhận ra màu nền và màu chữ thật của ảnh từ bảng màu Python
 * (`VisualPaletteRoleDetector`), thay cho cách đoán theo diện tích.
 * =====================================================================
 *
 * Class thuần GD, không phụ thuộc DB/HTTP và không import module khác.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - dominantBorderHex()          : màu ứng viên xuất hiện nhiều nhất trên dải viền ngoài (~4%).
 * - mostContrastingSwatchIndex() : chỉ số màu có độ sáng tương phản nhất với màu nền.
 * =====================================================================
 */
class VisualPaletteRoleDetector
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm màu trong `$candidateHexes` xuất hiện nhiều nhất ở dải viền
     *            ngoài (~4% mỗi cạnh, lấy mẫu tối đa 2000 điểm, khoảng cách RGB bình phương).
     * =====================================================================
     * INPUT : string $binary, array<int|string, mixed> $candidateHexes.
     * OUTPUT: ?string mã màu viết hoa `#RRGGBB`, hoặc null khi ảnh lỗi / không có ứng viên hợp lệ.
     * SIDE EFFECT: cấp phát và giải phóng ảnh GD trong `finally`.
     * =====================================================================
     *
     * @param  array<int|string, mixed>  $candidateHexes
     */
    public function dominantBorderHex(string $binary, array $candidateHexes): ?string
    {
        if (! function_exists('imagecreatefromstring') || $binary === '') {
            return null;
        }

        $candidates = $this->normalizeCandidateHexes($candidateHexes);
        if ($candidates === []) {
            return null;
        }

        $img = @imagecreatefromstring($binary);
        if ($img === false) {
            return null;
        }

        try {
            $width = imagesx($img);
            $height = imagesy($img);
            if ($width < 1 || $height < 1) {
                return null;
            }

            $rectangles = $this->buildBorderRectangles($width, $height);
            $totalArea = 0;
            foreach ($rectangles as $rect) {
                $totalArea += $rect[4];
            }
            if ($totalArea < 1) {
                return null;
            }

            $counts = array_fill_keys(array_keys($candidates), 0);
            $isTrueColor = imageistruecolor($img);
            $sampleCount = min($totalArea, 2000);

            for ($i = 0; $i < $sampleCount; $i++) {
                $linearIdx = min($totalArea - 1, (int) floor(($i + 0.5) * $totalArea / $sampleCount));
                [$px, $py] = $this->locateBorderPixel($rectangles, $linearIdx);
                [$r, $g, $b] = $this->readPixelRgb($img, $isTrueColor, $px, $py);

                $nearestHex = null;
                $nearestDist = PHP_INT_MAX;
                foreach ($candidates as $hex => [$cr, $cg, $cb]) {
                    $dr = $r - $cr;
                    $dg = $g - $cg;
                    $db = $b - $cb;
                    $distSq = $dr * $dr + $dg * $dg + $db * $db;
                    if ($distSq < $nearestDist) {
                        $nearestDist = $distSq;
                        $nearestHex = $hex;
                    }
                }

                if ($nearestHex !== null) {
                    $counts[$nearestHex]++;
                }
            }

            $winnerHex = null;
            $winnerCount = -1;
            foreach ($counts as $hex => $count) {
                if ($count > $winnerCount) {
                    $winnerCount = $count;
                    $winnerHex = $hex;
                }
            }

            return $winnerHex;
        } finally {
            imagedestroy($img);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chọn chỉ số màu còn lại trong palette có độ sáng tương phản
     *            nhất với màu nền tại `$bgIndex` (ưu tiên swatch có ratio >= `$minPreferredRatio`).
     * =====================================================================
     * INPUT : list<array<string, mixed>> $swatches, list<string> $hexList, int $bgIndex, float $minPreferredRatio.
     * OUTPUT: ?int chỉ số swatch trong `$swatches`, hoặc null nếu không còn màu nào ngoài nền.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  list<array<string, mixed>>  $swatches
     * @param  list<string>  $hexList
     */
    public function mostContrastingSwatchIndex(
        array $swatches,
        array $hexList,
        int $bgIndex,
        float $minPreferredRatio = 0.04,
    ): ?int {
        $preferred = [];
        $fallback = [];
        foreach ($swatches as $idx => $sw) {
            if ($idx !== $bgIndex) {
                $fallback[] = $idx;
                if ((float) ($sw['ratio'] ?? 0.0) >= $minPreferredRatio) {
                    $preferred[] = $idx;
                }
            }
        }

        $pool = $preferred !== [] ? $preferred : $fallback;
        if ($pool === []) {
            return null;
        }

        $bgLum = $this->perceivedLuminance($hexList[$bgIndex] ?? '#000000');
        $bestIdx = $pool[0];
        $bestDiff = -1.0;
        foreach ($pool as $idx) {
            $diff = abs($this->perceivedLuminance($hexList[$idx] ?? '#000000') - $bgLum);
            if ($diff > $bestDiff) {
                $bestDiff = $diff;
                $bestIdx = $idx;
            }
        }

        return $bestIdx;
    }

    /**
     * CHỨC NĂNG: Lọc và chuẩn hóa danh sách ứng viên mã màu hợp lệ `#RRGGBB` sang RGB.
     *
     * @param  array<int|string, mixed>  $candidateHexes
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    private function normalizeCandidateHexes(array $candidateHexes): array
    {
        $normalized = [];
        foreach ($candidateHexes as $rawHex) {
            if (! is_string($rawHex)) {
                continue;
            }
            $upper = strtoupper(trim($rawHex));
            if (preg_match('/^#([0-9A-F]{6})$/', $upper, $matches) !== 1) {
                continue;
            }
            if (! isset($normalized[$upper])) {
                $digits = $matches[1];
                $normalized[$upper] = [
                    (int) hexdec(substr($digits, 0, 2)),
                    (int) hexdec(substr($digits, 2, 2)),
                    (int) hexdec(substr($digits, 4, 2)),
                ];
            }
        }

        return $normalized;
    }

    /**
     * CHỨC NĂNG: Chia dải viền ngoài (~4% mỗi cạnh) thành các hình chữ nhật không chồng lắp.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int, 4: int}>
     */
    private function buildBorderRectangles(int $width, int $height): array
    {
        $borderX = max(1, (int) round($width * 0.04));
        $borderY = max(1, (int) round($height * 0.04));

        if ($width <= 2 * $borderX || $height <= 2 * $borderY) {
            return [[0, 0, $width, $height, $width * $height]];
        }

        $midHeight = $height - 2 * $borderY;

        return [
            [0, 0, $width, $borderY, $width * $borderY],
            [0, $height - $borderY, $width, $borderY, $width * $borderY],
            [0, $borderY, $borderX, $midHeight, $borderX * $midHeight],
            [$width - $borderX, $borderY, $borderX, $midHeight, $borderX * $midHeight],
        ];
    }

    /**
     * CHỨC NĂNG: Ánh xạ chỉ số tuyến tính sang tọa độ `(x, y)` trên các dải viền.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int, 4: int}>  $rectangles
     * @return array{0: int, 1: int}
     */
    private function locateBorderPixel(array $rectangles, int $linearIdx): array
    {
        $cursor = 0;
        foreach ($rectangles as [$x0, $y0, $rw, $rh, $area]) {
            if ($linearIdx < $cursor + $area) {
                $offset = $linearIdx - $cursor;

                return [$x0 + ($offset % $rw), $y0 + intdiv($offset, $rw)];
            }
            $cursor += $area;
        }

        $last = $rectangles[count($rectangles) - 1];

        return [$last[0], $last[1]];
    }

    /**
     * CHỨC NĂNG: Đọc màu RGB tại điểm `(x, y)` (pha nền trắng nếu điểm ảnh có kênh trong suốt).
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function readPixelRgb(GdImage $image, bool $isTrueColor, int $x, int $y): array
    {
        if ($isTrueColor) {
            $rgb = imagecolorat($image, $x, $y);
            $alpha = ($rgb >> 24) & 0x7F;
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
        } else {
            $index = imagecolorat($image, $x, $y);
            $rgba = imagecolorsforindex($image, $index);
            $r = (int) ($rgba['red'] ?? 0);
            $g = (int) ($rgba['green'] ?? 0);
            $b = (int) ($rgba['blue'] ?? 0);
            $alpha = (int) ($rgba['alpha'] ?? 0);
        }

        if ($alpha > 0) {
            $opacity = (127 - min(127, $alpha)) / 127.0;
            $r = (int) round($r * $opacity + 255.0 * (1.0 - $opacity));
            $g = (int) round($g * $opacity + 255.0 * (1.0 - $opacity));
            $b = (int) round($b * $opacity + 255.0 * (1.0 - $opacity));
        }

        return [$r, $g, $b];
    }

    /** CHỨC NĂNG: Tính độ sáng cảm nhận chuẩn hóa (0..1) từ mã màu `#RRGGBB`. */
    private function perceivedLuminance(string $hex): float
    {
        $clean = ltrim($hex, '#');
        if (strlen($clean) !== 6 || ! ctype_xdigit($clean)) {
            return 0.0;
        }

        return (
            0.299 * hexdec(substr($clean, 0, 2))
            + 0.587 * hexdec(substr($clean, 2, 2))
            + 0.114 * hexdec(substr($clean, 4, 2))
        ) / 255.0;
    }
}
