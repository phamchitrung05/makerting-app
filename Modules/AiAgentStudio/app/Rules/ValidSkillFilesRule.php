<?php

namespace Modules\AiAgentStudio\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra hợp lệ bản đồ tài liệu đính kèm `files_json`
 * cho AI Agent Skill (khớp giới hạn của `Laravel\Ai\Tools\LoadSkill`).
 * =====================================================================
 *
 * Quy tắc áp dụng:
 * - Tối đa `MAX_FILES` (20) file mỗi Skill.
 * - Key phải là đường dẫn tương đối kiểu POSIX an toàn (vd: `references/a.md`),
 *   không rỗng, không khoảng trắng thừa, không `/`, `\`, `..`, `.` hay `//`.
 * - Giá trị phải là chuỗi UTF-8 hợp lệ và dung lượng `<= MAX_BYTES` (256 KB).
 * =====================================================================
 */
class ValidSkillFilesRule implements ValidationRule
{
    public const MAX_FILES = 20;

    /** Giới hạn dung lượng byte khớp `Laravel\Ai\Tools\LoadSkill::MAX_BYTES`. */
    public const MAX_BYTES = 256 * 1024;

    public const MAX_PATH_LENGTH = 200;

    /**
     * CHỨC NĂNG: Kiểm tra toàn bộ cặp `path => content` trong `files_json`.
     * INPUT: string $attribute, mixed $value, Closure $fail. OUTPUT: void.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        if (count($value) > self::MAX_FILES) {
            $fail('Mỗi Skill chỉ được đính kèm tối đa ' . self::MAX_FILES . ' file tài liệu.');

            return;
        }

        foreach ($value as $path => $content) {
            if (! is_string($path) || $path === '' || trim($path) !== $path) {
                $fail('Đường dẫn file đính kèm phải là chuỗi tương đối không rỗng (vd: references/guide.md).');

                return;
            }

            if (strlen($path) > self::MAX_PATH_LENGTH || ! $this->isValidRelativePath($path)) {
                $fail("Đường dẫn file \"{$path}\" không hợp lệ (chỉ dùng đường dẫn tương đối dạng references/file.md, không chứa \"..\", \"\\\\\" hay bắt đầu bằng \"/\").");

                return;
            }

            if (! is_string($content)) {
                $fail("Nội dung file \"{$path}\" phải là chuỗi văn bản.");

                return;
            }

            if (! mb_check_encoding($content, 'UTF-8')) {
                $fail("Nội dung file \"{$path}\" phải là văn bản UTF-8 hợp lệ.");

                return;
            }

            if (strlen($content) > self::MAX_BYTES) {
                $maxKb = (int) (self::MAX_BYTES / 1024);
                $fail("File \"{$path}\" vượt quá giới hạn {$maxKb} KB.");

                return;
            }
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra đường dẫn tương đối POSIX an toàn, không traversal.
     * INPUT: string $path. OUTPUT: bool.
     */
    private function isValidRelativePath(string $path): bool
    {
        if (! preg_match('/^[a-zA-Z0-9._-]+(?:\/[a-zA-Z0-9._-]+)*$/', $path)) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
