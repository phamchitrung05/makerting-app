<?php

namespace Modules\AiWorkflow\Services\Expression;

use InvalidArgumentException;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ đánh giá biểu thức điều kiện an toàn cho `Condition Node`
 * bọc trên `symfony/expression-language` (tuyệt đối không dùng `eval()`).
 * =====================================================================
 *
 * Bảo mật:
 * - Chỉ truyền dữ liệu thuần (`scalar` / `array`), loại bỏ mọi object PHP.
 * - Chặn cú pháp gọi method/thuộc tính object (`->`, `::`), `new`, `constant(`,
 *   `enum(`, dấu nháy ngược backtick.
 * - Whitelist đúng các hàm thuần tiện ích: `in_array`, `strtolower`, `count`,
 *   `strlen`, `str_contains`, `is_empty`.
 * =====================================================================
 */
class SafeExpressionEvaluator
{
    public const ALLOWED_ROOT_VARS = ['slots', 'state', 'contact', 'message'];

    private const FORBIDDEN_PATTERNS = [
        '/->/'               => 'Không cho phép gọi phương thức object (`->`).',
        '/::/'               => 'Không cho phép truy cập static (`::`).',
        '/`/'                => 'Không cho phép ký tự backtick.',
        '/\bnew\s+[A-Za-z_]/i' => 'Không cho phép khởi tạo đối tượng (`new`).',
        '/\bconstant\s*\(/i' => 'Không cho phép gọi hàm `constant()`.',
        '/\benum\s*\(/i'     => 'Không cho phép gọi hàm `enum()`.',
    ];

    private ExpressionLanguage $language;

    public function __construct()
    {
        $this->language = new ExpressionLanguage();
        $this->registerSafeFunctions();
    }

    /**
     * Kiểm tra cú pháp biểu thức; trả `null` nếu hợp lệ hoặc chuỗi thông báo lỗi.
     *
     * @param  list<string>|null  $allowedNames
     */
    public function validate(string $expression, ?array $allowedNames = null): ?string
    {
        $clean = trim($expression);
        if ($clean === '') {
            return 'Biểu thức điều kiện không được để trống.';
        }

        if (mb_strlen($clean) > 500) {
            return 'Biểu thức điều kiện quá dài (tối đa 500 ký tự).';
        }

        foreach (self::FORBIDDEN_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $clean) === 1) {
                return $reason;
            }
        }

        try {
            $this->language->parse($clean, $allowedNames ?? self::ALLOWED_ROOT_VARS);
        } catch (SyntaxError $e) {
            return 'Cú pháp biểu thức không hợp lệ: ' . $e->getMessage();
        }

        return null;
    }

    /**
     * Đánh giá biểu thức trên dữ liệu thuần (đã làm sạch object).
     *
     * @param  array<string, mixed>  $variables
     *
     * @throws InvalidArgumentException
     */
    public function evaluate(string $expression, array $variables = []): mixed
    {
        $error = $this->validate($expression);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $safeContext = [];
        foreach (self::ALLOWED_ROOT_VARS as $root) {
            $raw = $variables[$root] ?? ($root === 'message' ? '' : []);
            $safeContext[$root] = ($root !== 'message' && $raw === [])
                ? new SafeExpressionBag()
                : $this->sanitizeValue($raw);
        }

        return $this->language->evaluate(trim($expression), $safeContext);
    }

    /**
     * Đánh giá biểu thức điều kiện và ép về boolean.
     *
     * @param  array<string, mixed>  $variables
     */
    public function evaluateBoolean(string $expression, array $variables = []): bool
    {
        return (bool) $this->evaluate($expression, $variables);
    }

    /**
     * Loại bỏ toàn bộ object/resource thật ra khỏi dữ liệu truyền vào ExpressionLanguage,
     * đồng thời chuyển mảng kết hợp (associative array) thành `stdClass` thuần
     * (không có method) để hỗ trợ cú pháp chấm `state.price`, `slots.qty`.
     */
    private function sanitizeValue(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            if ($value === [] || array_is_list($value)) {
                return array_map(fn (mixed $item): mixed => $this->sanitizeValue($item), $value);
            }

            $obj = new SafeExpressionBag();
            foreach ($value as $k => $v) {
                $obj->{(string) $k} = $this->sanitizeValue($v);
            }

            return $obj;
        }

        return null;
    }

    private function registerSafeFunctions(): void
    {
        $this->language->addFunction(new ExpressionFunction(
            'in_array',
            static fn ($needle, $haystack): string => sprintf('in_array(%s, (array) %s, false)', $needle, $haystack),
            static fn (array $args, mixed $needle, mixed $haystack): bool => is_array($haystack) && in_array($needle, $haystack, false),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'strtolower',
            static fn ($str): string => sprintf('mb_strtolower((string) %s)', $str),
            static fn (array $args, mixed $str): string => mb_strtolower((string) $str),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'count',
            static fn ($val): string => sprintf('is_array(%s) ? count(%s) : 0', $val, $val),
            static fn (array $args, mixed $val): int => is_array($val) ? count($val) : 0,
        ));

        $this->language->addFunction(new ExpressionFunction(
            'strlen',
            static fn ($str): string => sprintf('mb_strlen((string) %s)', $str),
            static fn (array $args, mixed $str): int => mb_strlen((string) $str),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'str_contains',
            static fn ($haystack, $needle): string => sprintf('str_contains(mb_strtolower((string) %s), mb_strtolower((string) %s))', $haystack, $needle),
            static fn (array $args, mixed $haystack, mixed $needle): bool => str_contains(mb_strtolower((string) $haystack), mb_strtolower((string) $needle)),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'is_empty',
            static fn ($val): string => sprintf('(%s === null || %s === "" || %s === [] || (\is_object(%s) && get_object_vars(%s) === []))', $val, $val, $val, $val, $val),
            static fn (array $args, mixed $val): bool => $val === null || $val === '' || $val === [] || (is_object($val) && get_object_vars($val) === []),
        ));
    }
}
