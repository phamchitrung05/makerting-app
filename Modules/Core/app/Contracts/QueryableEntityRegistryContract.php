<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry tập hợp các `QueryableEntityContract`
 * để Universal Data Query Tool (`studio.query_data`) tra cứu và kiểm quyền.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()           : đăng ký hoặc ghi đè 1 nguồn dữ liệu đọc theo khóa `entity()`.
 * - has() / get() / all(): kiểm tra và truy xuất các entity đã đăng ký.
 * - resolveMany()        : lấy danh sách entity khớp mảng khóa truyền vào.
 * - describeForCatalog() : xuất metadata schema phục vụ Studio UI và system prompt Agent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các đối tượng `QueryableEntityContract` đăng ký qua `RegisterAiStudio`.
 * - OUTPUT: Kho tra cứu entity và danh mục metadata chuẩn hóa.
 * =====================================================================
 */
interface QueryableEntityRegistryContract
{
    /**
     * CHỨC NĂNG: Đăng ký (hoặc cập nhật nếu trùng `entity()`) một nguồn dữ liệu đọc.
     * INPUT: QueryableEntityContract $entity. OUTPUT: void.
     */
    public function register(QueryableEntityContract $entity): void;

    /**
     * CHỨC NĂNG: Kiểm tra khóa entity đã được đăng ký chưa.
     * INPUT: string $entityKey. OUTPUT: bool.
     */
    public function has(string $entityKey): bool;

    /**
     * CHỨC NĂNG: Lấy implementation theo khóa entity (null nếu chưa đăng ký).
     * INPUT: string $entityKey. OUTPUT: ?QueryableEntityContract.
     */
    public function get(string $entityKey): ?QueryableEntityContract;

    /**
     * CHỨC NĂNG: Trả về toàn bộ map `entityKey => QueryableEntityContract`.
     * INPUT: không. OUTPUT: array<string, QueryableEntityContract>.
     *
     * @return array<string, QueryableEntityContract>
     */
    public function all(): array;

    /**
     * CHỨC NĂNG: Rút các `QueryableEntityContract` khớp danh sách khóa truyền vào (bỏ qua khóa chưa đăng ký).
     * INPUT: list<string> $entityKeys. OUTPUT: list<QueryableEntityContract>.
     *
     * @param  list<string>  $entityKeys
     * @return list<QueryableEntityContract>
     */
    public function resolveMany(array $entityKeys): array;

    /**
     * CHỨC NĂNG: Xuất metadata danh mục entity (dùng cho API Studio UI & sinh schema prompt cho Agent).
     * INPUT: ?list<string> $onlyKeys (null = lấy toàn bộ; mảng = chỉ lọc theo danh sách).
     * OUTPUT: list<array<string, mixed>>.
     *
     * @param  list<string>|null  $onlyKeys
     * @return list<array<string, mixed>>
     */
    public function describeForCatalog(?array $onlyKeys = null): array;
}
