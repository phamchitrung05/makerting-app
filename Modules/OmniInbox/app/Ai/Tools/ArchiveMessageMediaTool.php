<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Config\PromptPolicyConfigResolver;
use Modules\OmniInbox\Services\Media\InboundMediaDownloader;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.archive_message_media` cho phép Center
 * Agent tải ảnh khách gửi (vd: bill chuyển khoản, logo, mẫu in cũ) từ CDN
 * nền tảng về lưu vĩnh viễn trong thư viện `MediaAsset` đúng thư mục &
 * quyền hiển thị (`public` / `private`).
 * =====================================================================
 */
class ArchiveMessageMediaTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'omni_inbox.archive_message_media';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'omniinbox';
    }

    public function label(): string
    {
        return 'Lưu ảnh tin nhắn vào thư viện Media';
    }

    public function description(): string
    {
        return 'Tải ảnh khách hàng đã gửi trong một tin nhắn OmniInbox (theo `message_id`) về lưu vĩnh viễn trong thư viện Media đúng thư mục và quyền hiển thị (`public` hoặc `private`). Hỗ trợ chọn theo số thứ tự quy tắc tự lưu (`rule_index`) trong cài đặt OmniInbox hoặc truyền trực tiếp `folder` + `visibility`. Dùng khi chủ shop yêu cầu lưu bù ảnh bill chuyển khoản, logo hoặc ảnh mẫu cũ.';
    }

    public function requiredPermission(): ?string
    {
        return 'omni_inbox.view';
    }

    /** CHỨC NĂNG: Phân loại tool nghiệp vụ riêng module (`specific`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Mức tác động ghi dữ liệu nội bộ (`write`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected ArchiveMessageMediaTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'message_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID tin nhắn khách hàng chứa ảnh cần lưu (lấy từ `omni_inbox.search_messages`).'),
                    'rule_index' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('Số thứ tự danh mục tự lưu ảnh (1..N) trong cài đặt OmniInbox. Để null hoặc 0 nếu muốn tự chỉ định `folder` và `visibility`.'),
                    'folder' => $schema->string()
                        ->nullable()
                        ->description('Thư mục đích trong Media (vd: "omni-inbox/bills", "omni-inbox/customer"). Bỏ qua nếu đã chọn `rule_index`.'),
                    'visibility' => $schema->string()
                        ->nullable()
                        ->description('Quyền hiển thị: "private" (nội bộ, vd ảnh bill) hoặc "public". Bỏ qua nếu đã chọn `rule_index`.'),
                    'attachment_index' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('Chỉ mục đính kèm ảnh trong tin nhắn (0-based, mặc định null = ảnh hợp lệ đầu tiên).'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $userId = $context->userId();
        if ($userId !== null) {
            $user = User::query()->find($userId);
            if ($user !== null && ! $user->hasPermissionTo('media.manage', 'admin') && ! $user->can('media.manage')) {
                return $this->json([
                    'ok'      => false,
                    'error'   => 'permission_denied',
                    'message' => 'Bạn chưa có quyền `media.manage` để lưu ảnh vào thư viện Media.',
                ]);
            }
        }

        $messageId = isset($args['message_id']) && is_numeric($args['message_id'])
            ? (int) $args['message_id']
            : 0;

        if ($messageId <= 0) {
            return $this->json([
                'ok'      => false,
                'error'   => 'invalid_message_id',
                'message' => 'Thiếu hoặc sai `message_id`.',
            ]);
        }

        /** @var ?InboxMessage $message */
        $message = InboxMessage::query()->find($messageId);
        if ($message === null) {
            return $this->json([
                'ok'      => false,
                'error'   => 'message_not_found',
                'message' => "Không tìm thấy tin nhắn #{$messageId}.",
            ]);
        }

        if ($message->direction !== MessageDirection::Inbound->value) {
            return $this->json([
                'ok'      => false,
                'error'   => 'not_inbound_message',
                'message' => 'Hiện chỉ hỗ trợ lưu ảnh từ tin nhắn khách hàng gửi vào (inbound).',
            ]);
        }

        $conversation = InboxConversation::query()
            ->with(['contact', 'channel'])
            ->find($message->conversation_id);

        if ($conversation === null) {
            return $this->json([
                'ok'      => false,
                'error'   => 'conversation_not_found',
                'message' => 'Không tìm thấy cuộc hội thoại chứa tin nhắn này.',
            ]);
        }

        $downloader = app(InboundMediaDownloader::class);
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $requestedIdx = isset($args['attachment_index']) && is_numeric($args['attachment_index'])
            ? (int) $args['attachment_index']
            : null;

        $selectedAtt = null;
        $selectedIdx = null;
        if ($requestedIdx !== null) {
            $candidate = $attachments[$requestedIdx] ?? null;
            if (is_array($candidate) && ! $downloader->isNonMediaAttachment($candidate, $message) && trim((string) ($candidate['url'] ?? '')) !== '') {
                $selectedAtt = $candidate;
                $selectedIdx = $requestedIdx;
            }
        } else {
            foreach ($attachments as $idx => $candidate) {
                if (is_array($candidate) && ! $downloader->isNonMediaAttachment($candidate, $message) && trim((string) ($candidate['url'] ?? '')) !== '') {
                    $selectedAtt = $candidate;
                    $selectedIdx = (int) $idx;
                    break;
                }
            }
        }

        if ($selectedAtt === null) {
            return $this->json([
                'ok'      => false,
                'error'   => 'no_image_attachment',
                'message' => "Tin nhắn #{$messageId} không có đính kèm hình ảnh hợp lệ để lưu.",
            ]);
        }

        $ruleIndex = isset($args['rule_index']) && is_numeric($args['rule_index'])
            ? (int) $args['rule_index']
            : 0;

        $matchedRule = null;
        if ($ruleIndex >= 1) {
            $rules = app(OmniInboxConfigService::class)->mediaArchiveRules();
            foreach ($rules as $rule) {
                if ((int) $rule['index'] === $ruleIndex) {
                    $matchedRule = $rule;
                    break;
                }
            }

            if ($matchedRule === null) {
                return $this->json([
                    'ok'           => false,
                    'error'        => 'rule_not_found',
                    'message'      => "Không tìm thấy danh mục tự lưu ảnh đang bật số #{$ruleIndex}.",
                    'active_rules' => $rules,
                ]);
            }

            $folder = $matchedRule['folder'];
            $visibility = $matchedRule['visibility'];
        } else {
            $folder = PromptPolicyConfigResolver::sanitizeMediaFolder((string) ($args['folder'] ?? ''), 'omni-inbox/customer');
            $rawVisibility = strtolower(trim((string) ($args['visibility'] ?? MediaAsset::VISIBILITY_PUBLIC)));
            $visibility = in_array($rawVisibility, MediaAsset::VISIBILITIES, true)
                ? $rawVisibility
                : MediaAsset::VISIBILITY_PUBLIC;
        }

        $alreadySavedId = isset($selectedAtt['media_asset_id']) && is_numeric($selectedAtt['media_asset_id'])
            ? (int) $selectedAtt['media_asset_id']
            : null;

        try {
            $result = $downloader->downloadAndStore(
                conversation: $conversation,
                messageId: $message->id,
                url: trim((string) $selectedAtt['url']),
                userId: $userId,
                folder: $folder,
                visibility: $visibility,
                source: 'center_agent_archive',
                extraMeta: array_filter([
                    'archive_rule_index' => $matchedRule['index'] ?? null,
                    'archived_by'        => 'center_agent',
                ], static fn ($v) => $v !== null),
            );

            $asset = $result['asset'];

            return $this->json([
                'ok'               => true,
                'already_existed'  => $alreadySavedId !== null && $alreadySavedId === $asset->id,
                'message_id'       => $message->id,
                'conversation_id'  => $conversation->id,
                'attachment_index' => $selectedIdx,
                'media_asset_id'   => $asset->id,
                'title'            => $asset->title,
                'folder'           => $asset->folder,
                'visibility'       => $asset->visibility,
                'rule_index'       => $matchedRule['index'] ?? null,
            ]);
        } catch (Throwable $e) {
            return $this->json([
                'ok'      => false,
                'error'   => 'archive_failed',
                'message' => 'Không lưu được ảnh vào Media: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
