<?php

namespace Modules\VisualStyle\DTOs;

use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa ý màu chung cho từ khóa, AI và nhân viên.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct() / fromArray(): đóng gói và lọc dữ liệu đầu vào.
 * - cleanString(): giới hạn tên và câu hỏi.
 * - hex() / isEmpty() / toArray(): tra màu, kiểm tra và xuất dữ liệu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu màu thô và nguồn xác định từ nơi gọi.
 * - OUTPUT: Vai trò, màu cần tránh và câu hỏi đã chuẩn hóa.
 * =====================================================================
 */
final readonly class VisualColorIntentDto
{
    public const ROLES = ['background', 'text', 'primary', 'secondary', 'accent'];

    /**
     * CHỨC NĂNG: Giữ ý màu bất biến. INPUT: Các danh sách sạch và nguồn. OUTPUT: DTO.
     * @param list<array{role:string,hex:string,name:?string}> $roles
     * @param list<array{hex:string,name:?string,role:?string}> $avoid
     * @param list<string> $questions
     */
    private function __construct(
        public array $roles,
        public array $avoid,
        public array $questions,
        public string $source,
    ) {}

    /** CHỨC NĂNG: Giữ lựa chọn cuối theo vai trò, ưu tiên màu đã chọn. INPUT: Mảng thô, nguồn. OUTPUT: DTO. */
    public static function fromArray(array $raw, string $source): self
    {
        $metrics = new VisualColorMetrics();
        $roles = $avoid = $questions = [];
        foreach (['roles', 'avoid'] as $key) {
            foreach ((array) ($raw[$key] ?? []) as $item) {
                if (! is_array($item) || ! ($hex = $metrics->normalizeHex($item['hex'] ?? null))) {
                    continue;
                }
                $role = $item['role'] ?? null;
                if (! in_array($role, self::ROLES, true) && ! ($key === 'avoid' && $role === null)) {
                    continue;
                }
                $name = self::cleanString($item['name'] ?? null, 40);
                if ($key === 'roles') {
                    $id = $role === 'accent' ? 'accent_'.count($roles) : $role;
                    unset($roles[$id]);
                    $roles[$id] = compact('role', 'hex', 'name');
                    continue;
                }

                foreach ($roles as $chosen) {
                    if ($chosen['hex'] === $hex && ($role === null || $role === $chosen['role'])) {
                        continue 2;
                    }
                }
                $avoid[] = compact('hex', 'name', 'role');
                if (count($avoid) === 8) {
                    break;
                }
            }
            $roles = array_values(array_slice($roles, -8));
        }
        foreach ((array) ($raw['questions'] ?? []) as $question) {
            $question = self::cleanString($question, 200);
            if ($question !== null) {
                $questions[] = $question;
                if (count($questions) === 5) {
                    break;
                }
            }
        }

        return new self($roles, $avoid, $questions, in_array($source, ['staff', 'ai'], true) ? $source : 'keywords');
    }

    /** CHỨC NĂNG: Cắt chuỗi theo ký tự. INPUT: Giá trị, độ dài. OUTPUT: Chuỗi hoặc null. */
    private static function cleanString(mixed $value, int $limit): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $limit) : null;
    }

    /** CHỨC NĂNG: Tra mã màu đầu tiên. INPUT: Vai trò. OUTPUT: Mã chuẩn hoặc null. */
    public function hex(string $role): ?string
    {
        foreach ($this->roles as $item) {
            if ($item['role'] === $role) {
                return $item['hex'];
            }
        }

        return null;
    }

    /** CHỨC NĂNG: Kiểm tra đã có chỉ định màu chưa. INPUT: Không. OUTPUT: Đúng nếu chỉ có thể có câu hỏi. */
    public function isEmpty(): bool
    {
        return $this->roles === [] && $this->avoid === [];
    }

    /** CHỨC NĂNG: Xuất dữ liệu. INPUT: Không. OUTPUT: Mảng dùng cho JSON. */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
