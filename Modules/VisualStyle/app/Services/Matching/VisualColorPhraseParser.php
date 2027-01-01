<?php

namespace Modules\VisualStyle\Services\Matching;

use Illuminate\Support\Str;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Normalizer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc vai trò, phủ định và sắc độ theo thứ tự trong brief.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): lập từ điển cụm từ có dấu và không dấu.
 * - mentionsColor(): nhận biết câu có thể nói về màu để đọc bằng AI.
 * - parse(): đọc lần lượt từng mệnh đề.
 * - changeTarget(): phân biệt "đừng đổi màu" với "đừng đổi sang màu".
 * - tokens(): ưu tiên cụm dài nhất để tách đúng tên màu ghép.
 * - shade(): pha màu theo sắc độ khách nêu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Câu tiếng Việt hoặc null.
 * - OUTPUT: Ý màu từ từ khóa, không gọi dịch vụ ngoài.
 * =====================================================================
 */
final class VisualColorPhraseParser
{
    private const CUES = [
        'nền' => 'background', 'chữ' => 'text', 'viền' => 'accent', 'khung' => 'accent',
        'họa tiết' => 'accent', 'hoạ tiết' => 'accent', 'điểm nhấn' => 'accent', 'nhấn' => 'accent',
        'phụ' => 'secondary', 'chủ đạo' => 'primary', 'chính' => 'primary',
        'màu' => 'primary', 'tông' => 'primary', 'tone' => 'primary', 'in màu' => 'primary',
    ];

    private const NEGATIONS = ['không', 'đừng', 'bỏ', 'tránh', 'chớ', 'khỏi', 'hết', 'ko', 'k', 'hông', 'hok'];
    private const SHADES = ['nhạt', 'đậm', 'pastel'];

    private array $phrases = [];
    private array $colors;

    /** CHỨC NĂNG: Lập chỉ mục theo tên và bí danh. INPUT: Bộ đo màu. OUTPUT: Bộ phân tích. */
    public function __construct(private readonly VisualColorMetrics $metrics = new VisualColorMetrics())
    {
        $this->colors = require __DIR__.'/../../../config/brief_colors.php';
        $terms = [
            ',', '.', ';', '!', '?', '/', "\n", ...array_keys(self::CUES), ...self::NEGATIONS, ...self::SHADES,
            'xanh', 'và', 'với', 'mà', 'nhưng', 'thành', 'sang', 'từ', 'hơn', 'đổi', 'chuyển',
            'lấy', 'dùng', 'sử dụng', 'chọn', 'để', 'làm', 'là', 'dùng lại', 'nữa', 'thôi',
            'muốn', 'cần', 'có', 'thích', 'dùng đến', 'dùng tới', 'in', 'chuyển qua',
            'trà xanh', 'hồng trà', 'đậu đỏ', 'hồng đào', 'tiệm kem', 'màu nước', 'màu sắc',
        ];
        foreach ($terms as $word) {
            $this->phrases[$word] = $word;
        }
        foreach ($this->colors as $name => $entry) {
            foreach ([$name, ...($entry['aliases'] ?? [])] as $word) {
                $this->phrases[$word] = $name;
            }
        }
    }

    /** CHỨC NĂNG: Sàng lọc rộng, kể cả câu không dấu. INPUT: Câu khách. OUTPUT: Có dấu hiệu màu. */
    public function mentionsColor(string $text): bool
    {
        if (preg_match('/#(?:[\da-f]{6}|[\da-f]{3})\b/iu', $text)) {
            return true;
        }

        $words = ['màu', 'tông', 'tone', 'nền', 'sắc', 'sáng', 'tối', 'rực', 'xanh', 'đơn sắc', ...self::SHADES];
        foreach ($this->colors as $name => $entry) {
            array_push($words, $name, ...($entry['aliases'] ?? []));
        }
        $sentence = ' '.preg_replace('/[^\pL\d]+/u', ' ', mb_strtolower($text)).' ';
        foreach ($words as $word) {
            if (str_contains($sentence, " $word ") || str_contains($sentence, ' '.Str::ascii($word).' ')) {
                return true;
            }
        }

        return false;
    }

