<?php

namespace Modules\Taxonomy\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình Thẻ (`tags`).
 * =====================================================================
 */
class TagTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'taxonomy_tag';
    }

    public function requiredPermission(): ?string
    {
        return 'taxonomy.view';
    }

    public function filters(): array
    {
        return [
            [
                'key'         => 'scope',
                'label'       => 'Phân vùng',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Dùng chung', 'value' => 'shared'],
                    ['title' => 'Sản phẩm', 'value' => 'product'],
                    ['title' => 'Blog', 'value' => 'blog'],
                    ['title' => 'DNA Ảnh', 'value' => 'visual_style'],
                    ['title' => 'DNA Văn phong', 'value' => 'writing_profile'],
                    ['title' => 'YouTube', 'value' => 'youtube'],
                    ['title' => 'Campaign', 'value' => 'campaign'],
                    ['title' => 'Hộp thư OmniInbox', 'value' => 'omni_inbox'],
                ],
            ],
            [
                'key'         => 'status',
                'label'       => 'Trạng thái',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Hoạt động', 'value' => 'active'],
                    ['title' => 'Tắt', 'value' => 'inactive'],
                ],
            ],
            [
                'key'   => 'created_from',
                'label' => 'Từ ngày',
                'type'  => 'date',
            ],
            [
                'key'   => 'created_to',
                'label' => 'Đến ngày',
                'type'  => 'date',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'title' => 'Tên thẻ', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'scope', 'title' => 'Phân vùng', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'slug', 'title' => 'Slug', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            [
                'key'      => 'scope',
                'callback' => static fn (Builder $q, mixed $val) => $q->scope(is_string($val) ? $val : null),
            ],
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }
}
