<?php

namespace Modules\WritingStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu trích xuất văn bản mẫu từ URL hoặc tệp.
 * =====================================================================
 *
 * Hỗ trợ endpoint `POST /api/v1/admin/writing-style/samples/extract`:
 * người dùng gửi đúng 1 nguồn (`url` công khai hoặc `file` `.txt`/`.md`/`.docx`)
 * để xem trước văn bản sạch và số từ trước khi chạy AI Agent giải mã DNA.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON (`url`) hoặc multipart/form-data (`file`).
 * - OUTPUT: Mảng dữ liệu đã validate hoặc 422 ValidationException.
 * =====================================================================
 */
class ExtractSampleRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi tiếp sau khi route middleware kiểm tra quyền.
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Luật validate cho URL hoặc tệp tải lên theo cấu hình module.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = max(1, (int) ceil(((int) config('writingstyle.samples.max_file_bytes', 2 * 1024 * 1024)) / 1024));
        $extensions = implode(',', (array) config('writingstyle.samples.allowed_extensions', ['txt', 'md', 'markdown', 'docx']));

        return [
            'url'  => ['nullable', 'url', 'max:500'],
            'file' => ['nullable', 'file', "max:{$maxKb}", "mimes:{$extensions}"],
        ];
    }

    /**
     * CHỨC NĂNG: Bảo đảm người dùng gửi ít nhất 1 trong 2 nguồn (`url` hoặc `file`) và không gửi lẫn cả hai.
     * INPUT: không. OUTPUT: array<int, callable>. SIDE EFFECT: không.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $hasUrl = $this->filled('url');
                $hasFile = $this->hasFile('file');

                if (! $hasUrl && ! $hasFile) {
                    $validator->errors()->add('url', 'Vui lòng cung cấp đường dẫn URL hoặc chọn tệp bài mẫu để trích xuất.');
                } elseif ($hasUrl && $hasFile) {
                    $validator->errors()->add('file', 'Mỗi lượt trích xuất chỉ chọn URL hoặc tệp tải lên, không gửi đồng thời cả hai.');
                }
            },
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho Frontend.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'url.url'    => 'Đường dẫn URL bài viết mẫu không đúng định dạng.',
            'file.mimes' => 'Chỉ hỗ trợ tệp định dạng .docx, .txt, .md hoặc .markdown.',
            'file.max'   => 'Dung lượng tệp vượt quá giới hạn cho phép.',
        ];
    }
}