    /** CHỨC NĂNG: Theo dõi vai trò và phạm vi phủ định. INPUT: Brief. OUTPUT: Ý màu, kèm câu hỏi nếu mơ hồ. */
    public function parse(?string $text): VisualColorIntentDto
    {
        $tokens = $this->tokens(mb_strtolower((string) Normalizer::normalize((string) $text, Normalizer::FORM_C)));
        $roles = $avoid = $questions = [];
        $role = $tokens === ['xanh'] ? 'primary' : null;
        $negative = $generic = $hasColor = $from = false;
        $keepNegativeAt = null;
        foreach ($tokens as $i => $word) {
            $next = $tokens[$i + 1] ?? '';
            if (in_array($word, self::NEGATIONS, true)) {
                // "đừng đổi màu đỏ" là giữ đỏ; "đừng đổi sang màu đỏ" mới là tránh đỏ.
                $target = $this->changeTarget($tokens, $i);
                if ($target === -1) {
                    continue;
                }
                $keepNegativeAt = $target;
                if ($hasColor) {
                    $role = null;
                    $generic = false;
                }
                $negative = true;
                $hasColor = $from = false;
                continue;
            }
            if (in_array($word, [',', 'và', 'với'], true) && $hasColor
                && (isset($this->colors[$next]) || $next === 'xanh' || str_starts_with($next, '#')
                    || ($next === 'màu' && in_array($role, ['primary', 'secondary', 'accent'], true)))) {
                if (! $negative && in_array($role, ['primary', 'secondary'], true)) {
                    $role = $role === 'primary' ? 'secondary' : 'accent';
                }
                $hasColor = false;
                continue;
            }
            if (in_array($word, [',', '.', ';', '!', '?', '/', "\n", 'mà', 'nhưng', 'thôi', 'và', 'với'], true)) {
                // "nền không phải trắng mà là kem": vế sau vẫn nói về nền.
                $role = $word === 'mà' && $negative ? $role : null;
                $negative = $generic = $hasColor = $from = false;
                continue;
            }
            if (isset(self::CUES[$word])) {
                if ($word === 'màu' && $role !== null && ! $hasColor) {
                    continue;
                }
                // "không viền chữ đỏ": phủ định chỉ thuộc về viền.
                if ($hasColor || ($role !== null && ! $generic)) {
                    $negative = false;
                }
                $role = self::CUES[$word];
                $generic = in_array($word, ['màu', 'tông', 'tone', 'in màu'], true);
                $hasColor = false;
                continue;
            }
            if ($word === '' && $role === null) {
                $negative = false;
                continue;
            }
            if ($word === 'từ' && $role !== null) {
                $from = true;
                continue;
            }
            if ($word === 'sang' || $word === 'thành') {
                if ($role === null && $next === 'xanh' && in_array($tokens[$i - 1] ?? '', ['đổi', 'chuyển'], true)) {
                    $role = 'primary';
                }
                $negative = $negative && $i === $keepNegativeAt;
                $hasColor = $from = false;
                continue;
            }
            if ($from || $hasColor || ($role === null && ! $negative)) {
                continue;
            }
            if ($word === 'xanh') {
                $questions[] = 'Khách muốn xanh lá hay xanh dương?';
                $hasColor = true;
                continue;
            }
            if (in_array($word, ['nhạt', 'đậm'], true) && $next === 'hơn' && $role === 'background') {
                $questions[] = "Khách muốn nền màu gì để pha {$word} hơn?";
                continue;
            }

            $hex = $this->colors[$word]['hex'] ?? $this->metrics->normalizeHex(str_starts_with($word, '#') ? $word : null);
            if ($hex === null) {
                continue;
            }
            $name = isset($this->colors[$word]) ? $word : null;
            if (in_array($next, self::SHADES, true)) {
                $hex = $this->shade($hex, $next);
                $name = $name === null ? null : "{$name} {$next}";
            }
            if ($negative || $next === 'thành') {
                $avoid[] = ['hex' => $hex, 'name' => $name, 'role' => $generic ? null : $role];
            } else {
                $roles[] = compact('role', 'hex', 'name');
            }
            $hasColor = true;
        }

        return VisualColorIntentDto::fromArray([
            'roles' => $roles, 'avoid' => $avoid, 'questions' => array_unique($questions),
        ], 'keywords');
    }

    /**
     * CHỨC NĂNG: Xem phủ định có đi liền với "đổi/chuyển" không.
     * INPUT : Cụm từ, vị trí từ phủ định. OUTPUT: null nếu không; -1 nếu là giữ nguyên; vị trí "sang/thành" nếu là cấm đổi sang màu đó.
     */
    private function changeTarget(array $tokens, int $i): ?int
    {
        $next = $i + 1;
        while (in_array($tokens[$next] ?? null, ['muốn', 'cần', 'có', 'thích'], true)) {
            $next++;
        }
        if (! in_array($tokens[$next] ?? null, ['đổi', 'chuyển', 'chuyển qua'], true)) {
            return null;
        }
        for (; isset($tokens[$next]) && ! in_array($tokens[$next], [',', '.', ';', '!', '?', "\n", 'mà', 'nhưng'], true); $next++) {
            if (in_array($tokens[$next], ['sang', 'thành', 'chuyển qua'], true)) {
                return $next;
            }
        }

        return -1;
    }

    /** CHỨC NĂNG: Chỉ bỏ dấu từ điển khi câu không dấu. INPUT: Chữ thường. OUTPUT: Cụm từ và dấu ngắt. */
    private function tokens(string $text): array
    {
        $dictionary = $this->phrases;
        if (! preg_match('/(?![a-z])[\pL\pM]/u', $text)) {
            $dictionary = array_combine(array_map(Str::ascii(...), array_keys($dictionary)), array_values($dictionary));
        }
        preg_match_all('/#[\pL\d]+|[\pL\d]+|[,.;!?\/\n]/u', $text, $matches);
        $words = $matches[0];
        $tokens = [];
        for ($i = 0; $i < count($words); $i++) {
            for ($size = min(3, count($words) - $i); $size > 0; $size--) {
                $phrase = implode(' ', array_slice($words, $i, $size));
                if (isset($dictionary[$phrase])) {
                    $tokens[] = $dictionary[$phrase];
                    $i += $size - 1;
                    continue 2;
                }
            }
            // Tên riêng và từ lạ không phải màu, kể cả khi trùng từ điển không dấu.
            $tokens[] = str_starts_with($words[$i], '#') ? $words[$i] : '';
        }

        return $tokens;
    }

    /** CHỨC NĂNG: Pha trắng hoặc đen. INPUT: Mã gốc và sắc độ. OUTPUT: Mã sau pha. */
    private function shade(string $hex, string $shade): string
    {
        return match ($shade) {
            'đậm' => $this->metrics->blend($hex, '#000000', 0.25),
            'pastel' => $this->metrics->blend($hex, '#FFFFFF', 0.6),
            default => $this->metrics->blend($hex, '#FFFFFF', 0.35),
        };
    }
}
