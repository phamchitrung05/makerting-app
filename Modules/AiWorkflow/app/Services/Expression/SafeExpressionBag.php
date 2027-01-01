<?php

namespace Modules\AiWorkflow\Services\Expression;

use AllowDynamicProperties;
use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Túi dữ liệu thuần hỗ trợ thuộc tính và chỉ mục (`SafeExpressionBag`)
 * cho `SafeExpressionEvaluator`.
 * =====================================================================
 *
 * Trả về `null` an toàn khi biểu thức đọc một khóa chưa tồn tại trên `slots`,
 * `state` hoặc `contact` (tránh lỗi `Undefined property` hoặc `non-object` khi
 * mảng gốc đang rỗng). Mọi lời gọi method từ biểu thức bị evaluator chặn.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __get(), __isset(): đọc thuộc tính an toàn.
 * - offsetExists(), offsetGet(), offsetSet(), offsetUnset(): truy cập chỉ mục.
 * - count(), getIterator(), toArray(): đếm, duyệt và lấy dữ liệu thuần.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): khóa/giá trị đã làm sạch → dữ liệu hoặc null.
 * =====================================================================
 */
#[AllowDynamicProperties]
final class SafeExpressionBag implements ArrayAccess, Countable, IteratorAggregate
{
    /** INPUT: Tên thuộc tính chưa có. OUTPUT: null, không phát sinh cảnh báo. */
    public function __get(string $name): mixed
    {
        return null;
    }

    /** INPUT: Tên thuộc tính. OUTPUT: Có giá trị khác null hay không. */
    public function __isset(string $name): bool
    {
        return property_exists($this, $name) && $this->{$name} !== null;
    }

    /** INPUT: Khóa chỉ mục. OUTPUT: Có giá trị khác null hay không. */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->{(string) $offset});
    }

    /** INPUT: Khóa chỉ mục. OUTPUT: Giá trị hoặc null khi khóa chưa có. */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->{(string) $offset} ?? null;
    }

    /** INPUT: Khóa và giá trị đã làm sạch. OUTPUT: void; SIDE EFFECT: cập nhật túi dữ liệu. */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $items = $this->toArray();
            $items[] = $value;
            $offset = array_key_last($items);
        }
        $this->{(string) $offset} = $value;
    }

    /** INPUT: Khóa chỉ mục. OUTPUT: void; SIDE EFFECT: bỏ khóa khỏi túi dữ liệu. */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->{(string) $offset});
    }

    /** INPUT: Không có. OUTPUT: Số khóa trong túi dữ liệu. */
    public function count(): int
    {
        return count($this->toArray());
    }

    /** INPUT: Không có. OUTPUT: Bộ duyệt các khóa và giá trị. */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->toArray());
    }

    /** INPUT: Không có. OUTPUT: Mảng khóa/giá trị, không chứa metadata nội bộ. */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
