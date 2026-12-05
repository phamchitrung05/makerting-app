<?php

namespace Modules\WritingStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `writing_style.get_dna` đọc chi tiết DNA 7 trục của
 * một Writing Profile kèm `compiled_system_prompt` và danh sách cách ly.
 * =====================================================================
 *
 * Cho phép AI Agent (`writing_style.writer`, Blog, SocialPublisher, VideoStudio...)
 * lấy trọn vẹn Snapshot DNA đã gộp `overrides_json` và lọc bỏ các field `unknown`
 * thông qua `WritingProfileSnapshotService::snapshot()` trước khi viết nội dung.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'writing_style.get_dna'`.
 * - module()             : trả `'writingstyle'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'writing.profile.view'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeGetDna()      : đọc snapshot DNA sạch trả JSON cho LLM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `writing_profile_id` (int > 0).
 * - OUTPUT: chuỗi JSON `{ ok, writing_profile }` (read-only).
 * =====================================================================
 */
class GetWritingProfileDnaTool implements StudioToolContract
{
    public const KEY = 'writing_style.get_dna';

    public function __construct(
        protected ?WritingProfileSnapshotService $snapshots = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả mã định danh duy nhất của Tool.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu (`writingstyle`).
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return 'writingstyle';
    }

    /**
     * CHỨC NĂNG: Nhãn hiển thị tiếng Việt trên giao diện AI Agent Studio.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Đọc DNA Writing Profile';
    }

    /**
     * CHỨC NĂNG: Mô tả công dụng của Tool cho Admin & LLM.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function description(): string
    {
        return 'Đọc đầy đủ hồ sơ DNA 7 trục, compiled_system_prompt, đoạn trích neo giọng (style_anchors), danh sách dữ kiện riêng của bài mẫu cần cách ly (source_specific_items) và chỉ số định lượng của một Writing Profile trước khi viết nội dung.';
    }

    /**
     * CHỨC NĂNG: Khai báo quyền Spatie bắt buộc để thực thi Tool.
     * INPUT: không. OUTPUT: ?string (`writing.profile.view`). SIDE EFFECT: không.
     */
    public function requiredPermission(): ?string
    {
        return 'writing.profile.view';
    }

    /**
     * CHỨC NĂNG: Dựng instance `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh thực thi.
     * INPUT: AgentExecutionContextContract $context.
     * OUTPUT: Tool. SIDE EFFECT: không.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner) implements Tool
        {
            public function __construct(
                protected GetWritingProfileDnaTool $owner,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeGetDna($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'writing_profile_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID hồ sơ Writing Profile cần đọc chi tiết DNA 7 trục và compiled_system_prompt.'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc Snapshot DNA của 1 Writing Profile và trả JSON cho LLM.
     * =====================================================================
     * INPUT: array<string, mixed> $args (`writing_profile_id`).
     * OUTPUT: string JSON `{ ok, writing_profile }`.
     * SIDE EFFECT: đọc `writing_profiles` (read-only).
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function executeGetDna(array $args): string
    {
        $profileId = (int) ($args['writing_profile_id'] ?? 0);
        if ($profileId <= 0) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'validation_error',
                'message' => 'Thiếu writing_profile_id hợp lệ.',
            ]);
        }

        $profile = WritingProfile::query()->find($profileId);
        if ($profile === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'not_found',
                'message' => "Không tìm thấy Writing Profile #{$profileId}.",
            ]);
        }

        if (! $profile->isUsable()) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'profile_not_usable',
                'message' => "Writing Profile #{$profileId} ({$profile->name}) hiện chưa ở trạng thái khả dụng (status={$profile->status}, is_active=" . ($profile->is_active ? 'true' : 'false') . ').',
            ]);
        }

        $snapshotService = $this->snapshots ?? app(WritingProfileSnapshotService::class);
        $snapshot = $snapshotService->snapshot($profile);

        return $this->encodeJson([
            'ok'              => true,
            'writing_profile' => [
                'writing_profile_id'     => $snapshot->id,
                'name'                   => $snapshot->name,
                'description'            => $profile->description,
                'content_type'           => $snapshot->contentType,
                'language'               => $snapshot->language,
                'status'                 => $snapshot->status,
                'dna_schema_version'     => $snapshot->dnaSchemaVersion,
                'compiled_system_prompt' => $snapshot->compiledSystemPrompt,
                'style_anchors'          => $snapshot->styleAnchors,
                'source_specific_items'  => $snapshot->sourceSpecificItems,
                'metrics'                => $snapshot->metricsJson,
                'dna'                    => $snapshot->dnaJson,
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Mã hóa payload phản hồi Tool sang JSON UTF-8 chuẩn.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
