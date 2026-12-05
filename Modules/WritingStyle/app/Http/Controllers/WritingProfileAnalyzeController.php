<?php

namespace Modules\WritingStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CoreAi\Models\AiModel;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\WritingStyle\Adapters\WritingProfileAnalyzeTaskCenterAdapter;
use Modules\WritingStyle\Enums\SampleSourceType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Http\Requests\AnalyzeWritingSamplesRequest;
use Modules\WritingStyle\Http\Resources\WritingProfileResource;
use Modules\WritingStyle\Jobs\AnalyzeWritingProfileJob;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\TextIngestionService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Endpoint đẩy Job giải mã 7 DNA văn phong (202) & poll kết quả.
 * =====================================================================
 *
 * Cung cấp 2 API bất đồng bộ qua queue `ai-agent` & TaskCenter:
 * - POST /api/v1/admin/writing-style/profiles/analyze            -> 202 Accepted
 * - GET  /api/v1/admin/writing-style/profiles/analyses/{taskRun} -> 200 OK | 404
 *
 * Hỗ trợ 2 chế độ:
 * - Stateless (`writing_profile_id = null`): không tạo bản ghi rác trong
 *   `writing_profiles` trước khi người dùng duyệt & bấm Lưu hồ sơ.
 * - Bound (`writing_profile_id` có sẵn): tái giải mã trên hồ sơ đã lưu kèm
 *   khóa chống trùng job (`last_task_run_id`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AnalyzeWritingSamplesRequest hoặc UUID taskRun.
 * - OUTPUT: 202 BaseResponse::accepted hoặc 200 BaseResponse::success.
 * =====================================================================
 */
class WritingProfileAnalyzeController extends Controller
{
    public function __construct(
        protected readonly TaskTrackerContract $tracker,
        protected readonly TextIngestionService $ingestion,
    ) {}

    /**
     * =====================================================================
     * POST /api/v1/admin/writing-style/profiles/analyze
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa 1–5 bài mẫu, tạo SystemTaskRun & đẩy AnalyzeWritingProfileJob.
     * INPUT: AnalyzeWritingSamplesRequest $request.
     * OUTPUT: JsonResponse 202 BaseResponse::accepted.
     * EXCEPTION: ValidationException (422) nếu hồ sơ archived/analyzing hoặc model/mẫu lỗi.
     * =====================================================================
     */
    public function store(AnalyzeWritingSamplesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()?->id;
        $profileId = isset($data['writing_profile_id']) ? (int) $data['writing_profile_id'] : null;

        $selectedModel = null;
        if (! empty($data['ai_model_id'])) {
            $selectedModel = AiModel::query()
                ->with('provider:id,key,name')
                ->usable()
                ->withCapability(AiModel::CAP_TEXT_GENERATION)
                ->find((int) $data['ai_model_id']);

            if ($selectedModel === null) {
                throw ValidationException::withMessages([
                    'ai_model_id' => ['Model AI được chọn hiện không khả dụng hoặc chưa bật sinh văn bản.'],
                ]);
            }
        }

        $serializedSamples = [];
        if (! empty($data['samples']) && is_array($data['samples'])) {
            $preparedSamples = $this->prepareRawSamples($request, $data['samples']);
            $ingested = $this->ingestion->ingestMany($preparedSamples);
            $serializedSamples = array_map(
                static fn ($dto): array => $dto->toArray(),
                $ingested['samples'],
            );
        }

        $result = DB::transaction(function () use ($data, $profileId, $userId, $selectedModel, $serializedSamples): array {
            $profile = null;

            if ($profileId !== null) {
                /** @var WritingProfile $profile */
                $profile = WritingProfile::query()->whereKey($profileId)->lockForUpdate()->firstOrFail();

                if ($profile->status === WritingProfileStatus::Archived->value) {
                    throw ValidationException::withMessages([
                        'writing_profile_id' => ['Không thể giải mã lại hồ sơ Writing Profile đang lưu trữ.'],
                    ]);
                }

                if ($profile->status === WritingProfileStatus::Analyzing->value) {
                    throw ValidationException::withMessages([
                        'writing_profile_id' => ['Hồ sơ Writing Profile đang trong tiến trình giải mã DNA. Vui lòng chờ hoàn tất.'],
                    ]);
                }

                if ($serializedSamples === [] && $profile->samples()->doesntExist()) {
                    throw ValidationException::withMessages([
                        'samples' => ['Hồ sơ chưa có bài viết mẫu nào. Vui lòng nạp ít nhất 1 bài mẫu để phân tích.'],
                    ]);
                }

                $updates = [
                    'status'             => WritingProfileStatus::Analyzing->value,
                    'last_error_code'    => null,
                    'last_error_message' => null,
                    'updated_by'         => $userId,
                ];

                if (! empty(trim((string) ($data['name'] ?? '')))) {
                    $updates['name'] = trim((string) $data['name']);
                }
                if (! empty($data['content_type'])) {
                    $updates['content_type'] = $data['content_type'];
                }
                if (array_key_exists('objective', $data)) {
                    $updates['objective'] = $data['objective'];
                }
                if (! empty($data['language'])) {
                    $updates['language'] = $data['language'];
                }

                $profile->fill($updates)->save();
            }

            $titleName = $profile?->name
                ?: (trim((string) ($data['name'] ?? '')) ?: ($serializedSamples[0]['source_label'] ?? 'Hồ sơ mới'));

            $title = app(TaskRunAdapterRegistry::class)->formatTitle(
                WritingProfileAnalyzeTaskCenterAdapter::MODULE,
                WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE,
                ['name' => $titleName],
            ) ?? ('Giải mã DNA văn phong — ' . Str::limit($titleName, 90, ''));

            $taskRun = $this->tracker->create(new CreateTaskRunDto(
                dedupeKey: sprintf('ws-analyze:%s:%s', $profile?->id ?? 'draft', Str::uuid()->toString()),
                module: WritingProfileAnalyzeTaskCenterAdapter::MODULE,
                taskType: WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE,
                title: $title,
                channelGroupId: isset($data['channel_group_id']) ? (string) $data['channel_group_id'] : null,
                taskableType: $profile !== null ? WritingProfile::class : null,
                taskableId: $profile !== null ? (string) $profile->id : null,
                initiatedBy: $userId,
                meta: array_filter([
                    'writing_profile_id' => $profile?->id,
                    'name'               => $titleName,
                    'sample_count'       => $serializedSamples !== [] ? count($serializedSamples) : ($profile?->samples()->count() ?? 0),
                ], static fn ($v): bool => $v !== null),
            ));

            if ($profile !== null) {
                $profileMeta = is_array($profile->analysis_meta_json) ? $profile->analysis_meta_json : [];
                $profileMeta['last_task_run_id'] = $taskRun->id;
                $profile->forceFill(['analysis_meta_json' => $profileMeta])->save();
            }

            $jobOptions = array_filter([
                'name'                  => $data['name'] ?? $profile?->name,
                'content_type'          => $data['content_type'] ?? $profile?->content_type,
                'objective'             => $data['objective'] ?? $profile?->objective,
                'language'              => $data['language'] ?? $profile?->language,
                'channel_group_id'      => $data['channel_group_id'] ?? null,
                'user_id'               => $userId,
                'override_provider_key' => $selectedModel?->provider?->key,
                'override_model_id'     => $selectedModel?->remote_model_id,
            ], static fn ($v): bool => $v !== null && $v !== '');

            AnalyzeWritingProfileJob::dispatch(
                writingProfileId: $profile?->id,
                taskRunId:        $taskRun->id,
                rawSamples:       $serializedSamples,
                options:          $jobOptions,
            );

            return [
                'profile' => $profile?->fresh(['samples', 'categories', 'tags']),
                'taskRun' => $taskRun,
            ];
        });

        /** @var ?WritingProfile $profile */
        $profile = $result['profile'];
        /** @var SystemTaskRun $taskRun */
        $taskRun = $result['taskRun'];

        $payload = [
            'task_run_id' => $taskRun->id,
            'status'      => $profile !== null ? $profile->status : $taskRun->status,
        ];

        if ($profile !== null) {
            $payload['writing_profile_id'] = $profile->id;
            $payload['profile'] = (new WritingProfileResource($profile))->resolve($request);
        }

        return BaseResponse::accepted($payload, 'Đã tiếp nhận yêu cầu giải mã DNA văn phong');
    }

    /**
     * =====================================================================
     * GET /api/v1/admin/writing-style/profiles/analyses/{taskRun}
     * =====================================================================
     * CHỨC NĂNG: Poll tiến độ & kết quả giải mã 7 DNA từ SystemTaskRun.
     * INPUT: string $taskRun (UUID). OUTPUT: JsonResponse 200 | 404.
     * =====================================================================
     */
    public function show(string $taskRun): JsonResponse
    {
        $run = SystemTaskRun::query()
            ->whereKey($taskRun)
            ->where('module', WritingProfileAnalyzeTaskCenterAdapter::MODULE)
            ->where('task_type', WritingProfileAnalyzeTaskCenterAdapter::TASK_TYPE)
            ->first();

        if ($run === null) {
            return BaseResponse::error('Không tìm thấy phiên giải mã DNA văn phong.', 404);
        }

        $meta = is_array($run->meta_json) ? $run->meta_json : [];

        return BaseResponse::success([
            'task_run_id'            => $run->id,
            'status'                 => $run->status,
            'progress'               => (int) $run->progress,
            'writing_profile_id'     => isset($meta['writing_profile_id']) ? (int) $meta['writing_profile_id'] : null,
            'dna_json'               => is_array($meta['dna_json'] ?? null) ? $meta['dna_json'] : null,
            'metrics_json'           => is_array($meta['metrics_json'] ?? null) ? $meta['metrics_json'] : null,
            'samples'                => is_array($meta['samples'] ?? null) ? $meta['samples'] : [],
            'compiled_system_prompt' => $meta['compiled_system_prompt'] ?? null,
            'warnings'               => is_array($meta['warnings'] ?? null) ? $meta['warnings'] : [],
            'analysis_meta_json'     => is_array($meta['analysis_meta_json'] ?? null) ? $meta['analysis_meta_json'] : null,
            'error_code'             => $run->error_code,
            'error_message'          => $run->error_message,
            'completed_at'           => $run->completed_at?->toIso8601String(),
        ], 'Lấy trạng thái giải mã DNA văn phong thành công');
    }

    /**
     * CHỨC NĂNG: Giải nén các phần tử có file upload thành plaintext trước khi đưa vào Queue Job.
     *
     * @param  array<int, array<string, mixed>>  $rawSamples
     * @return array<int, array<string, mixed>>
     */
    protected function prepareRawSamples(AnalyzeWritingSamplesRequest $request, array $rawSamples): array
    {
        $prepared = [];

        foreach (array_values($rawSamples) as $index => $item) {
            $entry = is_array($item) ? $item : [];

            if ($request->hasFile("samples.{$index}.file")) {
                $extracted = $this->ingestion->extractFromUploadedFile($request->file("samples.{$index}.file"));
                $entry['source_type'] = SampleSourceType::File->value;
                $entry['source_label'] = ! empty($entry['source_label']) ? $entry['source_label'] : $extracted['title'];
                $entry['raw_content'] = $extracted['text'];
                unset($entry['file']);
            } elseif (empty($entry['source_type']) && ! empty($entry['source_url'])) {
                $entry['source_type'] = SampleSourceType::Url->value;
            } elseif (empty($entry['source_type'])) {
                $entry['source_type'] = SampleSourceType::Paste->value;
            }

            $entry['sort_order'] = $entry['sort_order'] ?? $index;
            $prepared[] = $entry;
        }

        return $prepared;
    }
}
