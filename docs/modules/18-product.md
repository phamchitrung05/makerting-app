# 18. Module Product (`Modules/Product`)

- **Tầng kiến trúc:** Tầng 1 (Danh mục lõi Thương mại điện tử — độc lập, không phụ thuộc `Inventory` / `Order`).
- **Mục đích:** Quản lý danh mục sản phẩm, SKU biến thể (`product_variants`), thông số kỹ thuật, ghi chú tư vấn AI, danh mục loại hình dịch vụ đi kèm (`product_services`) theo danh mục sản phẩm, gắn kết đa hình với `Slug`, `Taxonomy`, `Media` và `Seo`.

---

## 1. Cấu trúc Thư mục

```text
Modules/Product/
├── app/
│   ├── Ai/Entities/ProductQueryEntity.php
│   ├── Enums/ProductStatus.php                  # active | draft | inactive
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── ProductController.php
│   │   │   └── ProductServiceController.php
│   │   ├── Requests/
│   │   │   ├── StoreProductRequest.php
│   │   │   ├── UpdateProductRequest.php
│   │   │   ├── StoreProductServiceItemRequest.php
│   │   │   └── UpdateProductServiceItemRequest.php
│   │   └── Resources/
│   │       ├── ProductResource.php
│   │       └── ProductServiceItemResource.php
│   ├── Models/
│   │   ├── Product.php                          # HasSlug, HasTaxonomy, HasThumbnail, HasGallery, HasSeoMeta
│   │   ├── ProductVariant.php
│   │   └── ProductServiceItem.php               # HasTaxonomy (phạm vi danh mục áp dụng)
│   ├── Providers/ProductServiceProvider.php     # Bind ProductServiceDirectoryContract
│   ├── Register/
│   │   ├── RegisterAiStudio.php
│   │   ├── RegisterCore.php                     # PermissionRegistry, SlugRegistry, TaxonomyRegistry, TableSchemaRegistry
│   │   ├── RegisterMedia.php                    # product.thumbnail, product.gallery
│   │   └── RegisterSeo.php
│   ├── Services/
│   │   ├── ProductService.php                   # Facade CRUD sản phẩm (< 450 dòng)
│   │   ├── Product/
│   │   │   ├── ProductAttributeNormalizer.php
│   │   │   └── ProductVariantSyncService.php
│   │   ├── ProductServiceItemService.php
│   │   └── ProductServiceDirectoryService.php   # Implement Core\Contracts\ProductServiceDirectoryContract
│   └── Tables/
│       ├── ProductTableSchemaProvider.php
│       └── ProductServiceTableSchemaProvider.php
├── database/migrations/
│   ├── 2026_12_13_000001_create_products_table.php
│   ├── 2026_12_13_000002_create_product_variants_table.php
│   ├── 2026_12_14_000003_add_unit_to_product_variants_table.php
│   ├── 2026_12_17_000004_enforce_default_zero_stock_qty_on_products.php
│   └── 2026_12_18_000005_create_product_services_table.php
├── resources/js/
│   ├── components/
│   │   ├── dialogs/ProductServiceFormDialog.vue
│   │   └── ProductForm.vue / ProductInfoCard.vue / ProductPricingCard.vue / ProductVariantsCard.vue / ProductMediaCard.vue / ProductSidebarCard.vue
│   ├── data/productStaticData.js
│   ├── navigation.js
│   ├── pages/{products,services}/
│   ├── services/productApi.js
│   ├── stores/{product.js,productService.js}
│   └── views/{ProductList.vue,ProductCreate.vue,ProductEdit.vue,ProductServiceList.vue}
└── tests/Feature/ProductApiTest.php
```

---

## 2. Database Schema

- **`products`**: `name`, `sku`, `short_description`, `description`, `consultation_notes`, `specifications_json`, `price`, `compare_at_price`, `unit`, `min_order_qty`, `stock_qty` (mặc định `0`), `status`, `has_variants`, `is_featured`, `sort_order`, `created_by`, `updated_by`, `timestamps`, `softDeletes`.
- **`product_variants`**: `product_id`, `name`, `sku` (unique), `price`, `compare_at_price`, `unit`, `min_order_qty`, `stock_qty`, `is_default`, `is_active`, `sort_order`, `timestamps` (không `SoftDeletes`).
- **`product_services`**: `name`, `price`, `sort_order`, `is_active`, `created_by`, `updated_by`, `timestamps` (liên kết danh mục áp dụng qua đa hình `Taxonomy`).

---

## 3. Contracts & Giao tiếp Liên Module

- **Cung cấp (Implement):** `Modules\Core\Contracts\ProductServiceDirectoryContract` (qua `ProductServiceDirectoryService`) để `Order` lọc và snapshot dịch vụ theo danh mục sản phẩm.
- **Gọi qua Contract:** `Modules\Core\Contracts\InventoryCatalogSyncContract` (tự động khởi tạo/đồng bộ tồn kho sang `Inventory` mà không import trực tiếp `Modules\Inventory\*`).

---

## 4. API Endpoints (`/api/v1/admin/product`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/products/options` | `product.view` | Tùy chọn trạng thái & danh mục scope `product` |
| `GET/POST/PUT/DELETE` | `/products` | `product.*` | CRUD sản phẩm, biến thể, media, taxonomy, SEO |
| `GET` | `/services/options` | `product.view` | Danh mục áp dụng cho loại hình dịch vụ |
| `GET/POST/PUT/DELETE` | `/services` | `product.*` | CRUD loại hình dịch vụ đi kèm sản phẩm |
