<?php

namespace Modules\OmniInbox\Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Tools\SearchInboxMessagesTool;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho tool `omni_inbox.search_messages`
 * (tìm xuyên hộp thư & mô tả ảnh `ai_vision_summary` theo ngày/từ khóa/ảnh).
 * =====================================================================
 */
class SearchInboxMessagesToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('omni_inbox.view', 'admin');
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::query()->create([
            'name'     => 'Center Owner',
            'email'    => 'search-msg-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    public function test_tool_is_registered_and_enforces_omni_inbox_view_permission(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(SearchInboxMessagesTool::KEY));

        $tool = $registry->get(SearchInboxMessagesTool::KEY);
        $this->assertSame('omni_inbox.view', $tool->requiredPermission());

        $noPermUser = $this->makeUser([]);
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $noPermUser->id),
            new ToolTraceCollector(),
        );

        $raw = (string) $wrapper->handle(new \Laravel\Ai\Tools\Request(['keyword' => 'chuyển khoản']));
        $decoded = json_decode($raw, true);

        $this->assertFalse($decoded['ok'] ?? true);
        $this->assertSame('permission_denied', $decoded['error'] ?? null);
    }

    public function test_searches_across_channels_matches_vietnamese_vision_summary_and_excludes_internal_rooms(): void
    {
        $admin = $this->makeUser(['omni_inbox.view']);
        $context = new AgentExecutionContext(userId: $admin->id);
        $tool = new SearchInboxMessagesTool();

        $chShop = InboxChannel::query()->create([
            'code'                => 'zalo-shop-search',
            'name'                => 'In Ấn Malibu Print',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'shop_ext_1',
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);
        $chExec = InboxChannel::query()->create([
            'code'                => 'zalo-exec-search',
            'name'                => 'Mai - Báo Cáo Malibu Print',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'exec_ext_1',
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);

        $coffeeContact = $chShop->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'cust_coffee',
            'display_name'     => 'KHÁCH VUI COFFE',
            'phone'            => '0909111222',
        ]);
        $coffeeConv = InboxConversation::query()->create([
            'inbox_channel_id' => $chShop->id,
            'inbox_contact_id' => $coffeeContact->id,
            'thread_type'      => 'group',
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
        ]);

        $execContact = $chExec->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'grp_exec',
            'display_name'     => 'Báo Cáo Malibu',
        ]);
        $execConv = InboxConversation::query()->create([
            'inbox_channel_id'  => $chExec->id,
            'inbox_contact_id'  => $execContact->id,
            'thread_type'       => 'group',
            'status'            => 'open',
            'ai_mode'           => ConversationAiMode::AiAuto->value,
            'is_executive_room' => true,
        ]);

        $trainContact = $chShop->contacts()->create([
            'platform'         => InboxPlatform::ZaloPersonal->value,
            'external_user_id' => 'grp_train',
            'display_name'     => 'Dạy Agent',
        ]);
        $trainConv = InboxConversation::query()->create([
            'inbox_channel_id' => $chShop->id,
            'inbox_contact_id' => $trainContact->id,
            'thread_type'      => 'group',
            'status'           => 'pending',
            'ai_mode'          => ConversationAiMode::AiAuto->value,
            'is_training'      => true,
        ]);

        // Bill chuyển khoản hôm nay (17:19 giờ VN = 10:19 UTC ngày 20/12/2026).
        $billMsg = InboxMessage::query()->create([
            'conversation_id'  => $coffeeConv->id,
            'direction'        => MessageDirection::Inbound->value,
            'sender_type'      => MessageSenderType::Customer->value,
            'message_type'     => MessageType::Image->value,
            'content'          => '',
            'attachments_json' => [
                [
                    'type'              => 'image',
                    'url'               => 'https://b-f65-zpg-r.zdn.vn/sample.jpg',
                    'ai_vision_summary' => 'Ảnh chụp màn hình giao dịch VietinBank báo “Chuyển tiền thành công” với số tiền 1,370,000 VND. Người nhận là HO KINH DOANH MALIBU, STK 8607377666 tại BIDV; nội dung: “HO KINH DOANH VUI COFFEE chuyen tien ly nhua”.',
                ],
            ],
            'sent_at'          => Carbon::parse('2026-12-20 10:19:44', 'UTC'),
        ]);

        // Tin cũ hơn 2 ngày không được lọt vào bộ lọc hôm nay.
        InboxMessage::query()->create([
            'conversation_id' => $coffeeConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Bữa em chuyển khoản rồi nha chị',
            'sent_at'         => Carbon::parse('2026-12-17 10:00:00', 'UTC'),
        ]);

        // Tin trong Phòng Điều hành & Phòng Train -> mặc định phải bị loại bỏ.
        InboxMessage::query()->create([
            'conversation_id' => $execConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Hôm nay có ai chuyển tiền không',
            'sent_at'         => Carbon::parse('2026-12-20 12:35:00', 'UTC'),
        ]);
        InboxMessage::query()->create([
            'conversation_id' => $trainConv->id,
            'direction'       => MessageDirection::Inbound->value,
            'sender_type'     => MessageSenderType::Customer->value,
            'message_type'    => MessageType::Text->value,
            'content'         => 'Ví dụ chuyển tiền thành công 999.000đ',
            'sent_at'         => Carbon::parse('2026-12-20 12:36:00', 'UTC'),
        ]);

        // 1. Tìm tiếng Việt có dấu bên trong `ai_vision_summary` + lọc ngày hôm nay (giờ VN) + `has_images: true` + `direction: inbound` + `message_type: image`.
        $res1 = json_decode($tool->execute([
            'keyword'      => 'chuyển tiền',
            'from_date'    => '2026-12-20',
            'to_date'      => '2026-12-20',
            'has_images'   => true,
            'direction'    => 'inbound',
            'message_type' => 'image',
        ], $context), true);

        $this->assertTrue($res1['ok']);
        $this->assertSame(1, $res1['count']);
        $this->assertSame($billMsg->id, $res1['items'][0]['id']);
        $this->assertSame($coffeeConv->id, $res1['items'][0]['conversation_id']);
        $this->assertSame('KHÁCH VUI COFFE', $res1['items'][0]['customer_name']);
        $this->assertSame('20/12/2026 17:19', $res1['items'][0]['sent_at_local']);
        $this->assertStringContainsString('1,370,000 VND', $res1['items'][0]['vision_summaries'][0]);

        // 2. Tìm không dấu ("chuyen tien") vẫn khớp mô tả ảnh có dấu ("Chuyển tiền") & loại bỏ phòng nội bộ.
        $res2 = json_decode($tool->execute([
            'keyword'   => 'chuyen tien',
            'from_date' => '2026-12-20',
            'to_date'   => '2026-12-20',
        ], $context), true);

        $this->assertSame(1, $res2['count']);
        $this->assertSame($billMsg->id, $res2['items'][0]['id']);

        // 3. Truyền channel_id = 0 và conversation_id = 0 nghĩa là quét toàn bộ các kênh.
        $res3 = json_decode($tool->execute([
            'keyword'         => '1,370,000',
            'channel_id'      => 0,
            'conversation_id' => 0,
        ], $context), true);

        $this->assertSame(1, $res3['count']);
        $this->assertSame($billMsg->id, $res3['items'][0]['id']);

        // 4. Bật include_internal_rooms = true -> thấy cả tin trong Phòng Điều hành & Phòng Train.
        $res4 = json_decode($tool->execute([
            'keyword'                => 'chuyển tiền',
            'from_date'              => '2026-12-20',
            'to_date'                => '2026-12-20',
            'include_internal_rooms' => true,
        ], $context), true);

        $this->assertSame(3, $res4['count']);
    }
}
