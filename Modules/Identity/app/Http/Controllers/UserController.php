<?php

namespace Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Identity\Http\Requests\UserStoreRequest;
use Modules\Identity\Http\Requests\UserUpdateRequest;
use Modules\Identity\Http\Resources\UserResource;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD quản lý tài khoản nhân sự nội bộ
 * (`Modules\Identity\Models\User`) kèm gán vai trò & nhóm kênh.
 * =====================================================================
 *
 * Bảo vệ bằng quyền `users.view` (xem danh sách/options) và `users.manage`
 * (tạo/sửa/xóa nhân sự), đồng thời chặn tự xóa tài khoản đang đăng nhập
 * hoặc gỡ quyền `super-admin` cuối cùng gây khóa hệ thống.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): trả danh sách vai trò (guard `admin`) và nhóm kênh phục vụ form.
 * - index(Request $request): danh sách nhân sự phân trang có lọc tìm kiếm & vai trò.
 * - store(UserStoreRequest $request): tạo mới tài khoản + gán vai trò + gán nhóm kênh.
 * - show(User $user): trả chi tiết 1 nhân sự kèm `roles`, `channelGroups`.
 * - update(UserUpdateRequest $request, User $user): cập nhật hồ sơ, đổi mật khẩu (nếu nhập) & sync vai trò/nhóm kênh.
 * - destroy(Request $request, User $user): xóa tài khoản nhân sự an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests quản lý nhân sự (`/api/v1/admin/identity/users`).
 * - OUTPUT: JSON chuẩn `BaseResponse` bọc `UserResource` hoặc `dataTable`.
 * =====================================================================
 */
