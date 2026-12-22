<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Modules\Order\Services\OrderPrintDocumentService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test đính kèm tệp riêng theo từng dòng `order_items`
 * (`slot = order_item.attachments`), đảm bảo lưu đúng từng dòng và dọn
 * sạch `media_asset_usages` cũ khi cập nhật lại danh sách sản phẩm.
 * =====================================================================
 */
class OrderItemAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = ['order.view', 'order.create', 'order.update', 'order.manage'];
        foreach ($perms as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }

        $user = User::query()->create([
            'name'     => 'Order Attachment Admin',
            'email'    => 'order-att-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo($perms);

        return $user;
    }

    private function createMediaAsset(string $title): MediaAsset
    {
        return MediaAsset::query()->create([
            'title'           => $title,
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'checksum_sha256' => hash('sha256', $title . uniqid()),
        ]);
    }

    public function test_order_item_slot_is_registered_and_persists_per_row_with_cleanup_on_update(): void
    {
        Sanctum::actingAs($this->adminUser());

        $registry = app(MediaSlotRegistry::class);
        $this->assertTrue($registry->has('order_item.attachments'));

        $fileA = $this->createMediaAsset('File Ly 12oz');
        $fileB = $this->createMediaAsset('File Ly 16oz');
        $fileC = $this->createMediaAsset('File Mới');

        $createRes = $this->postJson('/api/v1/admin/order/orders', [
            'customer_name'   => 'Khách In Ly',
            'customer_phone'  => '0901234567',
            'create_customer' => true,
            'items'           => [
                [
                    'product_name'         => 'Ly 12oz',
                    'quantity'             => 100,
                    'unit_price'           => 1000,
                    'attachment_media_ids' => [$fileA->id],
                ],
                [
                    'product_name'         => 'Ly 16oz',
                    'quantity'             => 200,
                    'unit_price'           => 1200,
                    'attachment_media_ids' => [$fileB->id],
                ],
            ],
        ])->assertCreated();

        $orderId = (int) $createRes->json('data.id');
        $items = $createRes->json('data.items');

        $this->assertCount(2, $items);
        $this->assertSame([$fileA->id], $items[0]['attachment_media_ids']);
        $this->assertSame('File Ly 12oz', $items[0]['attachments'][0]['title']);
        $this->assertSame([$fileB->id], $items[1]['attachment_media_ids']);
        $this->assertSame('File Ly 16oz', $items[1]['attachments'][0]['title']);

        $this->assertSame(
            2,
            MediaAssetUsage::query()->where('slot', 'order_item.attachments')->count(),
        );

        // Cập nhật đơn: giữ dòng 1 đổi sang fileC, bỏ dòng 2 -> usage cũ phải được dọn sạch
        $updateRes = $this->putJson("/api/v1/admin/order/orders/{$orderId}", [
            'items' => [
                [
                    'product_name'         => 'Ly 12oz',
                    'quantity'             => 150,
                    'unit_price'           => 1000,
                    'attachment_media_ids' => [$fileC->id],
                ],
            ],
        ])->assertOk();

        $updatedItems = $updateRes->json('data.items');
        $this->assertCount(1, $updatedItems);
        $this->assertSame([$fileC->id], $updatedItems[0]['attachment_media_ids']);

        $remainingUsages = MediaAssetUsage::query()
            ->where('slot', 'order_item.attachments')
            ->get();
        $this->assertCount(1, $remainingUsages);
        $this->assertSame((new OrderItem())->getMorphClass(), $remainingUsages[0]->linkable_type);
        $this->assertSame((int) $updatedItems[0]['id'], (int) $remainingUsages[0]->linkable_id);
        $this->assertSame($fileC->id, (int) $remainingUsages[0]->media_asset_id);
    }

    public function test_order_item_note_persists_without_triggering_service_fee(): void
    {
        Sanctum::actingAs($this->adminUser());

        $res = $this->postJson('/api/v1/admin/order/orders', [
            'customer_name'   => 'Khách Ghi Chú',
            'customer_phone'  => '0909876543',
            'create_customer' => true,
            'items'           => [
                [
                    'product_name' => 'Ly 12oz',
                    'quantity'     => 100,
                    'unit_price'   => 1000,
                    'note'         => 'Giao kèm nắp cầu',
                ],
            ],
        ])->assertCreated();

        $this->assertSame('Giao kèm nắp cầu', $res->json('data.items.0.note'));
        $this->assertSame(0.0, (float) $res->json('data.items.0.service_total'));
        $this->assertSame(0.0, (float) $res->json('data.service_fee'));
        $this->assertSame(100000.0, (float) $res->json('data.total_amount'));

        $orderId = (int) $res->json('data.id');
        $updated = $this->putJson("/api/v1/admin/order/orders/{$orderId}", [
            'items' => [
                [
                    'product_name' => 'Ly 12oz',
                    'sku'          => 'LY-12OZ',
                    'quantity'     => 100,
                    'unit_price'   => 1000,
                    'note'         => 'Đổi sang nắp bằng',
                ],
            ],
        ])->assertOk();

        $this->assertSame('Đổi sang nắp bằng', $updated->json('data.items.0.note'));
        $this->assertSame(0.0, (float) $updated->json('data.service_fee'));

        $order = Order::query()->with(['customer', 'items'])->findOrFail($orderId);
        $printDoc = app(OrderPrintDocumentService::class)->buildDocument($order);
        $this->assertSame(['SKU: LY-12OZ', 'Đổi sang nắp bằng'], $printDoc['items'][0]['description']);
        $renderedHtml = app(OrderPrintDocumentService::class)->renderOrder($order);
        $this->assertStringContainsString('SKU: LY-12OZ', $renderedHtml);
        $this->assertStringContainsString('Đổi sang nắp bằng', $renderedHtml);
        $this->assertStringNotContainsString('Ghi chú: Đổi sang nắp bằng', $renderedHtml);
    }
}
