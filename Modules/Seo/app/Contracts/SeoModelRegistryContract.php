<?php

namespace Modules\Seo\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry quản lý whitelist Domain Model được phép SEO.
 * =====================================================================
 *
 * Cho phép các module nghiệp vụ tầng trên (Product, Post, LandingPage...)
 * đăng ký model qua `SeoModelRegistryContract` trong `RegisterCore` lúc `boot()`
 * mà không phụ thuộc trực tiếp vào class cài đặt cụ thể của module `Seo`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(string $class) : thêm model (FQCN dùng `HasSeoMeta`) vào whitelist.
 * - has(string $class)      : kiểm tra model đã thuộc whitelist chưa.
 * - models()                : trả danh sách toàn bộ FQCN model đã đăng ký.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : FQCN của Model cần bật SEO.
 * - OUTPUT: Trạng thái whitelist và danh sách model hợp lệ.
 * =====================================================================
 */
interface SeoModelRegistryContract
{
    /**
     * CHỨC NĂNG: Đăng ký model được phép SEO vào whitelist.
     * INPUT: string $class (FQCN). OUTPUT: void.
     */
    public function register(string $class): void;

    /**
     * CHỨC NĂNG: Kiểm tra model đã đăng ký trong whitelist SEO hay chưa.
     * INPUT: string $class (FQCN). OUTPUT: bool.
     */
    public function has(string $class): bool;

    /**
     * CHỨC NĂNG: Trả về danh sách FQCN toàn bộ model đã đăng ký SEO.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function models(): array;
}
