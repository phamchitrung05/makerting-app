<?php

namespace Modules\Media\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `media.attach_library_image` cho phép AI Agent
 * chọn 1 hoặc nhiều ảnh công khai (tối đa 5 ảnh/lượt) trong các thư mục
 * được phép (mặc định CHỈ `Ảnh Báo Giá`) để hệ thống tự động đính kèm
 * gửi khách hàng trong khung chat.
 * =====================================================================
 *
 * Thuộc `Modules/Media` (Tầng 1), implement `StudioToolContract` +
 * `HasToolMetadataContract` (`TYPE_SPECIFIC`, `IMPACT_READ`, chỉ yêu cầu
 * quyền `media.view`):
 * 1. Nhận `media_asset_ids` (mảng ID) hoặc `media_asset_id` (1 ID), tối đa 5 ảnh.
 * 2. Chốt bảo mật cấp code: CHỈ cho phép ảnh `kind = image`,
 *    `visibility = public`, nằm trong thư mục được cấp phép (`Ảnh Báo Giá`
 *    hoặc thư mục con của nó — chặn tuyệt đối `Ảnh Bill`, `Ảnh Đơn Đặt Hàng`, `root`...)
 *    và khớp `channel_group_id`.
 * 3. Trả payload `{ ok, count, attachments: [...], ... }` để `AiReplyPostProcessor`
 *    (OmniInbox) và `ChannelPersonaPromptResolver` (AiWorkflow) tự động đính kèm
 *    tất cả ảnh vào tin nhắn gửi khách.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - key() / module() / label() / description() / requiredPermission(): metadata Tool.
 * - toolType() / impactLevel(): phân loại `specific` + `read`.
 * - toSdkTool() / executeAttach() / isFolderAllowed(): kiểm tra & trả danh sách ảnh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `media_asset_ids` (int[]) hoặc `media_asset_id` (int), `reason` (?string), `AgentExecutionContextContract`.
 * - OUTPUT: JSON string chứa danh sách ảnh hợp lệ sẵn sàng đính kèm.
 * =====================================================================
 * - extractRequestedIds() / allowedFolders(): hỗ trợ thực thi Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 */
class AttachLibraryImageTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'media.attach_library_image';

    public const DEFAULT_ALLOWED_FOLDERS = ['Ảnh Báo Giá'];

    private const MAX_IMAGES_PER_CALL = 5;

    /** CHỨC NĂNG: Trả mã định danh duy nhất của Tool. INPUT: không. OUTPUT: string. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu Tool. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'media';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trong Studio. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Đính kèm Ảnh Báo Giá từ Thư viện Media';
    }

    /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Chọn 1 hoặc nhiều ảnh báo giá / bảng giá công khai (tối đa 5 ảnh/lượt) CHỈ từ thư mục "Ảnh Báo Giá" trong Thư viện Media theo ID lấy từ studio.query_data(entity="media", filters={"folder":"Ảnh Báo Giá","kind":"image"}) để hệ thống tự động đính kèm gửi khách hàng. Chặn tuyệt đối ảnh private hoặc ảnh ngoài thư mục được phép (như Ảnh Đơn Đặt Hàng, Ảnh Bill).';
    }

    /** CHỨC NĂNG: Trả quyền cần có để sử dụng Tool. INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'media.view';
    }

    /** CHỨC NĂNG: Phân loại nghiệp vụ của Tool. INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Khai báo mức tác động của Tool. INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /** CHỨC NĂNG: Khai báo cách chạy Tool trong Workflow. INPUT: không. OUTPUT: php hoặc ai. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /** CHỨC NĂNG: Gom nhóm Tool trên Workflow Canvas. INPUT: không. OUTPUT: nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Thư viện Media';
    }

    /** CHỨC NĂNG: Khai báo trường dùng chung cho Workflow và SDK. INPUT: không. OUTPUT: danh sách schema trường. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'media_asset_id', 'type' => 'integer', 'label' => 'ID 1 ảnh báo giá trong Media', 'placeholder' => '{{ state.lookup_first.id }}', 'description' => 'ID 1 ảnh công khai đơn lẻ trong thư mục "Ảnh Báo Giá" (tương thích ngược khi chỉ gửi 1 ảnh).'],
            ['key' => 'media_asset_ids', 'type' => 'tags', 'label' => 'Danh sách nhiều ID ảnh (tối đa 5)', 'description' => 'Danh sách 1 đến 5 ID ảnh công khai trong thư mục "Ảnh Báo Giá" (lấy từ studio.query_data entity="media"). Dùng khi cần gửi 1 hoặc nhiều ảnh báo giá / bảng giá cùng lúc (vd cả 2 bảng giá combo & theo tờ A3).'],
            ['key' => 'reason', 'type' => 'text', 'label' => 'Ghi chú lý do chọn ảnh', 'description' => 'Ghi chú ngắn lý do chọn ảnh để gửi khách (vd: "Gửi cả 2 bảng giá tem combo & in theo tờ A3 để khách chọn").'],
        ];
    }

    /** CHỨC NĂNG: Bọc Tool cùng ngữ cảnh thực thi để SDK sử dụng. INPUT: $context. OUTPUT: Tool. */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                protected AttachLibraryImageTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: Stringable|string. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK và ngữ cảnh sang Tool nghiệp vụ. INPUT: $request. OUTPUT: Stringable|string. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->executeAttach($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema SDK từ trường Workflow và giữ ràng buộc riêng. INPUT: $schema. OUTPUT: array. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['media_asset_ids']->items($schema->integer()->min(1));
                $props['media_asset_id']->min(1);

                return $props;
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra tính hợp lệ (công khai, đúng thư mục `Ảnh Báo Giá`,
     * cùng nhóm kênh) cho 1 hoặc nhiều `MediaAsset` và trả payload đính kèm.
     * =====================================================================
     * INPUT: array<string, mixed> $args, AgentExecutionContextContract $context.
     * OUTPUT: string JSON `{ ok, count, attachments: [...], skipped?: [...] }`.
     * EXCEPTION: InvalidArgumentException nếu không truyền bất kỳ ID ảnh hợp lệ nào.
     * =====================================================================
     */
    public function executeAttach(array $args, AgentExecutionContextContract $context): string
    {
        $ids = $this->extractRequestedIds($args);
        if ($ids === []) {
            throw new InvalidArgumentException('Cần truyền ít nhất 1 ID hợp lệ qua `media_asset_ids` hoặc `media_asset_id` lấy từ studio.query_data(entity="media", filters={"folder":"Ảnh Báo Giá"}).');
        }

        if (count($ids) > self::MAX_IMAGES_PER_CALL) {
            $ids = array_slice($ids, 0, self::MAX_IMAGES_PER_CALL);
        }

        $allowedFolders = $this->allowedFolders();
        $channelGroupId = $context->channelGroupId();

        $assetsById = MediaAsset::query()
            ->with(['media' => static fn ($q) => $q->where('collection_name', MediaAsset::COLLECTION_LIBRARY)])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $attachments = [];
        $skipped = [];

        foreach ($ids as $id) {
            /** @var MediaAsset|null $asset */
            $asset = $assetsById->get($id);
            if ($asset === null || ! $asset->isImage()) {
                $skipped[] = ['media_asset_id' => $id, 'error' => 'Không tìm thấy ảnh hợp lệ trong Thư viện Media.'];
                continue;
            }

            if ($asset->visibility !== MediaAsset::VISIBILITY_PUBLIC) {
                $skipped[] = ['media_asset_id' => $id, 'error' => 'Ảnh đang ở chế độ riêng tư (private), không được phép gửi khách.'];
                continue;
            }

            if (! $this->isFolderAllowed((string) ($asset->folder ?? ''), $allowedFolders)) {
                $skipped[] = [
                    'media_asset_id' => $id,
                    'error'          => 'Ảnh không nằm trong thư mục được phép (' . implode(', ', $allowedFolders) . ').',
                ];
                continue;
            }

            if ($channelGroupId !== null && $asset->channel_group_id !== null && (int) $asset->channel_group_id !== $channelGroupId) {
                $skipped[] = ['media_asset_id' => $id, 'error' => 'Ảnh thuộc nhóm kênh khác, không có quyền gửi trong hội thoại này.'];
                continue;
            }

            $dto = MediaItemDto::fromModel($asset);
            if (! is_string($dto->url) || trim($dto->url) === '') {
                $skipped[] = ['media_asset_id' => $id, 'error' => 'Ảnh chưa có URL công khai hợp lệ.'];
                continue;
            }

            $attachments[] = [
                'type'           => 'image',
                'media_asset_id' => $dto->id,
                'title'          => $dto->title,
                'name'           => $dto->title,
                'folder'         => $dto->folder,
                'url'            => $dto->url,
                'mime'           => $dto->mime,
                'width'          => $dto->width,
                'height'         => $dto->height,
            ];
        }

        if ($attachments === []) {
            $firstError = $skipped[0]['error'] ?? 'Không có ảnh bảng giá hợp lệ nào để đính kèm.';

            return (string) json_encode([
                'ok'              => false,
                'error'           => $firstError,
                'allowed_folders' => $allowedFolders,
                'skipped'         => $skipped,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $reason = trim((string) ($args['reason'] ?? ''));
        $payload = [
            'ok'          => true,
            'count'       => count($attachments),
            'attachments' => $attachments,
            'reason'      => $reason !== '' ? $reason : null,
        ];

        // Tương thích ngược với consumer đọc phẳng `media_asset_id`/`url` khi chỉ có 1 ảnh.
        if (count($attachments) === 1) {
            $payload['type'] = 'image';
            $payload['media_asset_id'] = $attachments[0]['media_asset_id'];
            $payload['title'] = $attachments[0]['title'];
            $payload['name'] = $attachments[0]['name'];
            $payload['folder'] = $attachments[0]['folder'];
            $payload['url'] = $attachments[0]['url'];
            $payload['mime'] = $attachments[0]['mime'];
        }

        if ($skipped !== []) {
            $payload['skipped'] = $skipped;
        }

        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa và loại trùng các ID ảnh dương. INPUT: $args. OUTPUT: array.
     * @param  array<string, mixed>  $args
     * @return list<int>
     */
    private function extractRequestedIds(array $args): array
    {
        $rawList = [];
        if (is_array($args['media_asset_ids'] ?? null)) {
            $rawList = array_merge($rawList, $args['media_asset_ids']);
        }
        if (isset($args['media_asset_id']) && is_numeric($args['media_asset_id'])) {
            $rawList[] = $args['media_asset_id'];
        }

        $ids = [];
        foreach ($rawList as $val) {
            if (is_numeric($val)) {
                $intVal = (int) $val;
                if ($intVal > 0 && ! in_array($intVal, $ids, true)) {
                    $ids[] = $intVal;
                }
            }
        }

        return $ids;
    }

    /**
     * CHỨC NĂNG: Đọc danh sách thư mục ảnh được phép từ cấu hình. INPUT: không. OUTPUT: array.
     * @return list<string>
     */
    private function allowedFolders(): array
    {
        $configured = config('media.ai_attachable_folders', self::DEFAULT_ALLOWED_FOLDERS);
        if (! is_array($configured) || $configured === []) {
            return self::DEFAULT_ALLOWED_FOLDERS;
        }

        $clean = array_values(array_filter(array_map(
            static fn (mixed $f): string => trim((string) $f, " \t\n\r\0\x0B/"),
            $configured,
        )));

        return $clean !== [] ? $clean : self::DEFAULT_ALLOWED_FOLDERS;
    }

    /**
     * CHỨC NĂNG: Kiểm tra ảnh thuộc thư mục được phép hoặc thư mục con. INPUT: $folder, $allowedFolders. OUTPUT: bool.
     * Khớp chính xác thư mục hoặc thư mục con (vd `Ảnh Báo Giá` hoặc `Ảnh Báo Giá/Tem Nhãn`).
     *
     * @param  list<string>  $allowedFolders
     */
    private function isFolderAllowed(string $folder, array $allowedFolders): bool
    {
        $normalized = mb_strtolower(trim($folder, " \t\n\r\0\x0B/"));
        if ($normalized === '') {
            return false;
        }

        foreach ($allowedFolders as $allowed) {
            $target = mb_strtolower(trim($allowed, " \t\n\r\0\x0B/"));
            if ($target === '') {
                continue;
            }
            if ($normalized === $target || str_starts_with($normalized, $target . '/')) {
                return true;
            }
        }

        return false;
    }
}
