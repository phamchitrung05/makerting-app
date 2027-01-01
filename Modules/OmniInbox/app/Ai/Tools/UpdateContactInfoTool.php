<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ContactPhoneNormalizerService;
use Modules\OmniInbox\Services\InboxCustomerLinkService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.update_contact_info` giúp AI Agent tự động
 * trích xuất & cập nhật thông tin liên hệ của khách hàng (SĐT, địa chỉ, email,
 * tên hiển thị, ghi chú) vào bảng `inbox_contacts` ngay trong lúc chat.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc tool theo SDK `Laravel\Ai`.
 * - execute(array $args, AgentExecutionContextContract $context): chuẩn hóa dữ liệu,
 *   cập nhật `inbox_contacts` trong transaction và phát `ConversationUpdated`.
 * - normalizeUpdates(array $args, InboxContact $contact): lọc & chuẩn hóa từng trường hợp lệ.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn trả về cho LLM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`phone`, `address`, `email`, `display_name`, `notes`, `inbox_conversation_id`) + context.
 * - OUTPUT: JSON kết quả cập nhật; side effect: UPDATE `inbox_contacts` & dispatch `ConversationUpdated`.
 * =====================================================================
 * - toolType() / impactLevel() / serializeContact(): hỗ trợ thực thi Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 */
class UpdateContactInfoTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'omni_inbox.update_contact_info';

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu tool.
     * INPUT: không. OUTPUT: string.
     */
    public function module(): string
    {
        return 'omniinbox';
    }

    /**
     * CHỨC NĂNG: Nhãn hiển thị của tool trong Studio & OmniInbox.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Cập nhật thông tin khách hàng OmniInbox';
    }

    /**
     * CHỨC NĂNG: Mô tả công dụng giúp LLM biết khi nào phải gọi tool.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Cập nhật SĐT, địa chỉ giao hàng/liên hệ, email, tên hiển thị hoặc ghi chú của khách hàng vào hồ sơ CRM OmniInbox ngay khi khách cung cấp trong đoạn chat.';
    }

    /**
     * CHỨC NĂNG: Quyền hệ thống yêu cầu khi gọi tool (AI nội bộ không cần gate riêng).
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return null;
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

    /** CHỨC NĂNG: Khai báo cách chạy Tool trong Workflow. INPUT: không. OUTPUT: php hoặc ai. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /** CHỨC NĂNG: Gom nhóm Tool trên Workflow Canvas. INPUT: không. OUTPUT: nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Khách hàng & Hội thoại';
    }

    /** CHỨC NĂNG: Khai báo trường dùng chung cho Workflow và SDK. INPUT: không. OUTPUT: danh sách schema trường. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'phone', 'type' => 'text', 'label' => 'Số điện thoại', 'description' => 'Số điện thoại khách hàng vừa cung cấp hoặc chỉnh sửa (chỉ điền nếu khách có nhắn rõ ràng, không tự bịa).'],
            ['key' => 'display_name', 'type' => 'text', 'label' => 'Tên hiển thị', 'description' => 'Tên thật hoặc tên khách yêu cầu gọi (chỉ điền khi khách tự giới thiệu).'],
            ['key' => 'address', 'type' => 'textarea', 'label' => 'Địa chỉ', 'description' => 'Địa chỉ nhận hàng hoặc địa chỉ liên hệ khách vừa nhắn (chỉ điền nếu khách cung cấp rõ ràng).'],
            ['key' => 'email', 'type' => 'text', 'label' => 'Email', 'description' => 'Email khách hàng vừa nhắn (chỉ điền nếu hợp lệ và khách tự cung cấp).'],
            ['key' => 'notes', 'type' => 'textarea', 'label' => 'Ghi chú', 'description' => 'Lưu ý giao hàng hoặc yêu cầu đặc biệt khách vừa dặn thêm (hệ thống tự nối vào ghi chú cũ).'],
            ['key' => 'inbox_conversation_id', 'type' => 'integer', 'label' => 'ID cuộc hội thoại OmniInbox', 'description' => 'ID cuộc hội thoại OmniInbox (tùy chọn, mặc định lấy từ ngữ cảnh phiên chạy).'],
        ];
    }

    /**
     * CHỨC NĂNG: Chuyển đổi `UpdateContactInfoTool` sang `Laravel\Ai\Contracts\Tool`.
     * INPUT: AgentExecutionContextContract $context. OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $self = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($self, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $tool, $context. OUTPUT: void. */
            public function __construct(
                private readonly UpdateContactInfoTool $tool,
                private readonly AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: Stringable|string. */
            public function description(): Stringable|string
            {
                return $this->tool->description();
            }

            /** CHỨC NĂNG: Dựng schema SDK từ trường Workflow và giữ ràng buộc riêng. INPUT: $schema. OUTPUT: array. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->tool->buildSdkSchemaFromWorkflowFields($schema);
                $props['phone']->max(32);
                $props['address']->max(500);
                $props['email']->max(160);
                $props['display_name']->max(160);
                $props['notes']->max(500);

                return $props;
            }

            /** CHỨC NĂNG: Chuyển tham số SDK và ngữ cảnh sang Tool nghiệp vụ. INPUT: $request. OUTPUT: Stringable|string. */
            public function handle(Request $request): Stringable|string
            {
                return $this->tool->execute($request->all(), $this->context);
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi cập nhật thông tin liên hệ vào bảng `inbox_contacts` và đồng bộ real-time.
     * INPUT: array<string, mixed> $args, AgentExecutionContextContract $context. OUTPUT: string JSON.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        if ((bool) $context->variable('is_training_room', false) === true
            || (bool) $context->variable('is_executive_room', false) === true) {
            return $this->encodeJson([
                'ok'      => false,
                'blocked' => true,
                'error'   => 'internal_room_blocked',
                'message' => 'Không cập nhật hồ sơ khách hàng CRM khi đang trong Phòng Train / Phòng Điều hành nội bộ.',
            ]);
        }

        $convId = (int) ($args['inbox_conversation_id'] ?? $context->variable('inbox_conversation_id') ?? 0);
        if ($convId <= 0) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'missing_conversation_id',
                'message' => 'Không xác định được ID cuộc hội thoại OmniInbox.',
            ]);
        }

        $conversation = InboxConversation::query()
            ->with(['contact'])
            ->find($convId);

        if ($conversation === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'not_found',
                'message' => "Không tìm thấy hội thoại #{$convId}.",
            ]);
        }

        if ($conversation->isTrainingRoom()) {
            return $this->encodeJson([
                'ok'      => false,
                'blocked' => true,
                'error'   => 'training_room_blocked',
                'message' => 'Không cập nhật hồ sơ khách hàng CRM cho hội thoại Phòng Train AI.',
            ]);
        }

        $contact = $conversation->contact;
        if (! $contact instanceof InboxContact) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'missing_contact',
                'message' => "Hội thoại #{$convId} chưa liên kết hồ sơ khách hàng.",
            ]);
        }

        $updates = $this->normalizeUpdates($args, $contact);
        if ($updates === []) {
            return $this->encodeJson([
                'ok'              => true,
                'conversation_id' => $conversation->id,
                'contact_id'      => $contact->id,
                'updated_fields'  => [],
                'message'         => 'Không có trường thông tin mới hợp lệ cần cập nhật.',
                'contact'         => $this->serializeContact($contact),
            ]);
        }

        $crmSyncedFields = [];
        $freshConversation = DB::transaction(static function () use ($contact, $updates, $conversation, &$crmSyncedFields): InboxConversation {
            $contact->update($updates);

            $crmCandidateFields = array_values(array_intersect(array_keys($updates), ['phone', 'address']));
            if ($contact->customer_id !== null && $crmCandidateFields !== []) {
                // Chỉ tự động đẩy SĐT & địa chỉ mới sang bảng `customers` cho khách đã đồng bộ/liên kết CRM.
                $contact->load('customer');
                if ($contact->customer !== null) {
                    $syncResult = app(InboxCustomerLinkService::class)->pushContactFields(
                        $contact,
                        $crmCandidateFields,
                        overwrite: true,
                    );
                    $crmSyncedFields = $syncResult['updated_fields'];
                }
            } elseif (array_key_exists('phone', $updates) && $contact->customer_id === null) {
                app(InboxCustomerLinkService::class)->autoLinkIfUnique($contact, $conversation);
            }

            return $conversation->fresh(['channel', 'contact.customer', 'tags']) ?? $conversation;
        });

        ConversationUpdated::dispatch($freshConversation, null, 'ai_updated_contact');

        $freshContact = $freshConversation->contact ?? $contact->fresh() ?? $contact;

        return $this->encodeJson([
            'ok'                => true,
            'conversation_id'   => $freshConversation->id,
            'contact_id'        => $freshContact->id,
            'updated_fields'    => array_keys($updates),
            'crm_synced_fields' => $crmSyncedFields,
            'contact'           => $this->serializeContact($freshContact),
        ]);
    }

    /**
     * CHỨC NĂNG: Lọc và chuẩn hóa các trường thông tin hợp lệ, tránh ghi đè rỗng dữ liệu cũ.
     * INPUT: array<string, mixed> $args, InboxContact $contact. OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function normalizeUpdates(array $args, InboxContact $contact): array
    {
        $updates = [];

        if (isset($args['phone']) && is_string($args['phone'])) {
            $normalizedPhone = ContactPhoneNormalizerService::normalize($args['phone']);
            $currentNormalized = $contact->phone_normalized
                ?? ContactPhoneNormalizerService::normalize($contact->phone);

            if ($normalizedPhone !== null && $normalizedPhone !== $currentNormalized) {
                $updates['phone'] = $normalizedPhone;
            }
        }

        if (isset($args['address']) && is_string($args['address'])) {
            $cleanAddress = trim((string) preg_replace('/\s+/u', ' ', $args['address']));
            if ($cleanAddress !== '') {
                $cleanAddress = mb_substr($cleanAddress, 0, 1000);
                if ($cleanAddress !== (string) $contact->address) {
                    $updates['address'] = $cleanAddress;
                }
            }
        }

        if (isset($args['email']) && is_string($args['email'])) {
            $cleanEmail = trim($args['email']);
            if ($cleanEmail !== '' && filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) !== false) {
                $cleanEmail = mb_substr($cleanEmail, 0, 160);
                if ($cleanEmail !== (string) $contact->email) {
                    $updates['email'] = $cleanEmail;
                }
            }
        }

        if (isset($args['display_name']) && is_string($args['display_name'])) {
            $cleanName = trim((string) preg_replace('/\s+/u', ' ', $args['display_name']));
            if ($cleanName !== '') {
                $cleanName = mb_substr($cleanName, 0, 160);
                if ($cleanName !== (string) $contact->display_name) {
                    $updates['display_name'] = $cleanName;
                }
            }
        }

        if (isset($args['notes']) && is_string($args['notes'])) {
            $incomingNote = trim((string) preg_replace('/\s+/u', ' ', $args['notes']));
            if ($incomingNote !== '') {
                $existingNotes = trim((string) ($contact->notes ?? ''));
                if ($existingNotes === '') {
                    $updates['notes'] = mb_substr($incomingNote, 0, 4000);
                } elseif (mb_stripos($existingNotes, $incomingNote) === false) {
                    $updates['notes'] = mb_substr($existingNotes . "\n" . $incomingNote, 0, 4000);
                }
            }
        }

        return $updates;
    }

    /**
     * CHỨC NĂNG: Trích xuất các trường cơ bản của `InboxContact` trả về cho AI tool output.
     * INPUT: InboxContact $contact. OUTPUT: array<string, ?string>.
     *
     * @return array<string, ?string>
     */
    protected function serializeContact(InboxContact $contact): array
    {
        return [
            'display_name' => $contact->display_name,
            'phone'        => $contact->phone,
            'email'        => $contact->email,
            'address'      => $contact->address,
            'notes'        => $contact->notes,
        ];
    }

    /**
     * CHỨC NĂNG: Mã hóa payload phản hồi sang chuỗi JSON UTF-8.
     * INPUT: array<string, mixed> $payload. OUTPUT: string JSON.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
