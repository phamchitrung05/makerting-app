<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route tạo mới sản phẩm.
  =====================================================================

  Trang shell ghép nối `ProductCreate` tại route
  `/admin/product/products/create` (`admin-product-products-create`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (ủy quyền toàn bộ logic cho `ProductCreate`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/product/products/create`.
  - OUTPUT: Render `ProductCreate`.
  =====================================================================
-->
<script setup>
import ProductCreate from '../../../views/ProductCreate.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <ProductCreate />
</template>
