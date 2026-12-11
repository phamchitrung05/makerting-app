<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách sản phẩm.
  =====================================================================

  Trang shell ghép nối `ProductList` tại route
  `/admin/product/products/list` (`admin-product-products-list`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (ủy quyền toàn bộ logic cho `ProductList`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/product/products/list`.
  - OUTPUT: Render `ProductList`.
  =====================================================================
-->
<script setup>
import ProductList from '../../../views/ProductList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <ProductList />
</template>
