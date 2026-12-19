<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test phân trang lịch sử tin nhắn trên ô chat
 * OmniInbox theo cài đặt `chat_messages_page_size` (100 / 150 / 200)
 * và con trỏ `before_id` phục vụ auto-load khi cuộn lên đỉnh.
 * =====================================================================
 */
class ConversationMessagesPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        static $seq = 0;
        $seq++;

        return User::query()->create([
            'name'     => "Pagination Admin {$seq}",
            'email'    => "pagination-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);
    }

    private function seedConversationWithMessages(int $count): InboxConversation
    {
        static $seq = 0;
        $seq++;

        $channel = InboxChannel::query()->create([
            'name'                => "Fanpage Paginate {$seq}",
            'code'                => "fp_paginate_{$seq}",
            'platform'            => InboxPlatform::FacebookMessenger->value,
            'external_account_id' => "PAGE_PG_{$seq}",
            'status'              => ChannelStatus::Active->value,
            'default_ai_mode'     => ConversationAiMode::AiDraft->value,
        ]);

        $contact = InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => InboxPlatform::FacebookMessenger->value,
            'external_user_id' => "PSID_PG_{$seq}",
            'display_name'     => "Khách Paginate {$seq}",
        ]);

        $conversation = InboxConversation::query()->create([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiDraft->value,
        ]);

        $now = now()->subMinutes($count + 5);
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $ts = $now->copy()->addSeconds($i);
            $rows[] = [
                'conversation_id' => $conversation->id,
                'direction'       => MessageDirection::Inbound->value,
                'sender_type'     => MessageSenderType::Customer->value,
                'message_type'    => MessageType::Text->value,
                'content'         => "Tin nhắn số {$i}",
                'delivery_status' => MessageDeliveryStatus::Delivered->value,
                'sent_at'         => $ts,
                'created_at'      => $ts,
                'updated_at'      => $ts,
            ];
        }

        InboxMessage::query()->insert($rows);

        return $conversation;
    }

    public function test_show_returns_newest_messages_according_to_page_size_and_paginates_older_with_before_id(): void
    {
        Sanctum::actingAs($this->adminUser());

        $conversation = $this->seedConversationWithMessages(230);

        // Mặc định chat_messages_page_size = 100 -> trả 100 tin mới nhất (#131..#230) theo thứ tự tăng dần.
        $showRes = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.has_more_messages', true)
            ->assertJsonPath('data.messages_page_size', 100);

        $firstPage = $showRes->json('data.messages');
        $this->assertCount(100, $firstPage);
        $this->assertSame('Tin nhắn số 131', $firstPage[0]['content']);
        $this->assertSame('Tin nhắn số 230', $firstPage[99]['content']);

        // Cuộn lên đỉnh lần 1 -> tải 100 tin ngay trước tin #131 (#31..#130).
        $cursor1 = $firstPage[0]['id'];
        $olderRes1 = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/messages?before_id={$cursor1}")
            ->assertOk()
            ->assertJsonPath('data.has_more', true)
            ->assertJsonPath('data.limit', 100);

        $older1 = $olderRes1->json('data.items');
        $this->assertCount(100, $older1);
        $this->assertSame('Tin nhắn số 31', $older1[0]['content']);
        $this->assertSame('Tin nhắn số 130', $older1[99]['content']);
        $this->assertSame($older1[0]['id'], $olderRes1->json('data.next_before_id'));

        // Cuộn lên đỉnh lần 2 -> tải 30 tin còn lại (#1..#30), has_more = false.
        $cursor2 = $olderRes1->json('data.next_before_id');
        $olderRes2 = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}/messages?before_id={$cursor2}")
            ->assertOk()
            ->assertJsonPath('data.has_more', false)
            ->assertJsonPath('data.next_before_id', null);

        $older2 = $olderRes2->json('data.items');
        $this->assertCount(30, $older2);
        $this->assertSame('Tin nhắn số 1', $older2[0]['content']);
        $this->assertSame('Tin nhắn số 30', $older2[29]['content']);
    }

    public function test_show_respects_configured_chat_messages_page_size_setting(): void
    {
        Sanctum::actingAs($this->adminUser());

        $settings = app(OmniInboxSettings::class);
        $settings->chat_messages_page_size = 150;
        $settings->save();

        $conversation = $this->seedConversationWithMessages(180);

        $res = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.has_more_messages', true)
            ->assertJsonPath('data.messages_page_size', 150);

        $messages = $res->json('data.messages');
        $this->assertCount(150, $messages);
        $this->assertSame('Tin nhắn số 31', $messages[0]['content']);
        $this->assertSame('Tin nhắn số 180', $messages[149]['content']);

        // Khi nâng lên 200 cho hội thoại chỉ có 180 tin -> has_more_messages = false.
        $settings->chat_messages_page_size = 200;
        $settings->save();

        $res200 = $this->getJson("/api/v1/admin/omni-inbox/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.has_more_messages', false)
            ->assertJsonPath('data.messages_page_size', 200);

        $this->assertCount(180, $res200->json('data.messages'));
    }

    public function test_chat_messages_page_size_validation_only_allows_100_150_200(): void
    {
        $rules = ['chat_messages_page_size' => OmniInboxSettings::validationRules()['chat_messages_page_size']];

        foreach ([100, 150, 200] as $valid) {
            $this->assertFalse(Validator::make(['chat_messages_page_size' => $valid], $rules)->fails());
        }

        foreach ([50, 120, 250, 0] as $invalid) {
            $this->assertTrue(Validator::make(['chat_messages_page_size' => $invalid], $rules)->fails());
        }
    }
}
