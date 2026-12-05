<?php

namespace Modules\WritingStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Http\Requests\ExtractSampleRequest;
use Modules\WritingStyle\Services\LinguisticMetricsCalculator;
use Modules\WritingStyle\Services\TextIngestionService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller trích xuất văn bản sạch từ URL (chống SSRF)
 * hoặc tệp (`.txt`/`.md`/`.docx`) để Frontend xem trước ngay.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ExtractSampleRequest (`url` hoặc `file`).
 * - OUTPUT: 200 BaseResponse::success gồm `{ source_type, source_label, source_url, raw_content, word_count, metrics }`.
 * =====================================================================
 */
class WritingSampleExtractController extends Controller
{
    public function __construct(
        protected readonly TextIngestionService $ingestion,
        protected readonly LinguisticMetricsCalculator $metrics,
    ) {}

    /**
     * =====================================================================
     * POST /api/v1/admin/writing-style/samples/extract
     * =====================================================================
     * CHỨC NĂNG: Trích xuất nội dung bài viết mẫu từ URL hoặc tệp tải lên.
     * INPUT: ExtractSampleRequest $request.
     * OUTPUT: JsonResponse 200 BaseResponse::success.
     * EXCEPTION: ValidationException (422) khi URL bị chặn SSRF hoặc tệp rỗng/sai định dạng.
     * =====================================================================
     */
    public function store(ExtractSampleRequest $request): JsonResponse
    {
        if ($request->hasFile('file')) {
            $extracted = $this->ingestion->extractFromUploadedFile($request->file('file'));
            $text = $extracted['text'];

            return BaseResponse::success([
                'source_type'  => SampleSourceType::File->value,
                'source_label' => $extracted['title'],
                'source_url'   => null,
                'raw_content'  => $text,
                'word_count'   => $extracted['word_count'],
                'metrics'      => $this->metrics->analyzeSample($text),
            ], 'Trích xuất văn bản từ tệp thành công');
        }

        $extracted = $this->ingestion->extractFromUrl((string) $request->validated('url'));
        $text = $extracted['text'];

        return BaseResponse::success([
            'source_type'  => SampleSourceType::Url->value,
            'source_label' => $extracted['title'] ?? $extracted['final_url'],
            'source_url'   => $extracted['final_url'],
            'raw_content'  => $text,
            'word_count'   => $extracted['word_count'],
            'metrics'      => $this->metrics->analyzeSample($text),
        ], 'Trích xuất văn bản từ URL thành công');
    }
}
