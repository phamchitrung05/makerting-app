<?php

namespace Modules\AiWorkflow\Services\Expression;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node\BinaryNode;
use Symfony\Component\ExpressionLanguage\Node\FunctionNode;
use Symfony\Component\ExpressionLanguage\Node\GetAttrNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ đánh giá biểu thức điều kiện an toàn cho `Condition Node`
 * bọc trên `symfony/expression-language` (tuyệt đối không dùng `eval()`).
 * =====================================================================
 *
 * Bảo mật:
 * - Chỉ truyền dữ liệu thuần (`scalar` / `array`), loại bỏ mọi object PHP.
 * - Parser chỉ biết sáu hàm thuần; AST chặn method, toán tử range và regex.
 * - Whitelist đúng các hàm thuần tiện ích: `in_array`, `strtolower`, `count`,
 *   `strlen`, `str_contains`, `is_empty`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), registerSafeFunctions(): tạo bộ ngôn ngữ chỉ có hàm cho phép.
 * - validate(), validateNodes(): kiểm tra cú pháp và toàn bộ AST.
 * - evaluate(), evaluateBoolean(): đánh giá trên ngữ cảnh đã làm sạch.
 * - sanitizeValue(): loại bỏ object/resource, bọc mảng kết hợp.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): biểu thức và dữ liệu → kết quả hoặc lỗi kiểm định.
 * =====================================================================
 */
class SafeExpressionEvaluator
{
    public const ALLOWED_ROOT_VARS = ['slots', 'state', 'contact', 'message'];

    private const ALLOWED_FUNCTIONS = ['in_array', 'strtolower', 'count', 'strlen', 'str_contains', 'is_empty'];

    private ExpressionLanguage $language;

    /** INPUT: Không có. OUTPUT: Ngôn ngữ chỉ đăng ký sáu hàm thuần được phép. */
    public function __construct()
    {
        /**
         * CHỨC NĂNG FILE: Tắt hàm mặc định của Symfony trước khi đăng ký whitelist.
         * CÁC HÀM/METHOD TRONG FILE: registerFunctions().
         * INPUT/OUTPUT CỦA CLASS (tổng thể): không có → ngôn ngữ chưa đăng ký hàm.
         */
        $this->language = new class extends ExpressionLanguage
        {
            /** INPUT: Không có. OUTPUT: void; không đăng ký constant, enum hay hàm mặc định khác. */
            protected function registerFunctions(): void {}
        };
        $this->registerSafeFunctions();
    }