class UserController extends Controller
{
    /**
     * CHỨC NĂNG: Trả danh sách vai trò và nhóm kênh dùng cho bộ lọc & form tạo/sửa User.
     * INPUT: không.
     * OUTPUT: JsonResponse {roles, channel_groups}.
     */
    public function options(): JsonResponse
    {
        $roles = Role::query()
            ->where('guard_name', 'admin')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Role $r): array => [
                'id'   => $r->id,
                'name' => $r->name,
            ])
            ->values();

        $channelGroups = ChannelGroup::query()
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(static fn (ChannelGroup $g): array => [
                'id'   => $g->id,
                'name' => $g->name,
                'code' => $g->code,
            ])
            ->values();

        return BaseResponse::success([
            'roles'          => $roles,
            'channel_groups' => $channelGroups,
        ], 'Lấy tùy chọn nhân sự thành công');
    }

    /**
     * CHỨC NĂNG: Liệt kê danh sách tài khoản nhân sự phân trang theo từ khóa & vai trò.
     * INPUT: Request (`search`, `role`, `itemsPerPage`, `per_page`).
     * OUTPUT: JsonResponse chuẩn `BaseResponse::dataTable`.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('itemsPerPage', $request->integer('per_page', 15))));
        $search = trim((string) $request->query('search', ''));
        $roleFilter = trim((string) $request->query('role', ''));

        $paginator = User::query()
            ->with(['roles', 'channelGroups'])
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when($roleFilter !== '', static fn ($q) => $q->role($roleFilter, 'admin'))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->appends($request->query());

        return BaseResponse::dataTable(
            $paginator->setCollection(
                UserResource::collection($paginator->getCollection())->collection
            )
        );
    }

    /**
     * CHỨC NĂNG: Tạo mới tài khoản nhân sự nội bộ kèm vai trò và nhóm kênh phụ trách.
     * INPUT: UserStoreRequest.
     * OUTPUT: JsonResponse (HTTP 201) bọc `UserResource`.
     */
    public function store(UserStoreRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data): User {
            /** @var User $user */
            $user = User::query()->create([
                'name'              => trim((string) $data['name']),
                'email'             => mb_strtolower(trim((string) $data['email'])),
                'password'          => Hash::make((string) $data['password']),
                'email_verified_at' => now(),
            ]);

            if (! empty($data['roles']) && is_array($data['roles'])) {
                $user->syncRoles($data['roles']);
            }

            if (! empty($data['channel_group_ids']) && is_array($data['channel_group_ids'])) {
                $syncData = [];
                foreach ($data['channel_group_ids'] as $groupId) {
                    $syncData[(int) $groupId] = ['role_in_group' => 'member'];
                }
                $user->channelGroups()->sync($syncData);
            }

            return $user->fresh(['roles', 'channelGroups']);
        });

        return BaseResponse::created(new UserResource($user), 'Tạo tài khoản nhân sự thành công');
    }

    /**
     * CHỨC NĂNG: Lấy thông tin chi tiết một tài khoản nhân sự.
     * INPUT: User $user.
     * OUTPUT: JsonResponse bọc `UserResource`.
     */
    public function show(User $user): JsonResponse
    {
        return BaseResponse::success(
            new UserResource($user->load(['roles', 'channelGroups'])),
            'Lấy thông tin nhân sự thành công',
        );
    }

    /**
     * CHỨC NĂNG: Cập nhật thông tin, mật khẩu (tùy chọn), vai trò & nhóm kênh cho nhân sự.
     * INPUT: UserUpdateRequest $request, User $user.
     * OUTPUT: JsonResponse bọc `UserResource` hoặc HTTP 409 nếu tự tước quyền `super-admin`.
     */
    public function update(UserUpdateRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();

        if (
            array_key_exists('roles', $data)
            && $user->hasRole('super-admin')
            && ! in_array('super-admin', $data['roles'] ?? [], true)
            && ($request->user()?->id === $user->id || User::role('super-admin', 'admin')->count() <= 1)
        ) {
            return BaseResponse::error(
                'Không thể gỡ vai trò super-admin của chính bạn hoặc tài khoản quản trị tối cao cuối cùng.',
                Response::HTTP_CONFLICT,
            );
        }

        $updated = DB::transaction(function () use ($user, $data): User {
            $updates = [];
            if (array_key_exists('name', $data)) {
                $updates['name'] = trim((string) $data['name']);
            }
            if (array_key_exists('email', $data)) {
                $updates['email'] = mb_strtolower(trim((string) $data['email']));
            }
            if (! empty($data['password'])) {
                $updates['password'] = Hash::make((string) $data['password']);
            }

            if ($updates !== []) {
                $user->forceFill($updates)->save();
            }

            if (array_key_exists('roles', $data)) {
                $user->syncRoles($data['roles'] ?? []);
            }

            if (array_key_exists('channel_group_ids', $data)) {
                $syncData = [];
                foreach ($data['channel_group_ids'] ?? [] as $groupId) {
                    $syncData[(int) $groupId] = ['role_in_group' => 'member'];
                }
                $user->channelGroups()->sync($syncData);
            }

            return $user->fresh(['roles', 'channelGroups']);
        });

        return BaseResponse::success(new UserResource($updated), 'Cập nhật tài khoản nhân sự thành công');
    }

    /**
     * CHỨC NĂNG: Xóa tài khoản nhân sự (chặn tự xóa bản thân hoặc `super-admin` cuối cùng).
     * INPUT: Request $request, User $user.
     * OUTPUT: JsonResponse HTTP 204 hoặc 409 Conflict.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($request->user()?->id === $user->id) {
            return BaseResponse::error('Không thể tự xóa tài khoản đang đăng nhập.', Response::HTTP_CONFLICT);
        }

        if ($user->hasRole('super-admin') && User::role('super-admin', 'admin')->count() <= 1) {
            return BaseResponse::error('Không thể xóa tài khoản super-admin cuối cùng.', Response::HTTP_CONFLICT);
        }

        $user->tokens()->delete();
        $user->delete();

        return BaseResponse::noContent();
    }
}
