<?php

namespace Modules\Seo\Contracts;

use Illuminate\Database\Eloquent\Model;
use Modules\Seo\Models\SeoMetadata;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng dịch vụ đọc & đồng bộ siêu dữ liệu SEO đa hình.
 * =====================================================================
 *
 * Tách phụ thuộc chéo giữa module nghiệp vụ (`Product`, `Post`...) với
 * `Modules\Seo`: module tầng trên chỉ inject hoặc resolve `SeoMetadataServiceContract`
 * để `resolve()` meta đã fallback hoặc `sync()` ghi đè bảng `seo_metadata`,
 * thay vì gọi thẳng vào `SyncSeoMetadataAction` hay `SeoMetadataService`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolve(Model $model): tính toán mảng meta đầy đủ sau fallback.
 * - sync(Model $model, array $payload): upsert các trường ghi đè SEO cho model.
 * - titleFor(Model $model, ?SeoMetadata $meta): render thẻ `<title>` cuối.
 * - canonicalFor(Model $model, ?SeoMetadata $meta): tính URL canonical cuối.
 * - robotsFor(?SeoMetadata $meta): tính chuỗi `index/noindex,follow/nofollow`.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : Model chủ dùng `HasSeoMeta` và mảng payload ghi đè SEO.
 * - OUTPUT: Mảng meta đã fallback hoặc bản ghi `SeoMetadata`.
 * =====================================================================
 */
interface SeoMetadataServiceContract
{
    /**
     * CHỨC NĂNG: Giải quyết toàn bộ thẻ meta của model (đã fallback).
     * INPUT: Model $model. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function resolve(Model $model): array;

    /**
     * CHỨC NĂNG: Upsert các trường ghi đè `seo_metadata` cho model chủ.
     * INPUT: Model $model, array<string, mixed> $payload. OUTPUT: SeoMetadata.
     *
     * @param  array<string, mixed>  $payload
     */
    public function sync(Model $model, array $payload): SeoMetadata;

    /**
     * CHỨC NĂNG: Render thẻ `<title>` cuối cùng (ưu tiên ghi đè -> template).
     * INPUT: Model $model, ?SeoMetadata $meta. OUTPUT: string.
     */
    public function titleFor(Model $model, ?SeoMetadata $meta = null): string;

    /**
     * CHỨC NĂNG: Tính Canonical URL cuối (ưu tiên ghi đè -> base_url + slug).
     * INPUT: Model $model, ?SeoMetadata $meta. OUTPUT: ?string.
     */
    public function canonicalFor(Model $model, ?SeoMetadata $meta = null): ?string;

    /**
     * CHỨC NĂNG: Chuỗi robots kết hợp cấu hình model và cấu hình toàn site.
     * INPUT: ?SeoMetadata $meta. OUTPUT: string.
     */
    public function robotsFor(?SeoMetadata $meta): string;
}
