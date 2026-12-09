<?php

namespace Modules\Customer\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Enums\CustomerNoteType;
use Modules\Customer\Enums\CustomerSource;
use Modules\Customer\Enums\CustomerStatus;
use Modules\Customer\Enums\CustomerType;
use Modules\Customer\Models\Customer;
use Modules\Customer\Models\CustomerNote;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test HTTP API cho module Customer CRM.
 * =====================================================================
 *
 * Kiểm chứng toàn bộ endpoint của module `Customer`:
 * - GET    /v1/admin/customer/customers/options
 * - GET    /v1/admin/customer/customers (phân trang, lọc, tìm kiếm, status_counts)
 * - POST   /v1/admin/customer/customers (tạo mới, tự sinh mã KH, taxonomy, avatar media)
 * - GET    /v1/admin/customer/customers/{id}
 * - PUT    /v1/admin/customer/customers/{id}
 * - DELETE /v1/admin/customer/customers/{id} (xóa mềm)
 * - POST   /v1/admin/customer/customers/{id}/restore (khôi phục)
 * - CRUD nhật ký chăm sóc (`notes`, `pin`, `destroy`)
 * - Kiểm tra phân quyền `customer.view` / `customer.create` / `customer.update` / `customer.manage`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests kèm Bearer Sanctum token + dữ liệu test trong SQLite `:memory:`.
 * - OUTPUT: Assertions kiểm chứng HTTP status, JSON BaseResponse, DB và quan hệ.
 * =====================================================================
 */
class CustomerApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo tập quyền module Customer cho guard `admin` trước mỗi test.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: tạo permissions trong DB test.
     * =====================================================================
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'customer.view',
            'customer.create',
            'customer.update',
            'customer.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * CHỨC NĂNG: Tạo user admin có tập quyền chỉ định phục vụ kiểm thử.
     * INPUT: array<int, string> $perms. OUTPUT: User.
     */
    private function admin(array $perms = [
        'customer.view',
        'customer.create',
        'customer.update',
        'customer.manage',
    ]): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Customer Admin {$seq}",
            'email'    => "customer-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo header Authorization Bearer từ Sanctum token của user.
     * INPUT: User $user. OUTPUT: array<string, string>.
     */
    private function token(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * CHỨC NĂNG: Tạo MediaAsset mẫu phục vụ kiểm tra slot `customer.avatar`.
     * INPUT: string $kind, string $title. OUTPUT: MediaAsset.
     */
    private function makeAsset(string $kind = MediaAsset::KIND_IMAGE, string $title = 'Customer Avatar'): MediaAsset
    {
        return MediaAsset::query()->create([
            'kind'            => $kind,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'customers',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra endpoint `/options` trả đủ danh mục enum, users và channel_groups.
     * INPUT: không. OUTPUT: void.
     */
    public function test_options_returns_enums_users_and_channel_groups(): void
    {
        $user = $this->admin(['customer.view']);
        ChannelGroup::query()->create([
            'name'      => 'Nhóm In Bao Bì',
            'code'      => 'in-bao-bi',
            'is_active' => true,
        ]);

        $res = $this->getJson('/api/v1/admin/customer/customers/options', $this->token($user));

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'customer_types',
                    'statuses',
                    'sources',
                    'note_types',
                    'users',
                    'channel_groups',
                ],
            ]);

        $this->assertCount(2, $res->json('data.customer_types'));
        $this->assertCount(4, $res->json('data.statuses'));
        $this->assertCount(6, $res->json('data.sources'));
    }

    /**
     * CHỨC NĂNG: Kiểm tra tạo mới khách hàng tự sinh mã, đồng bộ avatar và taxonomy.
     * INPUT: không. OUTPUT: void.
     */
    public function test_can_create_customer_with_auto_code_avatar_and_taxonomy(): void
    {
        $user = $this->admin();
        $avatar = $this->makeAsset();
        $category = Category::query()->create([
            'scope' => 'customer',
            'name'  => 'Đại lý sỉ',
        ]);
        $tag = Tag::query()->create([
            'scope' => 'customer',
            'name'  => 'Ưu tiên',
        ]);
        $group = ChannelGroup::query()->create([
            'name'      => 'Nhóm Zalo OA',
            'code'      => 'zalo-oa',
            'is_active' => true,
        ]);

        $res = $this->postJson('/api/v1/admin/customer/customers', [
            'customer_type'    => CustomerType::Business->value,
            'name'             => 'Nguyễn Minh Tuấn',
            'company_name'     => 'Công ty Bao Bì Minh Tuấn',
            'tax_code'         => '0109988776',
            'phone'            => '0901234567',
            'email'            => 'tuan@minhtuan.vn',
            'city'             => 'TP. Hồ Chí Minh',
            'address'          => '123 Lê Lợi, Quận 1',
            'source'           => CustomerSource::Zalo->value,
            'status'           => CustomerStatus::Active->value,
            'assigned_user_id' => $user->id,
            'channel_group_id' => $group->id,
            'avatar_media_id'  => $avatar->id,
            'category_ids'     => [$category->id],
            'tag_ids'          => [$tag->id],
            'new_tags'         => ['Khách tiềm năng lớn'],
            'notes'            => 'Đặt định kỳ 5.000 túi/tháng',
        ], $this->token($user));

        $res->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Nguyễn Minh Tuấn')
            ->assertJsonPath('data.company_name', 'Công ty Bao Bì Minh Tuấn')
            ->assertJsonPath('data.status', CustomerStatus::Active->value)
            ->assertJsonPath('data.avatar_media.id', $avatar->id);

        $code = $res->json('data.code');
        $this->assertMatchesRegularExpression('/^KH-\d{6}$/', $code);

        $customer = Customer::query()->where('code', $code)->firstOrFail();
        $this->assertSame($avatar->id, $customer->mediaItem('avatar')?->id);
        $this->assertCount(1, $customer->categories);
        $this->assertCount(2, $customer->tags);
    }

    /**
     * CHỨC NĂNG: Kiểm tra validation từ chối avatar không phải image và email sai định dạng.
     * INPUT: không. OUTPUT: void.
     */
    public function test_store_rejects_invalid_email_and_non_image_avatar(): void
    {
        $user = $this->admin();
        $video = $this->makeAsset(MediaAsset::KIND_VIDEO, 'Not An Image');

        $res = $this->postJson('/api/v1/admin/customer/customers', [
            'name'            => 'Khách Test Lỗi',
            'email'           => 'not-an-email',
            'avatar_media_id' => $video->id,
        ], $this->token($user));

        $res->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['email', 'avatar_media_id']]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra lọc, tìm kiếm danh sách và thống kê `status_counts`.
     * INPUT: không. OUTPUT: void.
     */
    public function test_index_filters_search_and_returns_status_counts(): void
    {
        $user = $this->admin();

        Customer::factory()->create([
            'code'          => 'KH-100001',
            'name'          => 'Trần Lan Anh',
            'phone'         => '0911222333',
            'status'        => CustomerStatus::Vip->value,
            'customer_type' => CustomerType::Individual->value,
            'source'        => CustomerSource::Facebook->value,
        ]);

        Customer::factory()->create([
            'code'          => 'KH-100002',
            'name'          => 'Lê Văn Bình',
            'phone'         => '0988777666',
            'status'        => CustomerStatus::Lead->value,
            'customer_type' => CustomerType::Business->value,
            'source'        => CustomerSource::Website->value,
        ]);

        $res = $this->getJson('/api/v1/admin/customer/customers?status=vip&search=Lan', $this->token($user));

        $res->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.code', 'KH-100001')
            ->assertJsonPath('data.status_counts.all', 2)
            ->assertJsonPath('data.status_counts.vip', 1)
            ->assertJsonPath('data.status_counts.lead', 1);
    }

    /**
     * CHỨC NĂNG: Kiểm tra cập nhật, xóa mềm và khôi phục hồ sơ khách hàng.
     * INPUT: không. OUTPUT: void.
     */
    public function test_update_soft_delete_and_restore_customer(): void
    {
        $user = $this->admin();
        $customer = Customer::factory()->create([
            'name'   => 'Phạm Hồng Sơn',
            'status' => CustomerStatus::Lead->value,
        ]);

        $updateRes = $this->putJson("/api/v1/admin/customer/customers/{$customer->id}", [
            'name'   => 'Phạm Hồng Sơn (Đã chốt)',
            'status' => CustomerStatus::Vip->value,
        ], $this->token($user));

        $updateRes->assertOk()
            ->assertJsonPath('data.name', 'Phạm Hồng Sơn (Đã chốt)')
            ->assertJsonPath('data.status', CustomerStatus::Vip->value);

        $deleteRes = $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($user));
        $deleteRes->assertNoContent();
        $this->assertSoftDeleted('customers', ['id' => $customer->id]);

        $trashedRes = $this->getJson('/api/v1/admin/customer/customers?status=trashed', $this->token($user));
        $trashedRes->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.id', $customer->id);

        $restoreRes = $this->postJson("/api/v1/admin/customer/customers/{$customer->id}/restore", [], $this->token($user));
        $restoreRes->assertOk()
            ->assertJsonPath('data.id', $customer->id);

        $this->assertDatabaseHas('customers', [
            'id'         => $customer->id,
            'deleted_at' => null,
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra thêm, ghim và xóa nhật ký chăm sóc khách hàng.
     * INPUT: không. OUTPUT: void.
     */
    public function test_customer_notes_create_pin_and_delete(): void
    {
        $user = $this->admin();
        $customer = Customer::factory()->create([
            'last_contacted_at' => null,
        ]);

        $createRes = $this->postJson("/api/v1/admin/customer/customers/{$customer->id}/notes", [
            'type'      => CustomerNoteType::Call->value,
            'content'   => 'Đã gọi xác nhận kích thước túi 25x35cm',
            'is_pinned' => false,
        ], $this->token($user));

        $createRes->assertCreated()
            ->assertJsonPath('data.type', CustomerNoteType::Call->value)
            ->assertJsonPath('data.is_pinned', false);

        $noteId = $createRes->json('data.id');
        $this->assertNotNull($customer->fresh()->last_contacted_at);

        $pinRes = $this->patchJson("/api/v1/admin/customer/customers/{$customer->id}/notes/{$noteId}/pin", [], $this->token($user));
        $pinRes->assertOk()
            ->assertJsonPath('data.is_pinned', true);

        $showRes = $this->getJson("/api/v1/admin/customer/customers/{$customer->id}", $this->token($user));
        $showRes->assertOk()
            ->assertJsonPath('data.customer_notes_count', 1)
            ->assertJsonPath('data.customer_notes.0.id', $noteId);

        $delRes = $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}/notes/{$noteId}", [], $this->token($user));
        $delRes->assertNoContent();
        $this->assertSame(0, CustomerNote::query()->whereKey($noteId)->count());
    }

    /**
     * CHỨC NĂNG: Kiểm tra chặn truy cập 403 khi tài khoản thiếu quyền tương ứng.
     * INPUT: không. OUTPUT: void.
     */
    public function test_permissions_enforce_access_control(): void
    {
        $viewerOnly = $this->admin(['customer.view']);
        $noPerms = $this->admin([]);
        $customer = Customer::factory()->create();

        $this->getJson('/api/v1/admin/customer/customers', $this->token($noPerms))
            ->assertForbidden();

        $this->postJson('/api/v1/admin/customer/customers', ['name' => 'Test'], $this->token($viewerOnly))
            ->assertForbidden();

        $this->putJson("/api/v1/admin/customer/customers/{$customer->id}", ['name' => 'Update'], $this->token($viewerOnly))
            ->assertForbidden();

        $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($viewerOnly))
            ->assertForbidden();
    }
}