    /**
     * Kiểm tra cú pháp biểu thức; trả `null` nếu hợp lệ hoặc chuỗi thông báo lỗi.
     * INPUT: Biểu thức và tên biến cho phép. OUTPUT: null hoặc thông báo lỗi.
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

        try {
            $parsed = $this->language->parse($clean, $allowedNames ?? self::ALLOWED_ROOT_VARS);

            return $this->validateNodes($parsed->getNodes());
        } catch (SyntaxError $e) {
            return 'Cú pháp biểu thức không hợp lệ: ' . $e->getMessage();
        }
    }

    /** INPUT: Node AST. OUTPUT: Lỗi đầu tiên hoặc null; kiểm tra cả các nhánh không được thực thi. */
    private function validateNodes(Node $node): ?string
    {
        if ($node instanceof GetAttrNode && $node->attributes['type'] === GetAttrNode::METHOD_CALL) {
            return 'Không cho phép gọi phương thức object.';
        }
        if ($node instanceof BinaryNode && in_array($node->attributes['operator'], ['..', 'matches'], true)) {
            return 'Không cho phép toán tử tạo dãy hoặc so khớp biểu thức chính quy.';
        }
        if ($node instanceof FunctionNode && ! in_array($node->attributes['name'], self::ALLOWED_FUNCTIONS, true)) {
            return 'Hàm trong biểu thức không thuộc danh sách cho phép.';
        }

        foreach ($node->nodes as $child) {
            $error = $this->validateNodes($child);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * Đánh giá biểu thức trên dữ liệu thuần (đã làm sạch object).
     * INPUT: Biểu thức và ngữ cảnh. OUTPUT: Kết quả; null khi truy cập thuộc tính/chỉ mục không hợp lệ.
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

        try {
            return $this->language->evaluate(trim($expression), $safeContext);
        } catch (RuntimeException $e) {
            // Không biến null thành object giả: phép so sánh state.missing == null vẫn đúng.
            if (str_starts_with($e->getMessage(), 'Unable to get property')
                || str_starts_with($e->getMessage(), 'Unable to get an item')) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Đánh giá biểu thức điều kiện và ép về boolean.
     * INPUT: Biểu thức và ngữ cảnh. OUTPUT: bool hoặc lỗi từ evaluate().
     *
     * @param  array<string, mixed>  $variables
     */
    public function evaluateBoolean(string $expression, array $variables = []): bool
    {
        return (bool) $this->evaluate($expression, $variables);
    }

    /**
     * Loại bỏ toàn bộ object/resource thật ra khỏi dữ liệu truyền vào ExpressionLanguage,
     * đồng thời bọc mảng kết hợp thành SafeExpressionBag để hỗ trợ dấu chấm và chỉ mục; giữ nguyên list rỗng.
     * INPUT: Giá trị thô. OUTPUT: Scalar, list, túi dữ liệu an toàn hoặc null.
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

    /** INPUT: Không có. OUTPUT: void; SIDE EFFECT: đăng ký sáu hàm chịu được null, list và túi dữ liệu. */
    private function registerSafeFunctions(): void
    {
        $this->language->addFunction(new ExpressionFunction(
            'in_array',
            static fn ($needle, $haystack): string => sprintf('in_array(%s, (array) %s, false)', $needle, $haystack),
            static fn (array $args, mixed $needle, mixed $haystack): bool => in_array($needle, $haystack instanceof SafeExpressionBag ? $haystack->toArray() : (is_array($haystack) ? $haystack : []), false),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'strtolower',
            static fn ($str): string => sprintf('mb_strtolower(is_scalar(%1$s) ? (string) %1$s : "")', $str),
            static fn (array $args, mixed $str): string => mb_strtolower(is_scalar($str) ? (string) $str : ''),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'count',
            static fn ($val): string => sprintf('((is_array(%1$s) || %1$s instanceof \\%2$s) ? count(%1$s) : 0)', $val, SafeExpressionBag::class),
            static fn (array $args, mixed $val): int => is_array($val) || $val instanceof SafeExpressionBag ? count($val) : 0,
        ));

        $this->language->addFunction(new ExpressionFunction(
            'strlen',
            static fn ($str): string => sprintf('mb_strlen(is_scalar(%1$s) ? (string) %1$s : "")', $str),
            static fn (array $args, mixed $str): int => mb_strlen(is_scalar($str) ? (string) $str : ''),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'str_contains',
            static fn ($haystack, $needle): string => sprintf('str_contains(mb_strtolower(is_scalar(%1$s) ? (string) %1$s : ""), mb_strtolower(is_scalar(%2$s) ? (string) %2$s : ""))', $haystack, $needle),
            static fn (array $args, mixed $haystack, mixed $needle): bool => str_contains(mb_strtolower(is_scalar($haystack) ? (string) $haystack : ''), mb_strtolower(is_scalar($needle) ? (string) $needle : '')),
        ));

        $this->language->addFunction(new ExpressionFunction(
            'is_empty',
            static fn ($val): string => sprintf('(%1$s === null || %1$s === "" || %1$s === [] || (%1$s instanceof \\%2$s && count(%1$s) === 0))', $val, SafeExpressionBag::class),
            static fn (array $args, mixed $val): bool => $val === null || $val === '' || $val === [] || ($val instanceof SafeExpressionBag && count($val) === 0),
        ));
    }
}
