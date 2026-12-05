<?php

namespace Modules\WritingStyle\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `writing_style.list_profiles` liệt kê hồ sơ DNA văn phong.
 * =====================================================================
 *
 * Thuộc `Modules/WritingStyle` (Tầng 2/4), cài đặt `StudioToolContract` (Tầng 0)
 * để các AI Agent (`writing_style.writer`, Blog, SocialPublisher, VideoStudio...)
 * tra cứu danh sách hồ sơ Writing Profile khả dụng (`is_active = true`) kèm tóm tắt
 * xưng hô, vai vế và loại nội dung trước khi gọi `writing_style.get_dna`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : trả `'writing_style.list_profiles'`.
 * - module()             : trả `'writingstyle'`.
 * - label()              : nhãn hiển thị trên AI Agent Studio UI.
 * - description()        : mô tả công dụng Tool cho Admin & LLM.
 * - requiredPermission() : yêu cầu quyền `'writing.profile.view'`.
 * - toSdkTool()          : dựng Tool chuẩn `Laravel\Ai\Contracts\Tool`.
 * - executeList()        : truy vấn danh sách `WritingProfile` và trả JSON sạch.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : tham số lọc (`keyword`, `content_type`, `language`, `include_analyzed`, `limit`).
 * - OUTPUT: chuỗi JSON `{ ok, count, items }` (read-only).
 * =====================================================================
 */
class ListWritingProfilesTool implements StudioToolContract
{
    public const KEY = 'writing_style.list_profiles';

    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 20;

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
        return 'Liệt kê Writing Profile';
    }

    /**
     * CHỨC NĂNG: Mô tả công dụng của Tool cho Admin & LLM.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function description(): string
    {
        return 'Tìm kiếm và liệt kê các hồ sơ Writing Profile (DNA văn phong) đang khả dụng theo từ khóa, loại nội dung và ngôn ngữ.';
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
        $maxLimit = self::MAX_LIMIT;
        $contentTypes = implode(', ', WritingContentType::values());

        return new class($owner, $maxLimit, $contentTypes) implements Tool
        {
            public function __construct(
                protected ListWritingProfilesTool $owner,
                protected int $maxLimit,
                protected string $contentTypes,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeList($request->all());
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'keyword' => $schema->string()
                        ->description('Từ khóa tìm theo tên hoặc mô tả Writing Profile (để trống nếu muốn lấy tất cả).'),
                    'content_type' => $schema->string()
                        ->description("Lọc theo loại nội dung ({$this->contentTypes}). Để trống nếu lấy mọi loại."),
                    'language' => $schema->string()
                        ->description('Lọc theo mã ngôn ngữ (ví dụ: vi, en). Để trống nếu không lọc.'),
                    'include_analyzed' => $schema->boolean()
                        ->description('Bật true để bao gồm cả hồ sơ ở trạng thái analyzed ngoài active (mặc định false chỉ lấy active).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max($this->maxLimit)
                        ->description('Số lượng hồ sơ tối đa cần trả về (mặc định 10, tối đa 20).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách Writing Profile khả dụng & tóm tắt DNA.
     * =====================================================================
     * INPUT: array<string, mixed> $args.
     * OUTPUT: string JSON `{ ok, count, items }`.
     * SIDE EFFECT: đọc bảng `writing_profiles` (read-only).
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function executeList(array $args): string
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));
        $contentType = trim((string) ($args['content_type'] ?? ''));
        $language = trim((string) ($args['language'] ?? ''));
        $includeAnalyzed = (bool) ($args['include_analyzed'] ?? false);
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));

        $query = WritingProfile::query()->enabled();

        if ($includeAnalyzed) {
            $query->whereIn('status', [
                WritingProfileStatus::Active->value,
                WritingProfileStatus::Analyzed->value,
            ]);
        } else {
            $query->where('status', WritingProfileStatus::Active->value);
        }

        if ($contentType !== '' && in_array($contentType, WritingContentType::values(), true)) {
            $query->where('content_type', $contentType);
        }

        if ($language !== '') {
            $query->where('language', $language);
        }

        if ($keyword !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword) . '%';
            $query->where(static function (Builder $sub) use ($like): void {
                $sub->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        $items = $query
            ->orderByDesc('is_default')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(static function (WritingProfile $profile): array {
                $dna = is_array($profile->dna_json) ? $profile->dna_json : [];
                $persona = is_array($dna['persona_stance'] ?? null) ? $dna['persona_stance'] : [];

                return [
                    'writing_profile_id' => $profile->id,
                    'name'               => $profile->name,
                    'description'        => $profile->description,
                    'content_type'       => $profile->content_type,
                    'language'           => $profile->language,
                    'status'             => $profile->status,
                    'is_default'         => (bool) $profile->is_default,
                    'style_summary'      => is_string($dna['style_summary'] ?? null) ? $dna['style_summary'] : null,
                    'author_role'        => $persona['author_role']['value'] ?? null,
                    'self_pronouns'      => $persona['self_pronouns']['value'] ?? [],
                    'audience_pronouns'  => $persona['audience_pronouns']['value'] ?? [],
                    'confidence'         => isset($dna['confidence']) && is_numeric($dna['confidence'])
                        ? (float) $dna['confidence']
                        : null,
                ];
            })
            ->values()
            ->all();

        return $this->encodeJson([
            'ok'    => true,
            'count' => count($items),
            'items' => $items,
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
