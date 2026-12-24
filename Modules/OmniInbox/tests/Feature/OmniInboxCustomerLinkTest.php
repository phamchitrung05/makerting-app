<?php

namespace Modules\OmniInbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\InboxCustomerLinkService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test liên kết & đồng bộ `inbox_contacts` với `customers`.
 * =====================================================================
 */
class OmniInboxCustomerLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function adminUser(): User
    {
        return User::query()->create([
            'name'     => 'Admin Test',
            'email'    => 'admin-link-' . uniqid() . '@example.com',
            'password' => Hash::make('secret123'),
        ]);
    }

    protected function makeConversation(array $contactOverrides = [], array $convOverrides = []): InboxConversation
    {
        $channel = InboxChannel::query()->create([
            'name'       => 'Zalo Test',
            'code'       => 'zalo-' . uniqid(),
            'platform'   => InboxPlatform::ZaloPersonal->value,
            'status'     => 'connected',
            'is_active'  => true,
        ]);

        $contact = InboxContact::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'platform'         => $channel->platform,
            'external_user_id' => 'ext-' . uniqid(),
            'display_name'     => 'Khách Test',
        ], $contactOverrides));

        return InboxConversation::query()->create(array_merge([
            'inbox_channel_id' => $channel->id,
            'inbox_contact_id' => $contact->id,
            'status'           => 'open',
            'ai_mode'          => ConversationAiMode::AiDraft->value,
        ], $convOverrides));
    }

    public function test_auto_links_unique_phone_and_normalizes_format(): void
    {
        $customer = Customer::query()->create([
            'name'      => 'Chị Hoa',
            'phone'     => '0909.111.222',
            'is_active' => true,
        ]);

        $conv = $this->makeConversation(['phone' => '+84 909 111 222']);
        $result = app(InboxCustomerLinkService::class)->autoLinkIfUnique($conv->contact, $conv);

        $this->assertSame('linked', $result['status']);
        $conv->contact->refresh();
        $this->assertSame($customer->id, $conv->contact->customer_id);
        $this->assertSame(InboxCustomerLinkService::SOURCE_AUTO_PHONE, $conv->contact->customer_link_source);
    }

    public function test_skips_placeholder_phones_and_internal_rooms(): void
    {
        Customer::query()->create([
            'name'      => 'Placeholder 1',
            'phone'     => '0000000001',
            'is_active' => true,
        ]);
        Customer::query()->create([
            'name'      => 'Khách Thật',
            'phone'     => '0988777666',
            'is_active' => true,
        ]);

        $placeholderConv = $this->makeConversation(['phone' => '0000000001']);
        $service = app(InboxCustomerLinkService::class);
        $this->assertSame('missing_phone', $service->autoLinkIfUnique($placeholderConv->contact, $placeholderConv)['status']);

        $trainingConv = $this->makeConversation(['phone' => '0988777666'], ['is_training' => true]);
        $this->assertSame('internal_skipped', $service->autoLinkIfUnique($trainingConv->contact, $trainingConv)['status']);

        Sanctum::actingAs($this->adminUser());
        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$trainingConv->id}/customer/sync")
            ->assertStatus(422);
    }

    public function test_sync_returns_ambiguous_when_multiple_customers_share_phone(): void
    {
        Sanctum::actingAs($this->adminUser());

        $c1 = Customer::query()->create(['name' => 'Khách A', 'phone' => '0912345678', 'is_active' => true]);
        $c2 = Customer::query()->create(['name' => 'Khách B', 'phone' => '0912.345.678', 'is_active' => true]);

        $conv = $this->makeConversation(['phone' => '0912 345 678']);

        $res = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/sync")
            ->assertOk()
            ->json('data');

        $this->assertSame('ambiguous', $res['status']);
        $this->assertCount(2, $res['candidates']);
        $this->assertNull($conv->contact->fresh()->customer_id);

        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/link", [
            'customer_id' => $c2->id,
        ])->assertOk();

        $this->assertSame($c2->id, $conv->contact->fresh()->customer_id);
        $this->assertSame(InboxCustomerLinkService::SOURCE_MANUAL, $conv->contact->fresh()->customer_link_source);
        $this->assertNotSame($c1->id, $conv->contact->fresh()->customer_id);
    }

    public function test_staff_contact_update_auto_links_and_sync_fills_blank_fields_and_reports_diffs(): void
    {
        Sanctum::actingAs($this->adminUser());

        $customer = Customer::query()->create([
            'name'      => 'Anh Minh',
            'phone'     => '0933444555',
            'address'   => null,
            'is_active' => true,
        ]);

        $conv = $this->makeConversation(['phone' => null, 'address' => '123 Lê Lợi']);

        $patchRes = $this->patchJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}", [
            'contact' => [
                'phone'   => '0933.444.555',
                'address' => '123 Lê Lợi',
            ],
        ])->assertOk()->json('data');

        $this->assertSame($customer->id, $patchRes['contact']['customer_id']);
        $this->assertSame('Anh Minh', $patchRes['contact']['customer']['name']);

        $syncRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/sync")
            ->assertOk()
            ->json('data');

        $this->assertSame('already_linked', $syncRes['status']);
        $this->assertContains('address', $syncRes['filled_fields']);
        $this->assertSame('123 Lê Lợi', $customer->fresh()->address);

        $conv->contact->update(['address' => '456 Nguyễn Huệ']);
        $diffRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/sync")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $diffRes['diffs']);
        $this->assertSame('address', $diffRes['diffs'][0]['field']);
        $this->assertSame('123 Lê Lợi', $customer->fresh()->address);

        $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/push-fields", [
            'fields'    => ['address'],
            'overwrite' => true,
        ])->assertOk();

        $this->assertSame('456 Nguyễn Huệ', $customer->fresh()->address);
    }

    public function test_create_and_link_and_unlink_flow(): void
    {
        Sanctum::actingAs($this->adminUser());

        $conv = $this->makeConversation([
            'display_name' => 'Khách Mới',
            'phone'        => '0977111222',
            'address'      => 'Quy Nhơn',
        ]);

        $syncRes = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/sync")
            ->assertOk()
            ->json('data');
        $this->assertSame('not_found', $syncRes['status']);

        $created = $this->postJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/create-and-link", [
            'name'    => 'Khách Mới CRM',
            'phone'   => '0977111222',
            'address' => 'Quy Nhơn',
        ])->assertCreated()->json('data');

        $customerId = (int) $created['customer']['id'];
        $this->assertSame($customerId, $conv->contact->fresh()->customer_id);
        $this->assertSame(InboxCustomerLinkService::SOURCE_CREATED_FROM_CHAT, $conv->contact->fresh()->customer_link_source);

        $this->deleteJson("/api/v1/admin/omni-inbox/conversations/{$conv->id}/customer/link")
            ->assertOk();

        $this->assertNull($conv->contact->fresh()->customer_id);
        $this->assertDatabaseHas('customers', ['id' => $customerId]);
    }

    public function test_artisan_command_dry_run_and_apply(): void
    {
        $customer = Customer::query()->create([
            'name'      => 'Khách Cũ',
            'phone'     => '0966555444',
            'is_active' => true,
        ]);

        $conv = $this->makeConversation(['phone' => '0966 555 444']);

        $this->artisan('omni-inbox:link-customers', ['--dry-run' => true])
            ->assertSuccessful();
        $this->assertNull($conv->contact->fresh()->customer_id);

        $this->artisan('omni-inbox:link-customers')
            ->assertSuccessful();
        $this->assertSame($customer->id, $conv->contact->fresh()->customer_id);
    }

    public function test_ai_update_contact_info_auto_syncs_phone_and_address_only_for_linked_customer(): void
    {
        $linkedCustomer = Customer::query()->create([
            'name'      => 'Khách Đã Đồng Bộ',
            'phone'     => '0901111222',
            'address'   => 'Địa chỉ cũ',
            'is_active' => true,
        ]);

        $linkedConv = $this->makeConversation([
            'phone'                => '0901111222',
            'address'              => 'Địa chỉ cũ',
            'customer_id'          => $linkedCustomer->id,
            'customer_linked_at'   => now(),
            'customer_link_source' => InboxCustomerLinkService::SOURCE_MANUAL,
        ]);

        $unlinkedConv = $this->makeConversation([
            'phone'   => '0903333444',
            'address' => 'Địa chỉ chat cũ',
        ]);

        $tool = new \Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool();

        // 1. Khách ĐÃ đồng bộ -> tự đẩy cả phone & address mới sang bảng `customers`.
        $linkedRes = json_decode($tool->execute([
            'phone'   => '0988 777 666',
            'address' => '93 Lê Văn Thủ, Quy Nhơn',
        ], new \Modules\AiAgentStudio\DTOs\AgentExecutionContext(variables: [
            'inbox_conversation_id' => $linkedConv->id,
        ])), true);

        $this->assertTrue($linkedRes['ok']);
        $this->assertSame(['phone', 'address'], $linkedRes['crm_synced_fields']);
        $this->assertSame('0988777666', $linkedCustomer->fresh()->phone);
        $this->assertSame('93 Lê Văn Thủ, Quy Nhơn', $linkedCustomer->fresh()->address);
        $this->assertSame('0988777666', $linkedConv->contact->fresh()->phone);

        // 2. Khách CHƯA đồng bộ -> chỉ cập nhật `inbox_contacts`, KHÔNG tạo mới/ghi đè `customers`.
        $customerCountBefore = Customer::query()->count();
        $unlinkedRes = json_decode($tool->execute([
            'phone'   => '0977 666 555',
            'address' => 'Địa chỉ chat mới',
        ], new \Modules\AiAgentStudio\DTOs\AgentExecutionContext(variables: [
            'inbox_conversation_id' => $unlinkedConv->id,
        ])), true);

        $this->assertTrue($unlinkedRes['ok']);
        $this->assertSame([], $unlinkedRes['crm_synced_fields']);
        $this->assertSame('0977666555', $unlinkedConv->contact->fresh()->phone);
        $this->assertSame('Địa chỉ chat mới', $unlinkedConv->contact->fresh()->address);
        $this->assertNull($unlinkedConv->contact->fresh()->customer_id);
        $this->assertSame($customerCountBefore, Customer::query()->count());
    }
}
